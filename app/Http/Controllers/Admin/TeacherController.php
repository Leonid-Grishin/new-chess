<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Teacher;
use App\Services\AdminFormState;
use App\Services\TeacherImageStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TeacherController extends Controller
{
    private const ACHIEVEMENT_NOT_FOUND = 'Достижение не найдено у этого преподавателя. Обновите страницу.';

    public function __construct(private TeacherImageStorage $images)
    {
    }

    public function index()
    {
        $teachers = Teacher::orderBy('order', 'asc')->get();
        return view('admin.teachers.index', ['teachers' => $teachers]);
    }

    public function create()
    {
        return view('admin.teachers.create');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedData($request);

        return $this->saveWithImages($request, function (array $images, array &$oldImages) use ($data) {
            $teacher = Teacher::create(array_merge(Arr::except($data, ['image', 'camp_image', 'achievement']), $images));
            $this->saveAchievements($teacher, $data['achievement'] ?? []);
            return redirect()->route('admin.teachers')->with('success', 'Преподаватель добавлен');
        });
    }

    public function edit(string $id)
    {
        $teacher = Teacher::with('achievements')->findOrFail($id);
        return view('admin.teachers.edit', ['teacher' => $teacher]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $teacher = Teacher::findOrFail($id);
        $data = $this->validatedData($request, $teacher);

        return $this->saveWithImages($request, function (array $images, array &$oldImages) use ($data, $teacher) {
            $teacher = Teacher::lockForUpdate()->findOrFail($teacher->id);
            $oldImages = [$teacher->image, $teacher->camp_image];
            $teacher->fill(array_merge(Arr::except($data, ['image', 'camp_image', 'achievement']), $images))->saveOrFail();
            $this->saveAchievements($teacher, $data['achievement'] ?? []);
            return redirect()->route('admin.teachers')->with('success', 'Данные преподавателя обновлены');
        });
    }

    private function validatedData(Request $request, ?Teacher $teacher = null): array
    {
        AdminFormState::remember($request);
        $data = $request->validate([
            'name' => ['bail', 'required', 'string', 'max:255'],
            'rank' => ['bail', 'required', 'string', 'max:255'],
            'order' => ['bail', 'required', 'integer', 'min:-2147483648', 'max:2147483647'],
            'camp_order' => ['bail', 'nullable', 'integer', 'min:-2147483648', 'max:2147483647'],
            'tg' => ['bail', 'nullable', 'string', 'max:255'],
            'is_camp_teacher' => ['bail', 'nullable', 'boolean'],
            'image' => ['bail', $teacher ? 'nullable' : 'required', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'camp_image' => ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'],
            'achievement' => ['bail', 'nullable', 'array'],
            'achievement.*' => ['bail', 'required', 'array:id,title,order,is_camp_achievement'],
            'achievement.*.id' => $teacher
                ? ['bail', 'nullable', 'integer', 'distinct', Rule::exists('teacher_achievements', 'id')->where('teacher_id', $teacher->id)]
                : ['nullable', 'prohibited'],
            'achievement.*.title' => ['bail', 'required', 'string', 'max:255'],
            'achievement.*.order' => ['bail', 'nullable', 'integer', 'min:-2147483648', 'max:2147483647'],
            'achievement.*.is_camp_achievement' => ['bail', 'nullable', 'boolean'],
        ], array_merge([
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'boolean' => 'Недопустимое значение поля «:attribute».',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
            ],
            'achievement.array' => 'Не удалось распознать список достижений. Обновите страницу.',
            'achievement.*.array' => 'Не удалось распознать строку достижения. Обновите страницу.',
            'achievement.*.id.prohibited' => 'У нового преподавателя не может быть существующих достижений. Обновите страницу.',
            'achievement.*.id.integer' => 'Не удалось распознать достижение. Обновите страницу.',
            'achievement.*.id.distinct' => 'Одно достижение указано несколько раз. Обновите страницу.',
            'achievement.*.id.exists' => self::ACHIEVEMENT_NOT_FOUND,
            'image.required' => 'Добавьте изображение JPG (.jpg).',
        ], $this->imageMessages()), [
            'name' => 'Имя', 'rank' => 'Звание', 'order' => 'Порядок сортировки',
            'camp_order' => 'Порядок для лагеря', 'tg' => 'Контакт преподавателя',
            'is_camp_teacher' => 'Преподаватель лагеря',
            'achievement.*' => 'Достижение', 'achievement.*.title' => 'Текст достижения',
            'achievement.*.order' => 'Порядок достижения', 'achievement.*.is_camp_achievement' => 'Достижение для лагеря',
        ]);
        $data['is_camp_teacher'] = $request->boolean('is_camp_teacher');
        return $data;
    }

    private function saveAchievements(Teacher $teacher, array $rows): void
    {
        $savedIds = [];
        foreach ($rows as $index => $row) {
            $id = $row['id'] ?? null;
            $achievement = $id ? $teacher->achievements()->whereKey($id)->lockForUpdate()->first() : null;
            if ($id && !$achievement) {
                throw ValidationException::withMessages(['achievement.'.$index.'.id' => self::ACHIEVEMENT_NOT_FOUND]);
            }
            $attributes = [
                'title' => $row['title'],
                'order' => $row['order'] ?? 0,
                'is_camp_achievement' => in_array($row['is_camp_achievement'] ?? null, [true, 1, '1'], true),
            ];
            if ($achievement) {
                $achievement->fill($attributes)->saveOrFail();
            } else {
                $achievement = $teacher->achievements()->create($attributes);
            }
            $savedIds[] = $achievement->id;
        }
        $teacher->achievements()->whereNotIn('id', $savedIds)->delete();
    }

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

    private function saveWithImages(Request $request, callable $save): RedirectResponse
    {
        $images = [];
        $oldImages = [];
        try {
            foreach (['image', 'camp_image'] as $field) {
                if ($request->hasFile($field)) {
                    $images[$field] = $this->images->store($request->file($field));
                }
            }
            $response = DB::transaction(function () use ($save, $images, &$oldImages) {
                return $save($images, $oldImages);
            });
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
