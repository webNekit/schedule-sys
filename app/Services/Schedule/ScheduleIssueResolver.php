<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Group;
use App\Models\ScheduleLesson;
use App\Models\TeacherDiscipline;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Последний проход доработки: убирает у преподавателей окна, дни с одной парой (даже «д/о»)
 * и «д/о» между очными парами переносами и обменами их же пар.
 *
 * Для каждой такой проблемы перебираются переносы пар этого преподавателя (и замена дисциплины
 * его пары этого дня на дисциплину группы, чей преподаватель в этот день уже работает) (сначала в тот же
 * день — «пусть он же и дальше работает»: пара после окна переезжает в окно, пара группы
 * из окна меняется с ней местами; затем в другие дни недели). Каждый вариант проверяется
 * MovePlanner — теми же правилами, что и ручная правка (окна и минимум пар у групп, смены,
 * корпуса и переезд в обед, кабинеты, кабинет 1 курса, «д/о» в конце дня группы). Берётся
 * вариант, который исправляет эту проблему, не добавляет ошибок у групп (окна, минимум пар,
 * смена, «д/о» в конце дня, корпуса, занятость) и в сумме даёт меньше проблем, чем было:
 * новое окно / одна пара у другого преподавателя допустимы, только если исправляется больше. Повторяется, пока есть улучшения (с ограничением по времени).
 */
final class ScheduleIssueResolver
{
    /** Проблемы преподавателя, которые решаются переносом его пар (ключи issues MovePlanner). */
    private const TARGETS = ['tw', 't0', 'tm', 't1'];

    public int $lastFixed = 0;

    public int $lastLeft = 0;

    public function __construct(private ScheduleMutationService $mutator) {}

    public function resolve(int $versionId, int $maxSeconds = 150): int
    {
        $this->lastFixed = 0;
        $this->lastLeft = 0;
        $started = microtime(true);
        $weeks = ScheduleLesson::where('version_id', $versionId)->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->startOfWeek()->format('Y-m-d'))->unique()->values();

        foreach ($weeks as $weekStart) {
            $unfixable = [];
            for ($iteration = 0; $iteration < 120; $iteration++) {
                if (microtime(true) - $started > $maxSeconds) {
                    break 2;
                }
                $targets = $this->targets($versionId, $weekStart, $unfixable);
                if (! $targets) {
                    break;
                }
                $applied = false;
                foreach ($targets as $issue) {
                    if (microtime(true) - $started > $maxSeconds) {
                        break 3;
                    }
                    $plan = $this->bestPlan($versionId, $weekStart, $issue);
                    if (! $plan) {
                        if (str_starts_with($issue['issue'], 't0|') && $this->swapThenSecond($versionId, $issue)) {
                            $this->lastFixed++;
                            $applied = true;
                            break;
                        }
                        $unfixable[$issue['issue']] = true;

                        continue;
                    }
                    if ($this->apply($versionId, $plan)) {
                        $this->lastFixed++;
                        $applied = true;
                        break; // состояние изменилось — пересчитать проблемы
                    }
                    $unfixable[$issue['issue']] = true;
                }
                if (! $applied) {
                    break;
                }
            }
            $this->lastLeft += count($this->targets($versionId, $weekStart, []));
        }

        return $this->lastFixed;
    }

    /**
     * Проблемы преподавателей недели: сначала ошибки, потом предупреждения.
     *
     * @param  array<string, bool>  $skip
     * @return array<int, array<string, mixed>>
     */
    private function targets(int $versionId, string $weekStart, array $skip): array
    {
        $list = app()->make(MovePlanner::class)->problemMap($versionId, $weekStart)['list'];
        $targets = array_values(array_filter($list, fn ($i) => isset($i['issue'])
            && in_array(explode('|', $i['issue'])[0], self::TARGETS, true) && ! isset($skip[$i['issue']])));
        usort($targets, fn ($a, $b) => ($a['level'] === 'bad' ? 0 : 1) <=> ($b['level'] === 'bad' ? 0 : 1));

        return $targets;
    }

    /**
     * Лучший перенос пары преподавателя, который исправляет проблему.
     *
     * @param  array<string, mixed>  $issue
     * @return array<string, mixed>|null
     */
    private function bestPlan(int $versionId, string $weekStart, array $issue): ?array
    {
        [, $teacherId, $date] = explode('|', $issue['issue']);
        $weekEnd = Carbon::parse($weekStart)->addDays(6)->format('Y-m-d');
        $lessons = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('teacher_id', (int) $teacherId)
            ->whereDate('date', '>=', $weekStart)->whereDate('date', '<=', $weekEnd)->where('status', '!=', 'cancelled')->get()
            ->reject(fn ($l) => in_array($l->discipline?->category, ['pe', 'practice', 'exam'], true));
        $planner = app()->make(MovePlanner::class);
        $days = [];
        for ($d = 0; $d < 6; $d++) {
            $days[] = Carbon::parse($weekStart)->addDays($d)->format('Y-m-d');
        }

        // Пары преподавателя по дням — для выбора осмысленных ячеек.
        $teacherSlots = [];
        foreach ($lessons as $l) {
            $teacherSlots[Carbon::parse($l->date)->format('Y-m-d')][] = (int) $l->lesson_number;
        }
        $near = function (string $day) use (&$teacherSlots): array {
            $slots = $teacherSlots[$day] ?? [];
            if (! $slots) {
                return [];
            }

            return array_values(array_filter(range(min($slots) - 1, max($slots) + 1), fn ($n) => $n >= 1 && $n <= 7));
        };
        $kind = explode('|', $issue['issue'])[0];

        $best = null;
        foreach ($lessons as $lesson) {
            $lessonDate = Carbon::parse($lesson->date)->format('Y-m-d');
            // Пары этого дня — в любую пару этого дня и (для одиночной пары / «д/о») рядом с парами
            // преподавателя в другие дни; пары других дней — в окно и по краям этого дня.
            $cells = [];
            if ($lessonDate === $date) {
                foreach (range(1, 7) as $n) {
                    $cells[] = [$date, $n];
                }
                if ($kind !== 'tw') {
                    foreach ($days as $other) {
                        if ($other !== $date) {
                            foreach ($near($other) as $n) {
                                $cells[] = [$other, $n];
                            }
                        }
                    }
                }
            } else {
                foreach ($near($date) as $n) {
                    $cells[] = [$date, $n];
                }
            }
            foreach ($cells as [$target, $slot]) {
                if ($target === $lessonDate && $slot === (int) $lesson->lesson_number) {
                    continue;
                }
                $plan = $planner->plan($lesson->id, ['type' => 'move', 'date' => $target, 'slot' => $slot]);
                if (empty($plan['operations'])) {
                    continue;
                }
                $messages = collect($plan['messages']);
                $fixed = $messages->where('level', 'good')->filter(fn ($m) => isset($m['key']) && $this->isTarget($m['key']));
                if (! $fixed->contains(fn ($m) => $m['key'] === $issue['issue'])) {
                    continue;
                }
                // Новые ошибки допустимы только «преподавательские» (окно, одна пара, «д/о»
                // вперемешку) — и только если в сумме проблем станет меньше.
                $newBad = $messages->where('level', 'bad');
                if ($newBad->contains(fn ($m) => ! in_array(explode('|', (string) ($m['key'] ?? 'x'))[0], self::TARGETS, true))) {
                    continue;
                }
                $gain = $fixed->sum(fn ($m) => ($m['was'] ?? 'bad') === 'bad' ? 1 : 0.5) - $newBad->count() - 0.5 * $messages->where('level', 'warn')->count();
                if ($gain <= 0) {
                    continue;
                }
                $score = [-$gain, $target === $date ? 0 : 1, count($plan['operations'])];
                if ($best === null || $score < $best['score']) {
                    $best = ['plan' => $plan, 'score' => $score];
                }
            }
        }

        // Замена дисциплины пары этого дня на дисциплину группы, чей преподаватель уже работает
        // в этот день: «д/о»-хвост, поставленный ради минимума пар группы, уходит к тому, кто и так
        // в этот день ведёт пары (как вкладка «Замена» в ручной правке).
        if (in_array($kind, ['t0', 'tw', 't1'], true)) {
            foreach ($lessons as $lesson) {
                if (Carbon::parse($lesson->date)->format('Y-m-d') !== $date) {
                    continue;
                }
                foreach ($planner->replaceOptions($lesson->id) as $option) {
                    if (($option['remaining'] ?? 0) <= 0) {
                        continue;
                    }
                    $messages = collect($option['messages']);
                    $fixed = $messages->where('level', 'good')->filter(fn ($m) => isset($m['key']) && $this->isTarget($m['key']));
                    if (! $fixed->contains(fn ($m) => $m['key'] === $issue['issue'])) {
                        continue;
                    }
                    $newBad = $messages->where('level', 'bad');
                    if ($newBad->contains(fn ($m) => ! in_array(explode('|', (string) ($m['key'] ?? 'x'))[0], self::TARGETS, true))) {
                        continue;
                    }
                    $gain = $fixed->sum(fn ($m) => ($m['was'] ?? 'bad') === 'bad' ? 1 : 0.5) - $newBad->count() - 0.5 * $messages->where('level', 'warn')->count();
                    if ($gain <= 0) {
                        continue;
                    }
                    // При равной пользе перенос лучше замены (часы дисциплины не сдвигаются).
                    $score = [-$gain, 1, 2];
                    if ($best === null || $score < $best['score']) {
                        // В списке вариантов нет операций — строим план замены для сохранения.
                        $plan = $planner->planReplaceLesson($lesson->id, (int) $option['discipline_id'], (int) $option['teacher_id']);
                        if (! empty($plan['operations']) && $plan['status'] !== 'bad') {
                            $plan['title'] = 'замена: '.$plan['title'];
                            $best = ['plan' => $plan, 'score' => $score];
                        }
                    }
                }
            }
        }

        // Одна пара за день: вторая пара этого же преподавателя у той же группы рядом.
        if ($kind === 't0') {
            $second = $this->secondPairPlan($versionId, (int) $teacherId, $date, $issue['issue'], $lessons, $planner);
            if ($second && ($best === null || $second['score'] < $best['score'])) {
                $best = $second;
            }
        }

        // Окно: поставить в него пару этого же преподавателя — заменой чужой пары у группы, которую
        // он ведёт, или добавлением пары группе, у которой эта пара свободна (без окон у группы).
        if ($kind === 'tw') {
            $daySlots = $teacherSlots[$date] ?? [];
            $gaps = $daySlots ? array_values(array_diff(range(min($daySlots), max($daySlots)), $daySlots)) : [];
            $groupIds = TeacherDiscipline::where('teacher_id', (int) $teacherId)->whereNotNull('group_id')->pluck('group_id')->map(fn ($id) => (int) $id)->unique();
            foreach ($gaps as $gap) {
                foreach ($groupIds as $groupId) {
                    $occupant = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('group_id', $groupId)
                        ->whereDate('date', $date)->where('lesson_number', $gap)->where('status', '!=', 'cancelled')->first();
                    if ($occupant && in_array($occupant->discipline?->category, ['pe', 'practice', 'exam'], true)) {
                        continue;
                    }
                    $options = $occupant
                        ? $planner->replaceOptions($occupant->id)
                        : $planner->addOptions($versionId, $groupId, $date, $gap);
                    foreach ($options as $option) {
                        if ((int) ($option['teacher_id'] ?? 0) !== (int) $teacherId || ($option['remaining'] ?? 0) <= 0) {
                            continue;
                        }
                        $gain = $this->gain($option, $issue['issue']);
                        if ($gain === null) {
                            continue;
                        }
                        $score = [-$gain, 1, $occupant ? 2 : 3];
                        if ($best === null || $score < $best['score']) {
                            $plan = $occupant
                                ? $planner->planReplaceLesson($occupant->id, (int) $option['discipline_id'], (int) $teacherId)
                                : $planner->planAddLesson($versionId, $groupId, $date, $gap, (int) $option['discipline_id'], (int) $teacherId);
                            if (! empty($plan['operations']) && $plan['status'] !== 'bad') {
                                $plan['title'] = ($occupant ? 'замена: ' : 'добавлена пара: ').$plan['title'];
                                $best = ['plan' => $plan, 'score' => $score];
                            }
                        }
                    }
                }
            }
        }

        return $best['plan'] ?? null;
    }

    /**
     * Вторая пара этого же преподавателя у той же группы рядом с его единственной парой дня
     * («пусть отведёт 2 свои пары у одной группы»): ячейка рядом свободна, часы дисциплины
     * есть, недельный лимит преподавателя не превышается; сверх 36 ч у группы — только если
     * можно убрать крайнюю пару в другом длинном дне группы.
     *
     * @param  iterable<int, ScheduleLesson>  $lessons
     * @return array{plan: array<string, mixed>, score: array<int, int|float>}|null
     */
    private function secondPairPlan(int $versionId, int $teacherId, string $date, string $issueKey, iterable $lessons, MovePlanner $planner): ?array
    {
        $best = null;
        foreach ($lessons as $lesson) {
            if (Carbon::parse($lesson->date)->format('Y-m-d') !== $date) {
                continue;
            }
            foreach ([(int) $lesson->lesson_number + 1, (int) $lesson->lesson_number - 1] as $slot) {
                if ($slot < 1 || $slot > 7) {
                    continue;
                }
                $busy = ScheduleLesson::where('version_id', $versionId)->where('group_id', $lesson->group_id)
                    ->whereDate('date', $date)->where('lesson_number', $slot)->where('status', '!=', 'cancelled')->exists();
                if ($busy) {
                    continue;
                }
                // Сверх 36 ч в неделю у группы нельзя: вторая пара — только если в недельном
                // лимите группы есть место или можно убрать крайнюю пару в другом длинном дне.
                $group = Group::find($lesson->group_id);
                $enforcer = app(GroupMinPairsEnforcer::class);
                $needsTrim = ! $enforcer->groupHasWeekCapacity($group, $date, $versionId);
                if ($needsTrim && ! $enforcer->trimWeek($group, $date, $versionId, dryRun: true)) {
                    continue;
                }
                foreach ($planner->addOptions($versionId, (int) $lesson->group_id, $date, $slot) as $option) {
                    if ((int) ($option['teacher_id'] ?? 0) !== $teacherId || ($option['remaining'] ?? 0) <= 0) {
                        continue;
                    }
                    // Недельный лимит часов преподавателя не превышаем.
                    if (collect($option['messages'] ?? [])->contains(fn ($m) => $m['level'] !== 'good' && str_starts_with((string) ($m['key'] ?? ''), 'tH|'))) {
                        continue;
                    }
                    if ($needsTrim) {
                        // Предупреждение о 36 ч уйдёт после удаления пары в другом дне.
                        $option['messages'] = array_values(array_filter($option['messages'] ?? [], fn ($m) => ! str_starts_with((string) ($m['key'] ?? ''), 'gW|')));
                    }
                    $gain = $this->gain($option, $issueKey);
                    if ($gain === null) {
                        continue;
                    }
                    // Своя же дисциплина пары — сдвоенная пара, это лучше всего.
                    $score = [-$gain, 1, (int) $option['discipline_id'] === (int) $lesson->discipline_id ? 1 : 2];
                    if ($best === null || $score < $best['score']) {
                        $plan = $planner->planAddLesson($versionId, (int) $lesson->group_id, $date, $slot, (int) $option['discipline_id'], $teacherId);
                        if (! empty($plan['operations']) && $plan['status'] !== 'bad') {
                            $plan['title'] = 'вторая пара: '.$plan['title'];
                            $plan['trim'] = $needsTrim ? ['group_id' => (int) $lesson->group_id, 'date' => $date] : null;
                            $best = ['plan' => $plan, 'score' => $score];
                        }
                    }
                }
            }
        }

        return $best;
    }

    /**
     * Одна пара за день, а рядом у группы ячейки заняты: меняем эту пару местами с крайней
     * парой дня группы и ставим вторую пару рядом. Не вышло — обмен отменяется.
     *
     * @param  array<string, mixed>  $issue
     */
    private function swapThenSecond(int $versionId, array $issue): bool
    {
        [, $teacherId, $date] = explode('|', $issue['issue']);
        $teacherId = (int) $teacherId;
        $lesson = ScheduleLesson::with('discipline')->where('version_id', $versionId)->where('teacher_id', $teacherId)
            ->whereDate('date', $date)->where('status', '!=', 'cancelled')->get();
        if ($lesson->count() !== 1 || in_array($lesson->first()->discipline?->category, ['pe', 'practice', 'exam'], true)) {
            return false;
        }
        $lesson = $lesson->first();
        $from = (int) $lesson->lesson_number;
        $slots = ScheduleLesson::where('version_id', $versionId)->where('group_id', $lesson->group_id)->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')->pluck('lesson_number')->map(fn ($n) => (int) $n)->unique()->sort()->values();

        foreach (array_unique([$slots->max(), $slots->min()]) as $edge) {
            if ($edge === $from) {
                continue;
            }
            $planner = app()->make(MovePlanner::class);
            $swap = $planner->plan($lesson->id, ['type' => 'move', 'date' => $date, 'slot' => $edge]);
            if (empty($swap['operations']) || collect($swap['messages'])->contains(fn ($m) => $m['level'] === 'bad'
                && ($m['key'] ?? '') !== $issue['issue'])) {
                continue;
            }
            if (! $this->apply($versionId, $swap)) {
                continue;
            }
            $planner = app()->make(MovePlanner::class);
            $moved = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacherId)->whereDate('date', $date)->get();
            $second = $this->secondPairPlan($versionId, $teacherId, $date, $issue['issue'], $moved, $planner);
            if ($second && $this->apply($versionId, $second['plan'])) {
                return true;
            }
            // Отмена обмена.
            $back = app()->make(MovePlanner::class)->plan($lesson->id, ['type' => 'move', 'date' => $date, 'slot' => $from]);
            if (! empty($back['operations'])) {
                $this->apply($versionId, $back);
            }
        }

        return false;
    }

    /**
     * Польза варианта: исправленные проблемы преподавателей (ошибка = 1, предупреждение = 0,5)
     * минус новые; null — вариант не исправляет нужную проблему или ломает правила групп.
     *
     * @param  array<string, mixed>  $plan
     */
    private function gain(array $plan, string $issueKey): ?float
    {
        $messages = collect($plan['messages'] ?? []);
        $fixed = $messages->where('level', 'good')->filter(fn ($m) => isset($m['key']) && $this->isTarget($m['key']));
        if (! $fixed->contains(fn ($m) => $m['key'] === $issueKey)) {
            return null;
        }
        $newBad = $messages->where('level', 'bad');
        if ($newBad->contains(fn ($m) => ! $this->isTarget((string) ($m['key'] ?? 'x')))) {
            return null;
        }
        $gain = $fixed->sum(fn ($m) => ($m['was'] ?? 'bad') === 'bad' ? 1 : 0.5) - $newBad->count() - 0.5 * $messages->where('level', 'warn')->count();

        return $gain > 0 ? (float) $gain : null;
    }

    /** Проблема преподавателя, которую решает этот проход (окно, одна пара, «д/о» вперемешку). */
    private function isTarget(string $key): bool
    {
        return in_array(explode('|', $key)[0], self::TARGETS, true);
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function apply(int $versionId, array $plan): bool
    {
        try {
            $this->mutator->applyPlan($plan['operations'], null, 'Автоисправление: '.$plan['title']);
        } catch (QueryException|ValidationException) {
            return false;
        }
        // Вторая пара сверх недельного лимита группы — убрать крайнюю пару в другом длинном дне.
        if (! empty($plan['trim'])) {
            $group = Group::find($plan['trim']['group_id']);
            app(GroupMinPairsEnforcer::class)->trimWeek($group, $plan['trim']['date'], $versionId);
        }

        return true;
    }
}
