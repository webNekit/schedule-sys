<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Корпус преподавателя по дням недели: в этот день — только эти корпуса и не больше N пар.
 * Рабочие дни и пары по дням остаются в teachers.working_days / working_lesson_numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_day_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained('teachers')->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');
            $table->json('building_ids')->nullable();
            $table->unsignedTinyInteger('max_pairs')->nullable();
            $table->timestamps();
            $table->unique(['teacher_id', 'weekday']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_day_rules');
    }
};
