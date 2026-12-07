<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CurriculumSemester;
use App\Models\Group;
use App\Models\HoursTracking;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class AnalyzeWindows extends Command
{
    protected $signature = 'windows:analyze {--group= : Group ID to analyze}
                           {--all : Analyze all groups}';

    protected $description = 'Анализ окон в расписании: причины и рекомендации по заполнению';

    public function handle(): int
    {
        $groupId = $this->option('group');
        $analyzeAll = $this->option('all');

        if ($groupId) {
            $this->analyzeGroup((int) $groupId);
        } elseif ($analyzeAll) {
            $this->analyzeAllGroups();
        } else {
            $this->info('Используйте:');
            $this->info('  php artisan windows:analyze --group=123  — анализ конкретной группы');
            $this->info('  php artisan windows:analyze --all         — анализ всех групп');
        }

        return Command::SUCCESS;
    }

    private function analyzeGroup(int $groupId): void
    {
        $group = Group::find($groupId);
        if (! $group) {
            $this->error("Группа ID {$groupId} не найдена.");

            return;
        }

        $this->info("=== Анализ окон для группы: {$group->name} ===");
        $this->line('');

        $lessons = ScheduleLesson::where('group_id', $groupId)
            ->where('status', '!=', 'cancelled')
            ->where('is_service_marker', false)
            ->orderBy('date')
            ->orderBy('lesson_number')
            ->get();

        if ($lessons->isEmpty()) {
            $this->warn('В расписании нет уроков.');

            return;
        }

        // 1. Находим окна
        $windows = $this->findWindows($lessons);

        if (empty($windows)) {
            $this->info('✅ Окна не найдены! Расписание оптимизировано.');

            return;
        }

        $this->error('⚠️  Найдено окон: '.count($windows));
        $this->line('');

        // 2. Для каждого окна анализируем причины
        foreach ($windows as $index => $window) {
            $this->warn('─── Окно #'.($index + 1).' ───');
            $this->line("Дата: {$window['date']} (".Carbon::parse($window['date'])->locale('ru')->isoFormat('dddd').')');
            $this->line("Между: {$window['from_pair']}-я и {$window['to_pair']}-я пара");
            $this->line("Пропуск: {$window['gap_size']} ".($window['gap_size'] == 1 ? 'пара' : ($window['gap_size'] < 5 ? 'пары' : 'пар')));
            $this->line('');

            // Проверяем доступных преподавателей
            $candidates = $this->findWindowCandidates($group, $window);

            $this->info('Кандидатов для заполнения: '.count($candidates));

            if (empty($candidates)) {
                $this->error('  ❌ НЕТ доступных преподавателей!');
                $this->analyzeRootCause($group, $window, $lessons);
            } else {
                $this->info('  ✅ Есть кандидаты:');
                foreach ($candidates as $candidate) {
                    $status = $candidate['score'] >= 80 ? '⭐' : ($candidate['score'] >= 60 ? '✓' : '○');
                    $this->line("    {$status} {$candidate['teacher_name']}");
                    $this->line("       Дисциплина: {$candidate['discipline_name']}");
                    $this->line("       Осталось часов: {$candidate['remaining_hours']}");
                    $this->line("       Загрузка: {$candidate['weekly_load']}/{$candidate['max_load']} ч/нед");
                    $this->line("       Score: {$candidate['score']}");
                    $this->line('');
                }
            }

            $this->line('');
        }

        // 3. Сводка
        $this->info('═══ СВОДКА ═══');
        $totalWindows = count($windows);
        $fillableWindows = collect($windows)->filter(fn ($w) => ! empty($this->findWindowCandidates($group, $w)))->count();
        $unfillableWindows = $totalWindows - $fillableWindows;

        $this->line("Всего окон: {$totalWindows}");
        $this->line("Заполняемых: {$fillableWindows}");
        $this->line("Незаполняемых (нет препод.): {$unfillableWindows}");
        $this->line('');

        if ($unfillableWindows > 0) {
            $this->error("⚠️  Проблема: нехватка преподавателей для {$unfillableWindows} окон");
            $this->info('Решение:');
            $this->info("  1. Добавьте преподавателей к дисциплинам через 'Преподаватель → Дисциплины'");
            $this->info('  2. Проверьте доступность преподавателей в этот день недели');
            $this->info('  3. Используйте WindowCloser для ручного назначения');
        }
    }

    private function analyzeAllGroups(): void
    {
        $this->info('=== Анализ всех групп ===');
        $this->line('');

        $groups = Group::where('is_active', true)->where('status', 'active')->orderBy('name')->get();

        $summary = [];

        foreach ($groups as $group) {
            $lessons = ScheduleLesson::where('group_id', $group->id)
                ->where('status', '!=', 'cancelled')
                ->get();

            $windows = $this->findWindows($lessons);

            if (! empty($windows)) {
                $summary[] = [
                    'group' => $group->name,
                    'windows' => count($windows),
                    'fillable' => collect($windows)->filter(fn ($w) => ! empty($this->findWindowCandidates($group, $w)))->count(),
                ];
            }
        }

        if (empty($summary)) {
            $this->info('✅ У групп нет окон!');

            return;
        }

        $this->table(
            ['Группа', 'Всего окон', 'Заполняемых'],
            $summary
        );
    }

    /**
     * Находит все окна в расписании.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<int, array<string, mixed>>
     */
    private function findWindows(Collection $lessons): array
    {
        $windows = [];
        $byDate = $lessons->groupBy('date');

        foreach ($byDate as $date => $dayLessons) {
            $numbers = $dayLessons->pluck('lesson_number')->sort()->values()->toArray();

            if (count($numbers) < 2) {
                continue;
            }

            for ($i = 1; $i < count($numbers); $i++) {
                $gap = $numbers[$i] - $numbers[$i - 1];

                if ($gap > 1) {
                    $fillableSlots = [];
                    for ($slot = $numbers[$i - 1] + 1; $slot < $numbers[$i]; $slot++) {
                        $fillableSlots[] = $slot;
                    }

                    $windows[] = [
                        'date' => $date,
                        'from_pair' => $numbers[$i - 1],
                        'to_pair' => $numbers[$i],
                        'gap_size' => $gap - 1,
                        'fillable_slots' => $fillableSlots,
                    ];
                }
            }
        }

        return $windows;
    }

    /**
     * Ищет кандидатов для заполнения окна.
     *
     * @param  array<string, mixed>  $window
     * @return array<int, array<string, mixed>>
     */
    private function findWindowCandidates(Group $group, array $window): array
    {
        $candidates = [];

        foreach ($window['fillable_slots'] as $slot) {
            $slotCandidates = $this->findSlotCandidates($group, $window['date'], $slot);
            $candidates = array_merge($candidates, $slotCandidates);
        }

        // Уникализируем по teacher_id + discipline_id
        $uniqueCandidates = [];
        foreach ($candidates as $candidate) {
            $key = $candidate['teacher_id'].'_'.$candidate['discipline_id'];
            if (! isset($uniqueCandidates[$key]) || $candidate['score'] > $uniqueCandidates[$key]['score']) {
                $uniqueCandidates[$key] = $candidate;
            }
        }

        // Сортируем по score
        uasort($uniqueCandidates, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_values($uniqueCandidates);
    }

    /**
     * Ищет кандидатов для конкретного слота.
     *
     * @return array<int, array<string, mixed>>
     */
    private function findSlotCandidates(Group $group, string $date, int $lessonNumber): array
    {
        $candidates = [];
        $dateObj = Carbon::parse($date);
        $dayOfWeek = (int) $dateObj->format('N');

        // Получаем дисциплины группы
        $disciplines = $group->curriculumPlans()
            ->with('disciplines.semesters')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines)
            ->filter(function ($discipline) use ($group) {
                return $this->getRemainingHours($group, $discipline) > 0;
            });

        foreach ($disciplines as $discipline) {
            $teachers = $discipline->teacherDisciplines()
                ->where(function ($q) use ($group) {
                    $q->where('group_id', $group->id)->orWhereNull('group_id');
                })
                ->with('teacher')
                ->get()
                ->pluck('teacher')
                ->filter();

            foreach ($teachers as $teacher) {
                // Проверяем доступность
                if (! $teacher->isAvailableOn($dateObj, $lessonNumber)) {
                    continue;
                }

                // Проверяем, работает ли в этот день
                if (! $this->teacherWorksThisDay($teacher, $dayOfWeek)) {
                    continue;
                }

                // Проверяем конфликты
                if ($this->hasTeacherConflict($teacher->id, $group->id, $date, $lessonNumber)) {
                    continue;
                }

                // Рассчитываем score
                $score = $this->calculateScore($teacher, $group, $date, $lessonNumber);

                $candidates[] = [
                    'teacher_id' => $teacher->id,
                    'teacher_name' => $teacher->short_name,
                    'discipline_id' => $discipline->id,
                    'discipline_name' => $discipline->display_name,
                    'remaining_hours' => $this->getRemainingHours($group, $discipline),
                    'weekly_load' => $this->getTeacherWeeklyLoad($teacher),
                    'max_load' => $teacher->max_hours_per_week,
                    'score' => $score,
                ];
            }
        }

        return $candidates;
    }

    /**
     * Анализирует корневую причину окна.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @param  array<string, mixed>  $window
     */
    private function analyzeRootCause(Group $group, array $window, Collection $lessons): void
    {
        $this->error('  Корневой анализ:');

        // 1. Проверяем, есть ли вообще преподаватели по дисциплинам группы
        $totalTeachers = $group->curriculumPlans()
            ->with('disciplines.teacherDisciplises.teacher')
            ->get()
            ->flatMap(fn ($plan) => $plan->disciplines)
            ->flatMap(fn ($disc) => $disc->teacherDisciplines)
            ->pluck('teacher')
            ->filter()
            ->unique();

        if ($totalTeachers->isEmpty()) {
            $this->error('    ❌ Нет назначенных преподавателей ни по одной дисциплине группы!');
            $this->info('    Решение: Добавьте преподавателей в учебный план');

            return;
        }

        $this->line("    ✓ Преподаватели есть: {$totalTeachers->count()} уникальных");

        // 2. Проверяем доступность преподавателей в этот день
        $dayOfWeek = (int) Carbon::parse($window['date'])->format('N');
        $availableTeachers = $totalTeachers->filter(fn ($t) => $this->teacherWorksThisDay($t, $dayOfWeek));

        if ($availableTeachers->isEmpty()) {
            $this->error('    ❌ Нет преподавателей, работающих в этот день недели!');
            $this->info('    Решение: Добавьте преподавателям рабочий день '.$this->getDayName($dayOfWeek));

            return;
        }

        $this->line("    ✓ Доступны в этот день: {$availableTeachers->count()}");

        // 3. Проверяем загрузку преподавателей
        $underloadedTeachers = $availableTeachers->filter(function ($teacher) {
            return $this->getTeacherWeeklyLoad($teacher) < ($teacher->max_hours_per_week ?? 36) - 4;
        });

        if ($underloadedTeachers->isEmpty()) {
            $this->error('    ❌ Все преподаватели перегружены в эту неделю!');
            $this->info('    Решение: Перераспределите часы или добавьте помощников');

            return;
        }

        $this->line("    ✓ Есть свободные преподаватели: {$underloadedTeachers->count()}");

        // 4. Проблема в аудиториях
        $this->warn('    ⚠️  Возможная проблема: нет свободных аудиторий');
        $this->info('    Решение: Проверьте доступность кабинетов');
    }

    private function teacherWorksThisDay(Teacher $teacher, int $dayOfWeek): bool
    {
        $availableDays = $teacher->available_days ?? [1, 2, 3, 4, 5, 6];

        return in_array($dayOfWeek, $availableDays, true);
    }

    private function hasTeacherConflict(int $teacherId, int $groupId, string $date, int $lessonNumber): bool
    {
        // Проверяем конфликты в этой группе
        $inThisGroup = ScheduleLesson::where('group_id', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('teacher_id', $teacherId)
            ->where('status', '!=', 'cancelled')
            ->exists();

        if ($inThisGroup) {
            return true;
        }

        // Проверяем конфликты в других группах
        $inOtherGroups = ScheduleLesson::where('group_id', '!=', $groupId)
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('teacher_id', $teacherId)
            ->where('status', '!=', 'cancelled')
            ->exists();

        return $inOtherGroups;
    }

    private function getRemainingHours(Group $group, $discipline): int
    {
        $currentSemesterNum = $group->getCurrentSemester();

        $totalHours = CurriculumSemester::where('discipline_id', $discipline->id)
            ->where('semester_number', $currentSemesterNum)
            ->sum('hours_total');

        $conductedHours = HoursTracking::where('group_id', $group->id)
            ->where('discipline_id', $discipline->id)
            ->where('semester_id', function ($q) use ($discipline, $currentSemesterNum) {
                $q->select('id')->from('curriculum_semesters')
                    ->where('discipline_id', $discipline->id)
                    ->where('semester_number', $currentSemesterNum);
            })
            ->where('is_cancelled', false)
            ->where('counts_for_group', true)
            ->sum('hours_conducted');

        return max(0, $totalHours - (int) $conductedHours);
    }

    private function getTeacherWeeklyLoad(Teacher $teacher): int
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $weekEnd = Carbon::now()->endOfWeek(Carbon::SUNDAY);

        return ScheduleLesson::where('teacher_id', $teacher->id)
            ->whereDate('date', '>=', $weekStart->toDateString())
            ->whereDate('date', '<=', $weekEnd->toDateString())
            ->where('status', '!=', 'cancelled')
            ->count() * 2;
    }

    private function calculateScore(Teacher $teacher, Group $group, string $date, int $lessonNumber): int
    {
        $score = 50; // Базовый score

        // +20 если преподаватель работает в этот день
        $dayOfWeek = (int) Carbon::parse($date)->format('N');
        if ($this->teacherWorksThisDay($teacher, $dayOfWeek)) {
            $score += 20;
        }

        // +10 если нет конфликтов в других группах
        if (! $this->hasTeacherConflict($teacher->id, $group->id, $date, $lessonNumber)) {
            $score += 10;
        }

        // +10 если не перегружен
        $load = $this->getTeacherWeeklyLoad($teacher);
        $maxLoad = $teacher->max_hours_per_week ?? 36;
        if ($load < $maxLoad - 4) {
            $score += 10;
        }

        return min(100, $score);
    }

    private function getDayName(int $dayOfWeek): string
    {
        $names = [
            1 => 'Понедельник',
            3 => 'Вторник',
            3 => 'Среда',
            4 => 'Четверг',
            5 => 'Пятница',
            6 => 'Суббота',
        ];

        return $names[$dayOfWeek] ?? "День {$dayOfWeek}";
    }
}
