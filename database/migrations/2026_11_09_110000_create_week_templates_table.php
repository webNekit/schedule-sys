<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Шаблон недели: удачная неделя расписания (группа → день → пара → дисциплина и преподаватель).
 * Генератор старается повторять его в других неделях (подсказка, не жёсткое правило).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('week_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('source_version_id')->nullable()->constrained('schedule_versions')->nullOnDelete();
            $table->date('week_start');
            $table->json('data');
            $table->unsignedInteger('groups_count')->default(0);
            $table->unsignedInteger('lessons_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('week_templates');
    }
};
