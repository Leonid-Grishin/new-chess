<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampAboutFeatureItem;
use App\Models\CampGallerySlider;
use App\Models\CampPrice;
use App\Models\User;
use App\Services\CampFeatureImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CampFeatureUploadTest extends TestCase
{
    private Camp $camp;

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
        $data = array_fill_keys((new Camp())->getFillable(), 'Test camp');
        $data['is_camp_promo'] = 0;
        $data['camp_promo_year'] = 2026;
        $this->camp = Camp::create($data)->refresh();
    }

    public function test_new_and_existing_blocks_use_public_jpg_webp_pairs_and_keep_nested_items(): void
    {
        $old = $this->pair('a');
        $feature = $this->feature($old);
        $item = $feature->items()->create(['title' => 'Existing label', 'order' => 1]);
        CampAboutFeature::updating(function () use ($old) {
            $this->assertGreaterThan(0, DB::transactionLevel());
            Storage::disk('public')->assertExists([$old, $this->webp($old)]);
        });
        $this->post(route('admin.camp.update'), ['campFeatures' => [
            4 => ['id' => $feature->id, 'title' => 'Updated', 'description' => 'Updated text', 'order' => 2,
                'features_image' => UploadedFile::fake()->image('replacement.jpg')->size(5120),
                'items' => [3 => ['id' => $item->id, 'title' => 'Updated label', 'order' => 2], 8 => ['id' => '', 'title' => 'Added label', 'order' => 3]]],
            9 => $this->newRow('new.jpg'),
        ]])->assertRedirect(route('admin.camp.edit'))->assertSessionHasNoErrors();
        $this->assertSame('Updated', $feature->fresh()->title);
        $this->assertSame('Updated label', $item->fresh()->title);
        $this->assertSame(2, $feature->items()->count());
        $this->assertSame(2, CampAboutFeature::count());
        foreach (CampAboutFeature::all() as $row) {
            $this->assertImagePair($row->features_image);
        }
        Storage::disk('public')->assertMissing([$old, $this->webp($old)]);
        $this->assertCount(4, $this->files());
        $new = CampAboutFeature::whereKeyNot($feature->id)->sole();
        $this->assertSame('New label', $new->items()->sole()->title);
        $this->get(route('admin.camp.edit'))->assertOk()->assertSee('JPG (.jpg), до 5 МБ')->assertSee('accept=".jpg"', false);
        $this->get(route('camp'))->assertOk()->assertSee($new->features_image);
    }

    public function test_missing_and_empty_upload_fields_preserve_existing_images(): void
    {
        $feature = $this->feature($this->pair('a'));
        $this->partialMock(CampFeatureImageStorage::class)->shouldNotReceive('store');
        $before = $this->files();
        foreach ([[], ['features_image' => null]] as $extra) {
            $this->post(route('admin.camp.update'), ['campFeatures' => [['id' => $feature->id, 'title' => 'Text only', 'order' => 8] + $extra]])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('Text only', $feature->fresh()->title);
            $this->assertSame(8, $feature->fresh()->order);
            $this->assertSame($feature->features_image, $feature->fresh()->features_image);
            $this->assertSame($before, $this->files());
        }
    }

    public function test_deletion_waits_for_commit_and_removes_jpg_webp_and_labels(): void
    {
        $path = $this->pair('a');
        $feature = $this->feature($path);
        $feature->items()->create(['title' => 'Label', 'order' => 1]);
        CampAboutFeature::deleting(function () use ($path) {
            $this->assertGreaterThan(0, DB::transactionLevel());
            Storage::disk('public')->assertExists([$path, $this->webp($path)]);
        });
        Camp::updating(fn () => Storage::disk('public')->assertExists([$path, $this->webp($path)]));
        $this->post(route('admin.camp.update'), ['h1' => 'Updated camp'])->assertRedirect();
        $this->assertSame(0, CampAboutFeature::count());
        $this->assertSame(0, CampAboutFeatureItem::count());
        $this->assertSame([], $this->files());
    }

    public function test_invalid_uploads_are_rejected_before_any_camp_data_or_files_change(): void
    {
        $feature = $this->feature($this->pair('a'));
        $price = CampPrice::create(['title' => 'Keep', 'amount' => '1000', 'description' => 'Keep', 'order' => 1]);
        $before = $this->files();
        // Laravel's fake file guesses MIME from its name; use a real upload for disguised contents.
        $invalidContents = UploadedFile::fake()->createWithContent('not-an-image.txt', '<?php echo "not a JPG";');
        foreach (['format', 'extension', 'size', 'path', 'array', 'disguised'] as $kind) {
            $bad = match ($kind) {
                'format' => UploadedFile::fake()->image('image.png'),
                'extension' => UploadedFile::fake()->image('image.jpeg'),
                'size' => UploadedFile::fake()->image('image.jpg')->size(5121),
                'path' => 'images/camp/existing.jpg',
                'array' => ['unexpected'],
                'disguised' => new UploadedFile($invalidContents->getPathname(), 'image.jpg', null, null, true),
            };
            foreach ([null, $feature->id] as $id) {
                $this->postJson(route('admin.camp.update'), ['h1' => 'Must not save', 'intro_video_poster' => UploadedFile::fake()->image('valid.jpg'),
                    'campFeatures' => [7 => ['id' => $id, 'features_image' => $bad]]])
                    ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.7.features_image');
                $this->assertSame($before, $this->files());
                $this->assertSame('Test camp', $this->camp->fresh()->h1);
                $this->assertSame($feature->features_image, $feature->fresh()->features_image);
                $this->assertNotNull($price->fresh());
            }
        }
    }

    public function test_new_blocks_require_images_and_duplicate_existing_ids_are_rejected(): void
    {
        $feature = $this->feature($this->pair('a'));
        $before = $this->files();
        foreach ([[], ['features_image' => null]] as $extra) {
            $this->postJson(route('admin.camp.update'), ['campFeatures' => [4 => ['id' => ''] + $extra]])
                ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.4.features_image');
        }
        $this->postJson(route('admin.camp.update'), ['campFeatures' => [['id' => $feature->id], ['id' => $feature->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('campFeatures.0.id');
        $this->assertSame($before, $this->files());
        $this->assertNotNull($feature->fresh());
    }

    public function test_later_upload_failure_discards_earlier_images_and_intro_uploads(): void
    {
        $this->feature($this->pair('a'));
        $before = $this->files();
        $storage = $this->partialMock(CampFeatureImageStorage::class);
        $storage->shouldReceive('store')->withAnyArgs()->passthru()->byDefault();
        $storage->shouldReceive('store')->once()->withArgs(fn (UploadedFile $file) => $file->getClientOriginalName() === 'fail.jpg')
            ->andThrow(new RuntimeException('Upload failed'));
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.camp.update'), ['intro_video_poster' => UploadedFile::fake()->image('poster.jpg'),
                'campFeatures' => [4 => $this->newRow('ok.jpg'), 9 => $this->newRow('fail.jpg')]]);
            $this->fail('The second upload must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Upload failed', $exception->getMessage());
        }
        $this->assertSame(1, CampAboutFeature::count());
        $this->assertSame('Test camp', $this->camp->fresh()->intro_video_poster);
        $this->assertSame($before, $this->files());
    }

    public function test_webp_failure_discards_partial_jpg_and_keeps_old_pair(): void
    {
        $feature = $this->feature($this->pair('a'));
        $before = $this->files();
        $storage = $this->partialMock(CampFeatureImageStorage::class)->shouldAllowMockingProtectedMethods();
        $storage->shouldReceive('createWebp')->once()->andThrow(new RuntimeException('WEBP failed'));
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.camp.update'), ['campFeatures' => [['id' => $feature->id, 'features_image' => UploadedFile::fake()->image('new.jpg')]]]);
            $this->fail('Conversion must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('WEBP failed', $exception->getMessage());
        }
        $this->assertSame($feature->features_image, $feature->fresh()->features_image);
        $this->assertSame($before, $this->files());
    }

    public function test_failure_in_last_camp_write_restores_deleted_blocks_and_nested_items(): void
    {
        $removed = $this->feature($this->pair('a'));
        $label = $removed->items()->create(['title' => 'Keep label', 'order' => 1]);
        $replaced = $this->feature($this->pair('b'));
        $price = CampPrice::create(['title' => 'Keep price', 'amount' => '1000', 'description' => 'Keep', 'order' => 1]);
        $before = $this->files();
        $camp = $this->camp->getAttributes();
        DB::unprepared("CREATE TRIGGER reject_camp_update BEFORE UPDATE ON camps BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.camp.update'), ['h1' => 'Must roll back', 'intro_video_poster' => UploadedFile::fake()->image('poster.jpg'),
                'campFeatures' => [4 => ['id' => $replaced->id, 'title' => 'Must roll back', 'features_image' => UploadedFile::fake()->image('replacement.jpg')], 9 => $this->newRow('new.jpg')]]);
            $this->fail('The final database write must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }
        $this->assertSame($camp, $this->camp->fresh()->getAttributes());
        $this->assertNotNull($removed->fresh());
        $this->assertSame('Keep label', $label->fresh()->title);
        $this->assertSame('Feature', $replaced->fresh()->title);
        $this->assertNotNull($price->fresh());
        $this->assertSame($before, $this->files());
    }

    public function test_nested_item_failure_discards_image_and_rolls_back_other_lists(): void
    {
        $removed = $this->feature($this->pair('a'));
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_label_insert BEFORE INSERT ON camp_about_feature_items BEGIN SELECT RAISE(FAIL, 'label failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.camp.update'), ['campFeatures' => [$this->newRow('new.jpg')]]);
            $this->fail('Saving the label must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('label failure', $exception->getMessage());
        }
        $this->assertNotNull($removed->fresh());
        $this->assertSame(1, CampAboutFeature::count());
        $this->assertSame($before, $this->files());
    }

    public function test_shared_images_survive_other_blocks_and_sliders_until_last_reference_is_removed(): void
    {
        $shared = $this->pair('a');
        $first = $this->feature($shared);
        $second = $this->feature($shared);
        $slider = CampGallerySlider::create(['order' => 1, 'image_prev' => $shared, 'image_big' => $shared]);
        $this->post(route('admin.camp.update'), ['campFeatures' => [['id' => $second->id]]])->assertRedirect();
        $this->assertNull($first->fresh());
        Storage::disk('public')->assertExists([$shared, $this->webp($shared)]);
        $this->post(route('admin.camp.update'))->assertRedirect();
        Storage::disk('public')->assertExists([$shared, $this->webp($shared)]);
        $this->post(route('admin.campGallerySlider.update'), ['firstSlider' => ['image_prev' => UploadedFile::fake()->image('preview.jpg'), 'image_big' => UploadedFile::fake()->image('big.jpg')]])
            ->assertRedirect()->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing([$shared, $this->webp($shared)]);
        $this->assertNotNull($slider->fresh());
    }

    public function test_shared_feature_image_is_cleaned_when_intro_releases_last_reference(): void
    {
        $this->post(route('admin.camp.update'), ['campFeatures' => [$this->newRow('new.jpg')]])->assertRedirect();
        $path = CampAboutFeature::sole()->features_image;
        $this->camp->refresh()->update(['intro_video_poster' => $path]);
        $this->post(route('admin.camp.update'))->assertRedirect();
        Storage::disk('public')->assertExists([$path, $this->webp($path)]);
        $this->post(route('admin.camp.update'), ['intro_video_poster' => UploadedFile::fake()->image('poster.jpg')])->assertRedirect();
        Storage::disk('public')->assertMissing([$path, $this->webp($path)]);
    }

    public function test_named_design_assets_and_paths_outside_upload_directories_are_preserved(): void
    {
        foreach (['images/camp/camp-og.jpg', 'images/keep.jpg', 'images/camp/../keep.jpg'] as $path) {
            Storage::disk('public')->put($path, 'protected JPG');
            Storage::disk('public')->put($this->webp($path), 'protected WEBP');
            $this->feature($path);
            $before = $this->files();
            $this->post(route('admin.camp.update'))->assertRedirect();
            $this->assertSame($before, $this->files());
        }
    }

    private function feature(string $path): CampAboutFeature
    {
        return CampAboutFeature::create(['title' => 'Feature', 'description' => 'Text', 'order' => 1, 'features_image' => $path]);
    }

    private function newRow(string $name): array
    {
        return ['id' => '', 'title' => 'New feature', 'description' => 'New text', 'order' => 3, 'features_image' => UploadedFile::fake()->image($name),
            'items' => [5 => ['id' => '', 'title' => 'New label', 'order' => 1]]];
    }

    private function pair(string $letter): string
    {
        $path = 'images/camp/'.str_repeat($letter, 40).'.jpg';
        Storage::disk('public')->put($path, 'old JPG');
        Storage::disk('public')->put($this->webp($path), 'old WEBP');
        return $path;
    }

    private function webp(string $path): string
    {
        return substr($path, 0, -4).'.webp';
    }

    private function assertImagePair(string $path): void
    {
        $this->assertMatchesRegularExpression('~^images/camp/[a-f0-9-]{36}\.jpg$~', $path);
        Storage::disk('public')->assertExists([$path, $this->webp($path)]);
        $this->assertSame('image/jpeg', mime_content_type(Storage::disk('public')->path($path)));
        $this->assertSame('image/webp', mime_content_type(Storage::disk('public')->path($this->webp($path))));
    }

    private function files(): array
    {
        $files = [];
        foreach (Storage::disk('public')->allFiles() as $file) {
            $files[$file] = hash('sha256', Storage::disk('public')->get($file));
        }
        ksort($files);
        return $files;
    }
}
