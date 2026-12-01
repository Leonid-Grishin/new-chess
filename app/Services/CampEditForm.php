<?php

namespace App\Services;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampAboutFeatureItem;
use App\Models\CampPrice;
use App\Models\CampPriceInclude;
use App\Models\CampScheduleActivity;
use App\Models\CampScheduleEducation;
use App\Models\CampScheduleMeal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class CampEditForm
{
    public const SOURCE = '_camp_content_form';
    private const MODELS = [
        'campPrices' => CampPrice::class, 'campPriceIncludes' => CampPriceInclude::class,
        'campEducations' => CampScheduleEducation::class, 'campMeals' => CampScheduleMeal::class,
        'campActivities' => CampScheduleActivity::class, 'campFeatures' => CampAboutFeature::class,
    ];

    public function restore(Request $request, Camp $camp, array $lists): array
    {
        $old = $request->session()->getOldInput();
        $restoring = ($old[self::SOURCE] ?? null) === '1';
        if ($restoring) {
            $camp = clone $camp;
            $this->fillText($camp, $old);
            $camp->is_camp_promo = $this->checked($old['is_camp_promo'] ?? null);
            foreach ($lists as $name => $records) {
                $lists[$name] = $this->rows($old[$name] ?? [], $records, self::MODELS[$name]);
            }
        }

        return ['camp' => $camp, 'lists' => $lists, 'restoringCampForm' => $restoring];
    }

    private function rows(mixed $input, Collection $saved, string $model): Collection
    {
        $restored = new Collection();
        if (!is_array($input)) {
            return $restored;
        }
        $byId = $saved->keyBy('id');
        foreach ($input as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            $original = is_scalar($id) && ctype_digit((string) $id) ? $byId->get((int) $id) : null;
            $record = $original ? clone $original : new $model();
            // Preserve even invalid submitted IDs for the next validation attempt.
            $record->setKeyType('string');
            $this->fillText($record, $row);
            $record->id = $this->text($id);
            if (in_array('is_discount', $record->getFillable(), true)) {
                $record->is_discount = $this->checked($row['is_discount'] ?? null);
            }
            if ($record instanceof CampAboutFeature) {
                $record->setRelation('items', $this->rows($row['items'] ?? [], $original?->items ?? new Collection(), CampAboutFeatureItem::class));
            }
            $restored->push($record);
        }

        return $restored;
    }

    private function fillText(Model $record, array $input): void
    {
        foreach ($record->getFillable() as $field) {
            // Media previews always come from persisted records, never flashed input.
            if (in_array($field, ['features_image', 'intro_video_poster', 'intro_video_short', 'intro_video_big', 'camp_about_feature_id'], true)) {
                continue;
            }
            if (array_key_exists($field, $input)) {
                $record->{$field} = $this->text($input[$field]);
            }
        }
    }

    private function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        return is_scalar($value) ? (string) $value : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }

    private function checked(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }
}
