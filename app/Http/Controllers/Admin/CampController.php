<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampAboutFeatureItem;
use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use App\Models\CampPrice;
use App\Models\CampPriceInclude;
use App\Models\CampScheduleActivity;
use App\Models\CampScheduleEducation;
use App\Models\CampScheduleMeal;
use App\Services\CampIntroFileStorage;
use App\Services\CampSliderUpdater;
use App\Src\Functions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CampController extends Controller
{
    private const INTRO_FIELDS = ['intro_video_poster' => 'jpg', 'intro_video_short' => 'mp4', 'intro_video_big' => 'mp4'];

    public function __construct(private CampIntroFileStorage $introFiles)
    {
    }
    public function index()
    {
        //return view('admin.camp');
    }
    public function edit()
    {
        $camp = Camp::firstOrFail();
        $prices = CampPrice::orderBy('order')->get();
        $priceIncludes = CampPriceInclude::orderBy('order')->get();
        $educations = CampScheduleEducation::all();
        $meals = CampScheduleMeal::all();
        $activities = CampScheduleActivity::all();
        $features = CampAboutFeature::orderBy('order', 'ASC')
            ->with('items')
            ->get();

       return view('admin.camp', [
           'camp' => $camp,
           'prices' => $prices,
           'priceIncludes' => $priceIncludes,
           'educations' => $educations,
           'meals' => $meals,
           'activities' => $activities,
           'features' => $features,
           ]);
    }

    public function update(Request $request)
    {
        $camp = Camp::firstOrFail();
        $this->validateIntroFiles($request);
        $this->validateLists($request, [
            'campPrices' => 'camp_prices',
            'campPriceIncludes' => 'camp_price_includes',
            'campEducations' => 'camp_schedule_educations',
            'campMeals' => 'camp_schedule_meals',
            'campActivities' => 'camp_schedule_activities',
            'campFeatures' => 'camp_about_features',
        ], [
            'campFeatures.*.items' => ['nullable', 'array'],
            'campFeatures.*.items.*' => ['array'],
            'campFeatures.*.items.*.id' => ['nullable', 'integer', 'exists:camp_about_feature_items,id'],
        ]);

        $files = [];
        $oldFiles = [];
        try {
            foreach (self::INTRO_FIELDS as $field => $extension) {
                if ($request->hasFile($field)) {
                    $files[$field] = $this->introFiles->store($request->file($field), $extension);
                }
            }

            $response = DB::transaction(function () use ($request, $camp, $files, &$oldFiles) {
                $current = Camp::lockForUpdate()->findOrFail($camp->id);
                foreach (array_keys($files) as $field) {
                    $oldFiles[] = $current->{$field};
                }

                return $this->updateCamp($request, $current, $files);
            });
        } catch (\Throwable $exception) {
            foreach ($files as $path) {
                $this->introFiles->discard($path);
            }
            throw $exception;
        }

        foreach (array_unique($oldFiles) as $path) {
            $this->introFiles->deleteIfUnused($path);
        }

        return $response;
    }

    private function updateCamp(Request $request, Camp $camp, array $introFiles)
    {

//Карточки с ценами
        $currentCampPriceCards = CampPrice::all();

        $newCampPriceCards = array_filter($request->campPrices ?? [], function($campPrice){
            return !isset($campPrice['id']);
        });

        $idsCampPriceCards = array_map(function ($campPrice){
            return $campPrice['id'];
        }, array_filter($request->campPrices ?? [], function($campPrice){
            return isset($campPrice['id']);
        }));

        $removedCampPriceCards = $currentCampPriceCards->filter(function($campPrice) use($idsCampPriceCards) {
            return !in_array($campPrice->id, $idsCampPriceCards);
        });

        $remainCampPrice = $currentCampPriceCards->filter(function($campPrice) use($idsCampPriceCards) {
            return in_array($campPrice->id, $idsCampPriceCards);
        });

        $remainIds = $remainCampPrice->map(function ($campPrice) {
            return $campPrice->id;
        } )->toArray();

        $remainCampPriceCards = array_filter($request->campPrices ?? [], function ($campPrice) use($remainIds) {
            return isset($campPrice['id']) && in_array($campPrice['id'], $remainIds);
        });

        $remainCampPrice = $remainCampPrice->mapWithKeys(function ($campPrice, $key) {
            return [$campPrice->id => $campPrice];
        });

        if(count($removedCampPriceCards)) {
            foreach ($removedCampPriceCards as $campPrice) {
                CampPrice::destroy($campPrice->id);
            }
        }

        if(count($newCampPriceCards)) {
            foreach ($newCampPriceCards as $newCampPriceCard) {
                CampPrice::create($newCampPriceCard);
            }
        }

        if(count($remainCampPriceCards)) {
            foreach ($remainCampPriceCards as $campPrice) {
                if(isset($campPrice['is_discount'])) {
                    $campPrice['is_discount'] = 1;
                } else {
                    $campPrice['is_discount'] = 0;
                }
                $remainCampPrice[$campPrice['id']]->update($campPrice);
            }
        }

        //Что включено
        $currentCampPriceIncludes = CampPriceInclude::all();

        $newCampPriceIncludes = array_filter($request->campPriceIncludes ?? [], function($campPriceInclude){
            return !isset($campPriceInclude['id']);
        });

        $idsCampPriceIncludes = array_map(function ($campPriceInclude){
            return $campPriceInclude['id'];
        }, array_filter($request->campPriceIncludes ?? [], function($campPriceInclude){
            return isset($campPriceInclude['id']);
        }));

        $removedCampPriceIncludes = $currentCampPriceIncludes->filter(function($campPriceInclude) use($idsCampPriceIncludes) {
            return !in_array($campPriceInclude->id, $idsCampPriceIncludes);
        });

        $remainIncludes = $currentCampPriceIncludes->filter(function($campPriceInclude) use($idsCampPriceIncludes) {
            return in_array($campPriceInclude->id, $idsCampPriceIncludes);
        });

        $remainIdsIncludes = $remainIncludes->map(function ($campPriceInclude) {
            return $campPriceInclude->id;
        } )->toArray();

        $remainCampPriceIncludes = array_filter($request->campPriceIncludes ?? [], function ($campPriceInclude) use($remainIdsIncludes) {
            return isset($campPriceInclude['id']) && in_array($campPriceInclude['id'], $remainIdsIncludes);
        });

        $remainIncludes = $remainIncludes->mapWithKeys(function ($campPriceInclude, $key) {
            return [$campPriceInclude->id => $campPriceInclude];
        });

        if(count($removedCampPriceIncludes)) {
            foreach ($removedCampPriceIncludes as $campPriceInclude) {
                CampPriceInclude::destroy($campPriceInclude->id);
            }
        }

        if(count($newCampPriceIncludes)) {
            foreach ($newCampPriceIncludes as $newCampPriceInclude) {
                CampPriceInclude::create($newCampPriceInclude);
            }
        }

        if(count($remainCampPriceIncludes)) {
            foreach ($remainCampPriceIncludes as $campPriceInclude) {
                if(isset($campPriceInclude['is_discount'])) {
                    $campPriceInclude['is_discount'] = 1;
                } else {
                    $campPriceInclude['is_discount'] = 0;
                }
                $remainIncludes[$campPriceInclude['id']]->update($campPriceInclude);
            }
        }

        //Расписание - Обучение
        $currentCampEducations = CampScheduleEducation::all();

        $newCampEducations = array_filter($request->campEducations ?? [], function($campEducation){
            return !isset($campEducation['id']);
        });

        $idsCampEducations = array_map(function ($campEducation){
            return $campEducation['id'];
        }, array_filter($request->campEducations ?? [], function($campEducation){
            return isset($campEducation['id']);
        }));

        $removedCampEducations = $currentCampEducations->filter(function($campEducation) use($idsCampEducations) {
            return !in_array($campEducation->id, $idsCampEducations);
        });

        $remainEducations = $currentCampEducations->filter(function($campEducation) use($idsCampEducations) {
            return in_array($campEducation->id, $idsCampEducations);
        });

        $remainIdsEducations = $remainEducations->map(function ($campEducation) {
            return $campEducation->id;
        } )->toArray();

        $remainCampEducations = array_filter($request->campEducations ?? [], function ($campEducation) use($remainIdsEducations) {
            return isset($campEducation['id']) && in_array($campEducation['id'], $remainIdsEducations);
        });

        $remainEducations = $remainEducations->mapWithKeys(function ($campEducation, $key) {
            return [$campEducation->id => $campEducation];
        });

        if(count($removedCampEducations)) {
            foreach ($removedCampEducations as $removedCampEducation) {
                CampScheduleEducation::destroy($removedCampEducation->id);
            }
        }

        if(count($newCampEducations)) {
            foreach ($newCampEducations as $newCampEducation) {
                CampScheduleEducation::create($newCampEducation);
            }
        }

        if(count($remainCampEducations)) {
            foreach ($remainCampEducations as $campEducation) {
                $remainEducations[$campEducation['id']]->update($campEducation);
            }
        }

        //Расписание - Еда
        $currentCampMeals = CampScheduleMeal::all();

        $newCampMeals = array_filter($request->campMeals ?? [], function($campMeal){
            return !isset($campMeal['id']);
        });

        $idsCampMeals = array_map(function ($campMeal){
            return $campMeal['id'];
        }, array_filter($request->campMeals ?? [], function($campMeal){
            return isset($campMeal['id']);
        }));

        $removedCampMeals = $currentCampMeals->filter(function($campMeal) use($idsCampMeals) {
            return !in_array($campMeal->id, $idsCampMeals);
        });

        $remainMeals = $currentCampMeals->filter(function($campMeal) use($idsCampMeals) {
            return in_array($campMeal->id, $idsCampMeals);
        });

        $remainIdsMeals = $remainMeals->map(function ($campMeal) {
            return $campMeal->id;
        } )->toArray();

        $remainCampMeals = array_filter($request->campMeals ?? [], function ($campMeal) use($remainIdsMeals) {
            return isset($campMeal['id']) && in_array($campMeal['id'], $remainIdsMeals);
        });

        $remainMeals = $remainMeals->mapWithKeys(function ($campMeal, $key) {
            return [$campMeal->id => $campMeal];
        });

        if(count($removedCampMeals)) {
            foreach ($removedCampMeals as $removedCampMeal) {
                CampScheduleMeal::destroy($removedCampMeal->id);
            }
        }

        if(count($newCampMeals)) {
            foreach ($newCampMeals as $newCampMeal) {
                CampScheduleMeal::create($newCampMeal);
            }
        }

        if(count($remainCampMeals)) {
            foreach ($remainCampMeals as $remainCampMeal) {
                $remainMeals[$remainCampMeal['id']]->update($remainCampMeal);
            }
        }

        //Расписание - Активности
        $currentCampActivities = CampScheduleActivity::all();

        $newCampActivities = array_filter($request->campActivities ?? [], function($campActivity){
            return !isset($campActivity['id']);
        });

        $idsCampActivities = array_map(function ($campActivity){
            return $campActivity['id'];
        }, array_filter($request->campActivities ?? [], function($campActivity){
            return isset($campActivity['id']);
        }));

        $removedCampActivities = $currentCampActivities->filter(function($campActivity) use($idsCampActivities) {
            return !in_array($campActivity->id, $idsCampActivities);
        });

        $remainActivities = $currentCampActivities->filter(function($campActivity) use($idsCampActivities) {
            return in_array($campActivity->id, $idsCampActivities);
        });

        $remainIdsActivities = $remainActivities->map(function ($campActivity) {
            return $campActivity->id;
        } )->toArray();

        $remainCampActivities = array_filter($request->campActivities ?? [], function ($campActivity) use($remainIdsActivities) {
            return isset($campActivity['id']) && in_array($campActivity['id'], $remainIdsActivities);
        });

        $remainActivities = $remainActivities->mapWithKeys(function ($campActivity, $key) {
            return [$campActivity->id => $campActivity];
        });

        if(count($removedCampActivities)) {
            foreach ($removedCampActivities as $removedCampActivity) {
                CampScheduleActivity::destroy($removedCampActivity->id);
            }
        }

        if(count($newCampActivities)) {
            foreach ($newCampActivities as $newCampActivity) {
                CampScheduleActivity::create($newCampActivity);
            }
        }

        if(count($remainCampActivities)) {
            foreach ($remainCampActivities as $remainCampActivity) {
                $remainActivities[$remainCampActivity['id']]->update($remainCampActivity);
            }
        }

        //Блоки о Лагере
        $currentCampFeatures = CampAboutFeature::all();

        $newCampFeatures = array_filter($request->campFeatures ?? [], function($campFeature){
            return !isset($campFeature['id']);
        });

        $idsCampFeatures = array_map(function ($campFeature){
            return $campFeature['id'];
        }, array_filter($request->campFeatures ?? [], function($campFeature){
            return isset($campFeature['id']);
        }));

        $removedCampFeatures = $currentCampFeatures->filter(function($campFeature) use($idsCampFeatures) {
            return !in_array($campFeature->id, $idsCampFeatures);
        });

        $remainFeature = $currentCampFeatures->filter(function($campFeature) use($idsCampFeatures) {
            return in_array($campFeature->id, $idsCampFeatures);
        });

        $remainIdsFeatures = $remainFeature->map(function ($campFeature) {
            return $campFeature->id;
        } )->toArray();

        $remainCampFeatures = array_filter($request->campFeatures ?? [], function ($campFeature) use($remainIdsFeatures) {
            return isset($campFeature['id']) && in_array($campFeature['id'], $remainIdsFeatures);
        });

        $remainFeature = $remainFeature->mapWithKeys(function ($campFeature, $key) {
            return [$campFeature->id => $campFeature];
        });

        if(count($removedCampFeatures)) {
            foreach ($removedCampFeatures as $removedCampFeature) {
                // A feature can share the active intro asset; its replacement owns that cleanup.
                $usedByIntro = in_array($removedCampFeature->features_image, [$camp->intro_video_poster, $camp->intro_video_short, $camp->intro_video_big], true);
                if(!$usedByIntro && File::exists($removedCampFeature->features_image)) {
                    $fileJpg = $removedCampFeature->features_image;
                    $fileName = basename($removedCampFeature->features_image, '.jpg');
                    $fileWebp = 'images/camp/'.$fileName.'.webp';
                    File::delete($fileJpg);
                    if(File::exists($fileWebp)) {
                        File::delete($fileWebp);
                    }
                }
                CampAboutFeature::destroy($removedCampFeature->id);
            }
        }

        if(count($newCampFeatures)) {
            foreach ($newCampFeatures as $newCampFeature) {
                if(array_key_exists('features_image', $newCampFeature)){
                    $image = $newCampFeature['features_image']->store('images/camp');
                    $dir = pathinfo($image, PATHINFO_DIRNAME);
                    $name = pathinfo($image, PATHINFO_FILENAME);
                    $filePath = "{$dir}/{$name}.jpg";
                    Functions::createWebp($filePath);
                    $newCampFeature['features_image'] = $filePath;
                    $feature = CampAboutFeature::create($newCampFeature);
                } else {
                    $feature = CampAboutFeature::create($newCampFeature);
                }
                $feature->items()->createMany($newCampFeature['items'] ?? []);
            }
        }

        if(count($remainCampFeatures)) {
            foreach ($remainCampFeatures as $remainCampFeature) {
            if(array_key_exists('features_image', $remainCampFeature)){

                $image = $remainCampFeature['features_image']->store('images/camp');
                $dir = pathinfo($image, PATHINFO_DIRNAME);
                $name = pathinfo($image, PATHINFO_FILENAME);
                $filePath = "{$dir}/{$name}.jpg";
                Functions::createWebp($filePath);
                $remainCampFeature['features_image'] = $filePath;
                $remainFeature[$remainCampFeature['id']]->update($remainCampFeature);

            } else {
                $remainFeature[$remainCampFeature['id']]->update($remainCampFeature);
            }

                $currentFeatureItems = CampAboutFeatureItem::where('camp_about_feature_id', $remainCampFeature['id'])->get();

                if(isset($remainCampFeature['items'])) {
                    $newFeatureItems = array_filter($remainCampFeature['items'], function($item) {
                        return !isset($item['id']);
                    });

                    if(count($newFeatureItems)) {
                        foreach ($newFeatureItems as $newFeatureItem) {
                            $remainFeature[$remainCampFeature['id']]->items()->create($newFeatureItem);
                        }
                    }

                    $idsItems = array_map(function ($item) {
                        return $item['id'];
                    }, array_filter($remainCampFeature['items'], function($item) {
                        return isset($item['id']);
                    }));

                    $removedItems = $currentFeatureItems->filter(function($item) use($idsItems) {
                        return !in_array($item->id, $idsItems);
                    });

                    $remainItems = $currentFeatureItems->filter(function($item) use($idsItems) {
                        return in_array($item->id, $idsItems);
                    });

                    $remainItemsIds = $remainItems->map(function ($item) {
                        return $item->id;
                    })->toArray();

                    $remainRequestItems = array_filter($remainCampFeature['items'], function($item) use($remainItemsIds) {
                        if(isset($item['id'])) {
                            return in_array($item['id'], $remainItemsIds);
                        }
                        return false;
                    });

                    $remainItems = $remainItems->mapWithKeys(function($item, $key) {
                        return [$item->id => $item];
                    });

                    if(count($remainRequestItems)) {
                        foreach ($remainRequestItems as $remainRequestItem) {
                            $remainItems[$remainRequestItem['id']]->update($remainRequestItem);
                        }
                    }

                    if(count($removedItems)) {
                        foreach ($removedItems as $removedItem) {
                            $removedItem->delete();
                        }
                    }

                }
                else {
                    if(count($currentFeatureItems)) {
                        foreach ($currentFeatureItems as $currentFeatureItem) {
                            $currentFeatureItem->delete();
                        }
                    }
                }

            }
        }

        $data = array_merge($request->except(array_keys(self::INTRO_FIELDS)), $introFiles);

        if(isset($data['is_camp_promo'])) {
            $data['is_camp_promo'] = 1;
        } else {
            $data['is_camp_promo'] = 0;
        }

        $camp->update($data);

        return redirect()->route('admin.camp.edit');
    }

    public function locationSliderEdit()
    {
        $sliders = CampLocationSlider::orderBy('order', 'ASC')->get();
        return view('admin.camp-location-slider', ['sliders' => $sliders]);
    }

    public function locationSliderEditUpdate(Request $request, CampSliderUpdater $sliders)
    {
        $this->validateLists($request, ['slider' => 'camp_location_sliders']);
        $this->validateSliderFiles($request, ['slider.*.image_prev'], ['slider']);
        $sliders->location($request->all()['slider'] ?? []);

        return redirect()->route('admin.campLocationSlider');
    }

    public function gallerySlider()
    {
        $firstSlider = CampGallerySlider::where('id', 1)->first();
        $secondSlider = CampGallerySlider::where('id', 2)->first();
        $thirdSlider = CampGallerySlider::where('id', 3)->first();
        $fourthSlider = CampGallerySlider::where('id', 4)->first();
        $fifthSlider = CampGallerySlider::where('id', 5)->first();
        $hiddenSliders = CampGallerySlider::where('id', '>', 5)->orderBy('order')->get();

        return view('admin.camp-gallery-slider', [
            'firstSlider' => $firstSlider,
            'secondSlider' => $secondSlider,
            'thirdSlider' => $thirdSlider,
            'fourthSlider' => $fourthSlider,
            'fifthSlider' => $fifthSlider,
            'hiddenSliders' => $hiddenSliders,
            ]);
    }

    public function gallerySliderUpdate(Request $request, CampSliderUpdater $sliders)
    {
        $fields = ['firstSlider' => 1, 'secondSlider' => 2, 'thirdSlider' => 3, 'fourthSlider' => 4, 'fifthSlider' => 5];
        $rules = [];
        $images = ['hiddenSliders.*.image_big'];
        foreach ($fields as $field => $id) {
            if ($request->has($field)) {
                CampGallerySlider::findOrFail($id);
            }
            $rules[$field] = ['nullable', 'array'];
            $rules[$field.'.id'] = ['nullable', 'integer', Rule::in([$id])];
            $images[] = $field.'.image_prev';
            $images[] = $field.'.image_big';
        }
        $this->validateLists($request, ['hiddenSliders' => 'camp_gallery_sliders']);
        $this->validateSliderFiles($request, $images, ['hiddenSliders'], $rules);
        $data = $request->all();
        $fixed = [];
        foreach ($fields as $field => $id) {
            if (isset($data[$field])) {
                $fixed[$id] = $data[$field];
            }
        }
        $sliders->gallery($fixed, $data['hiddenSliders'] ?? []);

        return redirect()->route('admin.campGallerySlider');
    }

    private function validateSliderFiles(Request $request, array $images, array $lists, array $rules = []): void
    {
        $messages = [];
        foreach ($images as $field) {
            $rules[$field] = ['bail', 'nullable', 'image', 'mimes:jpg', 'extensions:jpg', 'max:5120'];
            $messages[$field.'.image'] = 'Загрузите изображение JPG (.jpg).';
            $messages[$field.'.mimes'] = 'Допустим только формат JPG (.jpg).';
            $messages[$field.'.extensions'] = 'Требуется расширение .jpg.';
            $messages[$field.'.max'] = 'Максимальный размер изображения — 5 МБ.';
        }
        foreach ($lists as $list) {
            $rules[$list.'.*.id'] = ['nullable', 'distinct'];
            $rules[$list.'.*.order'] = ['nullable', 'integer', 'min:0', 'max:2147483647'];
            $messages[$list.'.*.id.distinct'] = 'Один слайд указан несколько раз. Обновите страницу.';
            $messages[$list.'.*.order.integer'] = 'Порядок должен быть целым числом.';
            $messages[$list.'.*.order.min'] = 'Порядок не может быть отрицательным.';
        }
        $request->validate($rules, $messages);
    }

    private function validateIntroFiles(Request $request): void
    {
        $rules = [];
        $messages = [];
        $labels = [
            'intro_video_poster' => 'Обложка видеоблока',
            'intro_video_short' => 'Короткое видео',
            'intro_video_big' => 'Основное видео',
        ];
        foreach (self::INTRO_FIELDS as $field => $extension) {
            $image = $extension === 'jpg';
            $format = $image ? 'JPG (.jpg)' : 'MP4 (.mp4)';
            $rules[$field] = ['bail', 'nullable', $image ? 'image' : 'file', 'mimes:'.$extension, 'extensions:'.$extension, 'max:'.($image ? 5120 : 512 * 1024)];
            $messages[$field.'.image'] = $labels[$field].' должна быть изображением JPG.';
            $messages[$field.'.file'] = 'Загрузите файл: '.$labels[$field].'.';
            $messages[$field.'.mimes'] = $labels[$field].': допустим только формат '.$format.'.';
            $messages[$field.'.extensions'] = $labels[$field].': требуется расширение .'.$extension.'.';
            $messages[$field.'.max'] = $labels[$field].': максимальный размер '.($image ? '5' : '512').' МБ.';
        }

        $request->validate($rules, $messages);
    }

    private function validateLists(Request $request, array $lists, array $extraRules = []): void
    {
        $rules = $extraRules;
        $messages = [];

        foreach ($lists as $name => $table) {
            $rules[$name] = ['nullable', 'array'];
            $rules[$name.'.*'] = ['array'];
            $rules[$name.'.*.id'] = [
                'bail',
                'nullable',
                'integer',
                'min:'.($name === 'hiddenSliders' ? 6 : 1),
                Rule::exists($table, 'id'),
            ];
            $messages[$name.'.array'] = 'Не удалось распознать список. Обновите страницу.';
            $messages[$name.'.*.array'] = 'Не удалось распознать строку списка. Обновите страницу.';
            $messages[$name.'.*.id.integer'] = 'Не удалось распознать элемент списка. Обновите страницу.';
            $messages[$name.'.*.id.min'] = 'Недопустимый элемент списка. Обновите страницу.';
            $messages[$name.'.*.id.exists'] = 'Один из элементов уже удалён. Обновите страницу.';
        }

        $request->validate($rules, $messages);
    }
}
