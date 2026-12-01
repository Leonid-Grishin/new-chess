<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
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

        foreach (glob($this->testPublicPath.'/video/*') as $file) {
            unlink($file);
        }
        rmdir($this->testPublicPath.'/video');
        rmdir($this->testPublicPath);

        parent::tearDown();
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
