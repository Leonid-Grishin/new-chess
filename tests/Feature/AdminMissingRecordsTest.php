<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\Review;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMissingRecordsTest extends TestCase
{
    private $assetStream;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->withoutVite();
        Storage::fake(config('filesystems.default'));

        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);

        // A real, non-image fixture allows metadata updates without creating WEBP files.
        $this->assetStream = tmpfile();
        fwrite($this->assetStream, '{}');
    }

    protected function tearDown(): void
    {
        fclose($this->assetStream);
        parent::tearDown();
    }

    public function test_missing_records_return_404_for_reads_and_writes_without_side_effects(): void
    {
        $this->records();
        $before = $this->snapshot();
        Cache::forever('ratingClassic', 'cached classic');
        Cache::forever('ratingRapid', 'cached rapid');

        foreach (['students', 'news', 'reviews'] as $resource) {
            $this->getJson('/admin/'.$resource.'/999999')->assertNotFound();
        }
        foreach (['students', 'news', 'reviews', 'teachers', 'prices'] as $resource) {
            $this->getJson('/admin/'.$resource.'/999999/edit')->assertNotFound();
            foreach (['PUT', 'PATCH'] as $method) {
                $this->json($method, '/admin/'.$resource.'/999999', [])->assertNotFound();
            }
            $this->deleteJson('/admin/'.$resource.'/999999')->assertNotFound();
        }
        foreach ([
            ['PATCH', '/admin/students/restore/999999'],
            ['DELETE', '/admin/students/trashed/999999'],
            ['DELETE', '/admin/requests/999999'],
            ['PATCH', '/admin/club/address/999999'],
            ['PATCH', '/admin/club/slider/999999'],
            ['DELETE', '/admin/club/slider/999999'],
            ['PATCH', '/admin/school/promo/999999'],
            ['DELETE', '/admin/school/promo/999999'],
            ['PATCH', '/admin/school/slider/999999'],
            ['DELETE', '/admin/school/slider/999999'],
            ['PATCH', '/admin/school/student-group/999999'],
            ['DELETE', '/admin/school/student-group/999999'],
        ] as [$method, $url]) {
            $this->json($method, $url, [])->assertNotFound();
        }

        $this->patch('/admin/students/999999', [
            'name' => 'Stale student', 'photo' => UploadedFile::fake()->image('photo.jpg'),
        ])->assertNotFound();
        $this->assertSame([], Storage::allFiles());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('cached classic', Cache::get('ratingClassic'));
        $this->assertSame('cached rapid', Cache::get('ratingRapid'));
    }

    public function test_html_404_renders_for_model_lookup_binding_and_unknown_urls(): void
    {
        foreach (['/admin/students/999999/edit', '/admin/prices/999999/edit', '/admin/not-a-page', '/not-a-page'] as $url) {
            $this->get($url)->assertNotFound()
                ->assertSee('Такой страницы не существует')
                ->assertSee('<title>Такой страницы не существует</title>', false);
        }
    }

    public function test_unimplemented_resource_routes_are_not_registered(): void
    {
        foreach (['teachers', 'prices', 'requests'] as $resource) {
            $this->get('/admin/'.$resource.'/1')->assertNotFound();
        }
        $this->get('/admin/requests/create')->assertNotFound();
        $this->get('/admin/requests/1/edit')->assertNotFound();
        foreach ([['POST', '/admin/requests'], ['PUT', '/admin/requests/1'], ['PATCH', '/admin/requests/1']] as [$method, $url]) {
            $this->assertContains($this->json($method, $url)->status(), [404, 405]);
        }
    }

    public function test_deleted_students_are_only_available_through_trash_actions(): void
    {
        $student = Student::create(['name' => 'Student']);
        $student->delete();

        $this->get('/admin/students/'.$student->id)->assertNotFound();
        $this->get('/admin/students/'.$student->id.'/edit')->assertNotFound();
        $this->patchJson('/admin/students/'.$student->id, ['name' => 'Stale'])->assertNotFound();
        $this->deleteJson('/admin/students/'.$student->id)->assertNotFound();

        $this->patch('/admin/students/restore/'.$student->id)->assertRedirect(route('admin.students'));
        $this->assertNotNull($student->fresh());
        $this->patchJson('/admin/students/restore/'.$student->id)->assertNotFound();
        $this->deleteJson('/admin/students/trashed/'.$student->id)->assertNotFound();
        $this->assertNotNull($student->fresh());

        $this->delete('/admin/students/'.$student->id)->assertRedirect(route('admin.students'));
        $this->delete('/admin/students/trashed/'.$student->id)->assertRedirect(route('admin.students'));
        $this->assertDatabaseMissing('students', ['id' => $student->id]);
        $this->deleteJson('/admin/students/trashed/'.$student->id)->assertNotFound();
        $this->patchJson('/admin/students/restore/'.$student->id)->assertNotFound();
    }

    public function test_existing_records_still_open_update_and_delete(): void
    {
        $records = $this->records();
        foreach ($records as $resource => $record) {
            $this->get('/admin/'.$resource.'/'.$record->id.'/edit')->assertOk();
            if ($resource !== 'teachers') {
                $this->get('/admin/'.$resource.'/'.$record->id)->assertOk();
            }
        }
        $this->patch('/admin/students/'.$records['students']->id, ['name' => 'Updated student'])->assertRedirect(route('admin.students'));
        $this->patch('/admin/news/'.$records['news']->id, [
            'title' => 'Updated news', 'date' => '2026-12-01', 'link' => 'https://example.test/news',
        ])->assertRedirect(route('admin.news'));
        $this->patch('/admin/reviews/'.$records['reviews']->id, ['description' => 'Updated review'])->assertRedirect(route('admin.reviews'));
        $this->patch('/admin/teachers/'.$records['teachers']->id, [
            'name' => 'Updated teacher', 'rank' => 'Master', 'order' => 1,
        ])->assertRedirect(route('admin.teachers'));
        $this->assertSame('Updated student', $records['students']->fresh()->name);
        $this->assertSame('Updated news', $records['news']->fresh()->title);
        $this->assertSame('Updated review', $records['reviews']->fresh()->description);
        $this->assertSame('Updated teacher', $records['teachers']->fresh()->name);

        foreach (['news', 'reviews', 'teachers'] as $resource) {
            $this->delete('/admin/'.$resource.'/'.$records[$resource]->id)->assertRedirect(route('admin.'.$resource));
            $this->assertDatabaseMissing($resource, ['id' => $records[$resource]->id]);
        }
        $requestId = DB::table('requests')->insertGetId(['name' => 'Test request', 'phone' => '+79000000000']);
        $this->delete('/admin/requests/'.$requestId)->assertRedirect(route('admin.requests'));
        $this->assertDatabaseMissing('requests', ['id' => $requestId]);
        $this->deleteJson('/admin/requests/'.$requestId)->assertNotFound();
    }

    public function test_missing_camp_and_deleted_fixed_gallery_slides_return_404(): void
    {
        $this->get('/admin/camp')->assertNotFound();
        $this->post('/admin/camp/update')->assertNotFound();
        $this->get('/admin/gallery-slider')->assertOk();
        foreach (['firstSlider', 'secondSlider', 'thirdSlider', 'fourthSlider', 'fifthSlider'] as $field) {
            $this->post('/admin/gallery-slider/update', [
                $field => ['id' => 1, 'image_prev' => UploadedFile::fake()->image('photo.jpg')],
            ])->assertNotFound();
        }
        $this->assertSame([], Storage::allFiles());
        $this->assertSame(0, DB::table('camp_gallery_sliders')->count());
    }

    private function records(): array
    {
        $asset = stream_get_meta_data($this->assetStream)['uri'];

        return [
            'students' => Student::create(['name' => 'Student', 'photo' => $asset]),
            'news' => News::create(['title' => 'News', 'image' => $asset, 'link' => 'https://example.test/news']),
            'reviews' => Review::create(['name' => 'Review', 'description' => 'Review', 'poster' => $asset, 'video' => 'test.mp4']),
            'teachers' => Teacher::create(['name' => 'Teacher', 'rank' => 'Master', 'order' => 1, 'image' => $asset]),
        ];
    }

    private function snapshot(): array
    {
        $rows = [];
        foreach (['students', 'news', 'reviews', 'teachers', 'requests', 'teacher_achievements'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }
}
