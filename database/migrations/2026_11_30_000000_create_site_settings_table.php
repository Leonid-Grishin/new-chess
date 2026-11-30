<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_settings', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 50);
            $table->timestamps();
        });

        $phone = Schema::hasTable('addresses')
            ? DB::table('addresses')->whereNotNull('phone')->where('phone', '!=', '')->orderBy('id')->value('phone')
            : null;

        DB::table('site_settings')->insert([
            'id' => 1,
            'phone' => $phone ?: '+7 (902) 202-71-48',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('site_settings');
    }
};
