<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\Teacher;
use App\Models\User;
use App\Services\TeacherImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class TeacherImageUploadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach ([
            '2025_01_01_000000_restore_site_tables.php',
            '2025_10_07_132855_create_teachers_table.php',
            '2025_10_07_133955_add_is_camp_teacher_to_teachers_table.php',
            '2025_10_07_142305_create_teacher_achievements_table.php',
        ] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
    }

    public function test_create_stores_both_jpg_and_webp_images_in_the_public_teachers_directory(): void
    {
        $this->post(route('admin.teachers.store'), array_merge($this->data(), $this->uploads(), [
            'achievement' => [['title' => 'Achievement', 'order' => 1]],
        ]))->assertRedirect(route('admin.teachers'))->assertSessionHasNoErrors();

        $teacher = Teacher::firstOrFail();
        foreach ([$teacher->image, $teacher->camp_image] as $path) {
            $this->assertMatchesRegularExpression('~^images/teachers/[^/]+\.jpg$~', $path);
            $this->assertSame(IMAGETYPE_JPEG, getimagesize(Storage::disk('public')->path($path))[2]);
            $this->assertSame(IMAGETYPE_WEBP, getimagesize(Storage::disk('public')->path($this->webp($path)))[2]);
        }
        $this->assertCount(4, Storage::disk('public')->allFiles());
        $this->assertSame(1, $teacher->achievements()->count());
    }

    public function test_create_requires_only_the_main_image_and_camp_photo_is_optional(): void
    {
        $this->post(route('admin.teachers.store'), $this->data(), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->assertSame(0, Teacher::count());

        $this->post(route('admin.teachers.store'), array_merge($this->data(), [
            'image' => UploadedFile::fake()->image('portrait.jpg'),
        ]))->assertRedirect(route('admin.teachers'));

        $this->assertNull(Teacher::firstOrFail()->camp_image);
        $this->assertCount(2, Storage::disk('public')->allFiles());
    }

    public function test_both_fields_reject_bad_formats_sizes_and_string_paths_before_writing(): void
    {
        $teacher = $this->teacherWithImages();
        $before = $this->files();
        $image = $teacher->image;
        $campImage = $teacher->camp_image;

        foreach (['store', 'update'] as $action) {
            foreach (['image', 'camp_image'] as $field) {
                foreach (['png', 'php', 'oversized', 'path', 'array'] as $kind) {
                    $bad = match ($kind) {
                        'png' => UploadedFile::fake()->image('photo.png'),
                        'php' => UploadedFile::fake()->create('photo.php', 1, 'image/jpeg'),
                        'oversized' => UploadedFile::fake()->image('photo.jpg')->size(5121),
                        'path' => 'images/news/another-person.jpg',
                        'array' => ['unexpected'],
                    };
                    $payload = array_merge($this->data(), $this->uploads(), [$field => $bad]);
                    $response = $action === 'store'
                        ? $this->post(route('admin.teachers.store'), $payload, ['Accept' => 'application/json'])
                        : $this->patch(route('admin.teachers.update', $teacher), $payload, ['Accept' => 'application/json']);
                    $response->assertUnprocessable()->assertJsonValidationErrors($field);

                    $this->assertSame(1, Teacher::count());
                    $this->assertSame($image, $teacher->fresh()->image);
                    $this->assertSame($campImage, $teacher->fresh()->camp_image);
                    $this->assertSame($before, $this->files());
                }
            }
        }
    }

    public function test_replacing_images_removes_old_pairs_only_after_database_commit(): void
    {
        $teacher = $this->teacherWithImages('images/news/old-main.jpg', 'images/teachers/old-camp.jpg');
        $old = array_keys($this->files());

        $this->postCommitProbe($teacher->id, $old);
        $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), $this->uploads()))
            ->assertRedirect(route('admin.teachers'));

        foreach ($old as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        $teacher->refresh();
        $this->assertStringStartsWith('images/teachers/', $teacher->image);
        $this->assertStringStartsWith('images/teachers/', $teacher->camp_image);
        $this->assertCount(4, $this->files());
    }

    public function test_metadata_update_preserves_images_and_does_not_reencode_them(): void
    {
        $teacher = $this->teacherWithImages();
        $before = $this->files();
        $this->partialMock(TeacherImageStorage::class)->shouldNotReceive('store');

        $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), ['name' => 'Updated teacher']))
            ->assertRedirect(route('admin.teachers'));

        $this->assertSame('Updated teacher', $teacher->fresh()->name);
        $this->assertSame($before, $this->files());
    }

    public function test_second_upload_failure_removes_the_first_new_pair_and_keeps_old_images(): void
    {
        $teacher = $this->teacherWithImages();
        $before = $this->files();
        $service = $this->partialMock(TeacherImageStorage::class);
        $service->shouldReceive('store')->once()
            ->with(Mockery::on(fn (UploadedFile $file) => $file->getClientOriginalName() === 'portrait.jpg'))->passthru();
        $service->shouldReceive('store')->once()
            ->with(Mockery::on(fn (UploadedFile $file) => $file->getClientOriginalName() === 'camp.jpg'))
            ->andThrow(new RuntimeException('Simulated upload failure'));

        $this->withoutExceptionHandling();
        try {
            $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), $this->uploads()));
            $this->fail('The failed upload must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated upload failure', $exception->getMessage());
        }

        $this->assertSame($before, $this->files());
        $this->assertSame('Teacher', $teacher->fresh()->name);
        $this->assertSame('images/teachers/old-main.jpg', $teacher->fresh()->image);
    }

    public function test_failed_webp_conversion_removes_partial_files_and_keeps_old_images(): void
    {
        $teacher = $this->teacherWithImages();
        $before = $this->files();
        $this->partialMock(TeacherImageStorage::class)->shouldAllowMockingProtectedMethods()
            ->shouldReceive('createWebp')->once()->andReturnUsing(function (string $source, string $destination) {
                file_put_contents($destination, 'partial WEBP');
                throw new RuntimeException('Simulated WEBP failure');
            });

        $this->withoutExceptionHandling();
        try {
            $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), [
                'image' => UploadedFile::fake()->image('portrait.jpg'),
            ]));
            $this->fail('The failed conversion must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated WEBP failure', $exception->getMessage());
        }

        $this->assertSame($before, $this->files());
        $this->assertSame('images/teachers/old-main.jpg', $teacher->fresh()->image);
    }

    public function test_database_failure_rolls_back_metadata_achievements_and_new_images(): void
    {
        $teacher = $this->teacherWithImages();
        $achievement = $teacher->achievements()->create(['title' => 'Keep', 'order' => 1]);
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_test_achievement BEFORE INSERT ON teacher_achievements BEGIN SELECT RAISE(FAIL, 'test failure'); END");

        $this->withoutExceptionHandling();
        try {
            $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), $this->uploads(), [
                'name' => 'Must roll back', 'achievement' => [['title' => 'New', 'order' => 1]],
            ]));
            $this->fail('The database failure must abort the update.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }

        $this->assertSame('Teacher', $teacher->fresh()->name);
        $this->assertSame('images/teachers/old-main.jpg', $teacher->fresh()->image);
        $this->assertSame('Keep', $achievement->fresh()->title);
        $this->assertSame($before, $this->files());
    }

    public function test_failed_creation_leaves_no_teacher_or_new_files(): void
    {
        DB::unprepared("CREATE TRIGGER reject_test_teacher BEFORE INSERT ON teachers BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->post(route('admin.teachers.store'), array_merge($this->data(), $this->uploads()));
            $this->fail('The database failure must abort creation.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }

        $this->assertSame(0, Teacher::count());
        $this->assertSame([], $this->files());
    }

    public function test_default_and_shared_images_are_preserved(): void
    {
        $teacher = $this->teacherWithImages('images/news/shared.jpg', 'images/news/default-news.jpg');
        News::create(['title' => 'Shared', 'image' => $teacher->image, 'link' => 'https://example.test']);
        $before = $this->files();

        $this->patch(route('admin.teachers.update', $teacher), array_merge($this->data(), $this->uploads()))
            ->assertRedirect(route('admin.teachers'));

        foreach ($before as $path => $hash) {
            $this->assertSame($hash, hash('sha256', Storage::disk('public')->get($path)));
        }
    }

    public function test_deletion_preserves_images_on_database_failure_then_cleans_up_after_success(): void
    {
        $teacher = $this->teacherWithImages();
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_teacher_delete BEFORE DELETE ON teachers BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->delete(route('admin.teachers.destroy', $teacher));
            $this->fail('The database failure must abort deletion.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }
        $this->assertNotNull($teacher->fresh());
        $this->assertSame($before, $this->files());

        DB::unprepared('DROP TRIGGER reject_teacher_delete');
        $this->delete(route('admin.teachers.destroy', $teacher))->assertRedirect(route('admin.teachers'));
        $this->assertNull($teacher->fresh());
        $this->assertSame([], $this->files());
    }

    private function data(): array
    {
        return ['name' => 'Teacher', 'rank' => 'Master', 'order' => 1];
    }

    private function uploads(): array
    {
        return ['image' => UploadedFile::fake()->image('portrait.jpg'), 'camp_image' => UploadedFile::fake()->image('camp.jpg')];
    }

    private function teacherWithImages(string $image = 'images/teachers/old-main.jpg', string $campImage = 'images/teachers/old-camp.jpg'): Teacher
    {
        foreach ([$image, $campImage] as $path) {
            Storage::disk('public')->put($path, UploadedFile::fake()->image('old.jpg')->getContent());
            Storage::disk('public')->put($this->webp($path), 'old WEBP');
        }

        return Teacher::create(array_merge($this->data(), ['image' => $image, 'camp_image' => $campImage]));
    }

    private function files(): array
    {
        $files = [];
        foreach (Storage::disk('public')->allFiles() as $path) {
            $files[$path] = hash('sha256', Storage::disk('public')->get($path));
        }
        ksort($files);

        return $files;
    }

    private function webp(string $path): string
    {
        return substr($path, 0, -4).'.webp';
    }

    private function postCommitProbe(int $teacherId, array $oldPaths): void
    {
        Teacher::updated(function (Teacher $teacher) use ($teacherId, $oldPaths) {
            if ($teacher->id === $teacherId) {
                foreach ($oldPaths as $path) {
                    Storage::disk('public')->assertExists($path);
                }
            }
        });
    }
}
