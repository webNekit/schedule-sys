<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Group;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class ScheduleAudit extends Command
{
    protected $signature = 'schedule:audit {--vid= : Version ID to audit}
                            {--fix : Automatically fix detectable issues}';

    protected $description = 'Аудит расписания: проверка перегрузок, параллелей преподавателей и двойных занятий в аудиториях';

    public function handle(): int
    {
        $versionId = $this->option('vid');
        $shouldFix = $this->option('fix');

        if ($versionId) {
            $this->auditVersion((int) $versionId, $shouldFix);
        } else {
            $this->auditAllVersions($shouldFix);
        }

        return Command::SUCCESS;
    }

    private function auditVersion(int $versionId, bool $shouldFix): void
    {
        $version = ScheduleVersion::findOrFail($versionId);
        $this->info("=== Аудит версии #{$versionId} ===");
        $this->line("Дата: {$version->date_from} → {$version->date_to}");
        $this->line('');

        $lessons = ScheduleLesson::where('version_id', $versionId)
            ->where('status', '!=', 'cancelled')
            ->with(['group', 'teacher', 'room'])
            ->get();

        $serviceMarkerCount = $lessons->filter(fn (ScheduleLesson $lesson): bool => $lesson->isServiceMarker())->count();
        $lessons = $lessons->reject(fn (ScheduleLesson $lesson): bool => $lesson->isServiceMarker())->values();

        if ($serviceMarkerCount > 0) {
            $this->error("⚠️  НЕЗАПОЛНЕННЫЕ МАРКЕРЫ ПРАКТИКИ: {$serviceMarkerCount}");
            $this->line('    Проверьте привязку практики к дисциплине и преподавателю в учебном плане.');
            $this->line('');
        }

        // 1. Проверка перегрузки групп (>36 часов/неделю)
        $groupOverloads = $this->checkGroupOverloads($lessons);
        if (! empty($groupOverloads)) {
            $this->error('⚠️  ПЕРЕГРУЗКА ГРУПП (максимум 36 часов/неделю):');
            foreach ($groupOverloads as $overload) {
                $this->error("  - Группа {$overload['group_name']}: {$overload['hours']} ч/неделю (превышение на {$overload['excess']} ч)");
                $this->line("    Даты: {$overload['dates']}");
            }
            $this->line('');
        } else {
            $this->info('✅ Группы: нет перегрузок');
        }

        // 2. Проверка параллелей преподавателей
        $teacherParallels = $this->checkTeacherParallels($lessons);
        if (! empty($teacherParallels)) {
            $this->error('⚠️  ПАРАЛЛЕЛИ ПРЕПОДАВАТЕЛЕЙ (преподаватель в двух местах одновременно):');
            foreach ($teacherParallels as $parallel) {
                $this->error("  - Преподаватель {$parallel['teacher_name']}");
                $this->line("    {$parallel['date']}, {$parallel['lesson_number']}-я пара");
                $this->line("    Группы: {$parallel['groups']}");
                $this->line("    Аудитории: {$parallel['rooms']}");
            }
            $this->line('');
        } else {
            $this->info('✅ Преподаватели: нет параллелей');
        }

        // 3. Проверка двойных занятий в аудиториях
        $roomOverlaps = $this->checkRoomOverlaps($lessons);
        if (! empty($roomOverlaps)) {
            $this->error('⚠️  ДВОЙНЫЕ ЗАНЯТИЯ В АУДИТОРИЯХ (две+ группы в одном кабинете):');
            foreach ($roomOverlaps as $overlap) {
                $this->error("  - Аудитория {$overlap['room_number']}");
                $this->line("    {$overlap['date']}, {$overlap['lesson_number']}-я пара");
                $this->line("    Группы: {$overlap['groups']}");
            }
            $this->line('');
        } else {
            $this->info('✅ Аудитории: нет двойных занятий');
        }

        // Итого
        $totalIssues = $serviceMarkerCount + count($groupOverloads) + count($teacherParallels) + count($roomOverlaps);
        if ($totalIssues === 0) {
            $this->info('🎉 Расписание корректно! Конфликтов не обнаружено.');
        } else {
            $this->warn("⚠️  Всего проблем: {$totalIssues}");
            if ($shouldFix) {
                $this->info('🔧 Запуск автоисправления...');
                $this->autoFixIssues($versionId, $groupOverloads, $teacherParallels, $roomOverlaps);
            }
        }
    }

    private function auditAllVersions(bool $shouldFix): void
    {
        $versions = ScheduleVersion::orderBy('created_at', 'desc')->limit(5)->get();

        if ($versions->isEmpty()) {
            $this->warn('Версии расписания не найдены.');

            return;
        }

        foreach ($versions as $version) {
            $this->info(str_repeat('=', 60));
            $this->auditVersion($version->id, $shouldFix);
            $this->line('');
        }
    }

    /**
     * Проверяет превышение нагрузки групп (>36 часов/неделю).
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<int, array<string, mixed>>
     */
    private function checkGroupOverloads(Collection $lessons): array
    {
        $maxHoursPerWeek = 36;
        $maxLessonsPerWeek = $maxHoursPerWeek / 2; // 18 пар

        $grouped = $lessons->groupBy('group_id');
        $overloads = [];

        foreach ($grouped as $groupId => $groupLessons) {
            $group = $groupLessons->first()?->group;
            if (! $group) {
                continue;
            }

            // Группируем по неделям
            $byWeek = $groupLessons->groupBy(fn ($l) => Carbon::parse($l->date)->startOfWeek(Carbon::MONDAY)->format('Y-m-d'));

            foreach ($byWeek as $weekStart => $weekLessons) {
                $count = $weekLessons->count();
                if ($count > $maxLessonsPerWeek) {
                    $hours = $count * 2;
                    $excess = $hours - $maxHoursPerWeek;
                    $dates = $weekLessons->pluck('date')->sort()->join(', ');

                    $overloads[] = [
                        'group_id' => $groupId,
                        'group_name' => $group->name,
                        'hours' => $hours,
                        'excess' => $excess,
                        'week_start' => $weekStart,
                        'dates' => $dates,
                    ];
                }
            }
        }

        return $overloads;
    }

    /**
     * Проверяет параллели преподавателей.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<int, array<string, mixed>>
     */
    private function checkTeacherParallels(Collection $lessons): array
    {
        $parallels = [];

        // Группируем по дате и номеру пары
        $byDateAndSlot = $lessons->groupBy(fn ($l) => $l->date.'_'.$l->lesson_number);

        foreach ($byDateAndSlot as $key => $slotLessons) {
            $parts = explode('_', $key);
            $date = $parts[0];
            $lessonNumber = $parts[1];

            // Группируем по преподавателю
            $byTeacher = $slotLessons->groupBy('teacher_id');

            foreach ($byTeacher as $teacherId => $teacherLessons) {
                if ($teacherLessons->count() <= 1) {
                    continue;
                }

                // Проверяем, действительно ли это разные группы/аудитории
                $uniqueCombos = $teacherLessons->map(fn ($l) => "{$l->group_id}-{$l->room_id}")->unique();
                if ($uniqueCombos->count() > 1) {
                    $teacher = $teacherLessons->first()?->teacher;
                    $groups = $teacherLessons->pluck('group.name')->filter()->join(', ');
                    $rooms = $teacherLessons->pluck('room.number')->filter()->join(', ');

                    $parallels[] = [
                        'teacher_id' => $teacherId,
                        'teacher_name' => $teacher?->short_name ?? 'Unknown',
                        'date' => $date,
                        'lesson_number' => $lessonNumber,
                        'groups' => $groups,
                        'rooms' => $rooms,
                    ];
                }
            }
        }

        return $parallels;
    }

    /**
     * Проверяет двойные занятия в аудиториях.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<int, array<string, mixed>>
     */
    private function checkRoomOverlaps(Collection $lessons): array
    {
        $overlaps = [];

        // Группируем по дате и номеру пары
        $byDateAndSlot = $lessons->groupBy(fn ($l) => $l->date.'_'.$l->lesson_number);

        foreach ($byDateAndSlot as $key => $slotLessons) {
            $parts = explode('_', $key);
            $date = $parts[0];
            $lessonNumber = $parts[1];

            // Группируем по аудитории
            $byRoom = $slotLessons->filter(fn (ScheduleLesson $lesson): bool => (bool) $lesson->room_id)->groupBy('room_id');

            foreach ($byRoom as $roomId => $roomLessons) {
                if ($roomLessons->count() <= 1) {
                    continue;
                }

                // Проверяем, действительно ли это разные группы
                $uniqueGroups = $roomLessons->pluck('group_id')->unique();
                if ($uniqueGroups->count() > 1) {
                    $room = $roomLessons->first()?->room;
                    $groups = $roomLessons->pluck('group.name')->filter()->join(', ');

                    $overlaps[] = [
                        'room_id' => $roomId,
                        'room_number' => $room?->number ?? 'Unknown',
                        'date' => $date,
                        'lesson_number' => $lessonNumber,
                        'groups' => $groups,
                    ];
                }
            }
        }

        return $overlaps;
    }

    /**
     * Автоматическое исправление проблем.
     *
     * @param  array<int, array<string, mixed>>  $groupOverloads
     * @param  array<int, array<string, mixed>>  $teacherParallels
     * @param  array<int, array<string, mixed>>  $roomOverlaps
     */
    private function autoFixIssues(int $versionId, array $groupOverloads, array $teacherParallels, array $roomOverlaps): void
    {
        $fixed = 0;

        // Исправление параллелей преподавателей - перенос на другой слот
        foreach ($teacherParallels as $parallel) {
            $lesson = ScheduleLesson::where('version_id', $versionId)
                ->where('teacher_id', $parallel['teacher_id'])
                ->whereDate('date', $parallel['date'])
                ->where('lesson_number', $parallel['lesson_number'])
                ->where('status', '!=', 'cancelled')
                ->first();

            if ($lesson) {
                $newSlot = $this->findNextFreeSlot($parallel['date'], $lesson->teacher_id, $lesson->group_id, $parallel['lesson_number'], $lesson->id, $versionId);
                if ($newSlot) {
                    $lesson->update(['lesson_number' => $newSlot]);
                    $this->info("  ✓ Перенесён урок (преп. {$parallel['teacher_name']}): {$parallel['lesson_number']}-я → {$newSlot}-я пара");
                    $fixed++;
                }
            }
        }

        // Исправление двойных занятий в аудиториях
        foreach ($roomOverlaps as $overlap) {
            $lesson = ScheduleLesson::where('version_id', $versionId)
                ->where('room_id', $overlap['room_id'])
                ->whereDate('date', $overlap['date'])
                ->where('lesson_number', $overlap['lesson_number'])
                ->where('status', '!=', 'cancelled')
                ->first();

            if ($lesson) {
                // Ищем свободную аудиторию
                $newRoom = $this->findFreeRoom($lesson, $overlap['date'], $overlap['lesson_number'], $versionId);
                if ($newRoom) {
                    $lesson->update(['room_id' => $newRoom->id, 'building_id' => $newRoom->building_id]);
                    $this->info("  ✓ Перенесён урок (группа {$overlap['groups']}): аудитория {$overlap['room_number']} → {$newRoom->number}");
                    $fixed++;
                }
            }
        }

        // Исправление перегрузок групп - перенос на следующую неделю
        foreach ($groupOverloads as $overload) {
            $lessons = ScheduleLesson::where('version_id', $versionId)
                ->where('group_id', $overload['group_id'])
                ->whereDate('date', '>=', $overload['week_start'])
                ->whereDate('date', '<=', Carbon::parse($overload['week_start'])->copy()->endOfWeek(Carbon::SUNDAY)->toDateString())
                ->where('status', '!=', 'cancelled')
                ->orderBy('date')
                ->orderBy('lesson_number')
                ->get();

            $excessCount = count($lessons) - 18; // 18 пар = 36 часов
            if ($excessCount > 0) {
                // Переносим последние excessCount уроков на следующую неделю
                $lessonsToMove = $lessons->skip(count($lessons) - $excessCount);
                foreach ($lessonsToMove as $lesson) {
                    $nextWeekStart = Carbon::parse($overload['week_start'])->copy()->addWeek();
                    $newDate = $nextWeekStart->copy();

                    // Ищем свободный день
                    $maxAttempts = 7;
                    for ($i = 0; $i < $maxAttempts; $i++) {
                        $dayOfWeek = (int) $newDate->format('N');
                        $group = $lesson->group;
                        if ($group && in_array($dayOfWeek, $group->getWorkingDays(), true)) {
                            // Проверяем, свободен ли слот
                            $existing = ScheduleLesson::where('version_id', $versionId)
                                ->where('group_id', $overload['group_id'])
                                ->whereDate('date', $newDate->toDateString())
                                ->where('lesson_number', $lesson->lesson_number)
                                ->where('status', '!=', 'cancelled')
                                ->exists();

                            if (! $existing) {
                                $lesson->update(['date' => $newDate->toDateString()]);
                                $this->info("  ✓ Перенесён урок (группа {$overload['group_name']}): {$lesson->date} → {$newDate->format('Y-m-d')}");
                                $fixed++;
                                break;
                            }
                        }
                        $newDate->addDay();
                    }
                }
            }
        }

        $this->info("Исправлено проблем: {$fixed}");
    }

    /**
     * Находит следующий свободный слот для переноса.
     */
    private function findNextFreeSlot(string $date, ?int $teacherId, int $groupId, int $fromSlot, ?int $excludeLessonId, int $versionId): ?int
    {
        $group = Group::find($groupId);
        if (! $group) {
            return null;
        }

        $allowedSlots = $group->getAllowedLessonNumbersForDay((int) Carbon::parse($date)->format('N'));

        foreach ($allowedSlots as $slot) {
            if ($slot <= $fromSlot) {
                continue;
            }

            // Проверяем конфликты
            $teacherBusy = ScheduleLesson::where('version_id', $versionId)
                ->where('teacher_id', $teacherId)
                ->whereDate('date', $date)
                ->where('lesson_number', $slot)
                ->where('status', '!=', 'cancelled')
                ->when($excludeLessonId, fn ($q) => $q->where('id', '!=', $excludeLessonId))
                ->exists();

            $groupBusy = ScheduleLesson::where('version_id', $versionId)
                ->where('group_id', $groupId)
                ->whereDate('date', $date)
                ->where('lesson_number', $slot)
                ->where('status', '!=', 'cancelled')
                ->when($excludeLessonId, fn ($q) => $q->where('id', '!=', $excludeLessonId))
                ->exists();

            if (! $teacherBusy && ! $groupBusy) {
                return $slot;
            }
        }

        return null;
    }

    /**
     * Находит свободную аудиторию.
     */
    private function findFreeRoom(ScheduleLesson $lesson, string $date, int $lessonNumber, int $versionId): ?Room
    {
        return Room::where('is_active', true)
            ->where('is_available_for_booking', true)
            ->where('capacity', '>=', $lesson->group?->students_count ?? 0)
            ->whereDoesntHave('lessons', fn ($q) => $q
                ->whereDate('date', $date)
                ->where('lesson_number', $lessonNumber)
                ->where('status', '!=', 'cancelled')
                ->where('version_id', $versionId)
            )
            ->first();
    }
}
