<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Рабочий график» (Справочники): именованные сетки «дни × пары». Рабочие дни и пары
 * по-прежнему хранятся у преподавателя (working_days / working_lesson_numbers) — график
 * объединяет преподавателей с одинаковой сеткой (pattern_key).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('pattern');
            $table->string('pattern_key')->unique();
            $table->string('color', 20)->default('indigo');
            $table->boolean('auto_name')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_schedules');
    }
};
