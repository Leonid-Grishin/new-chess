<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AdminFormState;
use App\Models\Address;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\ClubSliderImage;
use App\Services\ClubCampImageStorage;
use App\Services\ClubImageStorage;
use App\Services\ClubLocationImageStorage;
use App\Services\ClubOnlineImageStorage;
use App\Services\ClubSliderImageStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ClubController extends Controller
{
    private const ITEM_NOT_FOUND = 'Пункт не найден в этом блоке или уже удалён. Обновите страницу.';

    public function __construct(
        private ClubSliderImageStorage $sliderImages,
        private ClubLocationImageStorage $locationImages,
        private ClubOnlineImageStorage $onlineImages,
        private ClubCampImageStorage $campImages,
    ) {
    }

    public function index()
    {
        $slides = ClubSliderImage::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get();

        $addresses = Address::with([
            'features' => function ($query) {
                $query
                    ->orderBy('sort_order')
                    ->orderBy('id');
            },
        ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $onlineBlock = ClubOnlineBlock::with([
            'items' => function ($query) {
                $query
                    ->orderBy('sort_order')
                    ->orderBy('id');
            },
        ])->first();

        $campBlock = ClubCampBlock::with([
            'items' => function ($query) {
                $query
                    ->orderBy('sort_order')
                    ->orderBy('id');
            },
        ])->first();

        return view('admin.club', compact(
            'slides',
            'addresses',
            'onlineBlock',
            'campBlock'
        ));
    }

    public function storeSlide(Request $request)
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
            'alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'sort' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:2147483647',
            ],
        ], $this->validationMessages(), $this->validationAttributes());

        $this->saveWithImages($request, $this->sliderImages, ['image'], function (array $names) use ($validated) {
            ClubSliderImage::create([
                'filename' => $names['image'],
                'alt' => $validated['alt'] ?? null,
                'sort' => $validated['sort'] ?? 0,
                'is_active' => true,
            ]);
        });

        return back()->with(
            'success',
            'Слайд успешно добавлен.'
        );
    }

    public function updateSlide(
        Request $request,
                $id
    ) {
        AdminFormState::remember($request);
        $slide = ClubSliderImage::findOrFail($id);

        $validated = $request->validate([
            'alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'sort' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:2147483647',
            ],
            'is_active' => [
                'bail',
                'nullable',
                'boolean',
            ],
        ], $this->validationMessages(), $this->validationAttributes());

        $slide->update([
            'alt' => $validated['alt'] ?? null,
            'sort' => $validated['sort'] ?? $slide->sort,
            'is_active' => $request->boolean('is_active'),
        ]);

        return back()->with(
            'success',
            'Слайд обновлён.'
        );
    }

    public function destroySlide($id)
    {
        $path = DB::transaction(function () use ($id) {
            $slide = ClubSliderImage::lockForUpdate()->findOrFail($id);
            $path = $this->sliderImages->pathFor($slide->filename);
            $slide->delete();
            return $path;
        });
        $this->sliderImages->deleteIfUnused($path);
        return back()->with(
            'success',
            'Слайд удалён.'
        );
    }

    public function updateAddress(
        Request $request,
        Address $address
    ) {
        AdminFormState::remember($request);
        $validated = $request->validate([
            'title' => [
                'bail',
                'required',
                'string',
                'max:255',
            ],
            'name' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'address' => [
                'bail',
                'nullable',
                'string',
                'max:1000',
            ],
            'address_link' => [
                'bail',
                'nullable',
                'string',
                'url',
                'max:255',
            ],
            'sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
            'image_1' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_1_alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'image_2' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_2_alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'features' => [
                'bail',
                'nullable',
                'array',
            ],
            'features.*' => ['bail', 'required', 'array:id,title,description,sort_order,is_active'],
            'features.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('address_features', 'id')->where('address_id', $address->id),
            ],
            'features.*.title' => [
                'bail',
                'required',
                'string',
                'max:255',
            ],
            'features.*.description' => [
                'bail',
                'required',
                'string',
                $this->textColumnRule(),
            ],
            'features.*.sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
            'features.*.is_active' => [
                'bail',
                'nullable',
                'boolean',
            ],
        ], $this->validationMessages(), $this->validationAttributes('Заголовок адреса'));

        $this->saveWithImages($request, $this->locationImages, ['image_1', 'image_2'], function (array $names, array &$old) use ($validated, $address) {
            $address = Address::lockForUpdate()->findOrFail($address->id);
            $address->fill([
                'title' => $validated['title'],
                'name' => $validated['name'] ?? null,
                'address' => $validated['address'] ?? null,
                'address_link' => $validated['address_link'] ?? null,
                'image_1_alt' => $validated['image_1_alt'] ?? null,
                'image_2_alt' => $validated['image_2_alt'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);

            $this->replaceImages($address, $names, $this->locationImages, $old);
            $address->saveOrFail();

            foreach ($validated['features'] ?? [] as $index => $featureData) {
                $feature = $this->ownedItem($address->features(), $featureData['id'], 'features.'.$index.'.id');

                $feature->update([
                    'title' => $featureData['title'],
                    'description' => $featureData['description'],
                    'sort_order' => $featureData['sort_order'] ?? 0,
                    'is_active' => !empty(
                    $featureData['is_active']
                    ),
                ]);
            }
        });

        return back()->with(
            'success',
            'Данные адреса успешно сохранены.'
        );
    }

    public function updateOnlineBlock(Request $request)
    {
        AdminFormState::remember($request);
        $onlineBlock = ClubOnlineBlock::first() ?? new ClubOnlineBlock();
        $validated = $request->validate([
            'title' => [
                'bail',
                'required',
                'string',
                'max:255',
            ],
            'image_alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'image' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'items' => [
                'bail',
                'nullable',
                'array',
            ],
            'items.*' => ['bail', 'required', 'array:id,text,sort_order,is_active'],
            'items.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('club_online_block_items', 'id')->where('club_online_block_id', $onlineBlock->id),
            ],
            'items.*.text' => [
                'bail',
                'required',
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
            'items.*.is_active' => [
                'bail',
                'nullable',
                'boolean',
            ],
        ], $this->validationMessages(), $this->validationAttributes('Заголовок онлайн-блока'));

        $this->saveWithImages($request, $this->onlineImages, ['image'], function (array $names, array &$old) use ($validated, $onlineBlock) {
            $onlineBlock = $onlineBlock->exists ? ClubOnlineBlock::lockForUpdate()->findOrFail($onlineBlock->id) : $onlineBlock;
            $onlineBlock->fill([
                'title' => $validated['title'],
                'image_alt' => $validated['image_alt'] ?? null,
            ]);

            $this->replaceImages($onlineBlock, $names, $this->onlineImages, $old);
            $onlineBlock->saveOrFail();

            foreach ($validated['items'] ?? [] as $index => $itemData) {
                $item = $this->ownedItem($onlineBlock->items(), $itemData['id'], 'items.'.$index.'.id');

                $item->update([
                    'text' => $itemData['text'],
                    'sort_order' => $itemData['sort_order'] ?? 0,
                    'is_active' => !empty(
                    $itemData['is_active']
                    ),
                ]);
            }
        });

        return back()->with(
            'success',
            'Блок онлайн-обучения успешно сохранён.'
        );
    }

    public function updateCampBlock(Request $request)
    {
        AdminFormState::remember($request);
        $campBlock = ClubCampBlock::first() ?? new ClubCampBlock();
        $validated = $request->validate([
            'title' => [
                'bail',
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
            'image_1' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_1_alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'image_2' => [
                'bail',
                'nullable',
                'image',
                'mimes:jpg',
                'extensions:jpg',
                'max:5120',
            ],
            'image_2_alt' => [
                'bail',
                'nullable',
                'string',
                'max:255',
            ],
            'items' => [
                'bail',
                'nullable',
                'array',
            ],
            'items.*' => ['bail', 'required', 'array:id,title,description,sort_order'],
            'items.*.id' => [
                'bail',
                'required',
                'integer',
                'distinct',
                Rule::exists('club_camp_block_items', 'id')->where('club_camp_block_id', $campBlock->id),
            ],
            'items.*.title' => [
                'bail',
                'required',
                'string',
                'max:255',
            ],
            'items.*.description' => [
                'bail',
                'required',
                'string',
                $this->textColumnRule(),
            ],
            'items.*.sort_order' => [
                'bail',
                'nullable',
                'integer',
                'min:0',
                'max:4294967295',
            ],
        ], $this->validationMessages(), $this->validationAttributes('Заголовок лагеря'));

        $this->saveWithImages($request, $this->campImages, ['image_1', 'image_2'], function (array $names, array &$old) use ($validated, $campBlock) {
            $campBlock = $campBlock->exists ? ClubCampBlock::lockForUpdate()->findOrFail($campBlock->id) : $campBlock;
            $campBlock->fill([
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'image_1_alt' => $validated['image_1_alt'] ?? null,
                'image_2_alt' => $validated['image_2_alt'] ?? null,
            ]);

            $this->replaceImages($campBlock, $names, $this->campImages, $old);
            $campBlock->saveOrFail();

            foreach ($validated['items'] ?? [] as $index => $itemData) {
                $item = $this->ownedItem($campBlock->items(), $itemData['id'], 'items.'.$index.'.id');

                $item->update([
                    'title' => $itemData['title'],
                    'description' => $itemData['description'],
                    'sort_order' => $itemData['sort_order'] ?? 0,
                ]);
            }
        });

        return back()->with(
            'success',
            'Блок «Шахматный лагерь» успешно сохранён.'
        );
    }

    private function ownedItem(HasMany $items, int|string $id, string $field): Model
    {
        $item = $items->whereKey($id)->lockForUpdate()->first();
        if (!$item) {
            throw ValidationException::withMessages([$field => self::ITEM_NOT_FOUND]);
        }

        return $item;
    }

    private function saveWithImages(Request $request, ClubImageStorage $images, array $fields, callable $persist): void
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

    private function replaceImages(Model $record, array $names, ClubImageStorage $images, array &$old): void
    {
        foreach ($names as $field => $name) {
            $old[] = $images->pathFor($record->{$field});
            $record->{$field} = $name;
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
            'title' => $title, 'name' => 'Название', 'address' => 'Адрес', 'address_link' => 'Ссылка на карту',
            'alt' => 'Описание фотографии', 'image_alt' => 'Описание фотографии',
            'image_1_alt' => 'Описание первой фотографии', 'image_2_alt' => 'Описание второй фотографии',
            'sort' => 'Сортировка слайда', 'sort_order' => 'Порядок сортировки', 'is_active' => 'Активность',
            'description' => 'Описание блока', 'features' => 'Особенности адреса', 'items' => 'Пункты блока',
            'features.*.id' => 'Номер особенности', 'features.*.title' => 'Название особенности',
            'features.*.description' => 'Описание особенности', 'features.*.sort_order' => 'Порядок особенности',
            'features.*.is_active' => 'Активность особенности', 'items.*.id' => 'Номер пункта',
            'items.*.title' => 'Название пункта', 'items.*.description' => 'Описание пункта',
            'items.*.text' => 'Текст пункта', 'items.*.sort_order' => 'Порядок пункта', 'items.*.is_active' => 'Активность пункта',
        ];
    }

    private function validationMessages(): array
    {
        $messages = [
            'required' => 'Заполните поле «:attribute».',
            'string' => 'Поле «:attribute» должно быть текстом.',
            'url' => 'Укажите корректную ссылку в поле «:attribute».',
            'integer' => 'Поле «:attribute» должно быть целым числом.',
            'boolean' => 'Недопустимое значение поля «:attribute».',
            'array' => 'Не удалось распознать поле «:attribute». Обновите страницу.',
            'exists' => self::ITEM_NOT_FOUND,
            'distinct' => 'Один и тот же пункт указан несколько раз. Обновите страницу.',
            'min' => ['numeric' => 'Поле «:attribute» не может быть меньше :min.'],
            'max' => [
                'numeric' => 'Поле «:attribute» не может быть больше :max.',
                'string' => 'Поле «:attribute» должно содержать не более :max символов.',
                'array' => 'Поле «:attribute» должно содержать не более :max элементов.',
                'file' => 'Файл в поле «:attribute» слишком большой.',
            ],
        ];
        foreach (['image', 'image_1', 'image_2'] as $field) {
            $messages[$field.'.required'] = 'Добавьте изображение JPG (.jpg).';
            $messages[$field.'.image'] = 'Загрузите изображение JPG (.jpg).';
            $messages[$field.'.mimes'] = 'Допустим только формат JPG (.jpg).';
            $messages[$field.'.extensions'] = 'Требуется расширение .jpg.';
            $messages[$field.'.max'] = 'Максимальный размер изображения — 5 МБ.';
        }
        return $messages;
    }
}
