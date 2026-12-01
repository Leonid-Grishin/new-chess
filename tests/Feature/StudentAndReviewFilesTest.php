<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\Review;
use App\Models\Student;
use App\Models\User;
use App\Services\ReviewFileStorage;
use App\Services\StudentImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class StudentAndReviewFilesTest extends TestCase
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

    public function test_student_photo_is_optional_and_new_jpg_and_webp_use_the_public_students_directory(): void
    {
        $this->primeRatingCache();
        $this->post(route('admin.students.store'), [
            'name' => 'Student', 'photo' => UploadedFile::fake()->image('photo.jpg')->size(5120),
            'telephone' => '+79000000000', 'rating_classic' => 1450,
        ])->assertRedirect(route('admin.students'))->assertSessionHasNoErrors();

        $student = Student::firstOrFail();
        $this->assertStringStartsWith('images/students/', $student->photo);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize(Storage::disk('public')->path($student->photo))[2]);
        $this->assertSame(IMAGETYPE_WEBP, getimagesize(Storage::disk('public')->path($this->webp($student->photo)))[2]);
        $this->assertEquals(1450, $student->rating_classic);
        $this->assertSame('+79000000000', $student->telephone);
        $this->assertFalse(Cache::has('ratingClassic'));
        $this->assertFalse(Cache::has('ratingRapid'));

        $this->post(route('admin.students.store'), ['name' => 'Without photo'])->assertRedirect(route('admin.students'));
        $this->assertSame('images/students/default-photo.jpg', Student::latest('id')->firstOrFail()->photo);
        $this->assertCount(2, $this->files());
    }

    public function test_invalid_student_photos_do_not_change_files_records_or_rating_cache(): void
    {
        $student = $this->student();
        $before = $this->files();
        $row = $student->getAttributes();
        $this->primeRatingCache();

        foreach (['store', 'update'] as $action) {
            foreach (['png', 'php', 'oversized', 'path', 'array'] as $kind) {
                $photo = $this->invalidImage($kind);
                $response = $action === 'store'
                    ? $this->post(route('admin.students.store'), ['name' => 'New', 'photo' => $photo], ['Accept' => 'application/json'])
                    : $this->patch(route('admin.students.update', $student), ['name' => 'Updated', 'photo' => $photo], ['Accept' => 'application/json']);
                $response->assertUnprocessable()->assertJsonValidationErrors('photo');
                $this->assertSame($row, $student->fresh()->getAttributes());
                $this->assertSame(1, Student::count());
                $this->assertSame($before, $this->files());
                $this->assertRatingCachePreserved();
            }
        }
    }

    public function test_student_metadata_update_preserves_photo_and_other_fields_and_refreshes_ratings(): void
    {
        $student = $this->student();
        $before = $this->files();
        $this->partialMock(StudentImageStorage::class)->shouldNotReceive('store');
        $this->primeRatingCache();

        $this->patch(route('admin.students.update', $student), [
            'name' => 'Updated', 'photo' => null, 'rating_classic' => 1600,
            'telephone' => '+79000000000', 'parent' => 'Parent',
        ])->assertRedirect(route('admin.students'));

        $student->refresh();
        $this->assertEquals(1600, $student->rating_classic);
        $this->assertSame('Parent', $student->parent);
        $this->assertSame('+79000000000', $student->telephone);
        $this->assertSame('images/students/old.jpg', $student->photo);
        $this->assertSame($before, $this->files());
        $this->assertFalse(Cache::has('ratingClassic'));
        $this->assertFalse(Cache::has('ratingRapid'));
    }

    public function test_student_replacement_keeps_old_photo_until_save_and_removes_it_after_commit(): void
    {
        $student = $this->student();
        $old = $student->photo;
        Student::updated(function (Student $record) use ($student, $old) {
            if ($record->id === $student->id) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                Storage::disk('public')->assertExists([$old, $this->webp($old)]);
            }
        });

        $this->patch(route('admin.students.update', $student), [
            'name' => 'Updated', 'photo' => UploadedFile::fake()->image('new.jpg'),
        ])->assertRedirect(route('admin.students'));

        Storage::disk('public')->assertMissing([$old, $this->webp($old)]);
        Storage::disk('public')->assertExists([$student->fresh()->photo, $this->webp($student->fresh()->photo)]);
        $this->assertEquals(1450, $student->fresh()->rating_classic);
        $this->assertCount(2, $this->files());
    }

    public function test_student_webp_failure_keeps_old_files_data_and_cache(): void
    {
        $student = $this->student();
        $row = $student->getAttributes();
        $before = $this->files();
        $this->primeRatingCache();
        $this->partialMock(StudentImageStorage::class)->shouldAllowMockingProtectedMethods()
            ->shouldReceive('createWebp')->once()->andReturnUsing(function (string $source, string $destination) {
                file_put_contents($destination, 'partial WEBP');
                throw new RuntimeException('Simulated WEBP failure');
            });
        $this->withoutExceptionHandling();

        try {
            $this->patch(route('admin.students.update', $student), ['name' => 'Updated', 'photo' => UploadedFile::fake()->image('new.jpg')]);
            $this->fail('The failed conversion must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated WEBP failure', $exception->getMessage());
        }
        $this->assertSame($row, $student->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
        $this->assertRatingCachePreserved();
    }

    public function test_student_database_failures_clean_new_images_and_preserve_old_data_and_cache(): void
    {
        $student = $this->student();
        $row = $student->getAttributes();
        $before = $this->files();
        $this->primeRatingCache();
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared("CREATE TRIGGER reject_student_write BEFORE {$operation} ON students BEGIN SELECT RAISE(FAIL, 'test failure'); END");
            $this->expectDatabaseFailure(function () use ($operation, $student) {
                $payload = ['name' => 'Updated', 'photo' => UploadedFile::fake()->image('new.jpg')];
                $operation === 'INSERT'
                    ? $this->post(route('admin.students.store'), $payload)
                    : $this->patch(route('admin.students.update', $student), $payload);
            });
            DB::unprepared('DROP TRIGGER reject_student_write');
            $this->assertSame($row, $student->fresh()->getAttributes());
            $this->assertSame(1, Student::count());
            $this->assertSame($before, $this->files());
            $this->assertRatingCachePreserved();
        }
    }

    public function test_student_trash_restore_and_permanent_delete_preserve_photos_until_success(): void
    {
        $student = $this->student();
        $before = $this->files();
        $this->delete(route('admin.students.destroy', $student))->assertRedirect(route('admin.students'));
        $this->assertSame($before, $this->files());
        $this->patch(route('admin.students.restore', $student))->assertRedirect(route('admin.students'));
        $this->assertSame($before, $this->files());
        $this->delete(route('admin.students.destroy', $student))->assertRedirect(route('admin.students'));

        DB::unprepared("CREATE TRIGGER reject_student_delete BEFORE DELETE ON students BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->expectDatabaseFailure(fn () => $this->delete(route('admin.students.destroyForever', $student)));
        $this->assertSame($before, $this->files());
        $this->assertNotNull(Student::onlyTrashed()->find($student->id));

        DB::unprepared('DROP TRIGGER reject_student_delete');
        $this->delete(route('admin.students.destroyForever', $student))->assertRedirect(route('admin.students'));
        $this->assertSame([], $this->files());
        $this->assertDatabaseMissing('students', ['id' => $student->id]);
    }

    public function test_archived_student_references_and_default_photo_are_protected(): void
    {
        $student = $this->student('images/news/shared.jpg');
        $news = News::create(['title' => 'News', 'link' => 'https://example.test', 'image' => $student->photo]);
        $before = $this->files();
        $this->delete(route('admin.students.destroy', $student))->assertRedirect(route('admin.students'));
        $this->delete(route('admin.news.destroy', $news))->assertRedirect(route('admin.news'));
        $this->assertSame($before, $this->files());
        $this->delete(route('admin.students.destroyForever', $student))->assertRedirect(route('admin.students'));
        $this->assertSame([], $this->files());

        $default = $this->student('images/students/default-photo.jpg');
        $before = $this->files();
        $this->delete(route('admin.students.destroy', $default))->assertRedirect(route('admin.students'));
        $this->delete(route('admin.students.destroyForever', $default))->assertRedirect(route('admin.students'));
        $this->assertSame($before, $this->files());
    }

    public function test_review_accepts_jpg_up_to_5_mb_and_mp4_up_to_200_mb_in_public_video_directory(): void
    {
        $this->post(route('admin.reviews.store'), array_merge($this->reviewData(), [
            'poster' => UploadedFile::fake()->image('poster.jpg')->size(5120),
            'video' => $this->mp4()->size(200 * 1024),
        ]))->assertRedirect(route('admin.reviews'))->assertSessionHasNoErrors();

        $review = Review::firstOrFail();
        $this->assertMatchesRegularExpression('~^video/review-[^/]+\.jpg$~', $review->poster);
        $this->assertMatchesRegularExpression('~^video/review-[^/]+\.mp4$~', $review->video);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize(Storage::disk('public')->path($review->poster))[2]);
        $this->assertSame('video/mp4', mime_content_type(Storage::disk('public')->path($review->video)));
        $this->assertCount(2, $this->files());
        foreach ([route('admin.reviews.create'), route('admin.reviews.edit', $review)] as $url) {
            $this->get($url)->assertOk()->assertSee('до 200 МБ')->assertSee('до 5 МБ')
                ->assertSee('accept=".jpg"', false)->assertSee('accept=".mp4"', false);
        }
    }

    public function test_review_files_are_required_on_create_and_invalid_uploads_never_replace_existing_files(): void
    {
        $review = $this->review();
        $row = $review->getAttributes();
        $before = $this->files();
        $this->post(route('admin.reviews.store'), $this->reviewData(), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['poster', 'video']);

        foreach (['store', 'update'] as $action) {
            foreach (['poster', 'video'] as $field) {
                foreach (['wrong format', 'oversized', 'path', 'array', 'wrong extension'] as $kind) {
                    $invalid = match ($kind) {
                        'wrong format' => $field === 'poster' ? UploadedFile::fake()->image('photo.png') : UploadedFile::fake()->create('video.mp4', 1, 'image/jpeg'),
                        'oversized' => $field === 'poster' ? UploadedFile::fake()->image('photo.jpg')->size(5121) : $this->mp4()->size(200 * 1024 + 1),
                        'path' => 'video/other-file.'.($field === 'poster' ? 'jpg' : 'mp4'),
                        'array' => ['unexpected'],
                        'wrong extension' => $field === 'poster' ? UploadedFile::fake()->create('photo.php', 1, 'image/jpeg') : UploadedFile::fake()->create('video.webm', 1, 'video/mp4'),
                    };
                    $payload = array_merge($this->reviewData(), $this->reviewUploads(), [$field => $invalid]);
                    $response = $action === 'store'
                        ? $this->post(route('admin.reviews.store'), $payload, ['Accept' => 'application/json'])
                        : $this->patch(route('admin.reviews.update', $review), $payload, ['Accept' => 'application/json']);
                    $response->assertUnprocessable()->assertJsonValidationErrors($field);
                    $this->assertSame($row, $review->fresh()->getAttributes());
                    $this->assertSame(1, Review::count());
                    $this->assertSame($before, $this->files());
                }
            }
        }
    }

    public function test_review_metadata_and_individual_file_replacements_preserve_untouched_files(): void
    {
        $review = $this->review();
        $before = $this->files();
        $this->patch(route('admin.reviews.update', $review), [
            'name' => 'Updated', 'description' => 'Updated description', 'poster' => null, 'video' => null,
        ])->assertRedirect(route('admin.reviews'));
        $this->assertSame($before, $this->files());
        $this->assertSame('Updated', $review->fresh()->name);

        foreach (['poster', 'video'] as $field) {
            $review->refresh();
            $other = $field === 'poster' ? 'video' : 'poster';
            $oldPath = $review->{$field};
            $otherPath = $review->{$other};
            $otherContents = Storage::disk('public')->get($otherPath);
            $this->patch(route('admin.reviews.update', $review), array_merge($this->reviewData(), [
                $field => $field === 'poster' ? UploadedFile::fake()->image('new.jpg') : $this->mp4(),
            ]))->assertRedirect(route('admin.reviews'));
            Storage::disk('public')->assertMissing($oldPath);
            $this->assertSame($otherPath, $review->fresh()->{$other});
            $this->assertSame($otherContents, Storage::disk('public')->get($otherPath));
            $this->assertCount(2, $this->files());
        }
    }

    public function test_review_second_file_failure_cleans_first_upload_and_preserves_old_files(): void
    {
        $review = $this->review();
        $before = $this->files();
        $row = $review->getAttributes();
        $service = $this->partialMock(ReviewFileStorage::class);
        $service->shouldReceive('store')->once()->with(Mockery::type(UploadedFile::class), 'jpg')->passthru();
        $service->shouldReceive('store')->once()->with(Mockery::type(UploadedFile::class), 'mp4')
            ->andThrow(new RuntimeException('Simulated upload failure'));
        $this->withoutExceptionHandling();

        try {
            $this->patch(route('admin.reviews.update', $review), array_merge($this->reviewData(), $this->reviewUploads()));
            $this->fail('The failed upload must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated upload failure', $exception->getMessage());
        }
        $this->assertSame($row, $review->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
    }

    public function test_review_partial_write_failure_cleans_the_partial_file_and_preserves_old_files(): void
    {
        $review = $this->review();
        $before = $this->files();
        $row = $review->getAttributes();
        $disk = Storage::disk('public');
        $failingDisk = Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('putFileAs')->once()->andReturnUsing(function ($directory, $file, $name) use ($disk) {
            $disk->put($directory.'/'.$name, 'partial upload');

            return false;
        });
        Storage::set('public', $failingDisk);
        $this->withoutExceptionHandling();

        try {
            $this->patch(route('admin.reviews.update', $review), array_merge($this->reviewData(), $this->reviewUploads()));
            $this->fail('The failed write must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Не удалось сохранить файл отзыва.', $exception->getMessage());
        }

        $this->assertSame($row, $review->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
    }

    public function test_review_database_failures_clean_new_files_and_preserve_existing_records(): void
    {
        $review = $this->review();
        $row = $review->getAttributes();
        $before = $this->files();
        foreach (['INSERT', 'UPDATE'] as $operation) {
            DB::unprepared("CREATE TRIGGER reject_review_write BEFORE {$operation} ON reviews BEGIN SELECT RAISE(FAIL, 'test failure'); END");
            $this->expectDatabaseFailure(function () use ($operation, $review) {
                $payload = array_merge($this->reviewData(), $this->reviewUploads());
                $operation === 'INSERT'
                    ? $this->post(route('admin.reviews.store'), $payload)
                    : $this->patch(route('admin.reviews.update', $review), $payload);
            });
            DB::unprepared('DROP TRIGGER reject_review_write');
            $this->assertSame($row, $review->fresh()->getAttributes());
            $this->assertSame(1, Review::count());
            $this->assertSame($before, $this->files());
        }
    }

    public function test_review_deletion_preserves_files_on_database_failure_and_cleans_up_after_success(): void
    {
        $review = $this->review();
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_review_delete BEFORE DELETE ON reviews BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->expectDatabaseFailure(fn () => $this->delete(route('admin.reviews.destroy', $review)));
        $this->assertSame($before, $this->files());
        $this->assertNotNull($review->fresh());
        DB::unprepared('DROP TRIGGER reject_review_delete');
        $this->delete(route('admin.reviews.destroy', $review))->assertRedirect(route('admin.reviews'));
        $this->assertSame([], $this->files());
        $this->assertNull($review->fresh());
    }

    public function test_shared_review_files_and_main_video_files_are_protected(): void
    {
        $first = $this->review();
        $second = Review::create(array_merge($this->reviewData(), ['poster' => $first->poster, 'video' => $first->video]));
        $before = $this->files();
        $this->delete(route('admin.reviews.destroy', $first))->assertRedirect(route('admin.reviews'));
        $this->assertSame($before, $this->files());
        $this->delete(route('admin.reviews.destroy', $second))->assertRedirect(route('admin.reviews'));
        $this->assertSame([], $this->files());

        Storage::disk('public')->put('video/poster.jpg', 'main poster');
        Storage::disk('public')->put('video/video.mp4', 'main video');
        $review = Review::create(array_merge($this->reviewData(), ['poster' => 'video/poster.jpg', 'video' => 'video/video.mp4']));
        $before = $this->files();
        $this->delete(route('admin.reviews.destroy', $review))->assertRedirect(route('admin.reviews'));
        $this->assertSame($before, $this->files());
    }

    private function student(string $path = 'images/students/old.jpg'): Student
    {
        Storage::disk('public')->put($path, UploadedFile::fake()->image('old.jpg')->getContent());
        Storage::disk('public')->put($this->webp($path), 'old WEBP');

        return Student::create(['name' => 'Student', 'photo' => $path, 'rating_classic' => 1450])->refresh();
    }

    private function review(): Review
    {
        Storage::disk('public')->put('video/old-poster.jpg', UploadedFile::fake()->image('poster.jpg')->getContent());
        Storage::disk('public')->put('video/old-video.mp4', $this->mp4()->getContent());

        return Review::create(array_merge($this->reviewData(), ['poster' => 'video/old-poster.jpg', 'video' => 'video/old-video.mp4']))->refresh();
    }

    private function reviewData(): array
    {
        return ['name' => 'Review', 'description' => 'Test review'];
    }

    private function reviewUploads(): array
    {
        return ['poster' => UploadedFile::fake()->image('poster.jpg'), 'video' => $this->mp4()];
    }

    private function mp4(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('video.mp4', pack('N', 24).'ftypisom'.pack('N', 512).'isommp42');
    }

    private function invalidImage(string $kind): mixed
    {
        return match ($kind) {
            'png' => UploadedFile::fake()->image('photo.png'),
            'php' => UploadedFile::fake()->create('photo.php', 1, 'image/jpeg'),
            'oversized' => UploadedFile::fake()->image('photo.jpg')->size(5121),
            'path' => 'images/students/another-image.jpg',
            'array' => ['unexpected'],
        };
    }

    private function expectDatabaseFailure(callable $action): void
    {
        $this->withoutExceptionHandling();
        try {
            $action();
            $this->fail('The database failure must abort the action.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }
    }

    private function primeRatingCache(): void
    {
        Cache::forever('ratingClassic', 'cached classic');
        Cache::forever('ratingRapid', 'cached rapid');
    }

    private function assertRatingCachePreserved(): void
    {
        $this->assertSame('cached classic', Cache::get('ratingClassic'));
        $this->assertSame('cached rapid', Cache::get('ratingRapid'));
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
}
