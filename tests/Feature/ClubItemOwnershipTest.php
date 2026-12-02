<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\User;
use App\Services\ClubCampImageStorage;
use App\Services\ClubLocationImageStorage;
use App\Services\ClubOnlineImageStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClubItemOwnershipTest extends TestCase
{
    private array $blocks;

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

        $name = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        $this->blocks = [
            [Address::create(['title' => 'Address', 'image_1' => $name]), Address::create(['title' => 'Other address']),
                'features', 'address_id', 'admin.club.address.update', 'images/location', ['image_1', 'image_2']],
            [ClubOnlineBlock::create(['title' => 'Online', 'image' => $name]), ClubOnlineBlock::create(['title' => 'Other online']),
                'items', 'club_online_block_id', 'admin.club.online-block.update', 'images/online', ['image']],
            [ClubCampBlock::create(['title' => 'Camp', 'image_1' => $name]), ClubCampBlock::create(['title' => 'Other camp']),
                'items', 'club_camp_block_id', 'admin.club.camp-block.update', 'images/club/camp', ['image_1', 'image_2']],
        ];
        foreach ($this->blocks as [$parent, $other, $relation, , , $directory]) {
            foreach ([$parent, $other] as $record) {
                $record->{$relation}()->create($this->row($parent, null, 'First'));
                $record->{$relation}()->create($this->row($parent, null, 'Second'));
            }
            Storage::disk('public')->put($directory.'/'.$name.'.jpg', 'old JPG');
            Storage::disk('public')->put($directory.'/'.$name.'.webp', 'old WEBP');
        }
    }

    public function test_foreign_deleted_and_invalid_ids_are_rejected_before_uploads_or_writes(): void
    {
        $this->assertNoUploads();
        foreach ($this->blocks as $block) {
            [$parent, $other, $relation] = $block;
            $deleted = $parent->{$relation}()->create($this->row($parent, null, 'Deleted'));
            $deleted->delete();
            foreach ([$other->{$relation}()->first()->id, $deleted->id, 999999, 0, -1, 'invalid', ['unexpected'], null] as $id) {
                $before = $this->snapshot();
                $this->patchJson($this->action($block), $this->payload($block, [7 => $this->row($parent, $id)]))
                    ->assertUnprocessable()->assertJsonValidationErrors($relation.'.7.id')->assertSessionMissing('success');
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_duplicate_ids_are_rejected_including_integer_and_string_representations(): void
    {
        $this->assertNoUploads();
        foreach ($this->blocks as $block) {
            [$parent, , $relation] = $block;
            $id = $parent->{$relation}()->first()->id;
            $before = $this->snapshot();
            $this->patchJson($this->action($block), $this->payload($block, [2 => $this->row($parent, $id), 7 => $this->row($parent, (string) $id)]))
                ->assertUnprocessable()->assertJsonValidationErrors([$relation.'.2.id', $relation.'.7.id']);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_malformed_rows_and_parent_overrides_are_rejected(): void
    {
        $this->assertNoUploads();
        foreach ($this->blocks as $block) {
            [$parent, $other, $relation, $foreignKey] = $block;
            $own = $parent->{$relation}()->first();
            foreach (['bad row', null, [], $this->row($parent, $own->id) + [$foreignKey => $other->id]] as $row) {
                $before = $this->snapshot();
                $this->patchJson($this->action($block), $this->payload($block, [7 => $row]))
                    ->assertUnprocessable()->assertJsonValidationErrors($relation.'.7');
                $this->assertSame($before, $this->snapshot());
            }
        }
    }

    public function test_html_submission_shows_readable_errors_and_restores_the_submitted_title(): void
    {
        foreach ($this->blocks as $block) {
            [$parent, $other, $relation] = $block;
            $before = $this->snapshot();
            $payload = $this->payload($block, [7 => $this->row($parent, $other->{$relation}()->first()->id)], false);
            $this->from(route('admin.club'))->patch($this->action($block), $payload)
                ->assertRedirect(route('admin.club'))->assertSessionMissing('success')
                ->assertSessionHasErrors([$relation.'.7.id' => 'Пункт не найден в этом блоке или уже удалён. Обновите страницу.']);
            $this->get(route('admin.club'))->assertOk()
                ->assertSee('Пункт не найден в этом блоке или уже удалён. Обновите страницу.')
                ->assertSee('value="Draft title"', false);
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_owned_items_update_with_sparse_indexes_without_changing_other_or_omitted_items(): void
    {
        foreach ($this->blocks as $block) {
            [$parent, $other, $relation] = $block;
            [$first, $second] = $parent->{$relation}()->get()->all();
            $foreign = $other->{$relation}()->get()->toJson();
            $kept = $parent->{$relation}()->create($this->row($parent, null, 'Omitted'))->fresh()->getAttributes();
            $rows = [2 => $this->row($parent, (string) $first->id, 'Updated first'), 7 => $this->row($parent, $second->id, 'Updated second')];
            if (!($parent instanceof ClubCampBlock)) {
                $rows[2]['is_active'] = '0';
                $rows[7]['is_active'] = '1';
            }
            $this->patch($this->action($block), $this->payload($block, $rows))->assertRedirect()->assertSessionHasNoErrors();
            $field = $parent instanceof ClubOnlineBlock ? 'text' : 'title';
            $this->assertSame('Updated first', $first->fresh()->{$field});
            $this->assertSame('Updated second', $second->fresh()->{$field});
            if (!($parent instanceof ClubCampBlock)) {
                $this->assertFalse($first->fresh()->is_active);
                $this->assertTrue($second->fresh()->is_active);
            }
            $this->assertSame(3, $parent->{$relation}()->count());
            $this->assertEquals($kept, $parent->{$relation}()->findOrFail($kept['id'])->getAttributes());
            $this->assertSame($foreign, $other->{$relation}()->get()->toJson());
            foreach ([[], [$relation => null], [$relation => []]] as $extra) {
                $before = $parent->{$relation}()->get()->toJson();
                $this->patch($this->action($block), ['title' => 'Title'] + $extra)->assertRedirect()->assertSessionHasNoErrors();
                $this->assertSame($before, $parent->{$relation}()->get()->toJson());
            }
        }
    }

    public function test_item_deleted_or_moved_after_validation_rolls_back_parent_earlier_items_and_all_new_files(): void
    {
        foreach ($this->blocks as $block) {
            [$parent, $other, $relation, $foreignKey] = $block;
            [$first, $second] = $parent->{$relation}()->get()->all();
            foreach (['delete', 'move'] as $change) {
                $before = $this->snapshot();
                $parent::updating(function () use ($change, $second, $foreignKey, $other) {
                    if ($change === 'delete') {
                        $second->delete();
                    } else {
                        $second->update([$foreignKey => $other->id]);
                    }
                });
                try {
                    $this->patchJson($this->action($block), $this->payload($block, [2 => $this->row($parent, $first->id), 7 => $this->row($parent, $second->id)]))
                        ->assertUnprocessable()->assertJsonValidationErrors($relation.'.7.id')->assertSessionMissing('success');
                    $this->assertSame($before, $this->snapshot());
                } finally {
                    $parent::flushEventListeners();
                    $second = $parent->{$relation}()->findOrFail($second->id);
                }
            }
        }
    }

    public function test_missing_singleton_blocks_cannot_accept_existing_ids_from_an_old_form(): void
    {
        $this->assertNoUploads();
        foreach (array_slice($this->blocks, 1) as $block) {
            [$parent, , $relation] = $block;
            $id = $parent->{$relation}()->first()->id;
            $parent::query()->delete();
            $before = $this->snapshot();
            $this->patchJson($this->action($block), $this->payload($block, [7 => $this->row($parent, $id)]))
                ->assertUnprocessable()->assertJsonValidationErrors($relation.'.7.id');
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function row(Model $parent, mixed $id, string $text = 'Changed item'): array
    {
        $row = ['sort_order' => 5];
        if ($id !== null) {
            $row['id'] = $id;
        }
        return $row + ($parent instanceof ClubOnlineBlock ? ['text' => $text] : ['title' => $text, 'description' => $text]);
    }

    private function payload(array $block, array $rows, bool $upload = true): array
    {
        [, , $relation, , , , $fields] = $block;
        $payload = ['title' => 'Draft title', $relation => $rows];
        if ($upload) {
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image('new.jpg');
            }
        }
        return $payload;
    }

    private function action(array $block): string
    {
        return route($block[4], $block[0] instanceof Address ? $block[0] : []);
    }

    private function assertNoUploads(): void
    {
        foreach ([ClubLocationImageStorage::class, ClubOnlineImageStorage::class, ClubCampImageStorage::class] as $service) {
            $this->partialMock($service)->shouldNotReceive('store');
        }
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['addresses', 'address_features', 'club_online_blocks', 'club_online_block_items', 'club_camp_blocks', 'club_camp_block_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (Storage::disk('public')->allFiles() as $path) {
            $snapshot['file:'.$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($snapshot);
        return $snapshot;
    }
}
