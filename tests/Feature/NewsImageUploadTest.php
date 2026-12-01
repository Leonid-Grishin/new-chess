<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\Teacher;
use App\Models\User;
use App\Services\NewsImageStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class NewsImageUploadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        foreach (['2025_01_01_000000_restore_site_tables.php', '2025_10_07_132855_create_teachers_table.php'] as $migration) {
            (require database_path('migrations/'.$migration))->up();
        }

        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
    }

    public function test_create_stores_jpg_and_webp_in_the_public_news_directory(): void
    {
        $this->post(route('admin.news.store'), array_merge($this->data(), ['image' => UploadedFile::fake()->image('news.jpg')]))
            ->assertRedirect(route('admin.news'))->assertSessionHasNoErrors();

        $news = News::firstOrFail();
        $this->assertMatchesRegularExpression('~^images/news/[^/]+\.jpg$~', $news->image);
        $this->assertSame(IMAGETYPE_JPEG, getimagesize(Storage::disk('public')->path($news->image))[2]);
        $this->assertSame(IMAGETYPE_WEBP, getimagesize(Storage::disk('public')->path($this->webp($news->image)))[2]);
        $this->assertCount(2, $this->files());

        foreach ([route('admin.news.create'), route('admin.news.edit', $news)] as $url) {
            $this->get($url)->assertOk()->assertSee('accept=".jpg"', false)->assertSee('до 5 МБ');
        }
    }

    public function test_invalid_images_are_rejected_before_records_or_files_are_changed(): void
    {
        $news = $this->newsWithImage();
        $before = $this->files();
        $row = $news->fresh()->getAttributes();

        foreach (['store', 'update'] as $action) {
            foreach (['png', 'php', 'jpeg', 'oversized', 'path', 'array'] as $kind) {
                $image = match ($kind) {
                    'png' => UploadedFile::fake()->image('news.png'),
                    'php' => UploadedFile::fake()->create('news.php', 1, 'image/jpeg'),
                    'jpeg' => UploadedFile::fake()->image('news.jpeg'),
                    'oversized' => UploadedFile::fake()->image('news.jpg')->size(5121),
                    'path' => 'images/news/another-image.jpg',
                    'array' => ['unexpected'],
                };
                $payload = array_merge($this->data(), ['image' => $image]);
                $response = $action === 'store'
                    ? $this->post(route('admin.news.store'), $payload, ['Accept' => 'application/json'])
                    : $this->patch(route('admin.news.update', $news), $payload, ['Accept' => 'application/json']);
                $response->assertUnprocessable()->assertJsonValidationErrors('image');

                $this->assertSame(1, News::count());
                $this->assertSame($row, $news->fresh()->getAttributes());
                $this->assertSame($before, $this->files());
            }
        }
        $this->post(route('admin.news.store'), $this->data(), ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
    }

    public function test_metadata_updates_preserve_the_existing_jpg_and_webp_without_reencoding(): void
    {
        $news = $this->newsWithImage();
        $before = $this->files();
        $this->partialMock(NewsImageStorage::class)->shouldNotReceive('store');

        foreach ([[], ['image' => null]] as $extra) {
            $this->patch(route('admin.news.update', $news), array_merge($this->data(), $extra, ['title' => 'Updated news']))
                ->assertRedirect(route('admin.news'))->assertSessionHasNoErrors();

            $this->assertSame('Updated news', $news->fresh()->title);
            $this->assertSame('images/news/old.jpg', $news->fresh()->image);
            $this->assertSame($before, $this->files());
        }
    }

    public function test_replacement_preserves_old_files_during_the_transaction_and_cleans_them_after_commit(): void
    {
        $news = $this->newsWithImage();
        $oldImage = $news->image;
        News::updated(function (News $record) use ($news, $oldImage) {
            if ($record->id === $news->id) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                Storage::disk('public')->assertExists([$oldImage, $this->webp($oldImage)]);
            }
        });

        $this->patch(route('admin.news.update', $news), array_merge($this->data(), ['image' => UploadedFile::fake()->image('new.jpg')]))
            ->assertRedirect(route('admin.news'));

        $this->assertNotSame($oldImage, $news->fresh()->image);
        Storage::disk('public')->assertMissing([$oldImage, $this->webp($oldImage)]);
        Storage::disk('public')->assertExists([$news->fresh()->image, $this->webp($news->fresh()->image)]);
        $this->assertCount(2, $this->files());
    }

    public function test_webp_failure_removes_partial_uploads_and_preserves_old_data_and_files(): void
    {
        $news = $this->newsWithImage();
        $row = $news->fresh()->getAttributes();
        $before = $this->files();
        $this->partialMock(NewsImageStorage::class)->shouldAllowMockingProtectedMethods()
            ->shouldReceive('createWebp')->once()->andReturnUsing(function (string $source, string $destination) {
                file_put_contents($destination, 'partial WEBP');
                throw new RuntimeException('Simulated WEBP failure');
            });
        $this->withoutExceptionHandling();

        try {
            $this->patch(route('admin.news.update', $news), array_merge($this->data(), ['image' => UploadedFile::fake()->image('new.jpg')]));
            $this->fail('The failed conversion must abort the update.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated WEBP failure', $exception->getMessage());
        }

        $this->assertSame($row, $news->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
    }

    public function test_database_update_failure_keeps_old_data_and_cleans_up_new_images(): void
    {
        $news = $this->newsWithImage();
        $row = $news->fresh()->getAttributes();
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_news_update BEFORE UPDATE ON news BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->patch(route('admin.news.update', $news), array_merge($this->data(), ['image' => UploadedFile::fake()->image('new.jpg')]));
            $this->fail('The database failure must abort the update.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }

        $this->assertSame($row, $news->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
    }

    public function test_failed_creation_leaves_no_news_record_or_files(): void
    {
        DB::unprepared("CREATE TRIGGER reject_news_insert BEFORE INSERT ON news BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->post(route('admin.news.store'), array_merge($this->data(), ['image' => UploadedFile::fake()->image('new.jpg')]));
            $this->fail('The database failure must abort creation.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }

        $this->assertSame(0, News::count());
        $this->assertSame([], $this->files());
    }

    public function test_deletion_preserves_files_on_failure_and_removes_them_after_success(): void
    {
        $news = $this->newsWithImage();
        $before = $this->files();
        DB::unprepared("CREATE TRIGGER reject_news_delete BEFORE DELETE ON news BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();

        try {
            $this->delete(route('admin.news.destroy', $news));
            $this->fail('The database failure must abort deletion.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        }
        $this->assertNotNull($news->fresh());
        $this->assertSame($before, $this->files());

        DB::unprepared('DROP TRIGGER reject_news_delete');
        $this->delete(route('admin.news.destroy', $news))->assertRedirect(route('admin.news'));
        $this->assertNull($news->fresh());
        $this->assertSame([], $this->files());
    }

    public function test_shared_images_and_default_image_are_not_deleted(): void
    {
        foreach (['news', 'teacher', 'default'] as $reference) {
            $path = $reference === 'default' ? 'images/news/default-news.jpg' : 'images/news/shared-'.$reference.'.jpg';
            $news = $this->newsWithImage($path);
            if ($reference === 'news') {
                News::create(array_merge($this->data(), ['image' => $path]));
            } elseif ($reference === 'teacher') {
                Teacher::create(['name' => 'Teacher', 'rank' => 'Master', 'order' => 1, 'image' => $path]);
            }

            $this->delete(route('admin.news.destroy', $news))->assertRedirect(route('admin.news'));
            Storage::disk('public')->assertExists([$path, $this->webp($path)]);
        }
    }

    private function data(): array
    {
        return ['title' => 'News', 'date' => '2026-12-01', 'link' => 'https://example.test/news'];
    }

    private function newsWithImage(string $path = 'images/news/old.jpg'): News
    {
        Storage::disk('public')->put($path, UploadedFile::fake()->image('old.jpg')->getContent());
        Storage::disk('public')->put($this->webp($path), 'old WEBP');

        return News::create(array_merge($this->data(), ['image' => $path]));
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
