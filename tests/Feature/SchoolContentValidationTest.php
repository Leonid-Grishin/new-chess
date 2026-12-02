<?php

namespace Tests\Feature;

use App\Models\Promo;
use App\Models\SchoolGoal;
use App\Models\SchoolSlider;
use App\Models\StudentGroup;
use App\Models\User;
use App\Services\PromoImageStorage;
use App\Services\SchoolGalleryImageStorage;
use App\Services\SchoolImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SchoolContentValidationTest extends TestCase
{
    private Promo $promo;
    private Promo $otherPromo;
    private SchoolSlider $slide;
    private SchoolGoal $goal;
    private StudentGroup $group;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $this->promo = Promo::create(['title' => 'Promo', 'description' => 'Promo description', 'image' => 'promo-photo']);
        $this->otherPromo = Promo::create(['title' => 'Other promo', 'image' => 'other-promo']);
        $this->slide = SchoolSlider::create(['image' => 'small-photo', 'image_big' => 'big-photo']);
        $this->goal = SchoolGoal::create(['title' => 'Goal', 'description' => 'Goal description', 'text' => 'Goal text', 'image' => 'goal-photo']);
        $this->group = StudentGroup::create(['title' => 'Group', 'image' => 'group-photo']);
        $this->group->items()->create(['text' => 'Keep item', 'sort_order' => 1]);
        foreach (['images/promos/promo-photo.png', 'images/school/gallery/small-photo.jpg', 'images/school/gallery/big-photo.jpg', 'images/school/goal-photo.jpg', 'images/school/group-photo.jpg'] as $path) {
            Storage::disk('public')->put($path, 'old original');
            Storage::disk('public')->put(substr($path, 0, -4).'.webp', 'old WEBP');
        }
    }

    public function test_sorting_in_all_create_and_update_actions_rejects_overflow_and_invalid_values_before_uploads(): void
    {
        $this->assertNoUploads();
        foreach (['promo.store', 'promo.update', 'slider.store', 'slider.update', 'student-group.store', 'student-group.update'] as $form) {
            foreach ([4294967296, '999999999999999999999999', -1, 1.5, 'abc', ['unexpected']] as $bad) {
                $this->assertRejected($form, ['sort_order' => $bad], 'sort_order');
            }
        }
    }

    public function test_nested_sorting_is_checked_before_creating_or_modifying_a_group(): void
    {
        $this->assertNoUploads();
        $item = $this->group->items()->sole();
        foreach (['student-group.store', 'student-group.update'] as $form) {
            foreach ([4294967296, -1, 1.5, 'abc', ['unexpected']] as $bad) {
                $row = ['text' => 'Draft item', 'sort_order' => $bad];
                if ($form === 'student-group.update') {
                    $row['id'] = $item->id;
                }
                $this->assertRejected($form, ['items' => [7 => $row]], 'items.7.sort_order');
            }
        }
    }

    public function test_long_text_fields_reject_utf8_byte_overflow_without_writing_any_data_or_files(): void
    {
        $this->assertNoUploads();
        foreach (['promo.store' => ['description'], 'promo.update' => ['description'], 'goal.update' => ['description', 'text']] as $form => $fields) {
            foreach ($fields as $field) {
                foreach ([str_repeat('a', 65536), str_repeat('я', 32768), str_repeat('🙂', 16384), ['unexpected']] as $bad) {
                    $this->assertRejected($form, [$field => $bad], $field);
                }
            }
        }
    }

    public function test_full_text_capacity_accepts_ascii_cyrillic_html_and_emoji_without_truncation(): void
    {
        foreach ([str_repeat('a', 65535), '<p>'.str_repeat('я', 32764).'</p>', str_repeat('🙂', 16383).'abc'] as $text) {
            $this->assertSame(65535, strlen($text));
            $this->post(route('admin.school.promo.store'), ['title' => 'Created promo', 'description' => $text, 'image' => UploadedFile::fake()->image('photo.png')])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($text, Promo::latest('id')->firstOrFail()->description);
            $this->patch(route('admin.school.promo.update', $this->promo), ['title' => 'Promo', 'description' => $text])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($text, $this->promo->fresh()->description);
            $this->patch(route('admin.school.goal.update'), ['title' => 'Goal', 'description' => $text, 'text' => $text])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($text, $this->goal->fresh()->description);
            $this->assertSame($text, $this->goal->fresh()->text);
        }
    }

    public function test_zero_and_maximum_sorting_are_accepted_by_create_and_update_actions_and_group_items(): void
    {
        foreach ([0, 4294967295] as $sort) {
            foreach (['promo.store' => Promo::class, 'slider.store' => SchoolSlider::class, 'student-group.store' => StudentGroup::class] as $form => $model) {
                $payload = $this->withUploads($form, ['title' => 'Created', 'sort_order' => $sort, 'items' => [7 => ['text' => 'Created item', 'sort_order' => $sort]]]);
                $this->post($this->action($form), $payload)->assertRedirect()->assertSessionHasNoErrors();
                $created = $model::latest('id')->firstOrFail();
                $this->assertSame($sort, (int) $created->sort_order);
                if ($created instanceof StudentGroup) {
                    $this->assertSame($sort, $created->items()->sole()->sort_order);
                }
            }
            foreach (['promo.update' => $this->promo, 'slider.update' => $this->slide, 'student-group.update' => $this->group] as $form => $record) {
                $payload = ['title' => 'Updated', 'sort_order' => (string) $sort];
                if ($record instanceof StudentGroup) {
                    $payload['items'] = [7 => ['id' => $record->items()->sole()->id, 'text' => 'Updated item', 'sort_order' => (string) $sort]];
                }
                $this->patch($this->action($form), $payload)->assertRedirect()->assertSessionHasNoErrors();
                $this->assertSame($sort, (int) $record->fresh()->sort_order);
                if ($record instanceof StudentGroup) {
                    $this->assertSame($sort, $record->items()->sole()->sort_order);
                }
            }
        }
    }

    public function test_empty_optional_text_and_sorting_fields_keep_their_previous_defaults(): void
    {
        foreach ([null, ''] as $empty) {
            $this->patch(route('admin.school.promo.update', $this->promo), ['title' => 'Promo', 'description' => $empty, 'sort_order' => $empty])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNull($this->promo->fresh()->description);
            $this->assertSame(0, (int) $this->promo->fresh()->sort_order);
            $this->patch(route('admin.school.goal.update'), ['title' => 'Goal', 'description' => $empty, 'text' => $empty])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNull($this->goal->fresh()->description);
            $this->assertNull($this->goal->fresh()->text);
            $this->patch(route('admin.school.student-group.update', $this->group), ['title' => 'Group', 'sort_order' => $empty,
                'items' => [7 => ['id' => $this->group->items()->sole()->id, 'text' => 'Keep item', 'sort_order' => $empty]]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(0, $this->group->items()->sole()->sort_order);
        }
    }

    public function test_text_errors_are_readable_and_drafts_remain_in_the_submitted_form(): void
    {
        $before = $this->snapshot();
        $text = '<p>'.str_repeat('я', 32768).'</p>';
        $this->from(route('admin.school'))->patch(route('admin.school.promo.update', $this->promo), ['title' => 'Draft promo', 'description' => $text])
            ->assertRedirect(route('admin.school'))->assertSessionHasErrors(['description' => 'Поле «Описание блока» слишком длинное. Сократите текст.']);
        $html = $this->get(route('admin.school'))->assertOk()->getContent();
        $query = $this->dom($html);
        $action = route('admin.school.promo.update', $this->promo);
        $this->assertSame('Draft promo', $query->evaluate('string(//form[@action="'.$action.'"]//input[@name="title"]/@value)'));
        $this->assertSame($text, $query->evaluate('string(//form[@action="'.$action.'"]//textarea[@name="description"])'));
        $otherAction = route('admin.school.promo.update', $this->otherPromo);
        $this->assertSame('Other promo', $query->evaluate('string(//form[@action="'.$otherAction.'"]//input[@name="title"]/@value)'));
        $this->assertSame(0, $query->query('//textarea/p')->length);
        $this->from(route('admin.school'))->patch(route('admin.school.goal.update'), ['title' => 'Draft goal', 'text' => $text])
            ->assertSessionHasErrors(['text' => 'Поле «Текст блока» слишком длинное. Сократите текст.']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_sorting_errors_have_readable_messages_including_nested_group_items_and_html_limits(): void
    {
        $before = $this->snapshot();
        $this->from(route('admin.school'))->patch(route('admin.school.slider.update', $this->slide), ['sort_order' => 4294967296])
            ->assertSessionHasErrors(['sort_order' => 'Поле «Порядок сортировки» не может быть больше 4294967295.']);
        $this->from(route('admin.school'))->patch(route('admin.school.slider.update', $this->slide), ['sort_order' => -1])
            ->assertSessionHasErrors(['sort_order' => 'Поле «Порядок сортировки» не может быть меньше 0.']);
        $response = $this->patchJson(route('admin.school.student-group.update', $this->group), ['title' => 'Group',
            'items' => [7 => ['id' => $this->group->items()->sole()->id, 'text' => 'Item', 'sort_order' => 4294967296]]])->assertUnprocessable();
        $this->assertSame('Поле «Порядок пункта» не может быть больше 4294967295.', $response->json('errors')['items.7.sort_order'][0]);
        $query = $this->dom($this->get(route('admin.school'))->assertOk()->getContent());
        $this->assertSame(7, $query->query('//input[@type="number" and @name="sort_order" and @max="4294967295" and @min="0"]')->length);
        $this->assertSame($before, $this->snapshot());
    }

    private function assertRejected(string $form, array $payload, string $field): void
    {
        $before = $this->snapshot();
        $payload += ['title' => 'Must not save'];
        $payload = $this->withUploads($form, $payload);
        $method = str_ends_with($form, '.store') ? 'POST' : 'PATCH';
        $this->json($method, $this->action($form), $payload)->assertUnprocessable()->assertJsonValidationErrors($field)->assertSessionMissing('success');
        $this->assertSame($before, $this->snapshot());
    }

    private function withUploads(string $form, array $payload): array
    {
        foreach (str_starts_with($form, 'slider.') ? ['image', 'image_big'] : ['image'] as $field) {
            $extension = str_starts_with($form, 'promo.') ? 'png' : 'jpg';
            $payload[$field] = UploadedFile::fake()->image('new.'.$extension);
        }
        return $payload;
    }

    private function action(string $form): string
    {
        $record = match ($form) {
            'promo.update' => $this->promo,
            'slider.update' => $this->slide,
            'student-group.update' => $this->group,
            default => [],
        };
        return route('admin.school.'.$form, $record);
    }

    private function assertNoUploads(): void
    {
        foreach ([PromoImageStorage::class, SchoolGalleryImageStorage::class, SchoolImageStorage::class] as $service) {
            $this->partialMock($service)->shouldNotReceive('store');
        }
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

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['promos', 'school_sliders', 'school_goals', 'student_groups', 'student_group_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (Storage::disk('public')->allFiles() as $path) {
            $snapshot['file:'.$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($snapshot);
        return $snapshot;
    }
}
