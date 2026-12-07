<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Пара «д/о» (дистанционно): ставится без кабинета, когда в корпусе группы
 * на эту пару не осталось свободных аудиторий.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedule_lessons', function (Blueprint $table) {
            $table->boolean('is_distance')->default(false)->after('is_parallel_secondary');
        });
    }

    public function down(): void
    {
        Schema::table('schedule_lessons', function (Blueprint $table) {
            $table->dropColumn('is_distance');
        });
    }
};
