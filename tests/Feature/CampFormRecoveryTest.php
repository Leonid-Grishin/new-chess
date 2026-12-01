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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampFormRecoveryTest extends TestCase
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
        $data = array_fill_keys((new Camp())->getFillable(), 'Stored value');
        $data['is_camp_promo'] = 1;
        $data['camp_promo_year'] = 2026;
        $data['intro_video_poster'] = 'images/camp/stored-poster.jpg';
        $data['intro_video_short'] = 'images/camp/stored-short.mp4';
        $data['intro_video_big'] = 'images/camp/stored-big.mp4';
        $this->camp = Camp::create($data);
        $this->records = [];
        foreach ($this->definitions() as $name => [$model, $fields]) {
            $values = array_fill_keys($fields, 'Stored row');
            $values['order'] = 1;
            if ($name === 'campFeatures') {
                $values['features_image'] = 'images/camp/'.str_repeat('a', 40).'.jpg';
            }
            if (in_array($name, ['campPrices', 'campPriceIncludes'], true)) {
                $values['is_discount'] = 1;
            }
            $this->records[$name] = $model::create($values);
        }
        $this->records['campFeatures']->items()->create(['title' => 'Stored label', 'order' => 1]);
        Storage::disk('public')->put($this->records['campFeatures']->features_image, 'old JPG');
        Storage::disk('public')->put('images/camp/'.str_repeat('a', 40).'.webp', 'old WEBP');
    }

    public function test_failed_submission_restores_all_text_fields_and_empty_values_and_unchecked_boxes(): void
    {
        $payload = $this->validPayload();
        foreach (array_diff($this->camp->getFillable(), ['intro_video_poster', 'intro_video_short', 'intro_video_big', 'is_camp_promo']) as $field) {
            $payload[$field] = $field === 'camp_promo_year' ? '2027' : 'Edited '.$field;
        }
        $payload['intro_feature_1'] = '';
        $payload['location_description_2'] = '';
        $payload['campActivities'][4]['time'] = '';
        unset($payload['campPrices'][4]['is_discount'], $payload['campPriceIncludes'][4]['is_discount']);
        $before = $this->snapshot();
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('campActivities.4.time');
        $response = $this->get(route('admin.camp.edit'))->assertOk()->assertSee('нужно выбрать повторно');
        $fields = $this->formFields($response->getContent());
        foreach ($payload as $field => $value) {
            if (str_starts_with($field, 'camp') && $field !== 'camp_promo_year') {
                continue;
            }
            $this->assertSame($value, $fields[$field] ?? '');
        }
        $this->assertArrayNotHasKey('is_camp_promo', $fields);
        $this->assertArrayNotHasKey('is_discount', $fields['campPrices'][0]);
        $this->assertArrayNotHasKey('is_discount', $fields['campPriceIncludes'][0]);
        $this->assertSame('', $fields['campActivities'][0]['time']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_changed_added_and_removed_rows_and_labels_survive_error_and_round_trip_save(): void
    {
        $payload = $this->validPayload();
        $removed = [];
        foreach ($this->definitions() as $name => [$model, $columns]) {
            $removed[$name] = $model::create($this->records[$name]->only($this->records[$name]->getFillable()));
            $draft = array_fill_keys($columns, 'Added '.$name);
            $draft['order'] = '7';
            $draft['id'] = '';
            if ($name === 'campFeatures') {
                $draft['features_image'] = UploadedFile::fake()->image('draft.jpg');
                $draft['items'] = [8 => ['id' => '', 'title' => 'Draft label', 'order' => 4]];
            }
            $payload[$name] = [3 => $draft, 12 => $payload[$name][4]];
            $payload[$name][12]['order'] = '9';
        }
        $removedLabel = $this->records['campFeatures']->items()->create(['title' => 'Removed label', 'order' => 2]);
        $payload['campFeatures'][12]['items'][14] = ['id' => '', 'title' => 'New label', 'order' => 6];
        $payload['h1'] = '';
        $before = $this->snapshot();
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
        $html = $this->get(route('admin.camp.edit'))->assertOk()->getContent();
        $fields = $this->formFields($html);
        foreach ($this->definitions() as $name => [$model, $columns]) {
            $this->assertCount(2, $fields[$name]);
            $this->assertSame('', $fields[$name][0]['id']);
            $this->assertSame((string) $this->records[$name]->id, $fields[$name][1]['id']);
            $this->assertSame('7', $fields[$name][0]['order']);
            $this->assertSame('9', $fields[$name][1]['order']);
        }
        $this->assertSame('Draft label', $fields['campFeatures'][0]['items'][0]['title']);
        $this->assertSame('New label', $fields['campFeatures'][1]['items'][1]['title']);
        $this->assertSame($before, $this->snapshot());
        $dom = $this->dom($html);
        $this->assertSame('0', $dom->evaluate('string((//*[@data-campfeaturenumber])[1]/@data-campfeaturenumber)'));
        $this->assertSame('1', $dom->evaluate('string((//*[@data-campfeaturenumber])[2]/@data-campfeaturenumber)'));
        $this->assertSame(1, $dom->query('//form//input[@name="campFeatures[0][features_image]" and @required]')->length);
        $fields['h1'] = '2027';
        $fields['campFeatures'][0]['features_image'] = UploadedFile::fake()->image('reselected.jpg');
        $this->post(route('admin.camp.update'), $fields)->assertRedirect(route('admin.camp.edit'))->assertSessionHasNoErrors();
        foreach ($this->definitions() as $name => [$model, $columns]) {
            $this->assertSame(2, $model::count());
            $this->assertNull($removed[$name]->fresh());
            $this->assertSame(9, $this->records[$name]->fresh()->order);
        }
        $this->assertNull($removedLabel->fresh());
        $this->assertSame('2027', $this->camp->fresh()->h1);
        $this->get(route('admin.camp.edit'))->assertOk()->assertViewHas('restoringCampForm', false);
    }

    public function test_removing_all_lists_does_not_restore_database_rows_on_error(): void
    {
        foreach ([['h1' => ''], ['h1' => '', 'campPrices' => [], 'campPriceIncludes' => [], 'campEducations' => [], 'campMeals' => [], 'campActivities' => [], 'campFeatures' => []]] as $payload) {
            $before = $this->snapshot();
            $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
            $fields = $this->formFields($this->get(route('admin.camp.edit'))->assertOk()->getContent());
            foreach (array_keys($this->definitions()) as $name) {
                $this->assertArrayNotHasKey($name, $fields);
            }
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_empty_labels_stay_empty_and_add_button_is_available(): void
    {
        $payload = $this->validPayload();
        unset($payload['campFeatures'][4]['items']);
        $payload['h1'] = '';
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
        $html = $this->get(route('admin.camp.edit'))->assertOk()->getContent();
        $fields = $this->formFields($html);
        $this->assertArrayNotHasKey('items', $fields['campFeatures'][0]);
        $dom = $this->dom($html);
        $this->assertSame(1, $dom->query('//form//button[contains(@class,"camp-add-feature-items")]')->length);
        $this->assertSame(1, $this->records['campFeatures']->items()->count());
    }

    public function test_drafts_render_when_database_lists_are_empty(): void
    {
        $payload = [];
        foreach ($this->definitions() as $name => [$model, $columns]) {
            $model::query()->delete();
            $row = array_fill_keys($columns, 'Draft '.$name);
            $row['order'] = 2;
            if ($name === 'campFeatures') {
                $row['features_image'] = UploadedFile::fake()->image('draft.jpg');
                $row['items'] = [7 => ['title' => 'Draft label', 'order' => 1]];
            }
            $payload[$name] = [14 => $row];
        }
        $payload['h1'] = '';
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
        $html = $this->get(route('admin.camp.edit'))->assertOk()->getContent();
        $fields = $this->formFields($html);
        foreach (array_keys($this->definitions()) as $name) {
            $this->assertCount(1, $fields[$name]);
            $this->assertSame('2', $fields[$name][0]['order']);
        }
        $this->assertSame('Draft label', $fields['campFeatures'][0]['items'][0]['title']);
        $this->assertStringContainsString('images/admin/news-no-image.jpg', $html);
    }

    public function test_media_paths_are_trusted_and_uploaded_files_are_not_repopulated(): void
    {
        $payload = $this->validPayload();
        $payload['campFeatures'][4]['features_image'] = 'https://untrusted.invalid/preview.jpg';
        $payload['intro_video_poster'] = UploadedFile::fake()->image('secret-name.jpg');
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('campFeatures.4.features_image');
        $html = $this->get(route('admin.camp.edit'))->assertOk()->getContent();
        $this->assertStringContainsString('images/camp/stored-poster.jpg', $html);
        $this->assertStringContainsString($this->records['campFeatures']->features_image, $html);
        $this->assertStringNotContainsString('untrusted.invalid', $html);
        $this->assertStringNotContainsString('secret-name.jpg', $html);
        $this->assertSame(0, $this->dom($html)->query('//input[@type="file" and @value]')->length);
    }

    public function test_textarea_content_is_escaped_without_losing_html_text(): void
    {
        $payload = $this->validPayload();
        $text = '</textarea><script id="injected">alert(1)</script><p>Edited HTML & text</p>';
        $payload['campFeatures'][4]['description'] = $text;
        $payload['h1'] = '';
        $this->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
        $html = $this->get(route('admin.camp.edit'))->assertOk()->getContent();
        $this->assertSame($text, $this->formFields($html)['campFeatures'][0]['description']);
        $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
    }

    public function test_malformed_flashed_values_do_not_crash_form(): void
    {
        $this->post(route('admin.camp.update'), ['h1' => ['unexpected'], 'campPrices' => [['id' => [], 'title' => ['unexpected']]], 'campFeatures' => 'invalid'])
            ->assertSessionHasErrors('campFeatures');
        $this->get(route('admin.camp.edit'))->assertOk();
        $this->post(route('admin.camp.update'), ['h1' => '', 'campPrices' => [['id' => '1e0', 'title' => 'Invalid ID']]])
            ->assertSessionHasErrors('campPrices.0.id');
        $fields = $this->formFields($this->get(route('admin.camp.edit'))->assertOk()->getContent());
        $this->assertSame('1e0', $fields['campPrices'][0]['id']);
    }

    public function test_other_admin_form_input_does_not_override_camp_data(): void
    {
        $this->withSession(['_old_input' => ['h1' => 'Other form', 'is_camp_promo' => '0', 'campFeatures' => []]])
            ->get(route('admin.camp.edit'))->assertOk()->assertViewHas('restoringCampForm', false)->assertSee('Stored value')->assertDontSee('Other form');
    }

    private function definitions(): array
    {
        return [
            'campPrices' => [CampPrice::class, ['order', 'title', 'amount', 'description']],
            'campPriceIncludes' => [CampPriceInclude::class, ['order', 'description']],
            'campEducations' => [CampScheduleEducation::class, ['order', 'title', 'time']],
            'campMeals' => [CampScheduleMeal::class, ['order', 'title', 'time']],
            'campActivities' => [CampScheduleActivity::class, ['order', 'title', 'time']],
            'campFeatures' => [CampAboutFeature::class, ['order', 'title', 'description']],
        ];
    }

    private function validPayload(): array
    {
        $payload = [];
        foreach ($this->records as $name => $record) {
            $payload[$name] = [4 => $record->only(['id', ...$record->getFillable()])];
        }
        unset($payload['campFeatures'][4]['features_image']);
        $payload['campFeatures'][4]['items'] = [7 => $this->records['campFeatures']->items()->sole()->only(['id', 'title', 'order'])];
        return $payload;
    }

    private function dom(string $html): \DOMXPath
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new \DOMXPath($document);
    }

    private function formFields(string $html): array
    {
        $query = $this->dom($html);
        $form = $query->query('//form[@action="'.route('admin.camp.update').'"]')->item(0);
        $this->assertNotNull($form);
        $pairs = [];
        foreach ($query->query('.//input[@name] | .//textarea[@name]', $form) as $field) {
            $type = $field->getAttribute('type');
            if ($type === 'file' || ($type === 'checkbox' && !$field->hasAttribute('checked'))) {
                continue;
            }
            $value = $field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value');
            $pairs[] = rawurlencode($field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);
        return $fields;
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
        return $snapshot;
    }
}
