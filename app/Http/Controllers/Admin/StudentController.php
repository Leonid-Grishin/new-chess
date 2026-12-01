<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exceptions\RatingUpdateException;
use App\Models\RatingUpdateRun;
use App\Models\Student;
use App\Services\RatingUpdater;
use App\Services\StudentImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StudentController extends Controller
{
    public function __construct(private StudentImageStorage $images)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $students = Student::all();
        $ratingRuns = collect(RatingUpdateRun::TYPE_LABELS)->map(fn ($label, $type) =>
            RatingUpdateRun::whereJsonContains('types', $type)->latest('id')->first()
        );
        $skippedIds = $ratingRuns->filter()->flatMap(fn (RatingUpdateRun $run) => array_column($run->skipped_details, 'student_id'))->unique();
        $ratingStudentNames = Student::withTrashed()->whereIn('id', $skippedIds)->pluck('name', 'id');

        return view('admin.students.index', compact('students', 'ratingRuns', 'ratingStudentNames'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('admin.students.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->validateFields($request);

        return $this->saveWithPhoto($request, function (array $data) {
            Student::create($data);

            return redirect()->route('admin.students')->with('success', 'Ученик добавлен');
        });
    }

    /**
     * @param  int  $id
     * Display the specified resource.
     */
    public function show($id)
    {
        $student = Student::findOrFail($id);
        return view('admin.students.show', ['student' => $student]);
    }

    /**
     * @param  int  $id
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        $student = Student::findOrFail($id);
        return view('admin.students.edit', ['student' => $student]);
    }

    /**
     * @param  int  $id
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): RedirectResponse
    {
        $student = Student::findOrFail($id);
        $this->validateFields($request);

        return $this->saveWithPhoto($request, function (array $data) use ($student) {
            $student->update($data);

            return redirect()->route('admin.students')->with('success', 'Информация по ученику обновлена');
        }, $student->photo);
    }

    /**
     * @param  int  $id
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        Student::findOrFail($id)->delete();

        Cache::forget('ratingClassic');
        Cache::forget('ratingRapid');

        return redirect()->route('admin.students')->with('success',  'Ученик удален');
    }

    public function trashed()
    {
        $students = Student::onlyTrashed()->get();
        return view('admin.students.trashed', ['students' => $students]);
    }

    /**
     * @param  int  $id
     * Полное удаление ученика.
     */
    public function destroyForever($id)
    {
        $student = Student::onlyTrashed()->findOrFail($id);
        $oldPhoto = $student->photo;
        $student->forceDelete();
        $this->images->deleteIfUnused($oldPhoto);

        return redirect()->route('admin.students')->with('success',  'Ученик удален навсегда');
    }

    /**
     * @param  int  $id
     * Восстановление ученика.
     */
    public function restore($id)
    {
        Student::onlyTrashed()->findOrFail($id)->restore();

        Cache::forget('ratingClassic');
        Cache::forget('ratingRapid');

        return redirect()->route('admin.students')->with('success',  'Ученик восстановлен');
    }

    private function validateFields(Request $request): void
    {
        $request->validate([
            'name' => ['required'],
            'birth_date' => ['nullable', 'date'],
            'photo' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
        ], [
            'name.required' => 'Укажите Имя',
            'birth_date.date' => 'Не верный формат даты',
            'photo.image' => 'Фотография ученика должна быть изображением JPG.',
            'photo.mimes' => 'Фотография ученика должна быть в формате JPG (.jpg).',
            'photo.extensions' => 'Фотография ученика должна иметь расширение .jpg.',
            'photo.max' => 'Фотография ученика не должна превышать 5 МБ.',
        ]);
    }

    private function saveWithPhoto(Request $request, callable $save, ?string $oldPhoto = null): RedirectResponse
    {
        $data = $request->except(['photo']);
        $newPhoto = null;

        try {
            if ($request->hasFile('photo')) {
                $newPhoto = $this->images->store($request->file('photo'));
                $data['photo'] = $newPhoto;
            }

            $response = DB::transaction(fn () => $save($data));
        } catch (\Throwable $exception) {
            if ($newPhoto !== null) {
                $this->images->discard($newPhoto);
            }
            throw $exception;
        }

        if ($newPhoto !== null) {
            $this->images->deleteIfUnused($oldPhoto);
        }
        Cache::forget('ratingClassic');
        Cache::forget('ratingRapid');

        return $response;
    }

    public function ratingUpdate(RatingUpdater $updater): RedirectResponse
    {
        try {
            $run = $updater->run(['classic', 'rapid'], 'manual');
            $message = [
                'level' => $run->status === 'failed' ? 'danger' : (in_array($run->status, ['partial', 'warning'], true) ? 'warning' : 'success'),
                'text' => $run->summary(),
            ];
        } catch (RatingUpdateException $exception) {
            $message = ['level' => 'warning', 'text' => $exception->getMessage()];
        } catch (\Throwable $exception) {
            Log::error('Не удалось начать обновление рейтингов', ['exception' => $exception]);
            $message = ['level' => 'danger', 'text' => 'Не удалось начать обновление рейтингов. Подробности записаны в журнале.'];
        }

        return redirect()->route('admin.students')->with('rating_update_message', $message);
    }
}
