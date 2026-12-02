<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Exceptions\RatingUpdateException;
use App\Models\RatingUpdateRun;
use App\Models\Student;
use App\Services\AdminFormState;
use App\Services\RatingUpdater;
use App\Services\StudentImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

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
        $data = $this->validateFields($request);

        return $this->saveWithPhoto($request, $data, function (array $data) {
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
        $data = $this->validateFields($request);

        return $this->saveWithPhoto($request, $data, function (array $data) use ($student) {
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

    private function validateFields(Request $request): array
    {
        AdminFormState::remember($request);
        $rules = [
            'name' => ['bail', 'required', 'string', 'max:45'],
            'parent' => ['bail', 'nullable', 'string', 'max:45'],
            'email' => ['bail', 'nullable', 'string', 'max:45', 'email:rfc'],
            'telephone' => ['bail', 'nullable', 'string', 'max:20', 'regex:/\A\+?(?=[0-9 ()\-.]*[0-9])[0-9 ()\-.]+\z/'],
            'description' => ['bail', 'nullable', 'string', 'max:255'],
            'birth_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:1000-01-01', 'before_or_equal:9999-12-31'],
            'fshr_id' => ['bail', 'nullable', 'regex:/\A[0-9]+\z/', 'numeric', 'max:2147483647'],
            'photo' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
        ];
        $attributes = [
            'name' => 'Имя ученика', 'parent' => 'Имя родителя', 'email' => 'Почта', 'telephone' => 'Телефон',
            'description' => 'Заметки', 'birth_date' => 'Дата рождения', 'fshr_id' => 'ID ФШР',
        ];
        foreach (['classic' => 'Классика', 'rapid' => 'Быстрые', 'blitz' => 'Блиц'] as $type => $label) {
            $rules['rating_'.$type] = ['bail', 'nullable', 'integer', 'min:0', 'max:2147483647'];
            $rules['rating_'.$type.'_change'] = ['bail', 'nullable', 'integer', 'min:-2147483648', 'max:2147483647'];
            $rules['rating_'.$type.'_change_class'] = ['bail', 'nullable', 'string', Rule::in(['up', 'down'])];
            $attributes['rating_'.$type] = 'Рейтинг: '.$label;
            $attributes['rating_'.$type.'_change'] = 'Изменение рейтинга: '.$label;
            $attributes['rating_'.$type.'_change_class'] = 'Направление изменения: '.$label;
        }
        $data = $request->validate($rules, [
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'in' => 'Выберите допустимое значение поля «:attribute».',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
            ],
            'email.email' => 'Укажите корректный адрес электронной почты.',
            'telephone.regex' => 'Укажите телефон цифрами; допустимы +, пробелы, скобки, дефисы и точки.',
            'fshr_id.regex' => 'ID ФШР должен состоять из цифр.',
            'fshr_id.numeric' => 'ID ФШР должен состоять из цифр.',
            'birth_date.date_format' => 'Укажите корректную дату рождения в формате ГГГГ-ММ-ДД.',
            'birth_date.after_or_equal' => 'Укажите дату рождения от 01.01.1000 до 31.12.9999.',
            'birth_date.before_or_equal' => 'Укажите дату рождения от 01.01.1000 до 31.12.9999.',
            'photo.image' => 'Фотография ученика должна быть изображением JPG.',
            'photo.mimes' => 'Фотография ученика должна быть в формате JPG (.jpg).',
            'photo.extensions' => 'Фотография ученика должна иметь расширение .jpg.',
            'photo.max' => 'Фотография ученика не должна превышать 5 МБ.',
        ], $attributes);
        if (isset($data['fshr_id'])) {
            $data['fshr_id'] = (int) $data['fshr_id'];
        }

        return $data;
    }

    private function saveWithPhoto(Request $request, array $data, callable $save, ?string $oldPhoto = null): RedirectResponse
    {
        unset($data['photo']);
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
