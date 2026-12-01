<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Models\TeacherAchievement;
use App\Services\TeacherImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TeacherController extends Controller
{
    public function __construct(private TeacherImageStorage $images)
    {
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $teachers = Teacher::orderBy('order', 'asc')->get();
        return view('admin.teachers.index', ['teachers' => $teachers]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('admin.teachers.create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        $rules = [
            'name' => ['required'],
            'rank' => ['required'],
            'order' => ['required'],
            'image' => ['bail', 'required', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'camp_image' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
        ];

        $messages = [
            'name.required' => 'Укажите Имя',
            'rank.required' => 'Укажите Звание',
            'order.required' => 'Укажите Порядок сортировки',
            'image.required' => 'Добавьте Изображение jpg',
            'image.mimes' => 'Изображение должно быть в формате jpg',
        ];

        $request->validate($rules, array_merge($messages, $this->imageMessages()));
        $data = $request->except(['image', 'camp_image']);

        if(isset($data['is_camp_teacher'])){
            $data['is_camp_teacher'] = 1;
        } else {
            $data['is_camp_teacher'] = 0;
        }

        return $this->saveWithImages($request, function (array $images) use ($data) {
            $data = array_merge($data, $images);
            $teacher = Teacher::create($data);

            if(isset($data['achievement']) and count($data['achievement']) > 0) {
                $achievements = [];
                foreach ($data['achievement'] as $achievement) {
                    $achievements[] = new TeacherAchievement([
                        'title' => $achievement['title'] ?? '',
                        'order' => $achievement['order'] ?? 0,
                        'is_camp_achievement' => $achievement['is_camp_achievement'] ?? 0,
                    ]);
                }
                $teacher->achievements()->saveMany($achievements);
            }

            return redirect()->route('admin.teachers')->with('success', 'Преподаватель добавлен');
        });
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        $teacher = Teacher::findOrFail($id);
        return view('admin.teachers.edit', ['teacher' => $teacher]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $teacher = Teacher::findOrFail($id);
        $rules = [
            'name' => ['required'],
            'rank' => ['required'],
            'order' => ['required'],
            'image' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'camp_image' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'achievement' => ['nullable', 'array'],
            'achievement.*' => ['array'],
            'achievement.*.id' => ['bail', 'nullable', 'integer', Rule::exists('teacher_achievements', 'id')->where('teacher_id', $id)],
        ];

        $messages = [
            'name.required' => 'Укажите Имя',
            'rank.required' => 'Укажите Звание',
            'order.required' => 'Укажите Порядок сортировки',
        ];



        $request->validate($rules, array_merge($messages, $this->imageMessages(), [
            'achievement.array' => 'Не удалось распознать список достижений. Обновите страницу.',
            'achievement.*.array' => 'Не удалось распознать строку достижения. Обновите страницу.',
            'achievement.*.id.integer' => 'Не удалось распознать достижение. Обновите страницу.',
            'achievement.*.id.exists' => 'Достижение не найдено у этого преподавателя. Обновите страницу.',
        ]));

        return $this->saveWithImages(
            $request,
            fn (array $images) => $this->updateTeacher($request, $teacher, $images),
            [$teacher->image, $teacher->camp_image],
        );
    }

    private function updateTeacher(Request $request, Teacher $teacher, array $images)
    {
        $id = $teacher->getKey();
        $data = array_merge($request->except(['image', 'camp_image']), $images);

        if(isset($data['is_camp_teacher'])){
            $data['is_camp_teacher'] = 1;
        } else {
            $data['is_camp_teacher'] = 0;
        }

        $teacher->update($data);

        $currentTeacherAchievements = TeacherAchievement::where('teacher_id', $id)->get();

        $newTeacherAchievements = array_filter($request->achievement ?? [], function($teacherAchievement){
            return !isset($teacherAchievement['id']);
        });

        $idsTeacherAchievements = array_map(function ($teacherAchievement){
            return $teacherAchievement['id'];
        }, array_filter($request->achievement ?? [], function($teacherAchievement){
            return isset($teacherAchievement['id']);
        }));

        $removedTeacherAchievements = $currentTeacherAchievements->filter(function($teacherAchievement) use($idsTeacherAchievements) {
            return !in_array($teacherAchievement->id, $idsTeacherAchievements);
        });

        $remainAchievements = $currentTeacherAchievements->filter(function($teacherAchievement) use($idsTeacherAchievements) {
            return in_array($teacherAchievement->id, $idsTeacherAchievements);
        });

        $remainIdsAchievements = $remainAchievements->map(function ($teacherAchievement) {
            return $teacherAchievement->id;
        } )->toArray();

        $remainTeacherAchievements = array_filter($request->achievement ?? [], function ($teacherAchievement) use($remainIdsAchievements) {
            return isset($teacherAchievement['id']) && in_array($teacherAchievement['id'], $remainIdsAchievements);
        });

        $remainAchievements = $remainAchievements->mapWithKeys(function ($teacherAchievement, $key) {
            return [$teacherAchievement->id => $teacherAchievement];
        });

        if(count($removedTeacherAchievements)) {
            foreach ($removedTeacherAchievements as $removedTeacherAchievement) {
                TeacherAchievement::destroy($removedTeacherAchievement->id);
            }
        }

        if(count($newTeacherAchievements)) {
            foreach ($newTeacherAchievements as $newTeacherAchievement) {
                $newTeacherAchievement['teacher_id'] = $teacher->id;
                TeacherAchievement::create($newTeacherAchievement);
            }
        }

        //dd($remainTeacherAchievements);

        if(count($remainTeacherAchievements)) {
            foreach ($remainTeacherAchievements as $remainTeacherAchievement) {
                if(isset($remainTeacherAchievement['is_camp_achievement'])) {

                    $remainTeacherAchievement['is_camp_achievement'] = 1;
                } else {
                    $remainTeacherAchievement['is_camp_achievement'] = 0;
                }
                $remainAchievements[$remainTeacherAchievement['id']]->update($remainTeacherAchievement);
            }
        }

        return redirect()->route('admin.teachers')->with('success', 'Данные преподавателя обновлены');
    }


    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $teacher = Teacher::findOrFail($id);
        $oldImages = [$teacher->image, $teacher->camp_image];
        $teacher->delete();
        foreach (array_unique($oldImages) as $path) {
            $this->images->deleteIfUnused($path);
        }

        return redirect()->route('admin.teachers')->with('success', 'Преподаватель удалена');
    }

    private function saveWithImages(Request $request, callable $save, array $oldImages = []): RedirectResponse
    {
        $images = [];

        try {
            foreach (['image', 'camp_image'] as $field) {
                if ($request->hasFile($field)) {
                    $images[$field] = $this->images->store($request->file($field));
                }
            }

            $response = DB::transaction(fn () => $save($images));
        } catch (\Throwable $exception) {
            foreach ($images as $path) {
                $this->images->discard($path);
            }
            throw $exception;
        }

        foreach (array_unique($oldImages) as $path) {
            $this->images->deleteIfUnused($path);
        }

        return $response;
    }

    private function imageMessages(): array
    {
        $messages = [];
        foreach (['image' => 'Фотография преподавателя', 'camp_image' => 'Фотография для лагеря'] as $field => $label) {
            $messages[$field.'.image'] = $label.' должна быть изображением JPG.';
            $messages[$field.'.mimes'] = $label.' должна быть в формате JPG (.jpg).';
            $messages[$field.'.extensions'] = $label.' должна иметь расширение .jpg.';
            $messages[$field.'.max'] = $label.' не должна превышать 5 МБ.';
        }

        return $messages;
    }
}
