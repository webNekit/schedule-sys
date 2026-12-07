<?php

declare(strict_types=1);

namespace App\Services\Schedule;

/**
 * Пост-обработка версии после генерации и автоисправления. Правила влияют друг на друга
 * (убрали одиночную пару преподавателя — у группы стало меньше 3 пар; перенесли пары
 * короткого дня — у преподавателя осталась одна пара), поэтому проходы повторяются,
 * пока что-то меняется:
 *  - TeacherSingleTripRemover — у преподавателя не меньше 2 очных пар в день;
 *  - GroupMinPairsEnforcer — у группы не меньше 3 пар в день (кроме дней практики);
 *  - GroupWindowCompactor — без окон у группы;
 *  - TeacherDistanceBlockFixer — у преподавателя «д/о» одним блоком в начале или конце дня, не между очными.
 * Затем ScheduleIssueResolver убирает оставшиеся окна преподавателей, дни с одной парой
 * (даже «д/о») и «д/о» вперемешку переносами/обменами их пар (без ошибок у групп).
 * В конце RoomPriorityOptimizer рассаживает преподавателей по их кабинетам (приоритет 1, 2),
 * затем GroupHomeRoomAssigner даёт группам 1 курса один кабинет на весь день.
 */
final class ScheduleRepairPipeline
{
    public function __construct(
        private TeacherDayCompactor $teacherDays,
        private TeacherSingleTripRemover $singleTrips,
        private GroupMinPairsEnforcer $groupMinPairs,
        private GroupWindowCompactor $windows,
        private RoomPriorityOptimizer $roomPriorities,
        private GroupHomeRoomAssigner $homeRooms,
        private TeacherDistanceBlockFixer $distanceBlocks,
        private ScheduleIssueResolver $issues,
        private DisciplineRuleEnforcer $disciplineRules,
    ) {}

    /**
     * @param  bool  $resolveIssues  убирать окна/одиночные пары преподавателей переносами (дорого —
     *                               только в последнем проходе генерации)
     */
    public function run(int $versionId, bool $compactTeacherDays = true, bool $resolveIssues = true): void
    {
        // Пары шаблона недели (is_pinned) доработка не переносит и не удаляет — только кабинеты.
        $protected = MovePlanner::$protectPinned;
        MovePlanner::$protectPinned = true;
        try {
            $this->repair($versionId, $compactTeacherDays, $resolveIssues);
        } finally {
            MovePlanner::$protectPinned = $protected;
        }
    }

    private function repair(int $versionId, bool $compactTeacherDays, bool $resolveIssues): void
    {
        if ($compactTeacherDays) {
            $this->teacherDays->compact($versionId);
        }

        for ($round = 0; $round < 4; $round++) {
            $changes = $this->singleTrips->remove($versionId)
                + $this->singleTrips->lastConverted + $this->singleTrips->lastExtended;

            $group = $this->groupMinPairs->enforce($versionId);
            $changes += $group['added'] + $group['moved'] + $group['removed'];

            $window = $this->windows->compact($versionId);
            $changes += $window['moved'] + $window['removed'] + $window['cleaned'];

            $changes += $this->distanceBlocks->fix($versionId);

            if ($changes === 0) {
                break;
            }
        }

        $this->distanceBlocks->fix($versionId);
        if ($resolveIssues) {
            $this->issues->resolve($versionId);
        }
        // «Ограничения дисциплин» (если строгие): нарушившие пары — на разрешённые места.
        $this->disciplineRules->enforce($versionId);
        $this->distanceBlocks->alignDistanceBuildings($versionId);
        $this->roomPriorities->optimize($versionId);
        // 1 курс — весь день в одном кабинете (после приоритетов, они 1 курс не двигают).
        $this->homeRooms->assign($versionId);
    }
}
