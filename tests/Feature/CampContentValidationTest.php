<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampPrice;
use App\Models\CampPriceInclude;
use App\Models\CampScheduleActivity;
use App\Models\CampScheduleEducation;
use App\Models\CampScheduleMeal;
use App\Models\User;
use App\Services\CampFeatureImageStorage;
use App\Services\CampIntroFileStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampContentValidationTest extends TestCase
{
    private Camp $camp;
    private array $records;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        Storage::fake('public');
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $data = array_fill_keys((new Camp())->getFillable(), 'Initial camp');
        $data['is_camp_promo'] = 1;
        $data['camp_promo_year'] = 2026;
        $this->camp = Camp::create($data)->refresh();
        $this->records = [];
        foreach ($this->definitions() as $name => [$model, $fields]) {
            $row = array_fill_keys($fields, 'Initial text');
            $row['order'] = 1;
            if ($name === 'campFeatures') {
                $row['features_image'] = 'images/camp/'.str_repeat('a', 40).'.jpg';
            }
            $this->records[$name] = $model::create($row);
        }
        $this->records['campFeatures']->items()->create(['title' => 'Label', 'order' => 1]);
        Storage::disk('public')->put($this->records['campFeatures']->features_image, 'old JPG');
        Storage::disk('public')->put('images/camp/'.str_repeat('a', 40).'.webp', 'old WEBP');
    }

    public function test_required_metadata_rejects_empty_values_arrays_and_text_beyond_database_limits(): void
    {
        $this->assertNoUploads();
        foreach (['h1', 'about_h2', 'schedule_h2', 'teachers_h2', 'teachers_description', 'location_h2', 'location_title', 'location_address', 'location_description'] as $field) {
            foreach (['', null, ['unexpected'], str_repeat('я', 256)] as $bad) {
                $this->assertRejected([$field => $bad], $field);
            }
        }
    }

    public function test_optional_metadata_rejects_wrong_types_and_long_strings(): void
    {
        $this->assertNoUploads();
        foreach (['intro_feature_1', 'intro_feature_2', 'intro_feature_3', 'date_1', 'date_2', 'date_departure', 'date_duration', 'location_title_2', 'location_description_2', 'location_title_3', 'location_description_3'] as $field) {
            foreach ([['unexpected'], str_repeat('я', 256)] as $bad) {
                $this->assertRejected([$field => $bad], $field);
            }
        }
    }

    public function test_new_rows_require_every_non_nullable_field_before_uploads_or_other_lists_change(): void
    {
        $this->assertNoUploads();
        foreach ($this->definitions() as $name => [$model, $fields]) {
            foreach ($fields as $missing) {
                $row = array_fill_keys($fields, 'Text');
                $row['order'] = 1;
                $row['id'] = '';
                if ($name === 'campFeatures') {
                    $row['features_image'] = UploadedFile::fake()->image('new.jpg');
                }
                unset($row[$missing]);
                $this->assertRejected([$name => [7 => $row]], $name.'.7.'.$missing);
            }
        }
        foreach (['title', 'order'] as $missing) {
            $row = ['title' => 'New label', 'order' => 1];
            unset($row[$missing]);
            $this->assertRejected(['campFeatures' => [4 => ['id' => $this->records['campFeatures']->id, 'items' => [7 => $row]]]], 'campFeatures.4.items.7.'.$missing);
        }
    }

    public function test_existing_rows_reject_empty_required_fields_and_non_text_values(): void
    {
        $this->assertNoUploads();
        foreach ($this->definitions() as $name => [$model, $fields]) {
            foreach (array_diff($fields, ['order']) as $field) {
                foreach (['', null, ['unexpected']] as $bad) {
                    $this->assertRejected([$name => [7 => ['id' => $this->records[$name]->id, $field => $bad]]], $name.'.7.'.$field);
                }
                if ($name !== 'campFeatures' || $field !== 'description') {
                    $this->assertRejected([$name => [7 => ['id' => $this->records[$name]->id, $field => str_repeat('я', 256)]]], $name.'.7.'.$field);
                }
            }
        }
        $item = $this->records['campFeatures']->items()->sole();
        foreach (['', ['unexpected'], str_repeat('я', 256)] as $bad) {
            $this->assertRejected(['campFeatures' => [4 => ['id' => $this->records['campFeatures']->id, 'items' => [7 => ['id' => $item->id, 'title' => $bad]]]]], 'campFeatures.4.items.7.title');
        }
    }

    public function test_sorting_rejects_letters_negative_fractions_null_and_integer_overflow_in_every_list(): void
    {
        $this->assertNoUploads();
        foreach (['abc', -1, 1.5, null, [], 2147483648] as $bad) {
            foreach ($this->records as $name => $record) {
                $this->assertRejected([$name => [7 => ['id' => $record->id, 'order' => $bad]]], $name.'.7.order');
            }
            $feature = $this->records['campFeatures'];
            $this->assertRejected(['campFeatures' => [4 => ['id' => $feature->id, 'items' => [7 => ['id' => $feature->items()->sole()->id, 'order' => $bad]]]]], 'campFeatures.4.items.7.order');
        }
    }

    public function test_optional_row_descriptions_and_discount_fields_are_checked(): void
    {
        $this->assertNoUploads();
        foreach (['campEducations' => ['description'], 'campMeals' => ['description'], 'campActivities' => ['description'], 'campPrices' => ['second_amount', 'second_description']] as $name => $fields) {
            foreach ($fields as $field) {
                foreach ([['unexpected'], str_repeat('я', 256)] as $bad) {
                    $this->assertRejected([$name => [7 => ['id' => $this->records[$name]->id, $field => $bad]]], $name.'.7.'.$field);
                }
            }
        }
    }

    public function test_duplicate_list_ids_and_invalid_flags_and_year_are_rejected(): void
    {
        $this->assertNoUploads();
        foreach ($this->records as $name => $record) {
            $this->assertRejected([$name => [2 => ['id' => $record->id], 9 => ['id' => $record->id]]], $name.'.2.id');
        }
        foreach (['yes', 2, ['unexpected']] as $bad) {
            $this->assertRejected(['is_camp_promo' => $bad], 'is_camp_promo');
            foreach (['campPrices', 'campPriceIncludes'] as $name) {
                $this->assertRejected([$name => [7 => ['id' => $this->records[$name]->id, 'is_discount' => $bad]]], $name.'.7.is_discount');
            }
        }
        foreach (['year', -1, 2026.5, 2147483648, []] as $bad) {
            $this->assertRejected(['camp_promo_year' => $bad], 'camp_promo_year');
        }
    }

    public function test_valid_formatted_prices_time_dates_and_long_html_are_preserved(): void
    {
        $payload = $this->validPayload();
        $payload['campPrices'][4]['amount'] = 'от 25 000 ₽';
        $payload['campPrices'][4]['second_amount'] = '20 000 ₽ / смена';
        foreach (['campEducations', 'campMeals', 'campActivities'] as $name) {
            $payload[$name][4]['time'] = '09:00–10:30';
        }
        $html = '<p>'.str_repeat('Описание лагеря. ', 100).'</p>';
        $payload['campFeatures'][4]['description'] = $html;
        $payload['date_1'] = '1–14 июля';
        $payload['date_duration'] = '14 дней / 13 ночей';
        $this->post(route('admin.camp.update'), $payload)->assertRedirect(route('admin.camp.edit'))->assertSessionHasNoErrors();
        $this->assertSame('от 25 000 ₽', $this->records['campPrices']->fresh()->amount);
        foreach (['campEducations', 'campMeals', 'campActivities'] as $name) {
            $this->assertSame('09:00–10:30', $this->records[$name]->fresh()->time);
        }
        $this->assertSame($html, $this->records['campFeatures']->fresh()->description);
        $this->assertSame('1–14 июля', $this->camp->fresh()->date_1);
        $this->assertSame('14 дней / 13 ночей', $this->camp->fresh()->date_duration);
    }

    public function test_255_character_text_and_integer_sorting_boundaries_are_accepted(): void
    {
        foreach ([0, 2147483647] as $order) {
            $payload = $this->validPayload();
            $payload['h1'] = str_repeat('я', 255);
            foreach ($this->definitions() as $name => [$model, $fields]) {
                foreach ($fields as $field) {
                    $payload[$name][4][$field] = $field === 'order' ? $order : str_repeat('я', 255);
                }
            }
            $payload['campFeatures'][4]['items'][7]['title'] = str_repeat('я', 255);
            $payload['campFeatures'][4]['items'][7]['order'] = $order;
            $this->post(route('admin.camp.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(255, mb_strlen($this->camp->fresh()->h1));
            foreach ($this->records as $record) {
                $this->assertSame($order, $record->fresh()->order);
            }
        }
    }

    public function test_partial_edits_and_clearing_nullable_fields_keep_required_existing_values(): void
    {
        $payload = $this->validPayload();
        foreach ($this->records as $name => $record) {
            $payload[$name][4] = ['id' => $record->id];
        }
        $payload['campFeatures'][4]['items'] = [7 => ['id' => $this->records['campFeatures']->items()->sole()->id]];
        $payload['intro_feature_1'] = null;
        $payload['location_description_2'] = null;
        $payload['campActivities'][4]['description'] = null;
        $payload['campPrices'][4]['second_amount'] = null;
        $this->post(route('admin.camp.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Initial camp', $this->camp->fresh()->h1);
        $this->assertNull($this->camp->fresh()->intro_feature_1);
        $this->assertNull($this->camp->fresh()->location_description_2);
        $this->assertNull($this->records['campPrices']->fresh()->second_amount);
        foreach ($this->records as $record) {
            $this->assertSame(1, $record->fresh()->order);
        }
    }

    public function test_flags_respect_false_values_and_nullable_discount_on_new_rows(): void
    {
        foreach ([false, '0', null, true, '1'] as $flag) {
            $payload = $this->validPayload();
            $payload['is_camp_promo'] = $flag;
            foreach (['campPrices', 'campPriceIncludes'] as $name) {
                $payload[$name][4]['is_discount'] = $flag;
            }
            $this->post(route('admin.camp.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame((int) (bool) $flag, $this->camp->fresh()->is_camp_promo);
            foreach (['campPrices', 'campPriceIncludes'] as $name) {
                $this->assertSame((int) (bool) $flag, $this->records[$name]->fresh()->is_discount);
            }
        }
        $payload = $this->validPayload();
        foreach (['campPrices', 'campPriceIncludes'] as $name) {
            unset($payload[$name][4]['id']);
            $payload[$name][4]['is_discount'] = null;
        }
        $this->post(route('admin.camp.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, CampPrice::sole()->is_discount);
        $this->assertSame(0, CampPriceInclude::sole()->is_discount);
    }

    public function test_html_error_names_the_field_and_preserves_input_and_database(): void
    {
        $before = $this->snapshot();
        $this->from(route('admin.camp.edit'))->post(route('admin.camp.update'), ['h1' => 'Unsaved title', 'campActivities' => [7 => ['title' => 'Activity', 'order' => 1]]])
            ->assertRedirect(route('admin.camp.edit'))
            ->assertSessionHasErrors(['campActivities.7.time' => 'Заполните поле «Время активности».'])
            ->assertSessionHasInput('h1', 'Unsaved title');
        $this->assertSame($before, $this->snapshot());
        $this->get(route('admin.camp.edit'))->assertOk()->assertSee('Заполните поле «Время активности».');
    }

    public function test_length_and_numeric_limit_messages_are_readable(): void
    {
        foreach ([
            [['h1' => str_repeat('я', 256)], 'h1', 'Поле «Заголовок лагеря» должно содержать не более 255 символов.'],
            [['campPrices' => [7 => ['id' => $this->records['campPrices']->id, 'order' => -1]]], 'campPrices.7.order', 'Поле «Порядок сортировки» не может быть меньше 0.'],
            [['campPrices' => [7 => ['id' => $this->records['campPrices']->id, 'order' => 2147483648]]], 'campPrices.7.order', 'Поле «Порядок сортировки» не может быть больше 2147483647.'],
        ] as [$payload, $field, $message]) {
            $response = $this->postJson(route('admin.camp.update'), $payload)->assertUnprocessable();
            $this->assertSame($message, $response->json('errors')[$field][0]);
        }
    }

    private function definitions(): array
    {
        return [
            'campPrices' => [CampPrice::class, ['order', 'title', 'amount', 'description']],
            'campPriceIncludes' => [CampPriceInclude::class, ['order', 'description']],
            'campEducations' => [CampScheduleEducation::class, ['order', 'time', 'title']],
            'campMeals' => [CampScheduleMeal::class, ['order', 'time', 'title']],
            'campActivities' => [CampScheduleActivity::class, ['order', 'time', 'title']],
            'campFeatures' => [CampAboutFeature::class, ['order', 'title', 'description']],
        ];
    }

    private function validPayload(): array
    {
        $payload = [];
        foreach ($this->records as $name => $record) {
            $payload[$name] = [4 => $record->fresh()->only(['id', ...$record->getFillable()])];
        }
        unset($payload['campFeatures'][4]['features_image']);
        $payload['campFeatures'][4]['items'] = [7 => $this->records['campFeatures']->items()->sole()->only(['id', 'title', 'order'])];
        return $payload;
    }

    private function assertRejected(array $payload, string $key): void
    {
        $before = $this->snapshot();
        $this->postJson(route('admin.camp.update'), array_merge(['h1' => 'Must not save', 'intro_video_poster' => UploadedFile::fake()->image('poster.jpg')], $payload))
            ->assertUnprocessable()->assertJsonValidationErrors($key);
        $this->assertSame($before, $this->snapshot());
    }

    private function assertNoUploads(): void
    {
        foreach ([CampFeatureImageStorage::class, CampIntroFileStorage::class] as $service) {
            $this->partialMock($service)->shouldNotReceive('store');
        }
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['camps', 'camp_prices', 'camp_price_includes', 'camp_schedule_educations', 'camp_schedule_meals', 'camp_schedule_activities', 'camp_about_features', 'camp_about_feature_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (Storage::disk('public')->allFiles() as $path) {
            $snapshot['file:'.$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($snapshot);
        return $snapshot;
    }
}
