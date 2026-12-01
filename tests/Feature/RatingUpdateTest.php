<?php

namespace Tests\Feature;

use App\Models\RatingUpdateRun;
use App\Models\Student;
use App\Models\User;
use App\Services\FshrRatingFeed;
use App\Services\RatingUpdater;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class RatingUpdateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame('array', config('cache.default'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->freezeTime();
        $this->withoutVite();
        Http::preventStrayRequests();
        $user = new User(['name' => 'Test admin']);
        $user->id = 1;
        $this->actingAs($user);
    }

    public function test_manual_update_handles_leading_zero_ids_default_1000_and_archived_students(): void
    {
        $student = $this->student(1);
        $default = $this->student(null);
        $default->update(['rating_classic_change' => 80, 'rating_classic_change_class' => 'up']);
        $archived = $this->student(3);
        $archived->delete();
        $this->fakeFeeds([1 => 1350, 3 => 1700], [1 => 1250, 3 => 1600]);
        $this->primeCache();

        $this->patch(route('admin.students.ratingUpdate'))->assertRedirect(route('admin.students'))
            ->assertSessionHas('rating_update_message.level', 'success');

        $run = RatingUpdateRun::firstOrFail();
        $this->assertSame('manual', $run->source);
        $this->assertSame('success', $run->status);
        $this->assertSame(['updated' => 3, 'skipped' => 0], $run->results['classic']);
        $this->assertSame(['updated' => 3, 'skipped' => 0], $run->results['rapid']);
        $this->assertEquals(1350, $student->fresh()->rating_classic);
        $this->assertEquals(150, $student->fresh()->rating_classic_change);
        $this->assertSame('up', $student->fresh()->rating_classic_change_class);
        $this->assertEquals(-50, $student->fresh()->rating_rapid_change);
        $this->assertSame('down', $student->fresh()->rating_rapid_change_class);
        $this->assertEquals(1000, $default->fresh()->rating_classic);
        $this->assertEquals(1000, $default->fresh()->rating_rapid);
        $this->assertNull($default->fresh()->rating_classic_change_class);
        $this->assertEquals(0, $default->fresh()->rating_classic_change);
        $this->assertEquals(1700, $archived->fresh()->rating_classic);
        $this->assertFalse(Cache::has('ratingClassic'));
        $this->assertFalse(Cache::has('ratingRapid'));
        $this->assertNotNull($run->finished_at);
    }

    public function test_missing_id_is_skipped_and_other_students_continue(): void
    {
        $first = $this->student(1);
        $missing = $this->student(2);
        $last = $this->student(3);
        $old = $missing->getAttributes();
        $this->fakeFeeds([1 => 1500, 3 => 1700]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame('partial', $run->status);
        $this->assertSame(['updated' => 2, 'skipped' => 1], $run->results['classic']);
        $this->assertEquals(1500, $first->fresh()->rating_classic);
        $this->assertEquals(1700, $last->fresh()->rating_classic);
        $this->assertSame($old, $missing->fresh()->getAttributes());
        $this->assertSame($missing->id, $run->skipped_details[0]['student_id']);
        $this->assertStringContainsString('не найден', $run->skipped_details[0]['reason']);
    }

    public function test_empty_zero_and_invalid_ratings_preserve_previous_values(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->student($id);
        }
        $this->fakeFeeds([1 => '', 2 => 0, 3 => 'not a rating', 4 => 1700]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame(['updated' => 1, 'skipped' => 3], $run->results['classic']);
        foreach ([1, 2, 3] as $id) {
            $this->assertEquals(1200, Student::where('fshr_id', $id)->firstOrFail()->rating_classic);
        }
        $this->assertEquals(1700, Student::where('fshr_id', 4)->firstOrFail()->rating_classic);
    }

    public function test_duplicate_ids_and_bad_individual_rows_are_skipped(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->student($id);
        }
        $this->fakeHttp([FshrRatingFeed::URLS['classic'] => Http::response(
            $this->csv([1 => 1500]).$this->csv([1 => 1600])."0002;broken;row\n".$this->csv([3 => 1700])
        )]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame(['updated' => 1, 'skipped' => 2], $run->results['classic']);
        $this->assertEquals(1200, Student::where('fshr_id', 1)->firstOrFail()->rating_classic);
        $this->assertEquals(1200, Student::where('fshr_id', 2)->firstOrFail()->rating_classic);
        $this->assertEquals(1700, Student::where('fshr_id', 3)->firstOrFail()->rating_classic);
    }

    public function test_official_format_without_id_and_legacy_name_encoding_does_not_block_valid_rows(): void
    {
        $student = $this->student(1);
        $name = iconv('UTF-8', 'Windows-1251', 'Тестовый Ученик');
        $body = ";{$name};User;2000;1500;;;\n"."0001;{$name};User;2000;1500;;;\n";
        $this->fakeHttp([FshrRatingFeed::URLS['classic'] => Http::response($body)]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame('success', $run->status);
        $this->assertEquals(1500, $student->fresh()->rating_classic);
    }

    public function test_invalid_student_id_is_skipped_without_affecting_following_students(): void
    {
        $bad = $this->student(-1);
        $good = $this->student(1);
        $this->fakeFeeds([1 => 1500]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame('partial', $run->status);
        $this->assertEquals(1200, $bad->fresh()->rating_classic);
        $this->assertEquals(1500, $good->fresh()->rating_classic);
    }

    public function test_id_changed_during_download_is_not_overwritten_with_another_players_rating(): void
    {
        $student = $this->student(1);
        $this->fakeHttp([FshrRatingFeed::URLS['classic'] => function () use ($student) {
            $student->update(['fshr_id' => 2]);

            return Http::response($this->csv([1 => 1500, 2 => 1600]));
        }]);

        $run = $this->runUpdate(['classic']);

        $this->assertSame('partial', $run->status);
        $this->assertEquals(2, $student->fresh()->fshr_id);
        $this->assertEquals(1200, $student->fresh()->rating_classic);
        $this->assertStringContainsString('изменён', $run->skipped_details[0]['reason']);
    }

    public function test_available_rating_updates_even_if_other_rating_is_missing(): void
    {
        $student = $this->student(1);
        $this->fakeFeeds([1 => 1500], [2 => 1600]);
        $this->primeCache();

        $run = $this->runUpdate(['classic', 'rapid']);

        $this->assertSame('partial', $run->status);
        $this->assertSame(['updated' => 1, 'skipped' => 0], $run->results['classic']);
        $this->assertSame(['updated' => 0, 'skipped' => 1], $run->results['rapid']);
        $this->assertEquals(1500, $student->fresh()->rating_classic);
        $this->assertEquals(1300, $student->fresh()->rating_rapid);
        $this->assertFalse(Cache::has('ratingClassic'));
        $this->assertSame('rapid cache', Cache::get('ratingRapid'));
    }

    public function test_a_student_database_constraint_rolls_back_only_that_student_and_continues(): void
    {
        $first = $this->student(1);
        $bad = $this->student(2);
        $last = $this->student(3);
        $before = $bad->getAttributes();
        $this->fakeFeeds([1 => 1500, 2 => 1600, 3 => 1700], [1 => 1550, 2 => 1650, 3 => 1750]);
        DB::unprepared("CREATE TRIGGER reject_student_rating BEFORE UPDATE ON students WHEN OLD.id = {$bad->id} BEGIN SELECT RAISE(FAIL, 'individual student failure'); END");

        $run = $this->runUpdate(['classic', 'rapid']);

        $this->assertSame('partial', $run->status);
        foreach (['classic', 'rapid'] as $type) {
            $this->assertSame(['updated' => 2, 'skipped' => 1], $run->results[$type]);
        }
        $this->assertSame($before, $bad->fresh()->getAttributes());
        $this->assertEquals(1500, $first->fresh()->rating_classic);
        $this->assertEquals(1750, $last->fresh()->rating_rapid);
        $this->assertSame(2, count($run->skipped_details));
    }

    public function test_global_database_failure_rolls_back_previously_updated_students_and_hides_details(): void
    {
        Log::spy();
        $this->student(1);
        $bad = $this->student(2);
        $this->student(3);
        $before = DB::table('students')->get()->toJson();
        $this->fakeFeeds([1 => 1500, 2 => 1600, 3 => 1700]);
        $this->primeCache();
        Student::updating(function (Student $student) use ($bad) {
            if ($student->id === $bad->id) {
                $previous = new \PDOException('private_database_details: server has gone away');
                $previous->errorInfo = ['08006', 0, 'server has gone away'];
                throw new QueryException('sqlite', 'update students', [], $previous);
            }
        });

        $run = $this->runUpdate(['classic']);

        $this->assertSame('failed', $run->status);
        $this->assertSame($before, DB::table('students')->get()->toJson());
        $this->assertSame(['updated' => 0, 'skipped' => 0], $run->results['classic']);
        $this->assertStringNotContainsString('private_database_details', $run->message);
        $this->assertSame('classic cache', Cache::get('ratingClassic'));
        $this->assertNotNull($run->fresh()->finished_at);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_cache_is_cleared_only_after_ratings_and_report_are_committed(): void
    {
        $student = $this->student(1);
        $this->fakeFeeds([1 => 1500]);
        $this->primeCache();
        $manager = Cache::getFacadeRoot();
        $cache = Mockery::mock($manager)->makePartial();
        $cache->shouldReceive('forget')->once()->with('ratingClassic')->andReturnUsing(function (string $key) use ($manager, $student) {
            $this->assertSame(0, DB::transactionLevel());
            $this->assertEquals(1500, $student->fresh()->rating_classic);
            $this->assertSame('success', RatingUpdateRun::firstOrFail()->status);

            return $manager->forget($key);
        });
        Cache::swap($cache);

        $this->assertSame('success', $this->runUpdate(['classic'])->status);
    }

    public function test_cache_failure_is_reported_as_warning_without_claiming_saved_ratings_were_rolled_back(): void
    {
        $student = $this->student(1);
        $this->fakeFeeds([1 => 1500]);
        $manager = Cache::getFacadeRoot();
        $cache = Mockery::mock($manager)->makePartial();
        $cache->shouldReceive('forget')->once()->with('ratingClassic')->andThrow(new \RuntimeException('private cache details'));
        Cache::swap($cache);

        $run = $this->runUpdate(['classic']);

        $this->assertSame('warning', $run->status);
        $this->assertEquals(1500, $student->fresh()->rating_classic);
        $this->assertSame('warning', $run->fresh()->status);
        $this->assertStringContainsString('Рейтинги сохранены', $run->summary());
        $this->assertStringNotContainsString('private cache details', $run->summary());
    }

    public function test_report_save_failure_rolls_back_ratings_and_records_a_failed_attempt(): void
    {
        $student = $this->student(1);
        $old = $student->getAttributes();
        $this->fakeFeeds([1 => 1500]);
        $this->primeCache();
        DB::unprepared("CREATE TRIGGER reject_success_report BEFORE UPDATE ON rating_update_runs WHEN NEW.status != 'failed' BEGIN SELECT RAISE(FAIL, 'report failure'); END");

        $run = $this->runUpdate(['classic']);

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame($old, $student->fresh()->getAttributes());
        $this->assertSame(['updated' => 0, 'skipped' => 0], $run->results['classic']);
        $this->assertSame('classic cache', Cache::get('ratingClassic'));
    }

    public function test_both_files_are_checked_before_manual_update_changes_any_students(): void
    {
        $student = $this->student(1);
        $old = $student->getAttributes();
        $this->fakeHttp([
            FshrRatingFeed::URLS['classic'] => Http::response($this->csv([1 => 1500])),
            FshrRatingFeed::URLS['rapid'] => Http::response('unavailable', 503),
        ]);
        $this->primeCache();

        $this->patch(route('admin.students.ratingUpdate'))->assertRedirect(route('admin.students'))
            ->assertSessionHas('rating_update_message.level', 'danger');

        $this->assertSame($old, $student->fresh()->getAttributes());
        $this->assertSame('failed', RatingUpdateRun::firstOrFail()->status);
        $this->assertSame('classic cache', Cache::get('ratingClassic'));
        $this->assertSame('rapid cache', Cache::get('ratingRapid'));
    }

    public function test_empty_or_wrong_format_files_fail_without_changes(): void
    {
        $student = $this->student(1);
        $old = $student->getAttributes();
        foreach (['', '<html>Server error</html>', "1;only;three\n"] as $body) {
            $this->fakeHttp([FshrRatingFeed::URLS['classic'] => Http::response($body)]);
            $run = $this->runUpdate(['classic']);
            $this->assertSame('failed', $run->status);
            $this->assertSame($old, $student->fresh()->getAttributes());
        }
        $this->assertSame(3, RatingUpdateRun::count());
    }

    public function test_network_error_is_recorded_as_a_failed_attempt_and_does_not_change_ratings(): void
    {
        $student = $this->student(1);
        $old = $student->getAttributes();
        $this->fakeHttp(fn () => throw new ConnectionException('private network details'));

        $run = $this->runUpdate(['classic']);

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('Не удалось загрузить', $run->message);
        $this->assertStringNotContainsString('private network details', $run->message);
        $this->assertSame($old, $student->fresh()->getAttributes());
    }

    public function test_scheduled_commands_use_the_same_update_and_record_separate_results(): void
    {
        $student = $this->student(1);
        $this->fakeFeeds([1 => 1500], [1 => 1600]);

        $this->artisan('app:update-classic-command')->expectsOutputToContain('Классика: обновлено 1, пропущено 0')->assertExitCode(0);
        $this->artisan('app:update-rapid-command')->expectsOutputToContain('Рапид: обновлено 1, пропущено 0')->assertExitCode(0);

        $this->assertSame(2, RatingUpdateRun::where('source', 'scheduled')->count());
        $this->assertEquals(1500, $student->fresh()->rating_classic);
        $this->assertEquals(1600, $student->fresh()->rating_rapid);
    }

    public function test_scheduled_command_reports_partial_results_and_returns_failure_on_global_error(): void
    {
        $this->student(1);
        $this->fakeFeeds([2 => 1500]);
        $this->artisan('app:update-classic-command')->expectsOutputToContain('пропущено 1')->assertExitCode(0);
        $this->fakeHttp([FshrRatingFeed::URLS['classic'] => Http::response('', 503)]);
        $this->artisan('app:update-classic-command')->expectsOutputToContain('недоступен')->assertExitCode(1);

        $this->assertSame(['partial', 'failed'], RatingUpdateRun::orderBy('id')->pluck('status')->all());
    }

    public function test_existing_update_lock_blocks_duplicate_runs_without_downloading_or_changing_history(): void
    {
        $this->student(1);
        $lock = Cache::lock('fshr-rating-update', 600);
        $this->assertTrue($lock->get());
        try {
            $this->patch(route('admin.students.ratingUpdate'))->assertRedirect(route('admin.students'))
                ->assertSessionHas('rating_update_message.level', 'warning');
            $this->assertSame(0, RatingUpdateRun::count());
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_admin_shows_never_run_then_saved_dates_sources_results_and_skip_reasons(): void
    {
        $student = $this->student(1);
        $this->get(route('admin.students'))->assertOk()->assertSee('Записей о предыдущих запусках пока нет.');
        $this->fakeFeeds([1 => 1500], [2 => 1600]);
        $this->runUpdate(['classic', 'rapid']);
        $run = RatingUpdateRun::latest('id')->firstOrFail();

        $this->get(route('admin.students'))->assertOk()
            ->assertSee('Последнее обновление рейтингов ФШР')->assertSee('Вручную')
            ->assertSee('Завершено с пропусками')->assertSee('Причины пропуска')
            ->assertSee($student->name)->assertSee('ID ученика не найден')
            ->assertSee('datetime="'.$run->started_at->toIso8601String().'"', false);

        $this->travel(5)->minutes();
        $this->artisan('app:update-rapid-command')->assertExitCode(0);
        $this->get(route('admin.students'))->assertOk()->assertSee('Автоматически')->assertSee('Вручную');
        $this->assertSame(2, RatingUpdateRun::count());
    }

    private function runUpdate(array $types): RatingUpdateRun
    {
        return app(RatingUpdater::class)->run($types, 'manual');
    }

    private function student(?int $id): Student
    {
        return Student::create(['name' => 'Student '.($id ?? 'default'), 'fshr_id' => $id, 'rating_classic' => 1200, 'rating_rapid' => 1300])->refresh();
    }

    private function fakeFeeds(array $classic, array $rapid = []): void
    {
        $this->fakeHttp([
            FshrRatingFeed::URLS['classic'] => fn () => Http::response($this->csv($classic)),
            FshrRatingFeed::URLS['rapid'] => fn () => Http::response($this->csv($rapid)),
        ]);
    }

    private function fakeHttp(array|callable $responses): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake($responses);
    }

    private function csv(array $ratings): string
    {
        $csv = '';
        foreach ($ratings as $id => $rating) {
            $csv .= implode(';', [str_pad((string) $id, 4, '0', STR_PAD_LEFT), 'Test', 'User', '2000', $rating, '', '', ''])."\n";
        }

        return $csv;
    }

    private function primeCache(): void
    {
        Cache::forever('ratingClassic', 'classic cache');
        Cache::forever('ratingRapid', 'rapid cache');
    }
}
