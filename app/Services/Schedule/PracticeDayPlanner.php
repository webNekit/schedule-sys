<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\CurriculumDiscipline;
use App\Models\Group;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class PracticeDayPlanner
{
    public function pairsForDay(int $course, string $type, Carbon $date): int
    {
        $day = $date->dayOfWeekIso;
        if ($course === 2) {
            return match ($day) {
                1, 2, 3 => 4, 4, 5 => 3, default => 0
            };
        }
        if (in_array($course, [3, 4], true)) {
            return match ($day) {
                1 => $type === 'prod_practice' ? 4 : 0,
                2, 3 => 3,
                4, 5 => 4,
                6 => $type === 'prod_practice' ? 0 : 4,
                default => 0,
            };
        }

        return 0;
    }

    /** @return Collection<int, CurriculumDiscipline> */
    public function disciplines(Group $group, Carbon $date): Collection
    {
        $block = $group->getCalendarBlock($date);
        $assignment = $group->getCurriculumAssignmentForDate($date);
        if (! $block || ! $assignment || ! in_array($block->symbol, ['У', 'П', 'ПД'], true)) {
            return collect();
        }
        $prefix = $block->type === 'edu_practice' ? 'УП' : 'ПП';

        $query = CurriculumDiscipline::where('curriculum_plan_id', $assignment->curriculum_plan_id)
            ->where('category', 'practice')
            ->where('code', 'like', $prefix.'%')
            ->whereHas('semesters', fn ($query) => $query->where('semester_number', $group->getCurrentSemester($date))->where('hours_total', '>', 0))
            ->orderBy('code');

        if ($block->discipline_id) {
            $query->whereKey($block->discipline_id);
        }

        return $query->get();
    }
}
