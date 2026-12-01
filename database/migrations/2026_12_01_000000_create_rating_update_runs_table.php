<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rating_update_runs', function (Blueprint $table) {
            $table->id();
            $table->string('source', 20);
            $table->string('status', 20);
            $table->json('types');
            $table->json('results');
            $table->json('skipped_details');
            $table->text('message')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rating_update_runs');
    }
};
