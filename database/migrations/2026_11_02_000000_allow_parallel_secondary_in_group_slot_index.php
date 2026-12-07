<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Параллельные занятия (например, иностранный язык в двух подгруппах у двух преподавателей)
 * — это несколько пар одной группы в один слот: основная + вторичные (is_parallel_secondary = 1).
 * Индекс «одна пара у группы в слот» теперь распространяется только на основные пары.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_slot_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_slot_unique ON schedule_lessons (version_id, group_id, date, lesson_number) WHERE subgroup_id IS NULL AND deleted_at IS NULL AND is_parallel_secondary = 0');
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_slot_unique');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_slot_unique ON schedule_lessons (version_id, group_id, date, lesson_number) WHERE subgroup_id IS NULL AND deleted_at IS NULL');
    }
};
