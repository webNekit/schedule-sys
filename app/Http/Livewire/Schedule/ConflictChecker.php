<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\SchedulingRuleResolver;
use Carbon\Carbon;
use Livewire\Component;

/**
 * Компонент для асинхронной проверки конфликтов в реальном времени.
 * Используется для live-валидации при редактировании расписания.
 */
class ConflictChecker extends Component
{
    public int $lessonId = 0;

    public ?int $proposedTeacherId = null;

    public ?int $proposedRoomId = null;

    public ?int $proposedLessonNumber = null;

    public string $proposedDate = '';

    public array $conflicts = [];

    public bool $hasConflicts = false;

    public array $warnings = [];

    public function mount(int $lessonId = 0): void
    {
        $this->lessonId = $lessonId;
    }

    /**
     * Проверяет конфликты для предлагаемых изменений.
     */
    public function check(ConflictCheckerService $checker): void
    {
        if (! $this->lessonId) {
            $this->resetConflicts();

            return;
        }

        $lesson = ScheduleLesson::with(['group', 'teacher', 'room', 'discipline'])
            ->find($this->lessonId);

        if (! $lesson) {
            $this->resetConflicts();

            return;
        }

        $date = $this->proposedDate ?: $lesson->date;
        $date = Carbon::parse($date)->format('Y-m-d');
        $lessonNumber = $this->proposedLessonNumber ?? $lesson->lesson_number;
        $teacherId = $this->proposedTeacherId ?? $lesson->teacher_id;
        $roomId = $this->proposedRoomId ?? $lesson->room_id;

        $this->conflicts = [];
        $this->warnings = [];

        // Проверка параллели преподавателя
        if ($teacherId && $checker->checkTeacherConflict($teacherId, $date, $lessonNumber, $this->lessonId)) {
            $this->conflicts[] = [
                'type' => 'teacher_parallel',
                'severity' => 'error',
                'message' => "Преподаватель уже занят на {$lessonNumber}-й паре {$date}",
            ];
        }

        // Проверка параллели аудитории
        if ($roomId && $checker->checkRoomConflict($roomId, $date, $lessonNumber, $this->lessonId)) {
            $this->conflicts[] = [
                'type' => 'room_multi_group',
                'severity' => 'error',
                'message' => "Аудитория уже занята на {$lessonNumber}-й паре {$date}",
            ];
        }

        // Проверка параллели группы
        if ($checker->checkGroupConflict($lesson->group_id, $date, $lessonNumber, $this->lessonId)) {
            $this->conflicts[] = [
                'type' => 'group_parallel',
                'severity' => 'error',
                'message' => "У группы {$lesson->group?->name} уже есть занятие на {$lessonNumber}-й паре {$date}",
            ];
        }

        // Проверка доступности группы (смена)
        if ($lesson->group && ! $lesson->group->isAvailableOn(Carbon::parse($date), $lessonNumber)) {
            $this->warnings[] = [
                'type' => 'group_shift_mismatch',
                'severity' => 'warning',
                'message' => "Группа {$lesson->group->name} по графику не занимается на {$lessonNumber}-й паре",
            ];
        }

        // Проверка доступности преподавателя
        if ($teacherId) {
            $teacher = Teacher::find($teacherId);
            if ($teacher && ! $teacher->isAvailableOn(Carbon::parse($date), $lessonNumber)) {
                $this->warnings[] = [
                    'type' => 'teacher_unavailability',
                    'severity' => 'warning',
                    'message' => "Преподаватель {$teacher->short_name} недоступен на {$lessonNumber}-й паре {$date}",
                ];
            }
        }

        // Проверка вместимости аудитории
        if ($roomId && $lesson->group) {
            $room = Room::find($roomId);
            if ($room && $room->capacity > 0 && $lesson->group->students_count > $room->capacity) {
                $this->warnings[] = [
                    'type' => 'room_capacity',
                    'severity' => 'warning',
                    'message' => "Аудитория {$room->number} (вмест. {$room->capacity}) мала для группы {$lesson->group->name} ({$lesson->group->students_count} чел.)",
                ];
            }
        }

        // Проверка профиля аудитории: дисциплина может требовать конкретный тип кабинета
        // (например, «Информатика» → «Компьютерный класс»).
        $rules = app(SchedulingRuleResolver::class);
        $rules->load();
        $requiredRoomTypeId = $lesson->discipline?->required_room_type_id;
        if ($roomId && $requiredRoomTypeId && $rules->isEnabled('room_type_match', $lesson->group)) {
            $room = $room ?? Room::find($roomId);
            if ($room && (int) $room->room_type_id !== (int) $requiredRoomTypeId) {
                $this->conflicts[] = [
                    'type' => 'room_type_mismatch',
                    'severity' => 'error',
                    'message' => "Аудитория {$room->number} не подходит дисциплине «{$lesson->discipline?->display_name}» (требуется: ".($lesson->discipline?->requiredRoomType?->name ?? 'другой тип').')',
                ];
            }
        }

        $this->hasConflicts = ! empty($this->conflicts);
    }

    /**
     * Проверяет конфликты для предпросмотра перемещения.
     */
    public function checkMove(int $fromLessonId, string $toDate, int $toNumber): void
    {
        $lesson = ScheduleLesson::with(['group', 'teacher', 'room'])->findOrFail($fromLessonId);
        $date = Carbon::parse($toDate)->format('Y-m-d');

        $this->conflicts = [];
        $this->warnings = [];

        $checker = app(ConflictCheckerService::class);

        if ($lesson->teacher_id && $checker->checkTeacherConflict(
            $lesson->teacher_id, $date, $toNumber, $fromLessonId
        )) {
            $this->conflicts[] = [
                'type' => 'teacher_parallel',
                'severity' => 'error',
                'message' => "Преподаватель {$lesson->teacher?->short_name} уже занят на {$toNumber}-й паре {$date}",
            ];
        }

        if ($lesson->room_id && $checker->checkRoomConflict(
            $lesson->room_id, $date, $toNumber, $fromLessonId
        )) {
            $this->conflicts[] = [
                'type' => 'room_multi_group',
                'severity' => 'error',
                'message' => "Аудитория {$lesson->room?->number} уже занята на {$toNumber}-й паре {$date}",
            ];
        }

        if ($checker->checkGroupConflict(
            $lesson->group_id, $date, $toNumber, $fromLessonId
        )) {
            $this->conflicts[] = [
                'type' => 'group_parallel',
                'severity' => 'error',
                'message' => "У группы {$lesson->group?->name} уже есть занятие на {$toNumber}-й паре {$date}",
            ];
        }

        if ($lesson->group && ! $lesson->group->isAvailableOn(Carbon::parse($date), $toNumber)) {
            $this->warnings[] = [
                'type' => 'group_shift_mismatch',
                'severity' => 'warning',
                'message' => "Группа {$lesson->group->name} по графику не занимается на {$toNumber}-й паре",
            ];
        }

        $this->hasConflicts = ! empty($this->conflicts);
    }

    private function resetConflicts(): void
    {
        $this->conflicts = [];
        $this->warnings = [];
        $this->hasConflicts = false;
    }

    public function render()
    {
        return view('livewire.schedule.conflict-checker');
    }
}
