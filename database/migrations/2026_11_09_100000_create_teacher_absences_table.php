<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Отсутствие преподавателя на период (болезнь, командировка, отпуск) — для замен
 * («Поиск замен» → «Отсутствие преподавателя»). Плюс уникальные индексы пар не учитывают
 * отменённые пары: иначе замена в опубликованном расписании (отмена + новая пара в той же
 * ячейке) упиралась в индекс.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('teacher_absences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->date('date_from');
            $table->date('date_to');
            $table->string('reason', 30)->default('illness');
            $table->string('note')->nullable();
            $table->foreignId('teacher_unavailability_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['teacher_id', 'date_from']);
        });

        if (in_array(DB::getDriverName(), ['sqlite', 'pgsql'], true)) {
            $false = DB::getDriverName() === 'pgsql' ? 'false' : '0';
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_slot_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_subgroup_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_teacher_slot_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_room_slot_unique');
            DB::statement("CREATE UNIQUE INDEX schedule_lessons_group_slot_unique ON schedule_lessons (version_id, group_id, date, lesson_number) WHERE subgroup_id IS NULL AND deleted_at IS NULL AND is_parallel_secondary = {$false} AND status != 'cancelled'");
            DB::statement("CREATE UNIQUE INDEX schedule_lessons_group_subgroup_unique ON schedule_lessons (version_id, group_id, date, lesson_number, subgroup_id) WHERE subgroup_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
            DB::statement("CREATE UNIQUE INDEX schedule_lessons_teacher_slot_unique ON schedule_lessons (version_id, teacher_id, date, lesson_number) WHERE teacher_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
            DB::statement("CREATE UNIQUE INDEX schedule_lessons_room_slot_unique ON schedule_lessons (version_id, room_id, date, lesson_number) WHERE room_id IS NOT NULL AND deleted_at IS NULL AND status != 'cancelled'");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_absences');
    }
};
