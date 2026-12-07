<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Шаблон недели — ручная расстановка без дат: группа × день недели × пара → дисциплина,
 * преподаватель, кабинет, корпус (ин. язык — по строке на подгруппу). Генератор ставит
 * эти пары строго в каждую неделю периода (schedule_lessons.is_pinned) и досоставляет
 * только пустые места. Прежний шаблон-подсказка (week_templates.data) убран.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('week_template_lessons');
        Schema::dropIfExists('week_templates');

        Schema::create('week_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('week_start')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('week_template_lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('week_template_id')->constrained('week_templates')->cascadeOnDelete();
            $table->foreignId('group_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->unsignedTinyInteger('lesson_number');
            $table->foreignId('subgroup_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('discipline_id')->constrained('curriculum_disciplines')->cascadeOnDelete();
            $table->foreignId('teacher_id')->nullable()->constrained('teachers')->nullOnDelete();
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->nullOnDelete();
            $table->timestamps();
            $table->index(['week_template_id', 'day_of_week', 'lesson_number'], 'wtl_slot_index');
        });

        if (! Schema::hasColumn('schedule_lessons', 'is_pinned')) {
            Schema::table('schedule_lessons', function (Blueprint $table) {
                $table->boolean('is_pinned')->default(false)->after('is_distance');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('week_template_lessons');
        if (Schema::hasColumn('schedule_lessons', 'is_pinned')) {
            Schema::table('schedule_lessons', function (Blueprint $table) {
                $table->dropColumn('is_pinned');
            });
        }
    }
};
