<?php

namespace Tests\Feature;

use App\Models\Teacher;
use App\Models\User;
use App\Services\TeacherImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TeacherFormTest extends TestCase
{
    private Teacher $teacher;
    private Teacher $other;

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
        $this->teacher = Teacher::create($this->base() + ['image' => 'images/teachers/old-main.jpg', 'camp_image' => 'images/teachers/old-camp.jpg',
            'is_camp_teacher' => 1, 'camp_order' => 5, 'tg' => 'Existing contact']);
        $this->other = Teacher::create(['name' => 'Other teacher', 'rank' => 'Other rank', 'order' => 2, 'image' => 'images/teachers/other.jpg']);
        foreach ([$this->teacher, $this->other] as $teacher) {
            $teacher->achievements()->create(['title' => 'First '.$teacher->id, 'order' => 1, 'is_camp_achievement' => 1]);
            $teacher->achievements()->create(['title' => 'Second '.$teacher->id, 'order' => 2]);
        }
        foreach ([$this->teacher->image, $this->teacher->camp_image, $this->other->image] as $path) {
            Storage::disk('public')->put($path, 'old JPG');
            Storage::disk('public')->put(substr($path, 0, -4).'.webp', 'old WEBP');
        }
    }

    public function test_invalid_text_and_sorting_are_rejected_before_both_photos_or_metadata_are_written(): void
    {
        $this->partialMock(TeacherImageStorage::class)->shouldNotReceive('store');
        $cases = [];
        foreach (['name', 'rank'] as $field) {
            foreach ([null, '', ['unexpected'], str_repeat('я', 256)] as $value) {
                $cases[] = [[$field => $value], $field];
            }
        }
        foreach (['order', 'camp_order'] as $field) {
            foreach ([-2147483649, 2147483648, 1.5, 'abc', ['unexpected']] as $value) {
                $cases[] = [[$field => $value], $field];
            }
        }
        $cases[] = [['order' => null], 'order'];
        $cases[] = [['tg' => str_repeat('я', 256)], 'tg'];
        $cases[] = [['tg' => ['unexpected']], 'tg'];
        $cases[] = [['is_camp_teacher' => 'yes'], 'is_camp_teacher'];
        foreach ([false, true] as $updating) {
            foreach ($cases as [$payload, $field]) {
                $this->assertRejected($updating, $payload, $field);
            }
        }
    }

    public function test_malformed_achievement_lists_and_invalid_titles_orders_and_flags_are_rejected(): void
    {
        $this->partialMock(TeacherImageStorage::class)->shouldNotReceive('store');
        foreach ([false, true] as $updating) {
            foreach (['invalid', 123] as $list) {
                $this->assertRejected($updating, ['achievement' => $list], 'achievement');
            }
            foreach (['invalid', [], ['title' => 'Item', 'teacher_id' => $this->other->id]] as $row) {
                $this->assertRejected($updating, ['achievement' => [7 => $row]], 'achievement.7');
            }
            foreach ([null, '', ['unexpected'], str_repeat('я', 256)] as $value) {
                $this->assertRejected($updating, ['achievement' => [7 => ['title' => $value]]], 'achievement.7.title');
            }
            foreach ([-2147483649, 2147483648, 1.5, 'abc', ['unexpected']] as $value) {
                $this->assertRejected($updating, ['achievement' => [7 => ['title' => 'Item', 'order' => $value]]], 'achievement.7.order');
            }
            $this->assertRejected($updating, ['achievement' => [7 => ['title' => 'Item', 'is_camp_achievement' => 'yes']]], 'achievement.7.is_camp_achievement');
        }
    }

    public function test_existing_ids_must_belong_to_this_teacher_be_unique_and_cannot_be_used_when_creating(): void
    {
        $this->partialMock(TeacherImageStorage::class)->shouldNotReceive('store');
        $own = $this->teacher->achievements()->first()->id;
        $deleted = $this->teacher->achievements()->create(['title' => 'Deleted', 'order' => 3]);
        $deleted->delete();
        foreach ([$this->other->achievements()->first()->id, $deleted->id, 999999, 0, -1, 'bad', ['unexpected']] as $id) {
            $this->assertRejected(true, ['achievement' => [7 => ['id' => $id, 'title' => 'Item', 'order' => 1]]], 'achievement.7.id');
        }
        $this->assertRejected(false, ['achievement' => [7 => ['id' => $own, 'title' => 'Item']]], 'achievement.7.id');
        $this->assertRejected(true, ['achievement' => [2 => ['id' => $own, 'title' => 'One'], 7 => ['id' => (string) $own, 'title' => 'Two']]], 'achievement.7.id');
        $this->assertRejected(true, ['achievement' => [7 => ['id' => $own, 'title' => 'Item', 'teacher_id' => $this->other->id]]], 'achievement.7');
    }

    public function test_valid_text_and_full_signed_integer_boundaries_are_saved_on_create_and_update(): void
    {
        $other = $this->other->achievements()->get()->toJson();
        foreach ([-2147483648, 0, 2147483647] as $order) {
            $payload = ['name' => str_repeat('я', 255), 'rank' => str_repeat('я', 255), 'order' => (string) $order, 'camp_order' => (string) $order,
                'achievement' => [7 => ['id' => '', 'title' => str_repeat('я', 255), 'order' => (string) $order]]];
            $this->post($this->action(false), $payload + $this->uploads())->assertRedirect()->assertSessionHasNoErrors();
            $this->put($this->action(true), $payload)->assertRedirect()->assertSessionHasNoErrors();
            foreach ([$this->teacher->fresh(), Teacher::latest('id')->firstOrFail()] as $teacher) {
                $this->assertSame($payload['name'], $teacher->name);
                $this->assertSame($payload['rank'], $teacher->rank);
                $this->assertSame($order, (int) $teacher->order);
                $this->assertSame($order, (int) $teacher->camp_order);
                $this->assertSame($payload['name'], $teacher->achievements()->sole()->title);
                $this->assertSame($order, (int) $teacher->achievements()->sole()->order);
            }
        }
        $this->assertSame($other, $this->other->achievements()->get()->toJson());
        $this->assertSame('Existing contact', $this->teacher->fresh()->tg);
    }

    public function test_booleans_use_their_values_and_empty_achievement_orders_default_to_zero(): void
    {
        foreach ([null, false, 0, '0', true, 1, '1'] as $flag) {
            $expected = in_array($flag, [true, 1, '1'], true);
            $payload = $this->base() + ['is_camp_teacher' => $flag, 'achievement' => [7 => ['title' => 'New', 'order' => '', 'is_camp_achievement' => $flag]]];
            $this->post($this->action(false), $payload + ['image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect()->assertSessionHasNoErrors();
            $created = Teacher::latest('id')->firstOrFail();
            $this->assertSame($expected, (bool) $created->is_camp_teacher);
            $this->assertSame($expected, (bool) $created->achievements()->sole()->is_camp_achievement);
            $this->assertSame(0, (int) $created->achievements()->sole()->order);
            $payload['achievement'][7]['id'] = $this->teacher->achievements()->first()->id;
            $this->put($this->action(true), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($expected, (bool) $this->teacher->fresh()->is_camp_teacher);
            $this->assertSame($expected, (bool) $this->teacher->achievements()->sole()->is_camp_achievement);
        }
        $this->put($this->action(true), $this->base() + ['achievement' => [['id' => $this->teacher->achievements()->sole()->id, 'title' => 'No flag']]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->teacher->fresh()->is_camp_teacher);
        $this->assertFalse((bool) $this->teacher->achievements()->sole()->is_camp_achievement);
        $this->assertSame(5, (int) $this->teacher->fresh()->camp_order);
    }

    public function test_create_form_restores_sparse_drafts_and_flags_then_saves_after_reselecting_photo(): void
    {
        $before = $this->snapshot();
        $payload = ['name' => 'Draft name', 'rank' => 'Draft rank', 'order' => 'bad', 'is_camp_teacher' => 1,
            'achievement' => [7 => ['title' => 'First draft', 'order' => -2, 'is_camp_achievement' => 0], 'new_sparse' => ['title' => 'Second draft', 'order' => 3, 'is_camp_achievement' => 1]]];
        $this->from($this->page(false))->post($this->action(false), $payload + $this->uploads())->assertRedirect($this->page(false))->assertSessionHasErrors('order');
        $html = $this->get($this->page(false))->assertOk()->getContent();
        $fields = $this->fields($html);
        $this->assertSame('Draft name', $fields['name']);
        $this->assertSame('Draft rank', $fields['rank']);
        $this->assertSame('1', $fields['is_camp_teacher']);
        $this->assertSame(['First draft', 'Second draft'], array_column($fields['achievement'], 'title'));
        $this->assertArrayNotHasKey('is_camp_achievement', $fields['achievement'][0]);
        $this->assertSame('1', $fields['achievement'][1]['is_camp_achievement']);
        $this->assertSame($before, $this->snapshot());
        $fields['order'] = 1;
        $fields['image'] = UploadedFile::fake()->image('reselected.jpg');
        $this->post($this->action(false), $fields)->assertRedirect()->assertSessionHasNoErrors();
        $created = Teacher::where('name', 'Draft name')->sole();
        $this->assertSame(['First draft', 'Second draft'], $created->achievements()->pluck('title')->all());
        $this->assertTrue((bool) $created->is_camp_teacher);
        $this->assertTrue((bool) $created->achievements()->where('title', 'Second draft')->sole()->is_camp_achievement);
    }

    public function test_edit_form_restores_changes_additions_removals_and_unchecked_flags_and_round_trips(): void
    {
        $kept = $this->teacher->achievements()->first();
        $removed = $this->teacher->achievements()->get()->last();
        $before = $this->snapshot();
        $other = $this->other->achievements()->get()->toJson();
        $payload = ['name' => 'Changed name', 'rank' => 'Changed rank', 'order' => 'bad',
            '_admin_form_scope' => 'admin.teachers.update:'.$this->other->id,
            'achievement' => [7 => ['id' => $kept->id, 'title' => 'Changed achievement', 'order' => 3], 24 => ['id' => '', 'title' => 'New achievement', 'order' => 4, 'is_camp_achievement' => 1]]];
        $this->from($this->page(true))->put($this->action(true), $payload)->assertSessionHasErrors('order');
        $html = $this->get($this->page(true))->assertOk()->getContent();
        $fields = $this->fields($html);
        $this->assertSame('Changed name', $fields['name']);
        $this->assertSame('Changed rank', $fields['rank']);
        $this->assertSame('0', $fields['is_camp_teacher']);
        $this->assertSame(['Changed achievement', 'New achievement'], array_column($fields['achievement'], 'title'));
        $this->assertSame((string) $kept->id, $fields['achievement'][0]['id']);
        $this->assertArrayNotHasKey('is_camp_achievement', $fields['achievement'][0]);
        $this->assertStringNotContainsString('Second '.$this->teacher->id, $html);
        $this->assertSame($before, $this->snapshot());
        $fields['order'] = 1;
        $this->put($this->action(true), $fields)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($removed->fresh());
        $this->assertSame('Changed achievement', $kept->fresh()->title);
        $this->assertFalse((bool) $kept->fresh()->is_camp_achievement);
        $this->assertFalse((bool) $this->teacher->fresh()->is_camp_teacher);
        $this->assertSame(2, $this->teacher->achievements()->count());
        $this->assertSame($other, $this->other->achievements()->get()->toJson());
        $this->assertSame($before['files'], $this->snapshot()['files']);
    }

    public function test_empty_lists_stay_empty_after_errors_and_only_clear_the_selected_teacher(): void
    {
        foreach ([false, true] as $updating) {
            foreach ([[], ['achievement' => null], ['achievement' => []]] as $extra) {
                $before = $this->snapshot();
                $payload = ['name' => 'Empty list', 'rank' => 'Rank', 'order' => 'bad'] + $extra;
                $this->from($this->page($updating))->call($updating ? 'PUT' : 'POST', $this->action($updating), $payload + $this->uploads())->assertSessionHasErrors('order');
                $fields = $this->fields($this->get($this->page($updating))->assertOk()->getContent());
                $this->assertArrayNotHasKey('achievement', $fields);
                $this->assertSame($before, $this->snapshot());
                $fields['order'] = 1;
                if (!$updating) {
                    $fields['image'] = UploadedFile::fake()->image('new.jpg');
                }
                $this->call($updating ? 'PUT' : 'POST', $this->action($updating), $fields)->assertRedirect()->assertSessionHasNoErrors();
                $record = $updating ? $this->teacher : Teacher::latest('id')->firstOrFail();
                $this->assertSame(0, $record->achievements()->count());
                $this->assertSame(2, $this->other->achievements()->count());
            }
        }
    }

    public function test_drafts_do_not_leak_into_other_records_or_the_create_form(): void
    {
        $other = $this->fields($this->get(route('admin.teachers.edit', $this->other))->assertOk()->getContent());
        $create = $this->fields($this->get($this->page(false))->assertOk()->getContent());
        $this->assertCount(4, $create['achievement']);
        $this->put($this->action(true), ['name' => 'Private draft', 'rank' => '', 'order' => 1, 'achievement' => [['title' => 'Private row']]])->assertSessionHasErrors();
        $this->assertSame($other, $this->fields($this->get(route('admin.teachers.edit', $this->other))->assertOk()->getContent()));
        $this->put($this->action(true), ['name' => 'Private draft', 'rank' => '', 'order' => 1])->assertSessionHasErrors();
        $this->assertSame($create, $this->fields($this->get($this->page(false))->assertOk()->getContent()));
        $this->post($this->action(false), ['name' => 'Create draft'])->assertSessionHasErrors();
        $fields = $this->fields($this->get($this->page(true))->assertOk()->getContent());
        $this->assertSame('Teacher', $fields['name']);
        $this->assertSame('1', $fields['is_camp_teacher']);
        $this->assertCount(2, $fields['achievement']);
    }

    public function test_malformed_values_are_rendered_safely_and_previews_only_use_database_images(): void
    {
        $text = '"><script id="injected">alert(1)</script>';
        foreach ([false, true] as $updating) {
            $before = $this->snapshot();
            $this->from($this->page($updating))->call($updating ? 'PUT' : 'POST', $this->action($updating), ['name' => $text, 'rank' => ['unexpected'], 'order' => ['unexpected'],
                'image' => 'https://untrusted.invalid/photo.jpg', 'camp_image' => 'https://untrusted.invalid/camp.jpg', 'is_camp_teacher' => ['unexpected'],
                'achievement' => [7 => ['id' => ['unexpected'], 'title' => $text, 'order' => ['unexpected'], 'is_camp_achievement' => ['unexpected']]]])->assertSessionHasErrors();
            $html = $this->get($this->page($updating))->assertOk()->getContent();
            $fields = $this->fields($html);
            $this->assertSame($text, $fields['name']);
            $this->assertSame('["unexpected"]', $fields['rank']);
            $this->assertSame($text, $fields['achievement'][0]['title']);
            $this->assertSame(0, $this->dom($html)->query('//script[@id="injected"]')->length);
            $this->assertSame(0, $this->dom($html)->query('//input[@type="file" and @value]')->length);
            $this->assertStringNotContainsString('untrusted.invalid', $html);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_deletion_or_moving_an_achievement_after_validation_rolls_back_everything_and_cleans_new_photos(): void
    {
        [$first, $second] = $this->teacher->achievements()->get()->all();
        foreach (['delete', 'move'] as $change) {
            $before = $this->snapshot();
            Teacher::updating(function () use ($change, $second) {
                $change === 'delete' ? $second->delete() : $second->update(['teacher_id' => $this->other->id]);
            });
            try {
                $this->putJson($this->action(true), ['name' => 'Must roll back', 'rank' => 'Rank', 'order' => 1,
                    'achievement' => [2 => ['id' => $first->id, 'title' => 'Changed first'], 7 => ['id' => $second->id, 'title' => 'Missing second']]] + $this->uploads())
                    ->assertUnprocessable()->assertJsonValidationErrors('achievement.7.id');
                $this->assertSame($before, $this->snapshot());
            } finally {
                Teacher::flushEventListeners();
                $second = $this->teacher->achievements()->findOrFail($second->id);
            }
        }
    }

    public function test_errors_have_readable_field_names_and_boundary_messages(): void
    {
        foreach ([
            [['rank' => ''], ['rank' => 'Заполните поле «Звание».']],
            [['order' => 'abc'], ['order' => 'Поле «Порядок сортировки» должно быть целым числом.']],
            [['order' => 2147483648], ['order' => 'Поле «Порядок сортировки» не может быть больше 2147483647.']],
            [['order' => -2147483649], ['order' => 'Поле «Порядок сортировки» не может быть меньше -2147483648.']],
            [['achievement' => [7 => ['title' => str_repeat('я', 256)]]], ['achievement.7.title' => 'Поле «Текст достижения» должно содержать не более 255 символов.']],
        ] as [$payload, $messages]) {
            $before = $this->snapshot();
            $this->from($this->page(true))->put($this->action(true), $payload + $this->base())->assertSessionHasErrors($messages);
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function assertRejected(bool $updating, array $payload, string $field): void
    {
        $before = $this->snapshot();
        $this->json($updating ? 'PUT' : 'POST', $this->action($updating), $payload + $this->base() + $this->uploads())
            ->assertUnprocessable()->assertJsonValidationErrors($field)->assertSessionMissing('success');
        $this->assertSame($before, $this->snapshot());
    }

    private function base(): array
    {
        return ['name' => 'Teacher', 'rank' => 'Master', 'order' => 1];
    }

    private function uploads(): array
    {
        return ['image' => UploadedFile::fake()->image('new.jpg'), 'camp_image' => UploadedFile::fake()->image('camp.jpg')];
    }

    private function action(bool $updating): string
    {
        return $updating ? route('admin.teachers.update', $this->teacher) : route('admin.teachers.store');
    }

    private function page(bool $updating): string
    {
        return $updating ? route('admin.teachers.edit', $this->teacher) : route('admin.teachers.create');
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

    private function fields(string $html): array
    {
        $query = $this->dom($html);
        $pairs = [];
        foreach ($query->query('//form//input[@name] | //form//textarea[@name]') as $field) {
            $name = $field->getAttribute('name');
            $type = $field->getAttribute('type');
            if (in_array($name, ['_token', '_method'], true) || $type === 'file' || ($type === 'checkbox' && !$field->hasAttribute('checked'))) {
                continue;
            }
            $pairs[] = rawurlencode($name).'='.rawurlencode($field->nodeName === 'textarea' ? $field->textContent : $field->getAttribute('value'));
        }
        parse_str(implode('&', $pairs), $fields);
        return $fields;
    }

    private function snapshot(): array
    {
        $files = [];
        foreach (Storage::disk('public')->allFiles() as $path) {
            $files[$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($files);
        return ['teachers' => DB::table('teachers')->orderBy('id')->get()->toJson(), 'achievements' => DB::table('teacher_achievements')->orderBy('id')->get()->toJson(), 'files' => $files];
    }
}
