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
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class SchoolImageUploadTest extends TestCase
{
    private Promo $promo;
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
        $this->promo = Promo::create(['title' => 'Promo', 'image' => $this->legacy('images/promos', 'promo_', 'a')]);
        $this->slide = SchoolSlider::create(['image' => $this->legacy('images/school/gallery', 'school_slider_', 'b'), 'image_big' => $this->legacy('images/school/gallery', 'school_slider_big_', 'c')]);
        $this->goal = SchoolGoal::create(['title' => 'Goal', 'image' => $this->legacy('images/school', 'school_goal_', 'd')]);
        $this->group = StudentGroup::create(['title' => 'Group', 'image' => $this->legacy('images/school', 'student_group_', 'e')]);
        $this->group->items()->create(['text' => 'Keep item', 'sort_order' => 1]);
    }

    public function test_create_actions_keep_template_formats_and_store_webp_pairs_and_nested_group_items(): void
    {
        $this->freezeTime();
        foreach ($this->creations() as [$route, $model, $directory, $fields]) {
            $payload = ['title' => 'Created', 'image_alt' => 'Image description', 'sort_order' => 8, 'items' => [4 => ['text' => 'New item', 'sort_order' => 3]]];
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image('same.'.$this->extension($directory))->size(5120);
            }
            $this->post($route, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $record = $model::latest('id')->firstOrFail();
            foreach ($fields as $field) {
                $this->assertPair($directory, $record->{$field});
            }
            $this->assertSame('Image description', $record->image_alt);
            if ($record instanceof StudentGroup) {
                $this->assertSame('New item', $record->items()->sole()->text);
            }
            if ($record instanceof SchoolSlider) {
                $this->assertNotSame($record->image, $record->image_big);
            }
        }
        $promoName = Promo::latest('id')->first()->image;
        $this->get(route('admin.school'))->assertOk()->assertSee('до 5 МБ')->assertSee('accept=".jpg"', false)->assertSee('accept=".png"', false)
            ->assertSee('images/promos/'.$promoName.'.png', false)->assertDontSee('images/promos/'.$promoName.'.jpg', false);
        $this->get(route('school'))->assertOk()->assertSee('images/promos/'.$promoName.'.png', false)->assertDontSee('images/promos/'.$promoName.'.jpg', false);
    }

    public function test_updates_keep_old_files_until_commit_and_save_metadata_with_images(): void
    {
        foreach ($this->updates() as [$route, $record, $directory, $fields]) {
            $paths = [];
            foreach ($fields as $field) {
                $paths[] = $directory.'/'.$record->{$field}.'.'.$this->extension($directory);
                $paths[] = $directory.'/'.$record->{$field}.'.webp';
            }
            $record::updating(function () use ($paths) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                Storage::disk('public')->assertExists($paths);
            });
            $payload = $this->payload($record);
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image($field.'.'.$this->extension($directory))->size(5120);
            }
            $this->patch($route, $payload)->assertRedirect()->assertSessionHasNoErrors();
            foreach ($fields as $field) {
                $this->assertPair($directory, $record->fresh()->{$field});
            }
            $this->assertSame('Updated description', $record->fresh()->image_alt);
            Storage::disk('public')->assertMissing($paths);
        }
        $this->get(route('school'))->assertOk()->assertSee('src="images/school/'.$this->goal->fresh()->image.'.jpg" alt="Updated description"', false);
    }

    public function test_sorting_and_empty_upload_fields_preserve_existing_files_and_gallery_can_replace_each_image_separately(): void
    {
        foreach ($this->updates() as [$route, $record, $directory, $fields]) {
            $before = $this->files();
            $this->patch($route, $this->payload($record) + array_fill_keys($fields, null))->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($before, $this->files());
        }
        foreach (['image' => 'image_big', 'image_big' => 'image'] as $field => $other) {
            $oldOther = $this->slide->fresh()->{$other};
            $path = 'images/school/gallery/'.$oldOther.'.jpg';
            $before = $this->files();
            $this->patch(route('admin.school.slider.update', $this->slide), [$field => UploadedFile::fake()->image('one.jpg')])->assertRedirect();
            $this->assertSame($oldOther, $this->slide->fresh()->{$other});
            $this->assertSame($before[$path], $this->files()[$path]);
        }
    }

    public function test_invalid_formats_extensions_sizes_and_paths_are_rejected_for_all_create_and_update_fields(): void
    {
        $slots = [];
        foreach ($this->creations() as [$route, $model, $directory, $fields]) {
            $slots[] = ['POST', $route, $fields, $directory];
        }
        foreach ($this->updates() as [$route, $record, $directory, $fields]) {
            $slots[] = ['PATCH', $route, $fields, $directory];
        }
        $before = $this->files();
        $rows = $this->rows();
        $contents = UploadedFile::fake()->createWithContent('invalid.txt', '<?php echo "not a JPG";');
        foreach ($slots as [$method, $route, $fields, $directory]) {
            $extension = $this->extension($directory);
            $validContents = UploadedFile::fake()->image('valid.'.$extension);
            foreach ($fields as $field) {
                foreach (['format', 'webp', 'extension', 'size', 'path', 'array', 'disguised'] as $kind) {
                    $bad = match ($kind) {
                        'format' => UploadedFile::fake()->image('image.'.($extension === 'png' ? 'jpg' : 'png')),
                        'webp' => UploadedFile::fake()->image('image.webp'),
                        'extension' => new UploadedFile($validContents->getPathname(), 'image.'.($extension === 'png' ? 'jpg' : 'jpeg'), null, null, true),
                        'size' => UploadedFile::fake()->image('image.'.$extension)->size(5121),
                        'path' => 'images/school/existing.jpg',
                        'array' => ['unexpected'],
                        'disguised' => new UploadedFile($contents->getPathname(), 'image.'.$extension, null, null, true),
                    };
                    $payload = ['title' => 'Must not save'];
                    foreach ($fields as $validField) {
                        $payload[$validField] = UploadedFile::fake()->image('valid.'.$this->extension($directory));
                    }
                    $payload[$field] = $bad;
                    $this->json($method, $route, $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
                    $this->assertSame($before, $this->files());
                    $this->assertSame($rows, $this->rows());
                }
            }
        }
    }

    public function test_required_create_images_are_validated_before_any_file_is_written(): void
    {
        $before = $this->files();
        foreach ($this->creations() as [$route, $model, $directory, $fields]) {
            foreach ($fields as $missing) {
                $payload = ['title' => 'New'];
                foreach ($fields as $field) {
                    if ($field !== $missing) {
                        $payload[$field] = UploadedFile::fake()->image('valid.'.$this->extension($directory));
                    }
                }
                $this->postJson($route, $payload)->assertUnprocessable()->assertJsonValidationErrors($missing);
                $this->assertSame($before, $this->files());
            }
        }
    }

    public function test_failure_of_second_gallery_upload_discards_first_pair_for_create_and_update(): void
    {
        $before = $this->files();
        $rows = $this->rows();
        $storage = $this->partialMock(SchoolGalleryImageStorage::class);
        $storage->shouldReceive('store')->withAnyArgs()->passthru()->byDefault();
        $storage->shouldReceive('store')->twice()->withArgs(fn (UploadedFile $file) => $file->getClientOriginalName() === 'fail.jpg')->andThrow(new RuntimeException('Upload failed'));
        $this->withoutExceptionHandling();
        foreach ([['POST', route('admin.school.slider.store')], ['PATCH', route('admin.school.slider.update', $this->slide)]] as [$method, $route]) {
            try {
                $this->call($method, $route, ['image' => UploadedFile::fake()->image('ok.jpg'), 'image_big' => UploadedFile::fake()->image('fail.jpg')]);
                $this->fail('The second upload must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Upload failed', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_webp_failure_discards_partial_upload_in_each_directory(): void
    {
        $this->withoutExceptionHandling();
        $slots = [[$this->updates()[0][0], PromoImageStorage::class], [$this->updates()[1][0], SchoolGalleryImageStorage::class], [$this->updates()[2][0], SchoolImageStorage::class]];
        foreach ($slots as [$route, $service]) {
            $before = $this->files();
            $rows = $this->rows();
            $storage = $this->partialMock($service)->shouldAllowMockingProtectedMethods();
            $storage->shouldReceive('createWebp')->once()->andThrow(new RuntimeException('WEBP failed'));
            try {
                $this->patch($route, ['title' => 'Must not save', 'image' => UploadedFile::fake()->image($service === PromoImageStorage::class ? 'new.png' : 'new.jpg')]);
                $this->fail('Conversion must fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('WEBP failed', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_database_insert_and_update_failures_clean_uploads_and_keep_previous_rows(): void
    {
        $this->withoutExceptionHandling();
        $actions = [];
        foreach ($this->creations() as [$route, $model, $directory, $fields]) {
            $actions[] = ['POST', $route, new $model(), $fields, 'INSERT', $directory];
        }
        foreach ($this->updates() as [$route, $record, $directory, $fields]) {
            $actions[] = ['PATCH', $route, $record, $fields, 'UPDATE', $directory];
        }
        foreach ($actions as [$method, $route, $record, $fields, $operation, $directory]) {
            $before = $this->files();
            $rows = $this->rows();
            $table = $record->getTable();
            DB::unprepared("CREATE TRIGGER reject_school_write BEFORE {$operation} ON {$table} BEGIN SELECT RAISE(FAIL, 'test SQL failure'); END");
            $payload = ['title' => 'Must roll back'];
            foreach ($fields as $field) {
                $payload[$field] = UploadedFile::fake()->image($field.'.'.$this->extension($directory));
            }
            try {
                $this->call($method, $route, $payload);
                $this->fail('The SQL write must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test SQL failure', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
            DB::unprepared('DROP TRIGGER reject_school_write');
        }
    }

    public function test_group_item_failure_rolls_back_parent_items_and_new_image_for_create_and_update(): void
    {
        $before = $this->files();
        $rows = $this->rows();
        $kept = $this->group->items()->sole();
        DB::unprepared("CREATE TRIGGER reject_group_item BEFORE INSERT ON student_group_items BEGIN SELECT RAISE(FAIL, 'test item failure'); END");
        $this->withoutExceptionHandling();
        foreach ([['POST', route('admin.school.student-group.store')], ['PATCH', route('admin.school.student-group.update', $this->group)]] as [$method, $route]) {
            try {
                $this->call($method, $route, ['title' => 'Must roll back', 'image' => UploadedFile::fake()->image('new.jpg'),
                    'items' => [2 => ['id' => $method === 'PATCH' ? $kept->id : '', 'text' => 'Must roll back', 'sort_order' => 3], 8 => ['text' => 'Fail', 'sort_order' => 5]]]);
                $this->fail('Saving the new group item must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test item failure', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_deleted_group_items_can_be_rolled_back_with_image_replacement(): void
    {
        $this->group->items()->create(['text' => 'Removed item', 'sort_order' => 2]);
        $before = $this->files();
        $rows = $this->rows();
        DB::unprepared("CREATE TRIGGER reject_group_item_delete BEFORE DELETE ON student_group_items BEGIN SELECT RAISE(FAIL, 'test item delete failure'); END");
        $this->withoutExceptionHandling();
        try {
            $this->patch(route('admin.school.student-group.update', $this->group), $this->payload($this->group) + ['image' => UploadedFile::fake()->image('new.jpg')]);
            $this->fail('Deleting the omitted group item must fail.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test item delete failure', $exception->getMessage());
        }
        $this->assertSame($rows, $this->rows());
        $this->assertSame($before, $this->files());
    }

    public function test_deletion_waits_for_sql_commit_and_removes_image_pairs_and_group_items(): void
    {
        foreach ($this->deletions() as [$route, $record, $directory, $fields]) {
            $paths = [];
            foreach ($fields as $field) {
                $paths[] = $directory.'/'.$record->{$field}.'.'.$this->extension($directory);
                $paths[] = $directory.'/'.$record->{$field}.'.webp';
            }
            $record::deleted(function () use ($paths) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                Storage::disk('public')->assertExists($paths);
            });
            $this->delete($route)->assertRedirect();
            $this->assertNull($record->fresh());
            Storage::disk('public')->assertMissing($paths);
        }
        $this->assertSame(0, DB::table('student_group_items')->count());
    }

    public function test_failed_deletion_preserves_rows_and_files_for_all_three_actions(): void
    {
        $this->withoutExceptionHandling();
        foreach ($this->deletions() as [$route, $record]) {
            $before = $this->files();
            $rows = $this->rows();
            $table = $record->getTable();
            DB::unprepared("CREATE TRIGGER reject_school_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(FAIL, 'test delete failure'); END");
            try {
                $this->delete($route);
                $this->fail('Deletion must fail.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('test delete failure', $exception->getMessage());
            }
            $this->assertSame($rows, $this->rows());
            $this->assertSame($before, $this->files());
            DB::unprepared('DROP TRIGGER reject_school_delete');
        }
    }

    public function test_images_shared_by_school_goal_and_groups_survive_until_last_reference_changes(): void
    {
        $shared = $this->goal->image;
        $this->group->update(['image' => $shared]);
        $paths = ['images/school/'.$shared.'.jpg', 'images/school/'.$shared.'.webp'];
        $this->delete(route('admin.school.student-group.destroy', $this->group))->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->patch(route('admin.school.goal.update'), ['title' => 'Updated', 'image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect();
        Storage::disk('public')->assertMissing($paths);
    }

    public function test_gallery_image_shared_by_both_fields_and_other_slide_survives_partial_replacement_and_deletion(): void
    {
        $shared = $this->slide->image;
        $this->slide->update(['image_big' => $shared]);
        $other = SchoolSlider::create(['image' => $shared, 'image_big' => $shared]);
        $paths = ['images/school/gallery/'.$shared.'.jpg', 'images/school/gallery/'.$shared.'.webp'];
        $this->patch(route('admin.school.slider.update', $this->slide), ['image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->delete(route('admin.school.slider.destroy', $this->slide))->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->delete(route('admin.school.slider.destroy', $other))->assertRedirect();
        Storage::disk('public')->assertMissing($paths);
    }

    public function test_replacing_legacy_uploads_cleans_png_and_jpeg_variants_in_every_directory(): void
    {
        foreach ($this->updates() as [$route, $record, $directory]) {
            $old = $record->image;
            Storage::disk('public')->delete($directory.'/'.$old.'.'.$this->extension($directory));
            foreach (['png', 'jpeg'] as $extension) {
                Storage::disk('public')->put($directory.'/'.$old.'.'.$extension, 'legacy original');
            }
            $this->patch($route, $this->payload($record) + ['image' => UploadedFile::fake()->image('new.'.$this->extension($directory))])->assertRedirect();
            foreach (['jpg', 'jpeg', 'png', 'webp'] as $extension) {
                Storage::disk('public')->assertMissing($directory.'/'.$old.'.'.$extension);
            }
            $this->assertPair($directory, $record->fresh()->image);
        }
    }

    public function test_static_design_assets_and_untrusted_database_names_are_preserved(): void
    {
        foreach (['school-intro-desktop', '../keep', 'images/keep.jpg'] as $name) {
            $this->goal->update(['image' => $name]);
            Storage::disk('public')->put('images/school/school-intro-desktop.jpg', 'static JPG');
            Storage::disk('public')->put('images/school/school-intro-desktop.webp', 'static WEBP');
            Storage::disk('public')->put('images/keep.jpg', 'outside uploads');
            $before = $this->files();
            $this->patch(route('admin.school.goal.update'), ['title' => 'Updated', 'image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect();
            foreach ($before as $path => $hash) {
                $this->assertSame($hash, $this->files()[$path]);
            }
        }
    }

    public function test_missing_goal_can_be_created_with_an_image(): void
    {
        SchoolGoal::query()->delete();
        $this->patch(route('admin.school.goal.update'), ['title' => 'New goal', 'image' => UploadedFile::fake()->image('new.jpg')])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertPair('images/school', SchoolGoal::sole()->image);
    }

    public function test_promo_png_keeps_original_bytes_and_transparency_in_webp(): void
    {
        $file = UploadedFile::fake()->image('transparent.png');
        $image = imagecreatetruecolor(2, 2);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 20, 30, 127));
        imagepng($image, $file->getPathname());
        imagedestroy($image);
        $hash = hash_file('sha256', $file->getPathname());
        $this->post(route('admin.school.promo.store'), ['title' => 'Transparent promo', 'image' => $file])->assertRedirect()->assertSessionHasNoErrors();
        $name = Promo::latest('id')->firstOrFail()->image;
        $this->assertPair('images/promos', $name);
        $this->assertSame($hash, hash_file('sha256', Storage::disk('public')->path('images/promos/'.$name.'.png')));
        $webp = imagecreatefromwebp(Storage::disk('public')->path('images/promos/'.$name.'.webp'));
        try {
            $pixel = imagecolorsforindex($webp, imagecolorat($webp, 0, 0));
            $this->assertGreaterThanOrEqual(120, $pixel['alpha']);
        } finally {
            imagedestroy($webp);
        }
    }

    public function test_shared_promo_png_survives_until_last_promo_is_deleted(): void
    {
        $other = Promo::create(['title' => 'Shared promo', 'image' => $this->promo->image]);
        $paths = ['images/promos/'.$other->image.'.png', 'images/promos/'.$other->image.'.webp'];
        $this->delete(route('admin.school.promo.destroy', $this->promo))->assertRedirect();
        Storage::disk('public')->assertExists($paths);
        $this->delete(route('admin.school.promo.destroy', $other))->assertRedirect();
        Storage::disk('public')->assertMissing($paths);
    }

    private function creations(): array
    {
        return [
            [route('admin.school.promo.store'), Promo::class, 'images/promos', ['image']],
            [route('admin.school.slider.store'), SchoolSlider::class, 'images/school/gallery', ['image', 'image_big']],
            [route('admin.school.student-group.store'), StudentGroup::class, 'images/school', ['image']],
        ];
    }

    private function updates(): array
    {
        return [
            [route('admin.school.promo.update', $this->promo), $this->promo, 'images/promos', ['image']],
            [route('admin.school.slider.update', $this->slide), $this->slide, 'images/school/gallery', ['image', 'image_big']],
            [route('admin.school.goal.update'), $this->goal, 'images/school', ['image']],
            [route('admin.school.student-group.update', $this->group), $this->group, 'images/school', ['image']],
        ];
    }

    private function deletions(): array
    {
        return [
            [route('admin.school.promo.destroy', $this->promo), $this->promo, 'images/promos', ['image']],
            [route('admin.school.slider.destroy', $this->slide), $this->slide, 'images/school/gallery', ['image', 'image_big']],
            [route('admin.school.student-group.destroy', $this->group), $this->group, 'images/school', ['image']],
        ];
    }

    private function payload($record): array
    {
        $payload = ['title' => 'Updated', 'image_alt' => 'Updated description', 'sort_order' => 8];
        if ($record instanceof StudentGroup) {
            $payload['items'] = [['id' => $record->items()->firstOrFail()->id, 'text' => 'Updated item', 'sort_order' => 3]];
        }
        return $payload;
    }

    private function legacy(string $directory, string $prefix, string $letter): string
    {
        $name = $prefix.str_repeat($letter, 8).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 4).'-'.str_repeat($letter, 12);
        Storage::disk('public')->put($directory.'/'.$name.'.'.$this->extension($directory), 'old image');
        Storage::disk('public')->put($directory.'/'.$name.'.webp', 'old WEBP');
        return $name;
    }

    private function assertPair(string $directory, string $name): void
    {
        $this->assertMatchesRegularExpression('~^[a-f0-9-]{36}$~', $name);
        $this->assertSame($directory === 'images/promos' ? 'image/png' : 'image/jpeg', mime_content_type(Storage::disk('public')->path($directory.'/'.$name.'.'.$this->extension($directory))));
        $this->assertSame('image/webp', mime_content_type(Storage::disk('public')->path($directory.'/'.$name.'.webp')));
    }

    private function extension(string $directory): string
    {
        return $directory === 'images/promos' ? 'png' : 'jpg';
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
        foreach (['promos', 'school_sliders', 'school_goals', 'student_groups', 'student_group_items'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        return $rows;
    }
}
