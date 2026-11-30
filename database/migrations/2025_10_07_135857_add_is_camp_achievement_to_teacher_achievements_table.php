<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Keep the historical migration name. The column is created with teacher_achievements.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The column belongs to the later create_teacher_achievements_table migration.
    }
};
