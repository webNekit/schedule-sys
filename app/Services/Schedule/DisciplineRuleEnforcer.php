<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleLesson;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * Последний проход доработки: пары, нарушающие «Ограничения дисциплин» (день, пары, «не больше
 * N в день», «только сдвоенной»), переносятся на лучшее разрешённое место недели — той же
 * проверкой, что и ручная правка (MovePlanner). Пары шаблона не трогаются.
 */
final class DisciplineRuleEnforcer
{
    public int $lastFixed = 0;

    public function __construct(private ScheduleMutationService $mutator) {}

    public function enforce(int $versionId, int $maxSeconds = 60): int
    {
        $this->lastFixed = 0;
        if (! DisciplineRuleBook::all()) {
            return 0;
        }
        $started = microtime(true);
        $weeks = ScheduleLesson::where('version_id', $versionId)->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->startOfWeek()->format('Y-m-d'))->unique()->values();

        foreach ($weeks as $weekStart) {
            $tried = [];
            for ($i = 0; $i < 60 && microtime(true) - $started < $maxSeconds; $i++) {
                $planner = app()->make(MovePlanner::class);
                $issue = collect($planner->problemMap($versionId, $weekStart)['list'])
                    ->first(fn ($item) => $item['level'] === 'bad' && str_starts_with((string) ($item['issue'] ?? ''), 'dr|') && ! isset($tried[$item['issue']]));
                if (! $issue) {
                    break;
                }
                $tried[$issue['issue']] = true;
                // dr|группа|дата|дисциплина|n
                [, $groupId, $date, $disciplineId] = array_pad(explode('|', (string) $issue['issue']), 4, null);
                $lessons = ScheduleLesson::where('version_id', $versionId)->where('group_id', (int) $groupId)->whereDate('date', (string) $date)
                    ->where('discipline_id', (int) $disciplineId)->where('is_pinned', false)->orderByDesc('lesson_number')->get();
                foreach ($lessons as $lesson) {
                    if ($this->moveSomewhereAllowed($versionId, $lesson->id)) {
                        $this->lastFixed++;
                        unset($tried[$issue['issue']]);
                        break;
                    }
                }
            }
        }

        return $this->lastFixed;
    }

    private function moveSomewhereAllowed(int $versionId, int $lessonId): bool
    {
        $planner = app()->make(MovePlanner::class);
        foreach ($planner->timeOptions($lessonId, 40) as $option) {
            $plan = $planner->plan($lessonId, ['type' => 'move', 'date' => $option['date'], 'slot' => (int) $option['slot']]);
            if (empty($plan['operations']) || ($plan['status'] ?? 'ok') === 'bad') {
                continue;
            }
            // Перенос должен убрать нарушение дисциплины и не добавить новых ошибок.
            $messages = collect($plan['messages'] ?? []);
            if ($messages->where('level', 'bad')->isNotEmpty()) {
                continue;
            }
            try {
                $this->mutator->applyPlan($plan['operations'], null, 'Ограничения дисциплины: '.($plan['title'] ?? ''));

                return true;
            } catch (QueryException|ValidationException) {
                continue;
            }
        }

        return false;
    }
}
