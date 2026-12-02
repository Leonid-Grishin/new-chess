<?php

namespace Tests\Feature;

use App\Models\Camp;
use App\Models\CampScheduleActivity;
use App\Models\CampScheduleEducation;
use App\Models\CampScheduleMeal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CampScheduleOrderTest extends TestCase
{
    private array $lists;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
        $this->withoutVite();
        $data = array_fill_keys((new Camp())->getFillable(), 'Test camp');
        $data['is_camp_promo'] = 0;
        $data['camp_promo_year'] = 2026;
        Camp::create($data);
        $this->lists = [];
        foreach (['campEducations' => CampScheduleEducation::class, 'campMeals' => CampScheduleMeal::class, 'campActivities' => CampScheduleActivity::class] as $name => $model) {
            // Creation order, numeric order and time order deliberately disagree.
            $rows = [];
            foreach ([[20, '08:00'], [2, '20:00'], [2, '10:00'], [1, '23:00']] as $index => [$order, $time]) {
                $rows[] = $model::create(['title' => $name.' row '.$index, 'time' => $time, 'order' => $order]);
            }
            $this->lists[$name] = $rows;
        }
    }

    public function test_schedule_is_displayed_by_numeric_order_then_id_on_both_pages(): void
    {
        foreach (['camp', 'admin.camp.edit'] as $page) {
            $response = $this->get(route($page))->assertOk();
            foreach ($this->lists as $rows) {
                $response->assertSeeInOrder([$rows[3]->title, $rows[1]->title, $rows[2]->title, $rows[0]->title]);
            }
        }
    }

    public function test_failed_draft_keeps_submitted_row_order_and_corrected_save_reorders_both_pages(): void
    {
        $payload = ['h1' => ''];
        $before = [];
        foreach ($this->lists as $name => $rows) {
            $before[$name] = DB::table($rows[0]->getTable())->orderBy('id')->get()->toJson();
            // Keep the draft in this order even though its sorting values differ.
            $payload[$name] = [
                7 => ['id' => $rows[0]->id, 'title' => $rows[0]->title, 'order' => 3],
                14 => ['id' => $rows[1]->id, 'title' => $rows[1]->title, 'order' => 2],
                24 => ['id' => $rows[2]->id, 'title' => $rows[2]->title, 'order' => 0],
                32 => ['id' => $rows[3]->id, 'title' => $rows[3]->title, 'order' => 2],
            ];
        }
        $this->from(route('admin.camp.edit'))->post(route('admin.camp.update'), $payload)->assertSessionHasErrors('h1');
        $draft = $this->get(route('admin.camp.edit'))->assertOk();
        foreach ($this->lists as $name => $rows) {
            $draft->assertSeeInOrder(array_map(fn ($row) => $row->title, $rows));
            $this->assertSame($before[$name], DB::table($rows[0]->getTable())->orderBy('id')->get()->toJson());
        }
        $payload['h1'] = 'Corrected camp';
        $this->post(route('admin.camp.update'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        foreach (['camp', 'admin.camp.edit'] as $page) {
            $response = $this->get(route($page))->assertOk();
            foreach ($this->lists as $rows) {
                $response->assertSeeInOrder([$rows[2]->title, $rows[1]->title, $rows[3]->title, $rows[0]->title]);
            }
        }
    }
}
