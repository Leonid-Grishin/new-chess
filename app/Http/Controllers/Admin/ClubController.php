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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClubController extends Controller
{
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
                'nullable',
                'string',
                'max:255',
            ],
            'sort' => [
                'nullable',
                'integer',
                'min:0',
            ],
        ], $this->imageMessages());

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
                'nullable',
                'string',
                'max:255',
            ],
            'sort' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'is_active' => [
                'nullable',
                'boolean',
            ],
        ], $this->imageMessages());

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
                'nullable',
                'string',
                'max:255',
            ],
            'name' => [
                'nullable',
                'string',
                'max:255',
            ],
            'address' => [
                'nullable',
                'string',
                'max:1000',
            ],
            'address_link' => [
                'nullable',
                'url',
                'max:1000',
            ],
            'sort_order' => [
                'nullable',
                'integer',
                'min:0',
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
                'nullable',
                'string',
                'max:255',
            ],
            'features' => [
                'nullable',
                'array',
            ],
            'features.*.id' => [
                'required',
                'integer',
            ],
            'features.*.title' => [
                'required',
                'string',
                'max:255',
            ],
            'features.*.description' => [
                'required',
                'string',
            ],
            'features.*.sort_order' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'features.*.is_active' => [
                'nullable',
                'boolean',
            ],
        ], $this->imageMessages());

        $this->saveWithImages($request, $this->locationImages, ['image_1', 'image_2'], function (array $names, array &$old) use ($validated, $address) {
            $address = Address::lockForUpdate()->findOrFail($address->id);
            $address->fill([
                'title' => $validated['title'] ?? null,
                'name' => $validated['name'] ?? null,
                'address' => $validated['address'] ?? null,
                'address_link' => $validated['address_link'] ?? null,
                'image_1_alt' => $validated['image_1_alt'] ?? null,
                'image_2_alt' => $validated['image_2_alt'] ?? null,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);

            $this->replaceImages($address, $names, $this->locationImages, $old);
            $address->saveOrFail();

            foreach ($validated['features'] ?? [] as $featureData) {
                $feature = $address->features()
                    ->whereKey($featureData['id'])
                    ->first();

                if (!$feature) {
                    continue;
                }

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
        $validated = $request->validate([
            'title' => [
                'nullable',
                'string',
                'max:255',
            ],
            'image_alt' => [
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
                'nullable',
                'array',
            ],
            'items.*.id' => [
                'required',
                'integer',
            ],
            'items.*.text' => [
                'required',
                'string',
                'max:1000',
            ],
            'items.*.sort_order' => [
                'nullable',
                'integer',
                'min:0',
            ],
            'items.*.is_active' => [
                'nullable',
                'boolean',
            ],
        ], $this->imageMessages());

        $this->saveWithImages($request, $this->onlineImages, ['image'], function (array $names, array &$old) use ($validated) {
            $onlineBlock = ClubOnlineBlock::lockForUpdate()->first() ?? new ClubOnlineBlock();
            $onlineBlock->fill([
                'title' => $validated['title'] ?? null,
                'image_alt' => $validated['image_alt'] ?? null,
            ]);

            $this->replaceImages($onlineBlock, $names, $this->onlineImages, $old);
            $onlineBlock->saveOrFail();

            foreach ($validated['items'] ?? [] as $itemData) {
                $item = $onlineBlock->items()
                    ->whereKey($itemData['id'])
                    ->first();

                if (!$item) {
                    continue;
                }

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
        $validated = $request->validate([
            'title' => [
                'required',
                'string',
                'max:255',
            ],
            'description' => [
                'nullable',
                'string',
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
                'nullable',
                'string',
                'max:255',
            ],
            'items' => [
                'nullable',
                'array',
            ],
            'items.*.id' => [
                'required',
                'integer',
            ],
            'items.*.title' => [
                'required',
                'string',
                'max:255',
            ],
            'items.*.description' => [
                'required',
                'string',
            ],
            'items.*.sort_order' => [
                'nullable',
                'integer',
                'min:0',
            ],
        ], $this->imageMessages());

        $this->saveWithImages($request, $this->campImages, ['image_1', 'image_2'], function (array $names, array &$old) use ($validated) {
            $campBlock = ClubCampBlock::lockForUpdate()->first() ?? new ClubCampBlock();
            $campBlock->fill([
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'image_1_alt' => $validated['image_1_alt'] ?? null,
                'image_2_alt' => $validated['image_2_alt'] ?? null,
            ]);

            $this->replaceImages($campBlock, $names, $this->campImages, $old);
            $campBlock->saveOrFail();

            foreach ($validated['items'] ?? [] as $itemData) {
                $item = $campBlock->items()
                    ->whereKey($itemData['id'])
                    ->first();

                if (!$item) {
                    continue;
                }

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

    private function imageMessages(): array
    {
        $messages = [];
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
