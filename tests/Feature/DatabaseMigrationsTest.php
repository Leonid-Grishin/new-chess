<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseMigrationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }

    public function test_all_migrations_run_on_an_empty_database_and_can_be_repeated(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        foreach (['users', 'password_reset_tokens', 'personal_access_tokens', 'failed_jobs', 'jobs', 'job_batches', 'students', 'news', 'requests', 'reviews', 'teachers', 'teacher_achievements', 'site_settings'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertTrue(Schema::hasColumn('students', 'deleted_at'));
        $this->assertTrue(Schema::hasColumn('teacher_achievements', 'is_camp_achievement'));
        $this->assertSame(1, DB::table('site_settings')->count());
        $this->assertFalse(Schema::hasTable('subscribers'));

        $history = DB::table('migrations')->orderBy('id')->get()->toJson();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertSame($history, DB::table('migrations')->orderBy('id')->get()->toJson());
    }

    public function test_baseline_preserves_existing_rows_and_keeps_them_on_rollback(): void
    {
        $migration = $this->baseline();
        $migration->up();

        DB::table('students')->insert(['name' => 'Preserved student']);
        DB::table('news')->insert(['title' => 'Preserved news', 'image' => 'news.jpg', 'link' => 'https://example.com']);
        DB::table('requests')->insert(['name' => 'Preserved request', 'phone' => '+12025550199']);
        DB::table('reviews')->insert(['description' => 'Preserved review']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => 1, 'created_at' => 1]);
        DB::table('job_batches')->insert(['id' => 'preserved-batch', 'name' => 'Batch', 'total_jobs' => 0, 'pending_jobs' => 0, 'failed_jobs' => 0, 'failed_job_ids' => '[]', 'created_at' => 1]);

        $before = [];
        foreach (['students', 'news', 'requests', 'reviews', 'jobs', 'job_batches'] as $table) {
            $before[$table] = [Schema::getColumnListing($table), DB::table($table)->get()->toJson()];
        }

        $migration->up();
        $migration->down();
        $migration->up();

        foreach ($before as $table => [$columns, $rows]) {
            $this->assertSame($columns, Schema::getColumnListing($table));
            $this->assertSame($rows, DB::table($table)->get()->toJson());
        }
    }

    public function test_baseline_accepts_a_partially_existing_legacy_schema(): void
    {
        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('legacy_note');
        });
        DB::table('students')->insert(['name' => 'Preserved student', 'legacy_note' => 'Keep this column']);

        $this->baseline()->up();

        $this->assertSame(['id', 'name', 'legacy_note'], Schema::getColumnListing('students'));
        $this->assertSame('Keep this column', DB::table('students')->value('legacy_note'));
        foreach (['news', 'requests', 'reviews', 'jobs', 'job_batches'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    public function test_historical_achievement_migration_leaves_column_ownership_to_table_creation(): void
    {
        $historical = require database_path('migrations/2025_10_07_135857_add_is_camp_achievement_to_teacher_achievements_table.php');
        $historical->up();
        $this->assertFalse(Schema::hasTable('teacher_achievements'));

        (require database_path('migrations/2025_10_07_132855_create_teachers_table.php'))->up();
        (require database_path('migrations/2025_10_07_142305_create_teacher_achievements_table.php'))->up();
        $historical->up();
        $historical->down();

        $this->assertTrue(Schema::hasColumn('teacher_achievements', 'is_camp_achievement'));
    }

    public function test_restored_migration_names_match_an_existing_installation(): void
    {
        $files = [
            '2014_10_12_000000_create_users_table.php',
            '2014_10_12_100000_create_password_reset_tokens_table.php',
            '2019_08_19_000000_create_failed_jobs_table.php',
            '2019_12_14_000001_create_personal_access_tokens_table.php',
        ];
        $repository = app('migration.repository');
        $repository->createRepository();

        foreach ($files as $file) {
            (require database_path('migrations/'.$file))->up();
            $repository->log(pathinfo($file, PATHINFO_FILENAME), 1);
        }
        $user = User::factory()->create();
        $this->baseline()->up();
        DB::table('students')->insert(['name' => 'Existing student']);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        $this->assertSame($user->email, User::findOrFail($user->id)->email);
        $this->assertSame('Existing student', DB::table('students')->value('name'));
        foreach ($files as $file) {
            $this->assertSame(1, DB::table('migrations')->where('migration', pathinfo($file, PATHINFO_FILENAME))->value('batch'));
        }
    }

    public function test_fresh_schema_supports_auth_tokens_and_the_database_queue(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        $user = User::factory()->create();
        $token = $user->createToken('migration-test');
        $this->assertNotEmpty($token->plainTextToken);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $user->id, 'name' => 'migration-test']);

        config(['queue.connections.database.connection' => 'sqlite']);
        Queue::connection('database')->pushRaw('{}', 'migration-test');
        $this->assertSame(1, Queue::connection('database')->size('migration-test'));
    }

    private function baseline(): \Illuminate\Database\Migrations\Migration
    {
        return require database_path('migrations/2025_01_01_000000_restore_site_tables.php');
    }
}
