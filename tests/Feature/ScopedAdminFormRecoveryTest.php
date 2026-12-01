<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\ClubSliderImage;
use App\Models\Promo;
use App\Models\SchoolGoal;
use App\Models\SchoolSlider;
use App\Models\StudentGroup;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ScopedAdminFormRecoveryTest extends TestCase
{
    private array $addresses = [];
    private array $slides = [];
    private array $promos = [];
    private array $schoolSlides = [];
    private array $groups = [];
    private ClubOnlineBlock $online;
    private ClubCampBlock $camp;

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
        foreach (range(1, 2) as $i) {
            $this->slides[] = ClubSliderImage::create(['filename' => 'slide'.$i, 'alt' => 'Slide '.$i, 'sort' => $i, 'is_active' => true]);
            $address = Address::create(['title' => 'Address '.$i, 'name' => 'Name '.$i, 'image_1' => 'address'.$i, 'sort_order' => $i]);
            $address->features()->create(['title' => 'Feature '.$i, 'description' => 'Description '.$i, 'sort_order' => $i, 'is_active' => true]);
            $this->addresses[] = $address;
            $this->promos[] = Promo::create(['title' => 'Promo '.$i, 'description' => 'Promo description '.$i, 'image' => 'promo'.$i, 'sort_order' => $i]);
            $this->schoolSlides[] = SchoolSlider::create(['image' => 'school'.$i, 'image_big' => 'big'.$i, 'image_alt' => 'School slide '.$i, 'sort_order' => $i]);
            $group = StudentGroup::create(['title' => 'Group '.$i, 'image' => 'group'.$i, 'sort_order' => $i]);
            foreach (range(1, 2) as $j) {
                $group->items()->create(['text' => 'Group '.$i.' item '.$j, 'sort_order' => $j]);
            }
            $this->groups[] = $group;
        }
        $this->online = ClubOnlineBlock::create(['title' => 'Online', 'image' => 'online', 'image_alt' => 'Online image']);
        $this->online->items()->create(['text' => 'Online item', 'sort_order' => 1, 'is_active' => true]);
        $this->camp = ClubCampBlock::create(['title' => 'Camp', 'description' => 'Camp description', 'image_1' => 'camp1', 'image_2' => 'camp2']);
        $this->camp->items()->create(['title' => 'Camp item', 'description' => 'Camp item description', 'sort_order' => 1]);
        SchoolGoal::create(['title' => 'Goal', 'description' => 'Goal description', 'text' => 'Goal text', 'image' => 'goal']);
    }

    public function test_each_club_form_recovers_only_its_own_values_and_record(): void
    {
        $addressItem = $this->addresses[0]->features()->sole();
        $onlineItem = $this->online->items()->sole();
        $campItem = $this->camp->items()->sole();
        $cases = [
            ['POST', route('admin.club.slider.store'), ['alt' => 'Draft slide', 'sort' => -1, 'image' => UploadedFile::fake()->image('photo.jpg')], ['alt' => 'Draft slide', 'sort' => '-1']],
            ['PATCH', route('admin.club.slider.update', $this->slides[0]), ['alt' => '', 'sort' => -1, 'is_active' => 0], ['alt' => '', 'sort' => '-1', 'is_active' => '0']],
            ['PATCH', route('admin.club.address.update', $this->addresses[0]), ['title' => 'Draft address', 'name' => '', 'sort_order' => -1,
                'features' => [14 => ['id' => $addressItem->id, 'title' => 'Draft feature', 'description' => '', 'sort_order' => 7, 'is_active' => 0]]],
                ['title' => 'Draft address', 'name' => '', 'sort_order' => '-1']],
            ['PATCH', route('admin.club.online-block.update'), ['title' => 'Draft online', 'image_alt' => '',
                'items' => [14 => ['id' => $onlineItem->id, 'text' => '', 'sort_order' => 7, 'is_active' => 0]]], ['title' => 'Draft online', 'image_alt' => '']],
            ['PATCH', route('admin.club.camp-block.update'), ['title' => 'Draft camp', 'description' => '',
                'items' => [14 => ['id' => $campItem->id, 'title' => '', 'description' => 'Draft camp item', 'sort_order' => 7]]], ['title' => 'Draft camp', 'description' => '']],
        ];
        foreach ($cases as [$method, $action, $payload, $expected]) {
            $forms = $this->recoverOnly('admin.club', $method, $action, $payload);
            foreach ($expected as $field => $value) {
                $this->assertSame($value, $forms[$action][$field]);
            }
            if ($action === route('admin.club.address.update', $this->addresses[0])) {
                $this->assertSame('Draft feature', $forms[$action]['features'][$addressItem->id]['title']);
                $this->assertSame('', $forms[$action]['features'][$addressItem->id]['description']);
                $this->assertSame('0', $forms[$action]['features'][$addressItem->id]['is_active']);
            }
            if ($action === route('admin.club.online-block.update')) {
                $this->assertSame('', $forms[$action]['items'][$onlineItem->id]['text']);
                $this->assertSame('0', $forms[$action]['items'][$onlineItem->id]['is_active']);
            }
            if ($action === route('admin.club.camp-block.update')) {
                $this->assertSame('Draft camp item', $forms[$action]['items'][$campItem->id]['description']);
            }
        }
    }

    public function test_each_school_form_recovers_only_its_own_values_and_record(): void
    {
        $cases = [
            ['POST', route('admin.school.promo.store'), ['title' => 'Draft new promo', 'description' => '', 'sort_order' => -1, 'image' => UploadedFile::fake()->image('photo.png')]],
            ['PATCH', route('admin.school.promo.update', $this->promos[0]), ['title' => 'Draft promo', 'description' => '', 'sort_order' => -1]],
            ['POST', route('admin.school.slider.store'), ['image_alt' => 'Draft new gallery', 'sort_order' => -1, 'image' => UploadedFile::fake()->image('small.jpg'), 'image_big' => UploadedFile::fake()->image('big.jpg')]],
            ['PATCH', route('admin.school.slider.update', $this->schoolSlides[0]), ['image_alt' => 'Draft gallery', 'sort_order' => -1]],
            ['PATCH', route('admin.school.goal.update'), ['title' => '', 'description' => 'Draft goal', 'text' => '<p>Draft text</p>']],
            ['POST', route('admin.school.student-group.store'), ['title' => 'Draft new group', 'sort_order' => -1, 'image' => UploadedFile::fake()->image('group.jpg'), 'items' => [14 => ['text' => 'New draft item', 'sort_order' => 2]]]],
            ['PATCH', route('admin.school.student-group.update', $this->groups[0]), ['title' => 'Draft group', 'sort_order' => -1, 'items' => [14 => ['id' => $this->groups[0]->items()->first()->id, 'text' => 'Edited item', 'sort_order' => 2]]]],
        ];
        foreach ($cases as [$method, $action, $payload]) {
            $forms = $this->recoverOnly('admin.school', $method, $action, $payload);
            foreach (['title', 'image_alt', 'description', 'text', 'sort_order'] as $field) {
                if (array_key_exists($field, $payload)) {
                    $this->assertSame((string) $payload[$field], $forms[$action][$field]);
                }
            }
        }
    }

    public function test_group_item_changes_and_removals_recover_and_round_trip_without_affecting_other_group(): void
    {
        $action = route('admin.school.student-group.update', $this->groups[0]);
        $own = $this->groups[0]->items()->first();
        $removed = $this->groups[0]->items()->get()->last();
        $otherBefore = $this->groups[1]->items()->get()->toJson();
        $forms = $this->recoverOnly('admin.school', 'PATCH', $action, ['title' => 'Draft group', 'sort_order' => -1,
            'items' => [4 => ['id' => $own->id, 'text' => 'Changed item', 'sort_order' => 4], 'new_sparse' => ['text' => 'Added item', 'sort_order' => 5]]]);
        $fields = $forms[$action];
        $this->assertCount(2, $fields['items']);
        $this->assertSame((string) $own->id, $fields['items'][0]['id']);
        $this->assertSame('Changed item', $fields['items'][0]['text']);
        $this->assertSame('', $fields['items'][1]['id']);
        $this->assertSame('Added item', $fields['items'][1]['text']);
        $fields['sort_order'] = 7;
        $this->patch($action, $fields)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Draft group', $this->groups[0]->fresh()->title);
        $this->assertSame('Changed item', $own->fresh()->text);
        $this->assertNull($removed->fresh());
        $this->assertSame(2, $this->groups[0]->items()->count());
        $this->assertSame($otherBefore, $this->groups[1]->items()->get()->toJson());
    }

    public function test_removing_all_group_items_stays_empty_and_can_be_saved(): void
    {
        $action = route('admin.school.student-group.update', $this->groups[0]);
        foreach ([[], ['items' => []]] as $extra) {
            $forms = $this->recoverOnly('admin.school', 'PATCH', $action, ['title' => 'Draft', 'sort_order' => -1] + $extra);
            $this->assertArrayNotHasKey('items', $forms[$action]);
        }
        $fields = $forms[$action];
        $fields['sort_order'] = 0;
        $this->patch($action, $fields)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->groups[0]->items()->count());
        $this->assertSame(2, $this->groups[1]->items()->count());
    }

    public function test_new_group_recovers_multiple_draft_items_and_saves_after_reselecting_image(): void
    {
        $action = route('admin.school.student-group.store');
        $forms = $this->recoverOnly('admin.school', 'POST', $action, ['title' => 'New draft group', 'sort_order' => -1,
            'image' => UploadedFile::fake()->image('private-photo.jpg'), 'items' => ['new_7' => ['text' => 'First', 'sort_order' => 0], 24 => ['text' => 'Second', 'sort_order' => 1]]]);
        $fields = $forms[$action];
        $this->assertCount(2, $fields['items']);
        $fields['sort_order'] = 3;
        $fields['image'] = UploadedFile::fake()->image('reselected.jpg');
        $this->post($action, $fields)->assertRedirect()->assertSessionHasNoErrors();
        $new = StudentGroup::where('title', 'New draft group')->sole();
        $this->assertSame(['First', 'Second'], $new->items()->pluck('text')->all());
        $this->assertSame(3, StudentGroup::count());
    }

    public function test_validation_error_on_one_page_does_not_restore_data_on_other_page(): void
    {
        $before = $this->forms($this->get(route('admin.club'))->assertOk()->getContent());
        $this->post(route('admin.school.promo.store'), ['title' => 'Other page draft', 'sort_order' => -1])->assertSessionHasErrors();
        $html = $this->get(route('admin.club'))->assertOk()->getContent();
        $this->assertSame($before, $this->forms($html));
        $this->assertStringNotContainsString('Other page draft', $html);
    }

    public function test_second_record_and_submitted_source_marker_do_not_override_the_target_form(): void
    {
        $action = route('admin.club.address.update', $this->addresses[1]);
        $forms = $this->recoverOnly('admin.club', 'PATCH', $action, ['title' => 'Second address draft', 'sort_order' => -1,
            '_admin_form_scope' => 'admin.club.address.update:'.$this->addresses[0]->id]);
        $this->assertSame('Second address draft', $forms[$action]['title']);
        $this->assertSame('Address 1', $forms[route('admin.club.address.update', $this->addresses[0])]['title']);
        $action = route('admin.school.promo.update', $this->promos[1]);
        $forms = $this->recoverOnly('admin.school', 'PATCH', $action, ['title' => 'Second promo draft', 'sort_order' => -1]);
        $this->assertSame('Second promo draft', $forms[$action]['title']);
        $this->assertSame('Promo 1', $forms[route('admin.school.promo.update', $this->promos[0])]['title']);
    }

    public function test_recovered_values_are_escaped_and_file_previews_do_not_use_old_input(): void
    {
        $action = route('admin.club.address.update', $this->addresses[0]);
        $text = '"><script id="injected">alert(1)</script>';
        $this->patch($action, ['title' => $text, 'image_1' => 'https://untrusted.invalid/preview.jpg', 'sort_order' => -1])->assertSessionHasErrors();
        $html = $this->get(route('admin.club'))->assertOk()->getContent();
        $this->assertSame($text, $this->forms($html)[$action]['title']);
        $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
        $this->assertSame(0, $this->dom($html)->query('//input[@type="file" and @value]')->length);
        $this->assertStringNotContainsString('untrusted.invalid', $html);
        $this->assertStringContainsString('images/location/address1.jpg', $html);
        $this->patch(route('admin.school.goal.update'), ['title' => ['unexpected'], 'description' => ['unexpected']])->assertSessionHasErrors();
        $this->get(route('admin.school'))->assertOk();
    }

    private function recoverOnly(string $page, string $method, string $action, array $payload): array
    {
        $beforeForms = $this->forms($this->get(route($page))->assertOk()->getContent());
        $before = $this->snapshot();
        $this->from(route($page))->call($method, $action, $payload)->assertRedirect(route($page))->assertSessionHasErrors();
        $html = $this->get(route($page))->assertOk()->getContent();
        $afterForms = $this->forms($html);
        foreach ($beforeForms as $url => $fields) {
            if ($url !== $action) {
                $this->assertSame($fields, $afterForms[$url], 'Unsubmitted form changed: '.$url);
            }
        }
        $this->assertSame(1, $this->dom($html)->query('//form//p[contains(text(),"Введённые значения восстановлены")]')->length);
        $this->assertSame($before, $this->snapshot());
        return $afterForms;
    }

    private function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $doc->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new \DOMXPath($doc);
    }

    private function forms(string $html): array
    {
        $query = $this->dom($html);
        $forms = [];
        foreach ($query->query('//form[@action]') as $form) {
            $method = $query->evaluate('string(.//input[@name="_method"]/@value)', $form);
            if ($method === 'DELETE') {
                continue;
            }
            $pairs = [];
            foreach ($query->query('.//input[@name] | .//textarea[@name]', $form) as $field) {
                $name = $field->getAttribute('name');
                $type = $field->getAttribute('type');
                if ($name === '_token' || $name === '_method' || $type === 'file' || ($type === 'checkbox' && !$field->hasAttribute('checked'))) {
                    continue;
                }
                $value = $field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value');
                $pairs[] = rawurlencode($name).'='.rawurlencode($value);
            }
            parse_str(implode('&', $pairs), $fields);
            $forms[$form->getAttribute('action')] = $fields;
        }
        return $forms;
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['club_slider_images', 'addresses', 'address_features', 'club_online_blocks', 'club_online_block_items', 'club_camp_blocks', 'club_camp_block_items', 'promos', 'school_sliders', 'school_goals', 'student_groups', 'student_group_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $snapshot['files'] = Storage::disk('public')->allFiles();
        return $snapshot;
    }
}
