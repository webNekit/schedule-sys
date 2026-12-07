<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            $this->deduplicateExistingCollisions();
            foreach ([
                'CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_subgroup_unique ON schedule_lessons (version_id, group_id, date, lesson_number, subgroup_id) WHERE subgroup_id IS NOT NULL AND deleted_at IS NULL',
                'CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_group_slot_unique ON schedule_lessons (version_id, group_id, date, lesson_number) WHERE subgroup_id IS NULL AND deleted_at IS NULL',
                'CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_teacher_slot_unique ON schedule_lessons (version_id, teacher_id, date, lesson_number) WHERE teacher_id IS NOT NULL AND deleted_at IS NULL',
                'CREATE UNIQUE INDEX IF NOT EXISTS schedule_lessons_room_slot_unique ON schedule_lessons (version_id, room_id, date, lesson_number) WHERE room_id IS NOT NULL AND deleted_at IS NULL',
            ] as $sql) {
                try {
                    DB::statement($sql);
                } catch (Throwable $e) {
                    if (! str_contains($e->getMessage(), 'already exists') && ! str_contains($e->getMessage(), 'duplicate')) {
                        throw $e;
                    }
                }
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach ([
                'CREATE UNIQUE INDEX schedule_lessons_group_subgroup_unique ON schedule_lessons (version_id, group_id, date, lesson_number, subgroup_id)',
                'CREATE UNIQUE INDEX schedule_lessons_teacher_slot_unique ON schedule_lessons (version_id, teacher_id, date, lesson_number)',
                'CREATE UNIQUE INDEX schedule_lessons_room_slot_unique ON schedule_lessons (version_id, room_id, date, lesson_number)',
            ] as $sql) {
                try {
                    DB::statement($sql);
                } catch (Throwable $e) {
                }
            }
        } else {
            Schema::table('schedule_lessons', function ($table) {
                try {
                    $table->unique(['version_id', 'teacher_id', 'date', 'lesson_number'], 'schedule_lessons_teacher_slot_unique');
                } catch (Throwable $e) {
                }
                try {
                    $table->unique(['version_id', 'room_id', 'date', 'lesson_number'], 'schedule_lessons_room_slot_unique');
                } catch (Throwable $e) {
                }
            });
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_subgroup_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_group_slot_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_teacher_slot_unique');
            DB::statement('DROP INDEX IF EXISTS schedule_lessons_room_slot_unique');
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (['schedule_lessons_group_subgroup_unique', 'schedule_lessons_teacher_slot_unique', 'schedule_lessons_room_slot_unique', 'schedule_lessons_group_slot_unique'] as $idx) {
                try {
                    DB::statement("DROP INDEX {$idx} ON schedule_lessons");
                } catch (Throwable $e) {
                }
            }
        } else {
            Schema::table('schedule_lessons', function ($table) {
                foreach (['schedule_lessons_group_subgroup_unique', 'schedule_lessons_group_slot_unique', 'schedule_lessons_teacher_slot_unique', 'schedule_lessons_room_slot_unique'] as $idx) {
                    try {
                        $table->dropUnique($idx);
                    } catch (Throwable $e) {
                    }
                }
            });
        }
    }

    private function deduplicateExistingCollisions(): void
    {
        foreach (['teacher', 'room'] as $field) {
            $col = $field.'_id';
            $dups = DB::table('schedule_lessons')
                ->select('version_id', $col, 'date', 'lesson_number', DB::raw('COUNT(*) as c'))
                ->whereNotNull($col)
                ->whereNull('deleted_at')
                ->groupBy('version_id', $col, 'date', 'lesson_number')
                ->having('c', '>', 1)
                ->get();
            foreach ($dups as $dup) {
                $ids = DB::table('schedule_lessons')
                    ->where('version_id', $dup->version_id)
                    ->where($col, $dup->{$col})
                    ->where('date', $dup->date)
                    ->where('lesson_number', $dup->lesson_number)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->pluck('id');
                $keep = $ids->shift();
                if ($ids->isNotEmpty()) {
                    DB::table('schedule_lessons')->whereIn('id', $ids)->update(['deleted_at' => now()]);
                }
            }
        }
        $dups = DB::table('schedule_lessons')
            ->select('version_id', 'group_id', 'date', 'lesson_number', 'subgroup_id', DB::raw('COUNT(*) as c'))
            ->whereNotNull('subgroup_id')
            ->whereNull('deleted_at')
            ->groupBy('version_id', 'group_id', 'date', 'lesson_number', 'subgroup_id')
            ->having('c', '>', 1)
            ->get();
        foreach ($dups as $dup) {
            $ids = DB::table('schedule_lessons')
                ->where('version_id', $dup->version_id)
                ->where('group_id', $dup->group_id)
                ->where('date', $dup->date)
                ->where('lesson_number', $dup->lesson_number)
                ->where('subgroup_id', $dup->subgroup_id)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('id');
            $ids->shift();
            if ($ids->isNotEmpty()) {
                DB::table('schedule_lessons')->whereIn('id', $ids)->update(['deleted_at' => now()]);
            }
        }
        $dups = DB::table('schedule_lessons')
            ->select('version_id', 'group_id', 'date', 'lesson_number', DB::raw('COUNT(*) as c'))
            ->whereNull('subgroup_id')
            ->whereNull('deleted_at')
            ->groupBy('version_id', 'group_id', 'date', 'lesson_number')
            ->having('c', '>', 1)
            ->get();
        foreach ($dups as $dup) {
            $ids = DB::table('schedule_lessons')
                ->where('version_id', $dup->version_id)
                ->where('group_id', $dup->group_id)
                ->where('date', $dup->date)
                ->where('lesson_number', $dup->lesson_number)
                ->whereNull('subgroup_id')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->pluck('id');
            $ids->shift();
            if ($ids->isNotEmpty()) {
                DB::table('schedule_lessons')->whereIn('id', $ids)->update(['deleted_at' => now()]);
            }
        }
    }
};
