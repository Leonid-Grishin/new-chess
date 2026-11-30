<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->createIfMissing('students', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('photo')->nullable()->default('images/students/default-photo.jpg');
            $table->string('name', 45);
            $table->integer('rating_classic')->nullable()->default(1000);
            $table->integer('rating_rapid')->nullable()->default(1000);
            $table->string('email', 45)->nullable();
            $table->string('telephone', 20)->nullable();
            $table->string('description')->nullable();
            $table->string('parent', 45)->nullable();
            $table->integer('rating_blitz')->nullable()->default(1000);
            $table->string('rating_classic_change_class', 8)->nullable();
            $table->date('birth_date')->nullable();
            $table->integer('fshr_id')->nullable();
            $table->string('rating_rapid_change_class', 8)->nullable();
            $table->string('rating_blitz_change_class', 8)->nullable();
            $table->integer('rating_classic_change')->nullable();
            $table->integer('rating_rapid_change')->nullable();
            $table->integer('rating_blitz_change')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->softDeletes();
        });

        $this->createIfMissing('news', function (Blueprint $table) {
            $table->integer('id', true);
            $table->date('date')->nullable();
            $table->string('title')->nullable();
            $table->string('image');
            $table->string('link', 90);
            $table->timestamps();
        });

        $this->createIfMissing('requests', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('name', 45);
            $table->string('phone', 45);
            $table->boolean('agreement')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        $this->createIfMissing('reviews', function (Blueprint $table) {
            $table->integer('id', true);
            $table->string('name')->nullable();
            $table->string('poster')->nullable();
            $table->string('video')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();
        });

        $this->createIfMissing('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $this->createIfMissing('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        // These tables may predate Laravel's migration history. Keep their data on rollback.
    }

    private function createIfMissing(string $name, Closure $definition): void
    {
        if (!Schema::hasTable($name)) {
            Schema::create($name, $definition);
        }
    }
};
