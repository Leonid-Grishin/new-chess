<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampPrice;
use App\Models\User;
use App\Services\CampIntroFileStorage;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CampIntroUploadTest extends TestCase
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
        foreach (['intro_video_poster' => 'jpg', 'intro_video_short' => 'mp4', 'intro_video_big' => 'mp4'] as $field => $extension) {
            // Use distinct legacy Laravel upload names for the two videos.
            $path = 'images/camp/'.str_repeat(match ($field) { 'intro_video_poster' => 'a', 'intro_video_short' => 'b', default => 'c' }, 40).'.'.$extension;
            Storage::disk('public')->put($path, 'old '.$field);
            $data[$field] = $path;
        }
        $this->camp = Camp::create($data)->refresh();
    }

    public function test_all_intro_files_use_real_public_paths_and_old_files_survive_until_commit(): void
    {
        $old = array_keys($this->files());
        Camp::updating(function () use ($old) {
            $this->assertGreaterThan(0, DB::transactionLevel());
            Storage::disk('public')->assertExists($old);
        });
        $uploads = $this->uploads();
        $uploads['intro_video_poster']->size(5120);
        $uploads['intro_video_short']->size(512 * 1024);
        $uploads['intro_video_big']->size(512 * 1024);

        $this->post(route('admin.camp.update'), $uploads)->assertRedirect(route('admin.camp.edit'))->assertSessionHasNoErrors();

        foreach ($this->fields() as $field => $extension) {
            $path = $this->camp->fresh()->{$field};
            $this->assertMatchesRegularExpression('~^images/camp/intro-[a-f0-9-]{36}\.'.$extension.'$~', $path);
            Storage::disk('public')->assertExists($path);
            $this->assertSame($extension === 'jpg' ? 'image/jpeg' : 'video/mp4', mime_content_type(Storage::disk('public')->path($path)));
        }
        Storage::disk('public')->assertMissing($old);
        $this->assertCount(3, $this->files());
        $this->get(route('admin.camp.edit'))->assertOk()->assertSee('до 512 МБ')->assertSee('до 5 МБ')
            ->assertSee('accept=".jpg"', false)->assertSee('accept=".mp4"', false);
    }

    public function test_each_intro_asset_can_be_replaced_without_changing_the_other_files(): void
    {
        foreach ($this->fields() as $field => $extension) {
            $this->camp->refresh();
            $before = $this->files();
            $paths = array_intersect_key($this->camp->getAttributes(), $this->fields());
            $upload = $this->uploads()[$field];

            $this->post(route('admin.camp.update'), [$field => $upload])->assertRedirect(route('admin.camp.edit'));

            Storage::disk('public')->assertMissing($paths[$field]);
            foreach ($paths as $other => $path) {
                if ($other !== $field) {
                    $this->assertSame($path, $this->camp->fresh()->{$other});
                    $this->assertSame($before[$path], hash('sha256', Storage::disk('public')->get($path)));
                }
            }
            $this->assertCount(3, $this->files());
        }
    }

    public function test_metadata_and_empty_upload_fields_preserve_existing_assets(): void
    {
        $before = $this->files();
        $paths = array_intersect_key($this->camp->getAttributes(), $this->fields());
        $this->partialMock(CampIntroFileStorage::class)->shouldNotReceive('store');
        $this->post(route('admin.camp.update'), array_fill_keys(array_keys($this->fields()), null) + ['h1' => 'Updated camp'])
            ->assertRedirect(route('admin.camp.edit'));

        $this->assertSame('Updated camp', $this->camp->fresh()->h1);
        $this->assertSame($paths, array_intersect_key($this->camp->fresh()->getAttributes(), $this->fields()));
        $this->assertSame($before, $this->files());
    }

    public function test_invalid_formats_extensions_sizes_and_paths_do_not_change_files_or_camp_lists(): void
    {
        $price = CampPrice::create(['title' => 'Keep', 'amount' => '1000', 'description' => 'Keep', 'order' => 1]);
        $before = $this->files();
        $row = $this->camp->getAttributes();
        foreach ($this->fields() as $field => $extension) {
            foreach (['format', 'extension', 'size', 'path', 'array'] as $kind) {
                $bad = match ($kind) {
                    'format' => $extension === 'jpg' ? UploadedFile::fake()->image('photo.png') : UploadedFile::fake()->create('video.mp4', 1, 'image/jpeg'),
                    'extension' => $extension === 'jpg' ? UploadedFile::fake()->create('photo.php', 1, 'image/jpeg') : UploadedFile::fake()->create('video.webm', 1, 'video/mp4'),
                    'size' => $extension === 'jpg' ? UploadedFile::fake()->image('poster.jpg')->size(5121) : $this->mp4('video.mp4')->size(512 * 1024 + 1),
                    'path' => 'images/camp/existing.'.$extension,
                    'array' => ['unexpected'],
                };
                $this->post(route('admin.camp.update'), array_merge($this->uploads(), [$field => $bad, 'h1' => 'Must not save']), ['Accept' => 'application/json'])
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
                $this->assertSame($row, $this->camp->fresh()->getAttributes());
                $this->assertSame('Keep', $price->fresh()->title);
                $this->assertSame($before, $this->files());
            }
        }
    }

    public function test_last_upload_failure_cleans_new_uploads_and_preserves_old_data(): void
    {
        $before = $this->files();
        $row = $this->camp->getAttributes();
        $service = $this->partialMock(CampIntroFileStorage::class);
        $service->shouldReceive('store')->withAnyArgs()->passthru()->byDefault();
        $service->shouldReceive('store')->once()
            ->withArgs(fn (UploadedFile $file, string $extension) => $file->getClientOriginalName() === 'big.mp4')
            ->andThrow(new \RuntimeException('Simulated upload failure'));
        $this->withoutExceptionHandling();

        try {
            $this->post(route('admin.camp.update'), $this->uploads());
            $this->fail('The failed upload must abort the update.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated upload failure', $exception->getMessage());
        }
        $this->assertSame($row, $this->camp->fresh()->getAttributes());
        $this->assertSame($before, $this->files());
    }

    public function test_database_failure_rolls_back_camp_and_lists_and_cleans_new_files(): void
    {
        $price = CampPrice::create(['title' => 'Keep', 'amount' => '1000', 'description' => 'Keep', 'order' => 1]);
        $feature = CampAboutFeature::create(['title' => 'Shared', 'description' => 'Shared', 'order' => 1, 'features_image' => $this->camp->intro_video_poster]);
        $before = $this->files();
        $row = $this->camp->getAttributes();
        DB::unprepared("CREATE TRIGGER reject_camp_update BEFORE UPDATE ON camps BEGIN SELECT RAISE(FAIL, 'test failure'); END");
        $this->withoutExceptionHandling();
        $previousDirectory = getcwd();
        chdir(Storage::disk('public')->path(''));

        try {
            $this->post(route('admin.camp.update'), array_merge($this->uploads(), ['h1' => 'Must roll back']));
            $this->fail('The database failure must abort the update.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test failure', $exception->getMessage());
        } finally {
            chdir($previousDirectory);
        }
        $this->assertSame($row, $this->camp->fresh()->getAttributes());
        $this->assertNotNull($price->fresh());
        $this->assertNotNull($feature->fresh());
        $this->assertSame($before, $this->files());
    }

    public function test_files_referenced_by_another_camp_block_and_named_design_assets_are_preserved(): void
    {
        $oldPoster = $this->camp->intro_video_poster;
        $feature = CampAboutFeature::create(['title' => 'Shared', 'description' => 'Shared', 'order' => 1, 'features_image' => $oldPoster]);
        $this->post(route('admin.camp.update'), [
            'intro_video_poster' => UploadedFile::fake()->image('new.jpg'),
            'campFeatures' => [['id' => $feature->id, 'title' => 'Shared', 'description' => 'Shared', 'order' => 1]],
        ])->assertRedirect(route('admin.camp.edit'));
        Storage::disk('public')->assertExists($oldPoster);

        $this->camp->refresh()->update(['intro_video_poster' => 'images/camp/camp-og.jpg']);
        Storage::disk('public')->put('images/camp/camp-og.jpg', 'design asset');
        $this->post(route('admin.camp.update'), ['intro_video_poster' => UploadedFile::fake()->image('new.jpg')])
            ->assertRedirect(route('admin.camp.edit'));
        Storage::disk('public')->assertExists('images/camp/camp-og.jpg');
    }

    public function test_removing_a_feature_cannot_delete_the_active_intro_poster(): void
    {
        $poster = $this->camp->intro_video_poster;
        CampAboutFeature::create(['title' => 'Shared', 'description' => 'Shared', 'order' => 1, 'features_image' => $poster]);
        $previousDirectory = getcwd();
        chdir(Storage::disk('public')->path(''));
        try {
            $this->assertFileExists($poster);
            $this->post(route('admin.camp.update'), ['h1' => 'Updated'])->assertRedirect(route('admin.camp.edit'));
        } finally {
            chdir($previousDirectory);
        }
        Storage::disk('public')->assertExists($poster);
        $this->assertSame($poster, $this->camp->fresh()->intro_video_poster);
    }

    private function fields(): array
    {
        return ['intro_video_poster' => 'jpg', 'intro_video_short' => 'mp4', 'intro_video_big' => 'mp4'];
    }

    private function uploads(): array
    {
        return ['intro_video_poster' => UploadedFile::fake()->image('poster.jpg'), 'intro_video_short' => $this->mp4('short.mp4'), 'intro_video_big' => $this->mp4('big.mp4')];
    }

    private function mp4(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, pack('N', 24).'ftypisom'.pack('N', 512).'isommp42');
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
}
