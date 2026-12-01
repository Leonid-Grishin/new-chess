<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MainVideoStorage;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MainVideoUploadTest extends TestCase
{
    private string $testPublicPath;

    private array $uploadStreams = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        $this->testPublicPath = sys_get_temp_dir().'/new-chess-video-'.bin2hex(random_bytes(8));
        mkdir($this->testPublicPath.'/video', 0755, true);
        $this->app->usePublicPath($this->testPublicPath);

        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        foreach ($this->uploadStreams as $stream) {
            fclose($stream);
        }

        try {
            $resolved = realpath($this->testPublicPath);
            $this->assertNotFalse($resolved);
            $this->assertSame(realpath(sys_get_temp_dir()), dirname($resolved));
            $this->assertMatchesRegularExpression('/\Anew-chess-video-[a-f0-9]{16}\z/', basename($resolved));
            $this->assertFalse(is_link($this->testPublicPath));
            $this->assertTrue((new Filesystem())->deleteDirectory($resolved));
        } finally {
            parent::tearDown();
        }
    }

    public function test_jpg_and_mp4_replace_existing_files_at_the_public_urls(): void
    {
        foreach (['poster.jpg', 'poster.png', 'video.mp4', 'video.webm', 'video-prev.mp4', 'video-prev.ogg'] as $name) {
            file_put_contents(public_path('video/'.$name), 'old');
        }
        $jpg = UploadedFile::fake()->image('poster.jpg')->getContent();
        $mp4 = $this->mp4Content();

        $this->patch(route('admin.video.update'), [
            'poster' => $this->upload('new-cover.JPG', $jpg),
            'video' => $this->upload('new-video.MP4', $mp4),
            'video_prev' => $this->upload('new-preview.mp4', $mp4),
        ])->assertRedirect(route('admin.video'))->assertSessionHasNoErrors();

        $this->assertSame($jpg, file_get_contents(public_path('video/poster.jpg')));
        $this->assertSame($mp4, file_get_contents(public_path('video/video.mp4')));
        $this->assertSame($mp4, file_get_contents(public_path('video/video-prev.mp4')));
        foreach (['poster.png', 'video.webm', 'video-prev.ogg'] as $name) {
            $this->assertFileDoesNotExist(public_path('video/'.$name));
        }

        $this->get(route('admin.video'))->assertOk()
            ->assertSee(asset('video/poster.jpg'), false)
            ->assertSee(asset('video/video.mp4'), false)
            ->assertSee(asset('video/video-prev.mp4'), false)
            ->assertSee('accept=".jpg"', false)
            ->assertSee('accept=".mp4"', false);
    }

    #[DataProvider('invalidUploads')]
    public function test_invalid_formats_do_not_replace_any_existing_file(string $field, string $name, string $format): void
    {
        foreach (['poster.jpg', 'video.mp4', 'video-prev.mp4'] as $existing) {
            file_put_contents(public_path('video/'.$existing), 'original');
        }

        $content = $format === 'mp4'
            ? $this->mp4Content()
            : UploadedFile::fake()->image('image.'.$format)->getContent();
        $payload = [$field => $this->upload($name, $content)];
        if ($field !== 'poster') {
            // Validation must finish before any valid companion upload is saved.
            $payload['poster'] = UploadedFile::fake()->image('valid.jpg');
        }

        $this->from(route('admin.video'))->patch(route('admin.video.update'), $payload)
            ->assertRedirect(route('admin.video'))->assertSessionHasErrors($field);

        foreach (['poster.jpg', 'video.mp4', 'video-prev.mp4'] as $existing) {
            $this->assertSame('original', file_get_contents(public_path('video/'.$existing)));
        }
    }

    public static function invalidUploads(): array
    {
        return [
            'PNG poster' => ['poster', 'cover.png', 'png'],
            'WEBP poster' => ['poster', 'cover.webp', 'jpg'],
            'JPEG extension' => ['poster', 'cover.jpeg', 'jpg'],
            'PNG renamed to JPG' => ['poster', 'cover.jpg', 'png'],
            'WEBM video' => ['video', 'movie.webm', 'mp4'],
            'OGG preview' => ['video_prev', 'preview.ogg', 'mp4'],
            'image renamed to MP4' => ['video', 'movie.mp4', 'jpg'],
            'image renamed to MP4 preview' => ['video_prev', 'preview.mp4', 'png'],
        ];
    }

    public function test_empty_update_does_not_change_any_files(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();

        $this->patch(route('admin.video.update'))->assertRedirect(route('admin.video'))->assertSessionHasNoErrors();

        $this->assertSame($before, $this->fileContents());
        $this->assertSame([], $this->stagingDirectories());
        $this->assertFileDoesNotExist(public_path('video/.main-video.lock'));
    }

    public function test_single_asset_update_leaves_other_assets_and_review_files_unchanged(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $jpg = UploadedFile::fake()->image('new.jpg')->getContent();

        $this->patch(route('admin.video.update'), ['poster' => $this->upload('new.jpg', $jpg)])
            ->assertRedirect(route('admin.video'))->assertSessionHasNoErrors();

        foreach (['video.mp4', 'video.webm', 'video-prev.mp4', 'video-prev.ogg', 'review-example.mp4'] as $name) {
            $this->assertSame($before[$name], file_get_contents(public_path('video/'.$name)));
        }
        $this->assertSame($jpg, file_get_contents(public_path('video/poster.jpg')));
        $this->assertFileDoesNotExist(public_path('video/poster.png'));
        $this->assertSame([], $this->stagingDirectories());
    }

    public function test_first_upload_works_when_no_previous_assets_exist(): void
    {
        $this->patch(route('admin.video.update'), $this->uploads())
            ->assertRedirect(route('admin.video'))->assertSessionHasNoErrors();

        $this->assertFileExists(public_path('video/poster.jpg'));
        $this->assertSame($this->mp4Content(), file_get_contents(public_path('video/video.mp4')));
        $this->assertSame($this->mp4Content(), file_get_contents(public_path('video/video-prev.mp4')));
        $this->assertSame([], $this->stagingDirectories());
    }

    public function test_all_uploads_are_staged_before_any_old_file_is_replaced(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $service = $this->storageWithFailures();
        $service->shouldReceive('copyFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('copyFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_ends_with($destination, '/new/video.mp4'))
            ->andReturnUsing(function (string $source, string $destination) use ($before) {
                $this->assertSame($before, $this->fileContents());
                file_put_contents($destination, 'partial upload');
                throw new \RuntimeException('Simulated staging failure');
            });

        $this->assertFailedUpdatePreservesFiles($before);
    }

    public function test_incomplete_copy_is_detected_before_any_original_is_replaced(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $filesystem = Mockery::mock(Filesystem::class)->makePartial();
        $filesystem->shouldReceive('copy')->withAnyArgs()->passthru()->byDefault();
        $filesystem->shouldReceive('copy')->once()
            ->withArgs(fn (string $source, string $destination) => str_ends_with($destination, '/new/video.mp4'))
            ->andReturnUsing(function (string $source, string $destination) {
                file_put_contents($destination, 'partial');

                return true;
            });
        $this->instance(MainVideoStorage::class, new MainVideoStorage($filesystem));

        $this->assertFailedUpdatePreservesFiles($before);
    }

    public function test_backup_copy_failure_keeps_the_complete_original_set(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $service = $this->storageWithFailures();
        $service->shouldReceive('copyFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('copyFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_ends_with($destination, '/backup/video.mp4'))
            ->andReturnUsing(function (string $source, string $destination) {
                file_put_contents($destination, 'partial backup');
                throw new \RuntimeException('Simulated backup failure');
            });

        $this->assertFailedUpdatePreservesFiles($before);
    }

    #[DataProvider('replacementFailures')]
    public function test_failure_replacing_any_asset_restores_all_original_files(string $name): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $service = $this->storageWithFailures();
        $service->shouldReceive('moveFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('moveFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_contains($source, '/new/') && basename($destination) === $name)
            ->andThrow(new \RuntimeException('Simulated replacement failure'));

        $this->assertFailedUpdatePreservesFiles($before);
    }

    public static function replacementFailures(): array
    {
        return [['poster.jpg'], ['video.mp4'], ['video-prev.mp4']];
    }

    public function test_legacy_cleanup_failure_restores_canonical_and_legacy_files(): void
    {
        $this->seedFiles();
        $before = $this->fileContents();
        $service = $this->storageWithFailures();
        $service->shouldReceive('deleteFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('deleteFile')->once()
            ->withArgs(fn (string $path) => basename($path) === 'video.webm')
            ->andThrow(new \RuntimeException('Simulated cleanup failure'));

        $this->assertFailedUpdatePreservesFiles($before);
    }

    public function test_failed_first_upload_removes_new_assets_when_no_old_copies_existed(): void
    {
        $service = $this->storageWithFailures();
        $service->shouldReceive('moveFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('moveFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_contains($source, '/new/') && basename($destination) === 'video-prev.mp4')
            ->andThrow(new \RuntimeException('Simulated replacement failure'));

        $this->assertFailedUpdatePreservesFiles([]);
    }

    public function test_restore_failure_keeps_backups_for_recovery_and_does_not_report_success(): void
    {
        Log::spy();
        $this->seedFiles();
        $before = $this->fileContents();
        $service = $this->storageWithFailures();
        $service->shouldReceive('moveFile')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('moveFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_contains($source, '/new/') && basename($destination) === 'video.mp4')
            ->andThrow(new \RuntimeException('Simulated replacement failure'));
        $service->shouldReceive('moveFile')->once()
            ->withArgs(fn (string $source, string $destination) => str_contains($source, '/backup/') && basename($destination) === 'poster.jpg')
            ->andThrow(new \RuntimeException('Simulated restore failure'));

        $this->patch(route('admin.video.update'), $this->uploads())->assertRedirect(route('admin.video'))
            ->assertSessionHasErrors('video_block')->assertSessionMissing('success');

        $directories = $this->stagingDirectories();
        $this->assertCount(1, $directories);
        $this->assertSame($before['poster.jpg'], file_get_contents($directories[0].'/backup/poster.jpg'));
        Log::shouldHaveReceived('critical')->once()->withArgs(fn (string $message, array $context) =>
            $context['backup_directory'] === $directories[0].'/backup' && isset($context['failures']['poster.jpg'])
        );
    }

    private function storageWithFailures(): \Mockery\MockInterface
    {
        $service = Mockery::mock(MainVideoStorage::class, [new Filesystem()])->makePartial()->shouldAllowMockingProtectedMethods();
        $this->instance(MainVideoStorage::class, $service);

        return $service;
    }

    private function assertFailedUpdatePreservesFiles(array $before): void
    {
        $this->patch(route('admin.video.update'), $this->uploads())->assertRedirect(route('admin.video'))
            ->assertSessionHasErrors('video_block')->assertSessionMissing('success');

        $this->assertSame($before, $this->fileContents());
        $this->assertSame([], $this->stagingDirectories());
    }

    private function seedFiles(): void
    {
        foreach (['poster.jpg', 'poster.png', 'video.mp4', 'video.webm', 'video-prev.mp4', 'video-prev.ogg', 'review-example.mp4'] as $name) {
            file_put_contents(public_path('video/'.$name), 'original '.$name);
        }
    }

    private function uploads(): array
    {
        return [
            'poster' => $this->upload('new.jpg', UploadedFile::fake()->image('new.jpg')->getContent()),
            'video' => $this->upload('new.mp4', $this->mp4Content()),
            'video_prev' => $this->upload('preview.mp4', $this->mp4Content()),
        ];
    }

    private function fileContents(): array
    {
        $files = [];
        foreach ((new Filesystem())->files(public_path('video')) as $file) {
            $files[$file->getFilename()] = $file->getContents();
        }
        ksort($files);

        return $files;
    }

    private function stagingDirectories(): array
    {
        return glob(public_path('video').'/.main-video-*', GLOB_ONLYDIR);
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $stream = tmpfile();
        fwrite($stream, $content);
        $this->uploadStreams[] = $stream;

        return new UploadedFile(stream_get_meta_data($stream)['uri'], $name, null, null, true);
    }

    private function mp4Content(): string
    {
        // A minimal MP4 file-type box, detected by PHP's actual MIME inspection.
        return pack('N', 24).'ftypisom'.pack('N', 512).'isommp42';
    }
}
