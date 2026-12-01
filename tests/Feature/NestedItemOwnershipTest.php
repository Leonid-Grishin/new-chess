<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampPrice;
use App\Models\StudentGroup;
use App\Models\User;
use App\Services\CampFeatureImageStorage;
use App\Services\CampIntroFileStorage;
use App\Services\SchoolImageStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NestedItemOwnershipTest extends TestCase
{
    private StudentGroup $group;
    private StudentGroup $otherGroup;
    private CampAboutFeature $feature;
    private CampAboutFeature $otherFeature;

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
        $this->group = StudentGroup::create(['title' => 'Group', 'image' => 'student_group_aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa']);
        $this->otherGroup = StudentGroup::create(['title' => 'Other group']);
        $this->group->items()->create(['text' => 'Own item', 'sort_order' => 1]);
        $this->otherGroup->items()->create(['text' => 'Other item', 'sort_order' => 2]);
        $data = array_fill_keys((new Camp())->getFillable(), 'Test camp');
        $data['is_camp_promo'] = 0;
        $data['camp_promo_year'] = 2026;
        Camp::create($data);
        CampPrice::create(['title' => 'Keep price', 'amount' => '1000', 'description' => 'Keep price', 'order' => 1]);
        $this->feature = CampAboutFeature::create(['title' => 'Feature', 'description' => 'Text', 'order' => 1, 'features_image' => 'images/camp/'.str_repeat('a', 40).'.jpg']);
        $this->otherFeature = CampAboutFeature::create(['title' => 'Other feature', 'description' => 'Other text', 'order' => 2, 'features_image' => 'images/camp/'.str_repeat('b', 40).'.jpg']);
        $this->feature->items()->create(['title' => 'Own label', 'order' => 1]);
        $this->otherFeature->items()->create(['title' => 'Other label', 'order' => 2]);
        foreach (['images/school/'.$this->group->image.'.jpg', $this->feature->features_image, $this->otherFeature->features_image] as $path) {
            Storage::disk('public')->put($path, 'old original');
            Storage::disk('public')->put(substr($path, 0, -4).'.webp', 'old WEBP');
        }
    }

    public function test_foreign_group_item_is_rejected_before_metadata_or_images_are_saved_even_with_empty_text(): void
    {
        $this->assertNoUploads();
        foreach (['Changed', ''] as $text) {
            $before = $this->snapshot();
            $this->patchJson(route('admin.school.student-group.update', $this->group), [
                'title' => 'Must not save', 'image' => UploadedFile::fake()->image('new.jpg'),
                'items' => [7 => ['id' => $this->otherGroup->items()->sole()->id, 'text' => $text]],
            ])->assertUnprocessable()->assertJsonValidationErrors('items.7.id');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_foreign_camp_label_is_rejected_before_any_camp_lists_or_files_change(): void
    {
        $this->assertNoUploads();
        $before = $this->snapshot();
        $this->postJson(route('admin.camp.update'), $this->campPayload([
            7 => ['id' => $this->otherFeature->items()->sole()->id, 'title' => 'Must not save', 'order' => 3],
        ]))->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.7.id');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_new_parents_cannot_reuse_existing_child_ids(): void
    {
        $this->assertNoUploads();
        $before = $this->snapshot();
        $this->postJson(route('admin.school.student-group.store'), [
            'title' => 'Must not create', 'image' => UploadedFile::fake()->image('new.jpg'),
            'items' => [5 => ['id' => $this->group->items()->sole()->id, 'text' => 'Must not move']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.5.id');
        $this->postJson(route('admin.camp.update'), [
            'campFeatures' => [4 => ['id' => '', 'title' => 'New block', 'order' => 3, 'description' => 'Text', 'features_image' => UploadedFile::fake()->image('new.jpg'),
                'items' => [7 => ['id' => $this->feature->items()->sole()->id, 'title' => 'Must not move', 'order' => 1]]]],
        ])->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.7.id');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_deleted_nonexistent_and_malformed_child_ids_are_rejected_without_side_effects(): void
    {
        $this->assertNoUploads();
        $groupItem = $this->group->items()->create(['text' => 'Deleted', 'sort_order' => 3]);
        $label = $this->feature->items()->create(['title' => 'Deleted', 'order' => 3]);
        $groupItem->delete();
        $label->delete();
        foreach ([$groupItem->id, 999999, 0, -1, 'invalid', ['unexpected']] as $id) {
            $before = $this->snapshot();
            $this->patchJson(route('admin.school.student-group.update', $this->group), ['title' => 'Must not save', 'items' => [7 => ['id' => $id, 'text' => 'Changed']]])
                ->assertUnprocessable()->assertJsonValidationErrors('items.7.id');
            $this->assertSame($before, $this->snapshot());
        }
        foreach ([$label->id, 999999, 0, -1, 'invalid', ['unexpected']] as $id) {
            $before = $this->snapshot();
            $this->postJson(route('admin.camp.update'), $this->campPayload([7 => ['id' => $id, 'title' => 'Changed', 'order' => 3]]))
                ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.7.id');
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_duplicate_ids_and_parent_overrides_are_rejected(): void
    {
        $this->assertNoUploads();
        $own = $this->group->items()->sole()->id;
        $label = $this->feature->items()->sole()->id;
        $before = $this->snapshot();
        $this->patchJson(route('admin.school.student-group.update', $this->group), ['title' => 'Must not save',
            'items' => [2 => ['id' => $own, 'text' => 'One'], 7 => ['id' => $own, 'text' => 'Two']]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.2.id');
        $this->postJson(route('admin.camp.update'), $this->campPayload([2 => ['id' => $label, 'title' => 'One'], 7 => ['id' => $label, 'title' => 'Two']]))
            ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.2.id');
        $this->patchJson(route('admin.school.student-group.update', $this->group), ['title' => 'Must not save',
            'items' => [7 => ['id' => $own, 'text' => 'Changed', 'student_group_id' => $this->otherGroup->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('items.7');
        $this->postJson(route('admin.camp.update'), $this->campPayload([7 => ['id' => $label, 'title' => 'Changed', 'camp_about_feature_id' => $this->otherFeature->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.7');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_html_submission_shows_readable_error_and_preserves_group(): void
    {
        $before = $this->snapshot();
        $this->from(route('admin.school'))->patch(route('admin.school.student-group.update', $this->group), [
            'title' => 'Must not save', 'items' => [['id' => $this->otherGroup->items()->sole()->id, 'text' => 'Changed']],
        ])->assertRedirect(route('admin.school'))->assertSessionHasErrors(['items.0.id' => 'Пункт не найден в этой группе или уже удалён. Обновите страницу.']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_valid_group_items_can_be_updated_added_and_removed_with_sparse_indexes(): void
    {
        $own = $this->group->items()->sole();
        $removed = $this->group->items()->create(['text' => 'Remove', 'sort_order' => 2]);
        $foreign = $this->otherGroup->items()->sole()->getAttributes();
        $this->patch(route('admin.school.student-group.update', $this->group), ['title' => 'Updated', 'items' => [
            2 => ['id' => (string) $own->id, 'text' => 'Updated item', 'sort_order' => 4],
            7 => ['id' => '', 'text' => 'New one', 'sort_order' => 5],
            12 => ['text' => 'New two', 'sort_order' => 6],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated item', $own->fresh()->text);
        $this->assertNull($removed->fresh());
        $this->assertSame(3, $this->group->items()->count());
        $this->assertEquals($foreign, $this->otherGroup->items()->sole()->getAttributes());
    }

    public function test_valid_camp_labels_stay_with_each_parent_while_new_labels_are_added(): void
    {
        $own = $this->feature->items()->sole();
        $other = $this->otherFeature->items()->sole();
        $removed = $this->feature->items()->create(['title' => 'Remove', 'order' => 3]);
        $this->post(route('admin.camp.update'), ['campFeatures' => [
            4 => ['id' => $this->feature->id, 'items' => [2 => ['id' => $own->id, 'title' => 'Updated', 'order' => 4], 7 => ['id' => '', 'title' => 'New one', 'order' => 5], 12 => ['title' => 'New two', 'order' => 6]]],
            9 => ['id' => $this->otherFeature->id, 'items' => [7 => ['id' => $other->id, 'title' => 'Other updated', 'order' => 4]]],
            14 => ['id' => '', 'title' => 'New block', 'description' => 'Text', 'order' => 3, 'features_image' => UploadedFile::fake()->image('new.jpg'),
                'items' => [2 => ['id' => '', 'title' => 'New label', 'order' => 1]]],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Updated', $own->fresh()->title);
        $this->assertSame($this->feature->id, $own->fresh()->camp_about_feature_id);
        $this->assertSame('Other updated', $other->fresh()->title);
        $this->assertSame($this->otherFeature->id, $other->fresh()->camp_about_feature_id);
        $this->assertNull($removed->fresh());
        $this->assertSame(3, $this->feature->items()->count());
        $this->assertSame('New label', CampAboutFeature::where('title', 'New block')->sole()->items()->sole()->title);
    }

    public function test_empty_or_omitted_lists_can_still_clear_only_the_selected_parent(): void
    {
        foreach ([[], ['items' => null], ['items' => []]] as $extra) {
            $this->patch(route('admin.school.student-group.update', $this->group), ['title' => 'Updated'] + $extra)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(0, $this->group->items()->count());
            $this->assertSame(1, $this->otherGroup->items()->count());
            $this->group->items()->create(['text' => 'Again', 'sort_order' => 1]);
            $this->post(route('admin.camp.update'), ['campFeatures' => [
                4 => ['id' => $this->feature->id] + $extra,
                9 => ['id' => $this->otherFeature->id, 'items' => [$this->otherFeature->items()->sole()->only(['id', 'title', 'order'])]],
            ]])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(0, $this->feature->items()->count());
            $this->assertSame(1, $this->otherFeature->items()->count());
            $this->feature->items()->create(['title' => 'Again', 'order' => 1]);
        }
    }

    public function test_group_item_moved_after_validation_aborts_transaction_and_cleans_uploaded_image(): void
    {
        $own = $this->group->items()->sole();
        $before = $this->snapshot();
        StudentGroup::updating(function () use ($own) {
            $own->update(['student_group_id' => $this->otherGroup->id]);
        });
        $this->patchJson(route('admin.school.student-group.update', $this->group), [
            'title' => 'Must roll back', 'image' => UploadedFile::fake()->image('new.jpg'),
            'items' => [7 => ['id' => $own->id, 'text' => 'Changed']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.7.id');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_camp_label_deleted_after_validation_rolls_back_other_lists_and_cleans_all_new_files(): void
    {
        $own = $this->feature->items()->sole();
        $before = $this->snapshot();
        CampAboutFeature::updating(fn () => $own->delete());
        $this->postJson(route('admin.camp.update'), $this->campPayload([7 => ['id' => $own->id, 'title' => 'Changed', 'order' => 3]]))
            ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.items.7.id');
        $this->assertSame($before, $this->snapshot());
    }

    private function campPayload(array $items): array
    {
        return ['h1' => 'Must not save', 'intro_video_poster' => UploadedFile::fake()->image('poster.jpg'),
            'campFeatures' => [4 => ['id' => $this->feature->id, 'title' => 'Must not save', 'features_image' => UploadedFile::fake()->image('new.jpg'), 'items' => $items],
                9 => ['id' => $this->otherFeature->id]]];
    }

    private function assertNoUploads(): void
    {
        foreach ([SchoolImageStorage::class, CampFeatureImageStorage::class, CampIntroFileStorage::class] as $service) {
            $this->partialMock($service)->shouldNotReceive('store');
        }
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['student_groups', 'student_group_items', 'camps', 'camp_prices', 'camp_about_features', 'camp_about_feature_items'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (Storage::disk('public')->allFiles() as $path) {
            $snapshot['file:'.$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($snapshot);
        return $snapshot;
    }
}
