<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\ClubCampBlock;
use App\Models\ClubOnlineBlock;
use App\Models\ClubSliderImage;
use App\Models\User;
use App\Services\ClubCampImageStorage;
use App\Services\ClubLocationImageStorage;
use App\Services\ClubOnlineImageStorage;
use App\Services\ClubSliderImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ClubImageUploadTest extends TestCase
{
    private Address $address;
    private ClubOnlineBlock $online;
    private ClubCampBlock $camp;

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
        $this->address = Address::create(['title' => 'Address', 'image_1' => $this->legacy('images/location', 'location_1_', 'a'), 'image_2' => $this->legacy('images/location', 'location_2_', 'b')]);
        $this->address->features()->create(['title' => 'Feature', 'description' => 'Keep', 'sort_order' => 1]);
        $this->online = ClubOnlineBlock::create(['title' => 'Online', 'image' => $this->legacy('images/online', 'online_', 'c')]);
        $this->online->items()->create(['text' => 'Online item', 'sort_order' => 1]);
        $this->camp = ClubCampBlock::create(['title' => 'Camp', 'image_1' => $this->legacy('images/club/camp', 'camp_1_', 'd'), 'image_2' => $this->legacy('images/club/camp', 'camp_2_', 'e')]);
        $this->camp->items()->create(['title' => 'Camp item', 'description' => 'Keep', 'sort_order' => 1]);
    }

    public function test_same_named_slides_uploaded_in_one_second_have_distinct_jpg_webp_pairs(): void
    {
        $this->freezeTime();
        foreach (range(1, 2) as $i) {
            $this->post(route('admin.club.slider.store'), ['image' => UploadedFile::fake()->image('photo.jpg')->size(5120), 'alt' => 'Slide '.$i, 'sort' => $i])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $slides = ClubSliderImage::all();
        $this->assertCount(2, $slides);
        $this->assertNotSame($slides[0]->filename, $slides[1]->filename);
        foreach ($slides as $slide) {
            $this->assertTrue($slide->is_active);
            $this->assertPair('images/club/slider', $slide->filename);
        }
        $this->get(route('admin.club'))->assertOk()->assertSee('до 5 МБ')->assertSee('accept=".jpg"', false);
        $this->get(route('index'))->assertOk()->assertSee('images/club/slider/'.$slides[0]->filename.'.jpg', false);
    }

    public function test_each_block_updates_images_and_nested_text_without_deleting_old_files_before_commit(): void
    {
        foreach ($this->blocks() as [$route, $record, $directory, $fields, $relation]) {
            $oldNames = array_intersect_key($record->getAttributes(), array_flip($fields));
            $oldFiles = [];
            foreach ($oldNames as $name) {
                $oldFiles[] = $directory.'/'.$name.'.jpg';
                $oldFiles[] = $directory.'/'.$name.'.webp';
            }
            $record::updating(function () use ($oldFiles) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                Storage::disk('public')->assertExists($oldFiles);
            });
            $payload = $this->payload($record, $relation);
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image($field.'.jpg')->size(5120);
            }
            $this->patch($route, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame('Updated', $record->fresh()->title);
            foreach ($fields as $field) {
                $this->assertPair($directory, $record->fresh()->{$field});
            }
            $item = $record->{$relation}()->sole();
            $this->assertSame('Updated item', $relation === 'features' ? $item->title : ($record instanceof ClubOnlineBlock ? $item->text : $item->title));
            Storage::disk('public')->assertMissing($oldFiles);
        }
        $this->get(route('index'))->assertOk();
    }

    public function test_replacing_one_of_two_images_keeps_the_other_file_and_metadata_updates_keep_all_files(): void
    {
        foreach ($this->blocks() as [$route, $record, $directory, $fields]) {
            $before = $this->files();
            $this->patch($route, ['title' => 'Text only'] + array_fill_keys($fields, null))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($before, $this->files());
            $this->assertSame('Text only', $record->fresh()->title);
            if (count($fields) === 2) {
                $other = $record->fresh()->image_2;
                $this->patch($route, ['title' => 'One image', 'image_1' => UploadedFile::fake()->image('one.jpg')])->assertRedirect();
                $this->assertSame($other, $record->fresh()->image_2);
                foreach (['jpg', 'webp'] as $extension) {
                    $path = $directory.'/'.$other.'.'.$extension;
                    $this->assertSame($before[$path], $this->files()[$path]);
                }
            }
        }
    }

    public function test_invalid_uploads_for_all_six_fields_do_not_change_files_or_rows(): void
    {
        $slots = [[route('admin.club.slider.store'), 'POST', 'image']];
        foreach ($this->blocks() as [$route, $record, $directory, $fields]) {
            foreach ($fields as $field) {
                $slots[] = [$route, 'PATCH', $field];
            }
        }
        $before = $this->files();
        $rows = $this->rows();
        $contents = UploadedFile::fake()->createWithContent('invalid.txt', '<?php echo "not a JPG";');
        foreach ($slots as [$route, $method, $field]) {
            foreach (['format', 'extension', 'size', 'path', 'array', 'disguised'] as $kind) {
                $bad = match ($kind) {
                    'format' => UploadedFile::fake()->image('image.png'),
                    'extension' => UploadedFile::fake()->image('image.jpeg'),
                    'size' => UploadedFile::fake()->image('image.jpg')->size(5121),
                    'path' => 'images/existing.jpg',
                    'array' => ['unexpected'],
                    'disguised' => new UploadedFile($contents->getPathname(), 'image.jpg', null, null, true),
                };
                $this->json($method, $route, ['title' => 'Must not save', $field => $bad])->assertUnprocessable()->assertJsonValidationErrors($field);
                $this->assertSame($before, $this->files());
                $this->assertSame($rows, $this->rows());
            }
        }
    }

    public function test_failed_slide_insert_or_delete_keeps_database_and_files_consistent(): void
    {
        $name = $this->legacy('images/club/slider', '1700000000_photo_', 'a');
        $slide = ClubSliderImage::create(['filename' => $name, 'sort' => 1, 'is_active' => true]);
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_slide_insert BEFORE INSERT ON club_slider_images BEGIN SELECT RAISE(FAIL, 'test insert failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->post(route('admin.club.slider.store'), ['image' => UploadedFile::fake()->image('new.jpg')]);
            $this->fail('Slide insertion must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test insert failure', $exception->getMessage());
        }
        $this->assertSame(1, ClubSliderImage::count());
        $this->assertSame($before, $this->files());
        DB::unprepared("CREATE TRIGGER reject_slide_delete BEFORE DELETE ON club_slider_images BEGIN SELECT RAISE(FAIL, 'test delete failure'); END");
        try {
            $this->delete(route('admin.club.slider.destroy', $slide));
            $this->fail('Slide deletion must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test delete failure', $exception->getMessage());
        }
        $this->assertNotNull($slide->fresh());
        $this->assertSame($before, $this->files());
    }

    public function test_slide_files_are_removed_after_commit_and_shared_filename_survives(): void
    {
        $name = $this->legacy('images/club/slider', '1700000000_photo_', 'a');
        $first = ClubSliderImage::create(['filename' => $name, 'sort' => 1, 'is_active' => true]);
        $second = ClubSliderImage::create(['filename' => $name, 'sort' => 2, 'is_active' => true]);
        $paths = ['images/club/slider/'.$name.'.jpg', 'images/club/slider/'.$name.'.webp'];
        ClubSliderImage::deleting(function () use ($paths) {
            $this->assertGreaterThan(0, DB::transactionLevel());
            Storage::disk('public')->assertExists($paths);
        });
        $this->delete(route('admin.club.slider.destroy', $first))->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->delete(route('admin.club.slider.destroy', $second))->assertRedirect();
        Storage::disk('public')->assertMissing($paths);
    }

    public function test_nested_write_failure_rolls_back_both_photos_and_parent_and_children_for_every_block(): void
    {
        $this->withoutExceptionHandling();
        foreach ($this->blocks() as [$route, $record, $directory, $fields, $relation]) {
            $before = $this->files();
            $rows = $this->rows();
            $table = $record->{$relation}()->getRelated()->getTable();
            DB::unprepared("CREATE TRIGGER reject_child_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(FAIL, 'test nested failure'); END");
            $payload = $this->payload($record, $relation);
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image($field.'.jpg');
            }
            try {
                $this->patch($route, $payload);
                $this->fail('The nested write must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test nested failure', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
            DB::unprepared('DROP TRIGGER reject_child_update');
        }
    }

    public function test_failure_of_second_upload_cleans_first_pair_without_touching_old_address_or_camp_images(): void
    {
        $this->withoutExceptionHandling();
        foreach ([$this->blocks()[0] + [5 => ClubLocationImageStorage::class], $this->blocks()[2] + [5 => ClubCampImageStorage::class]] as [$route, $record, $directory, $fields, $relation, $service]) {
            $before = $this->files();
            $rows = $this->rows();
            $storage = $this->partialMock($service);
            $storage->shouldReceive('store')->withAnyArgs()->passthru()->byDefault();
            $storage->shouldReceive('store')->once()->withArgs(fn (UploadedFile $file) => $file->getClientOriginalName() === 'fail.jpg')->andThrow(new RuntimeException('Upload failed'));
            try {
                $this->patch($route, ['title' => 'Must not save', 'image_1' => UploadedFile::fake()->image('ok.jpg'), 'image_2' => UploadedFile::fake()->image('fail.jpg')]);
                $this->fail('The second upload must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Upload failed', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_webp_failure_removes_partial_upload_for_all_four_storage_directories(): void
    {
        $this->withoutExceptionHandling();
        $slots = [[route('admin.club.slider.store'), 'POST', 'image', ClubSliderImageStorage::class],
            [$this->blocks()[0][0], 'PATCH', 'image_1', ClubLocationImageStorage::class],
            [$this->blocks()[1][0], 'PATCH', 'image', ClubOnlineImageStorage::class],
            [$this->blocks()[2][0], 'PATCH', 'image_1', ClubCampImageStorage::class]];
        foreach ($slots as [$route, $method, $field, $service]) {
            $before = $this->files();
            $rows = $this->rows();
            $storage = $this->partialMock($service)->shouldAllowMockingProtectedMethods();
            $storage->shouldReceive('createWebp')->once()->andThrow(new RuntimeException('WEBP failed'));
            try {
                $this->call($method, $route, ['title' => 'Must not save', $field => UploadedFile::fake()->image('new.jpg')]);
                $this->fail('WEBP conversion must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('WEBP failed', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_shared_images_are_preserved_across_fields_and_records_until_last_reference_changes(): void
    {
        $shared = $this->address->image_1;
        $this->address->update(['image_2' => $shared]);
        $other = Address::create(['title' => 'Other address', 'image_1' => $shared]);
        $paths = ['images/location/'.$shared.'.jpg', 'images/location/'.$shared.'.webp'];
        $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Updated', 'image_1' => UploadedFile::fake()->image('one.jpg')])->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Updated', 'image_2' => UploadedFile::fake()->image('two.jpg')])->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->patch(route('admin.club.address.update', $other), ['title' => 'Updated', 'image_1' => UploadedFile::fake()->image('three.jpg')])->assertRedirect();
        Storage::disk('public')->assertMissing($paths);
    }

    public function test_legacy_png_and_jpeg_variants_are_cleaned_when_replaced(): void
    {
        $old = $this->address->image_1;
        $jpg = 'images/location/'.$old.'.jpg';
        Storage::disk('public')->delete($jpg);
        foreach (['png', 'jpeg'] as $extension) {
            Storage::disk('public')->put('images/location/'.$old.'.'.$extension, 'legacy original');
        }
        $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Updated', 'image_1' => UploadedFile::fake()->image('new.jpg')])->assertRedirect();
        foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
            Storage::disk('public')->assertMissing('images/location/'.$old.'.'.$extension);
        }
        $this->assertPair('images/location', $this->address->fresh()->image_1);
    }

    public function test_named_design_assets_and_untrusted_database_paths_are_not_deleted(): void
    {
        foreach (['design', '../keep', 'images/keep.jpg'] as $name) {
            $this->address->update(['image_1' => $name]);
            Storage::disk('public')->put('images/location/design.jpg', 'static JPG');
            Storage::disk('public')->put('images/location/design.webp', 'static WEBP');
            Storage::disk('public')->put('images/keep.jpg', 'outside uploads');
            $before = $this->files();
            $this->patch(route('admin.club.address.update', $this->address), ['title' => 'Updated', 'image_1' => UploadedFile::fake()->image('new.jpg')])->assertRedirect();
            foreach ($before as $path => $hash) {
                $this->assertSame($hash, $this->files()[$path]);
            }
        }
    }

    public function test_empty_online_and_camp_blocks_can_be_created_with_photos(): void
    {
        ClubOnlineBlock::query()->delete();
        ClubCampBlock::query()->delete();
        $this->patch(route('admin.club.online-block.update'), ['title' => 'New online', 'image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPair('images/online', ClubOnlineBlock::sole()->image);
        $this->patch(route('admin.club.camp-block.update'), ['title' => 'New camp', 'image_1' => UploadedFile::fake()->image('one.jpg'), 'image_2' => UploadedFile::fake()->image('two.jpg')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPair('images/club/camp', ClubCampBlock::sole()->image_1);
        $this->assertPair('images/club/camp', ClubCampBlock::sole()->image_2);
    }

    private function blocks(): array
    {
        return [
            [route('admin.club.address.update', $this->address), $this->address, 'images/location', ['image_1', 'image_2'], 'features'],
            [route('admin.club.online-block.update'), $this->online, 'images/online', ['image'], 'items'],
            [route('admin.club.camp-block.update'), $this->camp, 'images/club/camp', ['image_1', 'image_2'], 'items'],
        ];
    }

    private function payload($record, string $relation): array
    {
        $item = $record->{$relation}()->sole();
        $row = ['id' => $item->id, 'sort_order' => 5, 'is_active' => 1];
        if ($record instanceof ClubCampBlock) {
            unset($row['is_active']);
        }
        if ($record instanceof ClubOnlineBlock) {
            $row['text'] = 'Updated item';
        } else {
            $row['title'] = 'Updated item';
            $row['description'] = 'Updated description';
        }
        return ['title' => 'Updated', $relation => [$row]];
    }

    private function legacy(string $directory, string $prefix, string $letter): string
    {
        $name = $prefix.str_repeat($letter, 8).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 12);
        Storage::disk('public')->put($directory.'/'.$name.'.jpg', 'old JPG');
        Storage::disk('public')->put($directory.'/'.$name.'.webp', 'old WEBP');
        return $name;
    }

    private function assertPair(string $directory, string $name): void
    {
        $this->assertMatchesRegularExpression('~^[a-f0-9-]{36}$~', $name);
        $this->assertSame('image/jpeg', mime_content_type(Storage::disk('public')->path($directory.'/'.$name.'.jpg')));
        $this->assertSame('image/webp', mime_content_type(Storage::disk('public')->path($directory.'/'.$name.'.webp')));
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

    private function rows(): array
    {
        $rows = [];
        foreach (['club_slider_images', 'addresses', 'address_features', 'club_online_blocks', 'club_online_block_items', 'club_camp_blocks', 'club_camp_block_items'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $rows;
    }
}
