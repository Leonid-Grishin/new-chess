<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampAboutFeature;
use App\Models\CampAboutFeatureItem;
use App\Models\CampGallerySlider;
use App\Models\CampLocationSlider;
use App\Models\CampPrice;
use App\Models\CampPriceInclude;
use App\Models\CampScheduleActivity;
use App\Models\CampScheduleEducation;
use App\Models\CampScheduleMeal;
use App\Models\Teacher;
use App\Models\TeacherAchievement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminDynamicListsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        foreach ([
            '2025_10_04_141050_create_camps_table.php',
            '2025_10_05_121706_create_camp_prices_table.php',
            '2025_10_06_125129_create_camp_price_includes_table.php',
            '2025_10_07_132855_create_teachers_table.php',
            '2025_10_07_133955_add_is_camp_teacher_to_teachers_table.php',
            '2025_10_07_142305_create_teacher_achievements_table.php',
            '2025_10_10_122441_create_camp_schedule_educations_table.php',
            '2025_10_10_122636_create_camp_schedule_meals_table.php',
            '2025_10_10_122758_create_camp_schedule_activities_table.php',
            '2025_10_10_144945_create_camp_about_features_table.php',
            '2025_10_12_075215_create_camp_about_feature_items_table.php',
            '2025_10_13_145815_create_camp_location_sliders_table.php',
            '2025_10_14_161554_create_camp_gallery_sliders_table.php',
            '2025_10_15_153550_add_is_camp_promo_to_camps_table.php',
        ] as $file) {
            (require database_path('migrations/'.$file))->up();
        }

        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();

        $data = array_fill_keys((new Camp)->getFillable(), 'Test camp');
        $data['is_camp_promo'] = 0;
        $data['camp_promo_year'] = 2026;
        Camp::create($data);
    }

    public function test_teacher_achievements_can_be_added_updated_and_removed_together(): void
    {
        $teacher = $this->teacher();
        $kept = $teacher->achievements()->create(['title' => 'Keep', 'order' => 1, 'is_camp_achievement' => 1]);
        $removed = $teacher->achievements()->create(['title' => 'Remove', 'order' => 2]);

        $this->patch(route('admin.teachers.update', $teacher), [
            'name' => 'Updated teacher', 'rank' => 'Master', 'order' => 1,
            'achievement' => [
                3 => ['id' => (string) $kept->id, 'title' => 'Updated', 'order' => 2],
                8 => ['id' => '', 'title' => 'New', 'order' => 3, 'is_camp_achievement' => 1],
            ],
        ])->assertRedirect(route('admin.teachers'));

        $this->assertSame('Updated teacher', $teacher->fresh()->name);
        $this->assertSame(2, $teacher->achievements()->count());
        $this->assertSame('Updated', $kept->fresh()->title);
        $this->assertEquals(0, $kept->fresh()->is_camp_achievement);
        $this->assertNull($removed->fresh());
        $this->assertDatabaseHas('teacher_achievements', ['teacher_id' => $teacher->id, 'title' => 'New', 'is_camp_achievement' => 1]);
    }

    public function test_all_teacher_achievements_can_be_removed(): void
    {
        $teacher = $this->teacher();
        $teacher->achievements()->create(['title' => 'Remove', 'order' => 1]);

        foreach ([[], ['achievement' => []]] as $extra) {
            $this->patch(route('admin.teachers.update', $teacher), array_merge([
                'name' => 'Teacher', 'rank' => 'Master', 'order' => 1,
            ], $extra))->assertRedirect(route('admin.teachers'));
            $this->assertSame(0, $teacher->achievements()->count());
        }
    }

    public function test_another_teachers_achievement_is_rejected_before_saving(): void
    {
        $teacher = $this->teacher();
        $other = $this->teacher()->achievements()->create(['title' => 'Other teacher', 'order' => 1]);

        $this->patch(route('admin.teachers.update', $teacher), [
            'name' => 'Must not save', 'rank' => 'Master', 'order' => 1,
            'achievement' => [['id' => $other->id, 'title' => 'Changed', 'order' => 1]],
        ])->assertSessionHasErrors('achievement.0.id');

        $this->assertSame('Teacher', $teacher->fresh()->name);
        $this->assertSame('Other teacher', $other->fresh()->title);
    }

    public function test_camp_lists_accept_mixed_existing_and_new_rows(): void
    {
        $payload = [];
        $records = [];
        foreach ($this->campLists() as $name => [$model, $data]) {
            $kept = $model::create($data);
            $removed = $model::create($data);
            $payload[$name] = [
                2 => array_merge($data, ['id' => (string) $kept->id, 'order' => 10]),
                7 => array_merge($data, ['id' => '', 'order' => 20]),
            ];
            $records[] = [$model, $kept, $removed];
        }

        $feature = CampAboutFeature::create($this->featureData());
        $keptItem = $feature->items()->create(['title' => 'Keep', 'order' => 1]);
        $removedItem = $feature->items()->create(['title' => 'Remove', 'order' => 2]);
        $payload['campFeatures'] = [array_merge($this->featureData(), [
            'id' => $feature->id,
            'items' => [
                ['id' => $keptItem->id, 'title' => 'Updated item', 'order' => 3],
                ['id' => '', 'title' => 'New item', 'order' => 4],
            ],
        ])];
        unset($payload['campFeatures'][0]['features_image']);

        $this->post(route('admin.camp.update'), $payload)->assertRedirect(route('admin.camp.edit'));

        foreach ($records as [$model, $kept, $removed]) {
            $this->assertSame(2, $model::count());
            $this->assertEquals(10, $kept->fresh()->order);
            $this->assertNull($removed->fresh());
            $this->assertTrue($model::where('order', 20)->exists());
        }
        $this->assertSame('Updated item', $keptItem->fresh()->title);
        $this->assertNull($removedItem->fresh());
        $this->assertSame(2, $feature->items()->count());
    }

    public function test_all_camp_rows_and_nested_items_can_be_removed(): void
    {
        foreach ($this->campLists() as [$model, $data]) {
            $model::create($data);
        }
        $feature = CampAboutFeature::create($this->featureData());
        $feature->items()->create(['title' => 'Remove', 'order' => 1]);

        $this->post(route('admin.camp.update'))->assertRedirect(route('admin.camp.edit'));

        foreach ($this->campLists() as [$model]) {
            $this->assertSame(0, $model::count());
        }
        $this->assertSame(0, CampAboutFeature::count());
        $this->assertSame(0, CampAboutFeatureItem::count());
    }

    public function test_new_camp_features_keep_their_nested_items(): void
    {
        Storage::fake('public');
        config(['filesystems.default' => 'public']);
        $originalDirectory = getcwd();
        chdir(Storage::disk('public')->path(''));

        try {
            $this->post(route('admin.camp.update'), [
                'campFeatures' => [array_merge($this->featureData(), [
                    'id' => '',
                    'features_image' => UploadedFile::fake()->image('feature.jpg'),
                    'items' => [['id' => '', 'title' => 'New label', 'order' => 1]],
                ])],
            ])->assertRedirect(route('admin.camp.edit'));

            $feature = CampAboutFeature::firstOrFail();
            $this->assertSame('New label', $feature->items()->sole()->title);
            Storage::disk('public')->assertExists($feature->features_image);
        } finally {
            chdir($originalDirectory);
        }
    }

    public function test_malformed_lists_are_rejected_before_other_lists_are_changed(): void
    {
        $price = CampPrice::create($this->campLists()['campPrices'][1]);

        $this->post(route('admin.camp.update'), [
            'campPrices' => [], 'campMeals' => 'invalid',
        ])->assertSessionHasErrors('campMeals');

        $this->assertNotNull($price->fresh());
    }

    public function test_database_errors_do_not_leave_partially_saved_camp_lists(): void
    {
        $this->withoutExceptionHandling();
        $price = CampPrice::create($this->campLists()['campPrices'][1]);

        DB::unprepared("CREATE TRIGGER reject_activity_insert BEFORE INSERT ON camp_schedule_activities BEGIN SELECT RAISE(FAIL, 'test SQL failure'); END");
        try {
            $this->post(route('admin.camp.update'), [
                'campPrices' => [],
                'campActivities' => [['order' => 1, 'title' => 'Activity', 'time' => '10:00']],
            ]);
            $this->fail('The simulated database failure must abort the update.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('test SQL failure', $exception->getMessage());
            $this->assertNotNull($price->fresh());
            $this->assertSame(0, CampScheduleActivity::count());
        }
    }

    public function test_location_slides_accept_new_rows_and_can_all_be_removed(): void
    {
        $kept = CampLocationSlider::create(['order' => 1]);
        $removed = CampLocationSlider::create(['order' => 2]);

        $this->post(route('admin.campLocationSlider.update'), ['slider' => [
            ['id' => $kept->id, 'order' => 3], ['id' => '', 'order' => 4],
        ]])->assertRedirect(route('admin.campLocationSlider'));

        $this->assertSame(2, CampLocationSlider::count());
        $this->assertEquals(3, $kept->fresh()->order);
        $this->assertNull($removed->fresh());

        $this->post(route('admin.campLocationSlider.update'))->assertRedirect(route('admin.campLocationSlider'));
        $this->assertSame(0, CampLocationSlider::count());
    }

    public function test_hidden_gallery_slides_can_be_added_and_cleared_without_removing_fixed_slides(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            CampGallerySlider::create(['order' => $i]);
        }
        $kept = CampGallerySlider::create(['order' => 6]);
        $removed = CampGallerySlider::create(['order' => 7]);

        $this->post(route('admin.campGallerySlider.update'), ['hiddenSliders' => [
            ['id' => $kept->id, 'order' => 10], ['id' => '', 'order' => 20],
        ]])->assertRedirect(route('admin.campGallerySlider'));

        $this->assertSame(7, CampGallerySlider::count());
        $this->assertNull($removed->fresh());
        $this->assertEquals(10, $kept->fresh()->order);

        $this->post(route('admin.campGallerySlider.update'))->assertRedirect(route('admin.campGallerySlider'));
        $this->assertSame(5, CampGallerySlider::count());
        $this->assertSame(0, CampGallerySlider::where('id', '>', 5)->count());
    }

    private function teacher(): Teacher
    {
        return Teacher::create([
            'name' => 'Teacher', 'rank' => 'Master', 'order' => 1,
            'image' => base_path('composer.json'),
        ]);
    }

    private function featureData(): array
    {
        return ['order' => 1, 'title' => 'Feature', 'description' => 'Description', 'features_image' => 'nonexistent-feature.jpg'];
    }

    private function campLists(): array
    {
        return [
            'campPrices' => [CampPrice::class, ['order' => 1, 'title' => 'Price', 'amount' => '1000', 'description' => 'Description']],
            'campPriceIncludes' => [CampPriceInclude::class, ['order' => 1, 'description' => 'Included']],
            'campEducations' => [CampScheduleEducation::class, ['order' => 1, 'time' => '10:00', 'title' => 'Education']],
            'campMeals' => [CampScheduleMeal::class, ['order' => 1, 'time' => '12:00', 'title' => 'Lunch']],
            'campActivities' => [CampScheduleActivity::class, ['order' => 1, 'time' => '15:00', 'title' => 'Games']],
        ];
    }
}
