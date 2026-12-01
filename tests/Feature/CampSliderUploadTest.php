<?php

namespace Tests\Feature;

use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use App\Models\User;
use App\Services\CampGalleryImageStorage;
use App\Services\CampLocationImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CampSliderUploadTest extends TestCase
{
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
    }

    public function test_location_add_replace_sort_and_remove_use_public_jpg_and_webp(): void
    {
        $old = $this->pair('location', 'a');
        $slide = CampLocationSlider::create(['image_prev' => $old, 'order' => 1]);
        CampLocationSlider::updating(function () use ($old) {
            $this->assertGreaterThan(0, DB::transactionLevel());
            Storage::disk('public')->assertExists([$old, $this->webp($old)]);
        });
        $this->post(route('admin.campLocationSlider.update'), ['slider' => [
            4 => ['id' => $slide->id, 'order' => 7, 'image_prev' => UploadedFile::fake()->image('replace.jpg')->size(5120)],
            9 => ['id' => '', 'order' => 2, 'image_prev' => UploadedFile::fake()->image('new.jpg')],
        ]])->assertRedirect(route('admin.campLocationSlider'))->assertSessionHasNoErrors();
        $this->assertSame(7, $slide->fresh()->order);
        Storage::disk('public')->assertMissing([$old, $this->webp($old)]);
        foreach (CampLocationSlider::all() as $row) {
            $this->assertImagePair($row->image_prev, 'location');
        }
        // Sorting alone must not replace the image.
        CampLocationSlider::flushEventListeners();
        $before = $this->files();
        $rows = CampLocationSlider::all()->map(fn ($row) => ['id' => $row->id, 'order' => 10, 'image_prev' => null])->all();
        $this->post(route('admin.campLocationSlider.update'), ['slider' => $rows])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->files());
        $this->post(route('admin.campLocationSlider.update'))->assertRedirect();
        $this->assertSame(0, CampLocationSlider::count());
        $this->assertSame([], $this->files());
        $this->get(route('admin.campLocationSlider'))->assertOk()->assertSee('до 5 МБ')->assertSee('accept=".jpg"', false);
    }

    public function test_gallery_replaces_one_image_preserves_other_and_syncs_hidden_slides(): void
    {
        $fixed = $this->fixed();
        $oldPreview = $fixed->image_prev;
        $oldBig = $fixed->image_big;
        $removed = CampGallerySlider::create(['image_big' => $this->pair('gallery', 'c'), 'order' => 6]);
        $this->post(route('admin.campGallerySlider.update'), [
            'firstSlider' => ['id' => 1, 'image_prev' => UploadedFile::fake()->image('preview.jpg')],
            'hiddenSliders' => [7 => ['id' => '', 'order' => 9, 'image_big' => UploadedFile::fake()->image('large.jpg')]],
        ])->assertRedirect(route('admin.campGallerySlider'))->assertSessionHasNoErrors();
        $this->assertImagePair($fixed->fresh()->image_prev, 'gallery');
        $this->assertSame($oldBig, $fixed->fresh()->image_big);
        Storage::disk('public')->assertExists([$oldBig, $this->webp($oldBig)]);
        Storage::disk('public')->assertMissing([$oldPreview, $this->webp($oldPreview), $removed->image_big, $this->webp($removed->image_big)]);
        $this->assertNull($removed->fresh());
        $hidden = CampGallerySlider::where('id', '>', 5)->sole();
        $this->assertGreaterThan($removed->id, $hidden->id);
        $this->assertImagePair($hidden->image_big, 'gallery');
        $this->post(route('admin.campGallerySlider.update'))->assertRedirect();
        $this->assertSame(5, CampGallerySlider::count());
        $this->assertCount(4, $this->files());
        $this->get(route('admin.campGallerySlider'))->assertOk()->assertSee('до 5 МБ')->assertSee('accept=".jpg"', false);
    }

    public function test_additional_gallery_ids_never_occupy_fixed_positions_even_without_fixed_rows(): void
    {
        $this->post(route('admin.campGallerySlider.update'), ['hiddenSliders' => [['image_big' => UploadedFile::fake()->image('new.jpg')]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertGreaterThan(5, CampGallerySlider::sole()->id);
    }

    public function test_all_five_fixed_pairs_can_be_uploaded_and_public_page_skips_empty_slides(): void
    {
        $data = array_fill_keys((new \App\Models\Camp())->getFillable(), 'Test camp');
        $data['is_camp_promo'] = 0;
        $data['camp_promo_year'] = 2026;
        \App\Models\Camp::create($data);
        $this->fixed();
        CampLocationSlider::create(['order' => 1]);
        CampGallerySlider::create(['order' => 6]);
        $this->get(route('camp'))->assertOk()
            ->assertViewHas('locationSliders', fn ($rows) => $rows->isEmpty())
            ->assertViewHas('hiddenSliders', fn ($rows) => $rows->isEmpty());

        $payload = [];
        foreach (['firstSlider', 'secondSlider', 'thirdSlider', 'fourthSlider', 'fifthSlider'] as $i => $name) {
            $payload[$name] = ['id' => $i + 1, 'image_prev' => UploadedFile::fake()->image('preview.jpg'), 'image_big' => UploadedFile::fake()->image('big.jpg')];
        }
        $this->post(route('admin.campGallerySlider.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        foreach (CampGallerySlider::all() as $row) {
            $this->assertImagePair($row->image_prev, 'gallery');
            $this->assertImagePair($row->image_big, 'gallery');
        }
        $this->assertCount(20, $this->files());
        $this->get(route('camp'))->assertOk();
        CampGallerySlider::query()->delete();
        $this->get(route('camp'))->assertOk();
    }

    public function test_invalid_uploads_for_every_slot_leave_rows_and_files_unchanged(): void
    {
        $fixed = $this->fixed();
        $location = CampLocationSlider::create(['image_prev' => $this->pair('location', 'd'), 'order' => 1]);
        $hidden = CampGallerySlider::create(['image_big' => $this->pair('gallery', 'e'), 'order' => 6]);
        $before = $this->files();
        $slots = [
            ['admin.campLocationSlider.update', 'slider', 0, 'image_prev', $location->id],
            ['admin.campGallerySlider.update', 'hiddenSliders', 0, 'image_big', $hidden->id],
        ];
        foreach (['firstSlider', 'secondSlider', 'thirdSlider', 'fourthSlider', 'fifthSlider'] as $i => $name) {
            foreach (['image_prev', 'image_big'] as $image) {
                $slots[] = ['admin.campGallerySlider.update', $name, null, $image, $i + 1];
            }
        }
        foreach ($slots as [$route, $group, $index, $image, $id]) {
            foreach (['format', 'extension', 'size', 'path', 'array'] as $kind) {
                $bad = match ($kind) {
                    'format' => UploadedFile::fake()->image('image.png'),
                    'extension' => UploadedFile::fake()->image('image.jpeg'),
                    'size' => UploadedFile::fake()->image('image.jpg')->size(5121),
                    'path' => 'images/camp/gallery/existing.jpg',
                    'array' => ['unexpected'],
                };
                $row = ['id' => $id, $image => $bad];
                $payload = [$group => $index === null ? $row : [$index => $row]];
                $key = $group.($index === null ? '' : '.'.$index).'.'.$image;
                $this->postJson(route($route), $payload)->assertUnprocessable()->assertJsonValidationErrors($key);
                $this->assertSame($before, $this->files());
                $this->assertSame(6, CampGallerySlider::count());
                $this->assertSame($fixed->image_prev, $fixed->fresh()->image_prev);
                $this->assertNotNull($location->fresh());
            }
        }
    }

    public function test_duplicate_ids_invalid_order_and_forged_fixed_ids_are_rejected(): void
    {
        $this->fixed();
        $slide = CampLocationSlider::create(['order' => 1]);
        $this->postJson(route('admin.campLocationSlider.update'), ['slider' => [['id' => $slide->id], ['id' => $slide->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('slider.0.id');
        foreach ([-1, 'abc', [], 2147483648] as $order) {
            $this->postJson(route('admin.campLocationSlider.update'), ['slider' => [['id' => $slide->id, 'order' => $order]]])
                ->assertUnprocessable()->assertJsonValidationErrors('slider.0.order');
        }
        $this->postJson(route('admin.campGallerySlider.update'), ['firstSlider' => ['id' => 2]])
            ->assertUnprocessable()->assertJsonValidationErrors('firstSlider.id');
        $this->assertSame(1, CampLocationSlider::count());
    }

    public function test_second_upload_failure_and_webp_failure_remove_all_partial_files(): void
    {
        $before = $this->files();
        $storage = $this->partialMock(CampLocationImageStorage::class);
        $storage->shouldReceive('store')->withAnyArgs()->passthru()->byDefault();
        $storage->shouldReceive('store')->once()->withArgs(fn (UploadedFile $file) => $file->getClientOriginalName() === 'fail.jpg')
            ->andThrow(new RuntimeException('Upload failed'));
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.campLocationSlider.update'), ['slider' => [
                ['image_prev' => UploadedFile::fake()->image('ok.jpg')],
                ['image_prev' => UploadedFile::fake()->image('fail.jpg')],
            ]]);
            $this->fail('The second upload must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Upload failed', $exception->getMessage());
        }
        $this->assertSame($before, $this->files());
        $this->assertSame(0, CampLocationSlider::count());

        $gallery = $this->partialMock(CampGalleryImageStorage::class)->shouldAllowMockingProtectedMethods();
        $gallery->shouldReceive('createWebp')->once()->andThrow(new RuntimeException('WEBP failed'));
        try {
            $this->post(route('admin.campGallerySlider.update'), ['hiddenSliders' => [['image_big' => UploadedFile::fake()->image('new.jpg')]]]);
            $this->fail('WEBP conversion must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('WEBP failed', $exception->getMessage());
        }
        $this->assertSame($before, $this->files());
        $this->assertSame(0, CampGallerySlider::count());
    }

    public function test_database_failure_restores_deleted_rows_and_keeps_old_images_for_both_lists(): void
    {
        foreach ([['location', CampLocationSlider::class, 'slider', 'image_prev'], ['gallery', CampGallerySlider::class, 'hiddenSliders', 'image_big']] as [$directory, $model, $group, $field]) {
            $old = $this->pair($directory, 'f');
            $row = $model::create([$field => $old, 'order' => 1]);
            if ($directory === 'gallery') {
                $row->id = 6;
                $row->save();
            }
            $before = $this->files();
            $table = $row->getTable();
            DB::unprepared("CREATE TRIGGER reject_slider_insert BEFORE INSERT ON {$table} BEGIN SELECT RAISE(FAIL, 'test failure'); END");
            $this->withoutExceptionHandling();
            try {
                $this->post(route($directory === 'location' ? 'admin.campLocationSlider.update' : 'admin.campGallerySlider.update'), [
                    $group => [[$field => UploadedFile::fake()->image('new.jpg')]],
                ]);
                $this->fail('The database write must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test failure', $exception->getMessage());
            }
            $this->assertSame($old, $row->fresh()->{$field});
            $this->assertSame($before, $this->files());
            DB::unprepared('DROP TRIGGER reject_slider_insert');
        }
    }

    public function test_shared_images_survive_until_last_reference_is_removed_and_named_assets_are_protected(): void
    {
        $shared = $this->pair('gallery', 'b');
        $fixed = $this->fixed();
        $fixed->update(['image_big' => $shared, 'image_prev' => $shared]);
        $location = CampLocationSlider::create(['image_prev' => $shared, 'order' => 1]);
        $this->post(route('admin.campLocationSlider.update'))->assertRedirect();
        Storage::disk('public')->assertExists([$shared, $this->webp($shared)]);
        $this->post(route('admin.campGallerySlider.update'), ['firstSlider' => ['image_prev' => UploadedFile::fake()->image('new.jpg')]])->assertRedirect();
        Storage::disk('public')->assertExists($shared);
        $this->post(route('admin.campGallerySlider.update'), ['firstSlider' => ['image_big' => UploadedFile::fake()->image('new.jpg')]])->assertRedirect();
        Storage::disk('public')->assertMissing([$shared, $this->webp($shared)]);
        $named = 'images/camp/location/design.jpg';
        Storage::disk('public')->put($named, 'static');
        CampLocationSlider::create(['image_prev' => $named, 'order' => 1]);
        $this->post(route('admin.campLocationSlider.update'))->assertRedirect();
        Storage::disk('public')->assertExists($named);
    }

    private function fixed(): CampGallerySlider
    {
        foreach (range(1, 5) as $id) {
            $row = new CampGallerySlider(['order' => $id]);
            $row->id = $id;
            $row->save();
        }
        $row = CampGallerySlider::findOrFail(1);
        $row->update(['image_prev' => $this->pair('gallery', 'a'), 'image_big' => $this->pair('gallery', 'b')]);
        return $row;
    }

    private function pair(string $directory, string $letter): string
    {
        $path = 'images/camp/'.$directory.'/'.str_repeat($letter, 40).'.jpg';
        Storage::disk('public')->put($path, 'old JPG');
        Storage::disk('public')->put($this->webp($path), 'old WEBP');
        return $path;
    }

    private function webp(string $path): string
    {
        return substr($path, 0, -4).'.webp';
    }

    private function assertImagePair(string $path, string $directory): void
    {
        $this->assertMatchesRegularExpression('~^images/camp/'.$directory.'/[a-f0-9-]{36}\.jpg$~', $path);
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
