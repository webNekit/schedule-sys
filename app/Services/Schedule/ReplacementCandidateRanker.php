<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\AcademicYear;
use App\Models\CurriculumDiscipline;
use App\Models\HoursTracking;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use Illuminate\Support\Collection;

class ReplacementCandidateRanker
{
    public function rankForContext(
        ?int $disciplineId,
        string $date,
        int $lessonNumber,
        ?int $buildingId,
        ?int $activeVersionId,
        ?int $groupId = null
    ): Collection {
        $query = Teacher::with(['position', 'rooms.room', 'disciplines', 'dayBuildings', 'buildings'])->where('is_active', true);

        $teachers = $query->get();

        return $teachers->map(fn (Teacher $t) => $this->scoreTeacher($t, $disciplineId, $date, $lessonNumber, $buildingId, $activeVersionId, $groupId))
            ->sortByDesc(fn ($r) => $r['score'])
            ->values();
    }

    public function scoreTeacher(
        Teacher $teacher,
        ?int $disciplineId,
        string $date,
        int $lessonNumber,
        ?int $buildingId,
        ?int $activeVersionId,
        ?int $groupId = null
    ): array {
        $score = 0;
        $explanations = [];
        $badges = [];

        $teachesSubject = false;
        if ($disciplineId) {
            $currentYear = AcademicYear::where('is_current', true)->first();
            $target = CurriculumDiscipline::find($disciplineId);
            $has = $teacher->disciplines()
                ->where(function ($q) use ($disciplineId, $target) {
                    $q->where('discipline_id', $disciplineId);
                    if ($target) {
                        $q->orWhereHas('discipline', fn ($dq) => $dq->where('name', $target->name));
                    }
                })
                ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))
                ->where('planned_hours', '>', 0)
                ->exists();
            if (! $has && $target) {
                $has = $teacher->disciplines()->whereHas('discipline', fn ($q) => $q->where('name', $target->name))->exists();
            }
            $teachesSubject = $has;
        }

        if ($teachesSubject) {
            $score += 10;
            $explanations[] = 'Ведёт предмет (+10)';
            $badges[] = ['label' => 'Предмет', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = $disciplineId ? 'Не ведёт предмет (0)' : 'Предмет не выбран (0)';
            $badges[] = ['label' => 'Предмет', 'color' => 'red', 'ok' => false];
        }

        $isFree = true;
        $freeReasons = [];
        if (! $teacher->isAvailableOn($date, $lessonNumber)) {
            $isFree = false;
            $freeReasons[] = 'Не рабочий день/часы';
        }
        if ($activeVersionId) {
            $hasConflict = ScheduleLesson::where('version_id', $activeVersionId)
                ->where('teacher_id', $teacher->id)
                ->whereDate('date', $date)
                ->where('lesson_number', $lessonNumber)
                ->where('status', '!=', 'cancelled')
                ->exists();
        } else {
            $hasConflict = ScheduleLesson::where('teacher_id', $teacher->id)
                ->whereDate('date', $date)
                ->where('lesson_number', $lessonNumber)
                ->where('status', '!=', 'cancelled')
                ->when($activeVersionId, fn ($q) => $q->where('version_id', $activeVersionId))
                ->exists();
            if (! $activeVersionId) {
                $hasConflict = ScheduleLesson::where('teacher_id', $teacher->id)
                    ->whereDate('date', $date)
                    ->where('lesson_number', $lessonNumber)
                    ->where('status', '!=', 'cancelled')
                    ->exists();
            }
        }
        if ($hasConflict) {
            $isFree = false;
            $freeReasons[] = 'Занят в активной версии';
        }

        if ($isFree) {
            $score += 8;
            $explanations[] = 'Свободен в активной версии (+8)';
            $badges[] = ['label' => 'Свободен', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = 'Недоступен: '.implode(', ', $freeReasons).' (0)';
            $badges[] = ['label' => 'Занят', 'color' => 'red', 'ok' => false];
        }

        $sameBuilding = false;
        if ($buildingId) {
            $teacherBuildingId = $teacher->getBuildingForDate($date)?->id
                ?? $teacher->buildings()->first()?->building_id
                ?? $teacher->dayBuildings()->whereDate('date', $date)->first()?->building_id;
            if (! $teacherBuildingId) {
                $prefRoom = $teacher->rooms->first()?->room;
                $teacherBuildingId = $prefRoom?->building_id;
            }
            $sameBuilding = $teacherBuildingId && (int) $teacherBuildingId === (int) $buildingId;
        } else {
            $sameBuilding = true;
        }

        if ($sameBuilding) {
            $score += 5;
            $explanations[] = 'В том же корпусе (+5)';
            $badges[] = ['label' => 'Корпус', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = 'Другой корпус (0)';
            $badges[] = ['label' => 'Корпус', 'color' => 'amber', 'ok' => false];
        }

        $hasWindow = $this->wouldCreateWindow($teacher, $date, $lessonNumber, $activeVersionId);
        if (! $hasWindow) {
            $score += 3;
            $explanations[] = 'Без окна (+3)';
            $badges[] = ['label' => 'Окно', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = 'Появится окно (0)';
            $badges[] = ['label' => 'Окно', 'color' => 'amber', 'ok' => false];
        }

        $suitableRoom = $this->hasSuitableRoom($teacher, $disciplineId, $date, $lessonNumber, $activeVersionId, $buildingId);
        if ($suitableRoom) {
            $score += 3;
            $explanations[] = 'Подходящая аудитория (+3)';
            $badges[] = ['label' => 'Аудитория', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = 'Нет подходящей аудитории (0)';
            $badges[] = ['label' => 'Аудитория', 'color' => 'amber', 'ok' => false];
        }

        $loadOk = $this->isLoadNotExceeded($teacher, $disciplineId);
        if ($loadOk) {
            $score += 2;
            $explanations[] = 'Нагрузка не превышена (+2)';
            $badges[] = ['label' => 'Нагрузка', 'color' => 'emerald', 'ok' => true];
        } else {
            $explanations[] = 'Превышение нагрузки (0)';
            $badges[] = ['label' => 'Нагрузка', 'color' => 'red', 'ok' => false];
        }

        $busySlots = ScheduleLesson::where('teacher_id', $teacher->id)
            ->when($activeVersionId, fn ($q) => $q->where('version_id', $activeVersionId))
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->pluck('lesson_number')->unique()->sort()->values()->toArray();

        $prefRoom = $teacher->rooms->where('priority', 1)->first() ?? $teacher->rooms->first();
        $workloadInfo = null;
        if ($disciplineId) {
            $currentYear = AcademicYear::where('is_current', true)->first();
            $assignment = $teacher->disciplines()->where('discipline_id', $disciplineId)
                ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
            if (! $assignment) {
                $target = CurriculumDiscipline::find($disciplineId);
                if ($target) {
                    $assignment = $teacher->disciplines()->whereHas('discipline', fn ($q) => $q->where('name', $target->name))
                        ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
                }
            }
            if ($assignment) {
                $total = (int) ($assignment->planned_hours ?? 0);
                $actual = (int) HoursTracking::where('teacher_id', $teacher->id)
                    ->where('discipline_id', $assignment->discipline_id)
                    ->where('is_cancelled', false)
                    ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))
                    ->sum('hours_conducted');
                $workloadInfo = ['total' => $total, 'remaining' => $total - $actual];
            }
        }

        return [
            'teacher' => $teacher,
            'score' => $score,
            'explanations' => $explanations,
            'badges' => $badges,
            'is_available' => $isFree && $teachesSubject,
            'is_free' => $isFree,
            'teaches_subject' => $teachesSubject,
            'same_building' => $sameBuilding,
            'no_window' => ! $hasWindow,
            'suitable_room' => $suitableRoom,
            'load_ok' => $loadOk,
            'busy_slots' => $busySlots,
            'preferred_room' => $prefRoom?->room,
            'workload_info' => $workloadInfo,
        ];
    }

    private function wouldCreateWindow(Teacher $teacher, string $date, int $lessonNumber, ?int $activeVersionId): bool
    {
        $slots = ScheduleLesson::where('teacher_id', $teacher->id)
            ->when($activeVersionId, fn ($q) => $q->where('version_id', $activeVersionId))
            ->whereDate('date', $date)
            ->where('status', '!=', 'cancelled')
            ->pluck('lesson_number')->toArray();
        $slots[] = $lessonNumber;
        $slots = array_unique($slots);
        sort($slots);
        if (count($slots) < 2) {
            return false;
        }
        for ($i = 1; $i < count($slots); $i++) {
            if ($slots[$i] - $slots[$i - 1] > 1) {
                return true;
            }
        }

        return false;
    }

    private function hasSuitableRoom(Teacher $teacher, ?int $disciplineId, string $date, int $lessonNumber, ?int $activeVersionId, ?int $buildingId): bool
    {
        $discipline = $disciplineId ? CurriculumDiscipline::find($disciplineId) : null;
        $prefRoom = $teacher->rooms->where('priority', 1)->first()?->room ?? $teacher->rooms->first()?->room;
        if (! $prefRoom) {
            return false;
        }
        if ($discipline?->requires_lab && ! $prefRoom->roomType?->requires_lab) {
            return false;
        }
        if ($discipline?->required_room_type_id && (int) $prefRoom->room_type_id !== (int) $discipline->required_room_type_id) {
            return false;
        }
        if ($buildingId && (int) $prefRoom->building_id !== (int) $buildingId) {
        }
        $roomBusy = ScheduleLesson::where('room_id', $prefRoom->id)
            ->when($activeVersionId, fn ($q) => $q->where('version_id', $activeVersionId))
            ->whereDate('date', $date)
            ->where('lesson_number', $lessonNumber)
            ->where('status', '!=', 'cancelled')
            ->exists();

        return ! $roomBusy;
    }

    private function isLoadNotExceeded(Teacher $teacher, ?int $disciplineId): bool
    {
        if (! $disciplineId) {
            return true;
        }
        $currentYear = AcademicYear::where('is_current', true)->first();
        $assignment = $teacher->disciplines()->where('discipline_id', $disciplineId)
            ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
        if (! $assignment) {
            $target = CurriculumDiscipline::find($disciplineId);
            if ($target) {
                $assignment = $teacher->disciplines()->whereHas('discipline', fn ($q) => $q->where('name', $target->name))
                    ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))->first();
            }
        }
        if (! $assignment) {
            return true;
        }
        $total = (int) ($assignment->planned_hours ?? 0);
        if ($total <= 0) {
            return true;
        }
        $actual = (int) HoursTracking::where('teacher_id', $teacher->id)
            ->where('discipline_id', $assignment->discipline_id)
            ->where('is_cancelled', false)
            ->when($currentYear, fn ($q) => $q->where('academic_year_id', $currentYear->id))
            ->sum('hours_conducted');

        return ($actual + 2) <= $total;
    }
}
