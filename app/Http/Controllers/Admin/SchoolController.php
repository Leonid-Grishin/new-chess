<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminFormState;
use App\Models\Promo;
use App\Models\SchoolGoal;
use App\Models\SchoolSlider;
use App\Models\StudentGroup;
use App\Services\NamedImageStorage;
use App\Services\PromoImageStorage;
use App\Services\SchoolGalleryImageStorage;
use App\Services\SchoolImageStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SchoolController extends Controller
{
    public function __construct(
        private PromoImageStorage $promoImages,
        private SchoolGalleryImageStorage $galleryImages,
        private SchoolImageStorage $schoolImages,
    ) {
    }

    /**
     * Страница «Школа» в админке.
     */
    public function index()
    {
        $promos = Promo::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $schoolSliders = SchoolSlider::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $schoolGoal = SchoolGoal::first();

        $studentGroups = StudentGroup::with([
            'items' => function ($query) {
                $query
                    ->orderBy('sort_order')
                    ->orderBy('id');
            },
        ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view(
            'admin.school',
            compact(
                'promos',
                'schoolSliders',
                'schoolGoal',
                'studentGroups'
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Промо-блоки
    |--------------------------------------------------------------------------
    */

    public function storePromo(Request $request)
    {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'image' => [
                'bail',
                'required',
                'image',
                'mimes:png',
                'extensions:png',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'bail',
                'nullable',
                'string',
                $this->textColumnRule(),
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], $this->validationMessages('png'), $this->validationAttributes('Заголовок промоблока'));

        $this->saveWithImages($request, $this->promoImages, ['image'], function (array $names) use ($validated) {
            Promo::create([
                'image' => $names['image'],
                'image_alt' => $validated['image_alt'] ?? null,
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
        });

        return back()->with(
            'success',
            'Промо-блок успешно добавлен.'
        );
    }

    public function updatePromo(
        Request $request,
        Promo $promo
    ) {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'image' => [
                'bail',
                'nullable',
                'image',
                'mimes:png',
                'extensions:png',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'bail',
                'nullable',
                'string',
                $this->textColumnRule(),
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], $this->validationMessages('png'), $this->validationAttributes('Заголовок промоблока'));

        $this->saveWithImages($request, $this->promoImages, ['image'], function (array $names, array &$old) use ($validated, $promo) {
            $promo = Promo::lockForUpdate()->findOrFail($promo->id);
            $promo->fill([
                'image_alt' => $validated['image_alt'] ?? null,
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
            $this->replaceImages($promo, $names, $this->promoImages, $old);
            $promo->saveOrFail();
        });

        return back()->with(
            'success',
            'Промо-блок успешно обновлён.'
        );
    }

    public function destroyPromo(Promo $promo)
    {
        $this->deleteWithImages($promo, $this->promoImages, ['image']);

        return back()->with(
            'success',
            'Промо-блок удалён.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Слайдер школы
    |--------------------------------------------------------------------------
    */

    public function storeSchoolSlider(Request $request)
    {
        AdminFormState::remember($request);
        $validated = $this->validateSchoolSlider(
            $request,
            true
        );

        $this->saveWithImages($request, $this->galleryImages, ['image', 'image_big'], function (array $names) use ($validated) {
            SchoolSlider::create([
                'image' => $names['image'],
                'image_big' => $names['image_big'],
                'image_alt' => $validated['image_alt'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
        });

        return back()->with(
            'success',
            'Слайд школы успешно добавлен.'
        );
    }

    public function updateSchoolSlider(
        Request $request,
        SchoolSlider $schoolSlider
    ) {
        AdminFormState::remember($request);
        $validated = $this->validateSchoolSlider($request);

        $this->saveWithImages($request, $this->galleryImages, ['image', 'image_big'], function (array $names, array &$old) use ($validated, $schoolSlider) {
            $schoolSlider = SchoolSlider::lockForUpdate()->findOrFail($schoolSlider->id);
            $schoolSlider->fill([
                'image_alt' => $validated['image_alt'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
            $this->replaceImages($schoolSlider, $names, $this->galleryImages, $old);
            $schoolSlider->saveOrFail();
        });

        return back()->with(
            'success',
            'Слайд школы успешно обновлён.'
        );
    }

    public function destroySchoolSlider(
        SchoolSlider $schoolSlider
    ) {
        $this->deleteWithImages($schoolSlider, $this->galleryImages, ['image', 'image_big']);

        return back()->with(
            'success',
            'Слайд школы удалён.'
        );
    }

    private function validateSchoolSlider(
        Request $request,
        bool $imageRequired = false
    ): array {
        return $request->validate([
            'image' => [
                'bail',
                $imageRequired ? 'required' : 'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_big' => [
                'bail',
                $imageRequired ? 'required' : 'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], $this->validationMessages(), $this->validationAttributes());
    }

    /*
    |--------------------------------------------------------------------------
    | Цель школы
    |--------------------------------------------------------------------------
    */

    public function updateSchoolGoal(Request $request)
    {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'bail',
                'nullable',
                'string',
                $this->textColumnRule(),
            ],
            'text' => [
                'bail',
                'nullable',
                'string',
                $this->textColumnRule(),
            ],
            'image' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
        ], $this->validationMessages(), $this->validationAttributes('Заголовок цели школы'));

        $this->saveWithImages($request, $this->schoolImages, ['image'], function (array $names, array &$old) use ($validated) {
            $schoolGoal = SchoolGoal::lockForUpdate()->first() ?? new SchoolGoal();
            $schoolGoal->fill([
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'text' => $validated['text'] ?? null,
                'image_alt' => $validated['image_alt'] ?? null,
            ]);
            $this->replaceImages($schoolGoal, $names, $this->schoolImages, $old);
            $schoolGoal->saveOrFail();
        });

        return back()->with(
            'success',
            'Блок «Цель школы» успешно обновлён.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Группы учащихся
    |--------------------------------------------------------------------------
    */

    /**
     * Добавление группы учащихся.
     *
     * Изображение сохраняется в:
     *
     * public/images/school
     *
     * В базе хранится только имя файла без расширения.
     */
    public function storeStudentGroup(Request $request)
    {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'image' => [
                'bail',
                'required',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
            'items' => [
                'nullable',
                'array',
            ],
            'items.*' => ['array:id,text,sort_order'],
            'items.*.id' => ['nullable', 'prohibited'],
            'items.*.text' => [
                'nullable',
                'string',
                'max:1000',
            ],
            'items.*.sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], array_merge($this->validationMessages(), $this->groupItemMessages()), $this->validationAttributes('Название группы'));

        $this->saveWithImages($request, $this->schoolImages, ['image'], function (array $names) use ($validated) {
            $studentGroup = StudentGroup::create([
                'image' => $names['image'],
                'image_alt' => $validated['image_alt'] ?? null,
                'title' => $validated['title'],
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
            $this->saveStudentGroupItems($studentGroup, $validated['items'] ?? []);
        });

        return back()->with(
            'success',
            'Группа учащихся успешно добавлена.'
        );
    }

    /**
     * Обновление группы учащихся.
     */
    public function updateStudentGroup(
        Request $request,
        StudentGroup $studentGroup
    ) {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'image' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_alt' => [
                'nullable',
                'string',
                'max:255',
            ],
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
            'items' => [
                'nullable',
                'array',
            ],
            'items.*' => ['array:id,text,sort_order'],
            'items.*.id' => [
                'bail',
                'nullable',
                'integer',
                'distinct',
                Rule::exists('student_group_items', 'id')->where('student_group_id', $studentGroup->id),
            ],
            'items.*.text' => [
                'nullable',
                'string',
                'max:1000',
            ],
            'items.*.sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], array_merge($this->validationMessages(), $this->groupItemMessages()), $this->validationAttributes('Название группы'));

        $this->saveWithImages($request, $this->schoolImages, ['image'], function (array $names, array &$old) use ($validated, $studentGroup) {
            $studentGroup = StudentGroup::lockForUpdate()->findOrFail($studentGroup->id);
            $studentGroup->fill([
                'image_alt' => $validated['image_alt'] ?? null,
                'title' => $validated['title'],
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);
            $this->replaceImages($studentGroup, $names, $this->schoolImages, $old);
            $studentGroup->saveOrFail();
            $this->saveStudentGroupItems($studentGroup, $validated['items'] ?? []);
        });

        return back()->with(
            'success',
            'Группа учащихся успешно обновлена.'
        );
    }

    /**
     * Удаление группы учащихся.
     */
    public function destroyStudentGroup(
        StudentGroup $studentGroup
    ) {
        $this->deleteWithImages($studentGroup, $this->schoolImages, ['image']);

        return back()->with(
            'success',
            'Группа учащихся удалена.'
        );
    }

    /**
     * Сохранение пунктов группы.
     *
     * Существующие пункты обновляются.
     * Отсутствующие в запросе удаляются.
     * Новые пункты создаются.
     */
    private function saveStudentGroupItems(
        StudentGroup $studentGroup,
        array $items
    ): void {
        $savedItemIds = [];
        $current = $studentGroup->items()->lockForUpdate()->get()->keyBy('id');

        foreach ($items as $index => $itemData) {
            $itemId = $itemData['id'] ?? null;
            $item = $itemId ? $current->get((int) $itemId) : null;
            if ($itemId && $item === null) {
                throw ValidationException::withMessages(['items.'.$index.'.id' => $this->groupItemMessages()['items.*.id.exists']]);
            }
            $text = trim($itemData['text'] ?? '');

            if ($text === '') {
                continue;
            }

            if ($itemId) {
                $item->update([
                    'text' => $text,
                    'sort_order' => $itemData['sort_order'] ?? 0,
                ]);

                $savedItemIds[] = $item->id;
            } else {
                $item = $studentGroup->items()->create([
                    'text' => $text,
                    'sort_order' => $itemData['sort_order'] ?? 0,
                ]);

                $savedItemIds[] = $item->id;
            }
        }

        $studentGroup->items()
            ->whereNotIn('id', $savedItemIds)
            ->delete();
    }

    private function groupItemMessages(): array
    {
        return [
            'items.*.array' => 'Не удалось распознать пункт группы. Обновите страницу.',
            'items.*.id.prohibited' => 'У новой группы не может быть существующих пунктов. Обновите страницу.',
            'items.*.id.integer' => 'Не удалось распознать пункт группы. Обновите страницу.',
            'items.*.id.distinct' => 'Один пункт группы указан несколько раз. Обновите страницу.',
            'items.*.id.exists' => 'Пункт не найден в этой группе или уже удалён. Обновите страницу.',
        ];
    }

    private function saveWithImages(Request $request, NamedImageStorage $images, array $fields, callable $persist): void
    {
        $created = [];
        $old = [];
        try {
            foreach ($fields as $field) {
                if ($request->hasFile($field)) {
                    $created[$field] = $images->store($request->file($field));
                }
            }
            $names = array_map(fn ($path) => pathinfo($path, PATHINFO_FILENAME), $created);
            DB::transaction(function () use ($persist, $names, &$old) {
                $persist($names, $old);
            });
        } catch (\Throwable $exception) {
            foreach ($created as $path) {
                $images->discard($path);
            }
            throw $exception;
        }
        foreach (array_unique($old) as $path) {
            $images->deleteIfUnused($path);
        }
    }

    private function replaceImages(Model $record, array $names, NamedImageStorage $images, array &$old): void
    {
        foreach ($names as $field => $name) {
            $old[] = $images->pathFor($record->{$field});
            $record->{$field} = $name;
        }
    }

    private function deleteWithImages(Model $record, NamedImageStorage $images, array $fields): void
    {
        $paths = DB::transaction(function () use ($record, $images, $fields) {
            $current = $record->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            $paths = array_map(fn ($field) => $images->pathFor($current->{$field}), $fields);
            $current->delete();
            return $paths;
        });
        foreach (array_unique($paths) as $path) {
            $images->deleteIfUnused($path);
        }
    }

    private function textColumnRule(): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && strlen($value) > 65535) {
                $fail('Поле «:attribute» слишком длинное. Сократите текст.');
            }
        };
    }

    private function validationAttributes(string $title = 'Заголовок'): array
    {
        return [
            'title' => $title,
            'image_alt' => 'Описание изображения',
            'description' => 'Описание блока',
            'text' => 'Текст блока',
            'sort_order' => 'Порядок сортировки',
            'items' => 'Пункты группы',
            'items.*.text' => 'Текст пункта',
            'items.*.sort_order' => 'Порядок пункта',
        ];
    }

    private function validationMessages(string $extension = 'jpg'): array
    {
        $messages = [
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'array' => 'Не удалось распознать поле «:attribute». Обновите страницу.',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
                'array' => 'Поле «:attribute» должно содержать не более :max элементов.',
                'file' => 'Файл в поле «:attribute» слишком большой.',
            ],
        ];
        $format = strtoupper($extension).' (.'.$extension.')';
        foreach (['image', 'image_big'] as $field) {
            $messages[$field.'.required'] = 'Добавьте изображение '.$format.'.';
            $messages[$field.'.image'] = 'Загрузите изображение '.$format.'.';
            $messages[$field.'.mimes'] = 'Допустим только формат '.$format.'.';
            $messages[$field.'.extensions'] = 'Требуется расширение .'.$extension.'.';
            $messages[$field.'.max'] = 'Максимальный размер изображения — 5 МБ.';
        }
        return $messages;
    }
}
