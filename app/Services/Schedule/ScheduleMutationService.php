<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\Group;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleMutationService
{
    /** @var array<int, string> */
    private const EDITABLE_FIELDS = [
        'date',
        'lesson_number',
        'discipline_id',
        'lesson_type_id',
        'teacher_id',
        'room_id',
        'building_id',
        'notes',
    ];

    /**
     * Массовое перемещение уроков: переносит все уроки группы/преподавателя
     * с указанной даты на другую дату или в другой слот.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{moved: int, failed: int, errors: array<string>}
     */
    public function bulkMove(
        ?int $groupId = null,
        ?int $teacherId = null,
        string $fromDate = '',
        string $toDate = '',
        ?int $fromLessonNumber = null,
        ?int $toLessonNumber = null,
        ?string $reason = null,
    ): array {
        $query = ScheduleLesson::query()
            ->where('status', '!=', 'cancelled')
            ->whereDate('date', $fromDate);

        if ($groupId) {
            $query->where('group_id', $groupId);
        }
        if ($teacherId) {
            $query->where('teacher_id', $teacherId);
        }
        if ($fromLessonNumber !== null) {
            $query->where('lesson_number', $fromLessonNumber);
        }

        $lessons = $query->with(['group', 'teacher', 'room', 'version'])->get();

        $moved = 0;
        $failed = 0;
        $errors = [];

        DB::beginTransaction();
        try {
            foreach ($lessons as $lesson) {
                try {
                    // Проверяем конфликты перед перемещением
                    if ($toLessonNumber !== null) {
                        $teacherConflict = $this->checkConflictForMove(
                            $lesson->teacher_id, $toDate, $toLessonNumber, $lesson->id
                        );
                        $groupConflict = $this->checkConflictForMove(
                            null, $toDate, $toLessonNumber, $lesson->id, $lesson->group_id
                        );
                        $roomConflict = $lesson->room_id
                            ? $this->checkConflictForMove(
                                null, $toDate, $toLessonNumber, $lesson->id, null, $lesson->room_id
                            )
                            : false;

                        if ($teacherConflict || $groupConflict || $roomConflict) {
                            $failed++;
                            $errors[] = "Урок #{$lesson->id} ({$lesson->group?->name}, пара {$fromLessonNumber}) — конфликт при переносе на {$toDate} пара {$toLessonNumber}";

                            continue;
                        }
                    }

                    $changes = [];
                    if ($toDate) {
                        $changes['date'] = $toDate;
                    }
                    if ($toLessonNumber !== null) {
                        $changes['lesson_number'] = $toLessonNumber;
                    }

                    if (! empty($changes)) {
                        $this->recordChange($lesson, $changes, $reason);
                        $lesson->update($changes);
                        $moved++;
                    }
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = "Урок #{$lesson->id}: {$e->getMessage()}";
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return [
                'moved' => 0,
                'failed' => $lessons->count(),
                'errors' => [$e->getMessage()],
            ];
        }

        return ['moved' => $moved, 'failed' => $failed, 'errors' => $errors];
    }

    /**
     * Массовое удаление уроков по фильтру.
     *
     * @return array{deleted: int, errors: array<string>}
     */
    public function bulkDelete(
        ?int $groupId = null,
        ?int $teacherId = null,
        ?int $disciplineId = null,
        string $dateFrom = '',
        string $dateTo = '',
        ?string $reason = null,
    ): array {
        $query = ScheduleLesson::query()
            ->where('status', '!=', 'cancelled');

        if ($groupId) {
            $query->where('group_id', $groupId);
        }
        if ($teacherId) {
            $query->where('teacher_id', $teacherId);
        }
        if ($disciplineId) {
            $query->where('discipline_id', $disciplineId);
        }
        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query->get();
        $deleted = 0;
        $errors = [];

        DB::beginTransaction();
        try {
            foreach ($lessons as $lesson) {
                try {
                    $this->recordChange($lesson, [], $reason, 'cancelled_bulk');
                    $lesson->update(['status' => 'cancelled']);
                    $deleted++;
                } catch (\Throwable $e) {
                    $errors[] = "Урок #{$lesson->id}: {$e->getMessage()}";
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ['deleted' => 0, 'errors' => [$e->getMessage()]];
        }

        return ['deleted' => $deleted, 'errors' => $errors];
    }

    /**
     * Массовое изменение преподавателя для уроков группы.
     *
     * @return array{changed: int, errors: array<string>}
     */
    public function bulkChangeTeacher(
        int $groupId,
        int $fromTeacherId,
        int $toTeacherId,
        ?int $disciplineId = null,
        string $dateFrom = '',
        string $dateTo = '',
        ?string $reason = null,
    ): array {
        $query = ScheduleLesson::query()
            ->where('status', '!=', 'cancelled')
            ->where('group_id', $groupId)
            ->where('teacher_id', $fromTeacherId);

        if ($disciplineId) {
            $query->where('discipline_id', $disciplineId);
        }
        if ($dateFrom) {
            $query->whereDate('date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->whereDate('date', '<=', $dateTo);
        }

        $lessons = $query->get();
        $changed = 0;
        $errors = [];

        DB::beginTransaction();
        try {
            foreach ($lessons as $lesson) {
                try {
                    $this->recordChange($lesson, ['teacher_id' => $toTeacherId], $reason);
                    $lesson->update(['teacher_id' => $toTeacherId]);
                    $changed++;
                } catch (\Throwable $e) {
                    $errors[] = "Урок #{$lesson->id}: {$e->getMessage()}";
                }
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            return ['changed' => 0, 'errors' => [$e->getMessage()]];
        }

        return ['changed' => $changed, 'errors' => $errors];
    }

    /**
     * Проверяет конфликты при перемещении урока.
     */
    private function checkConflictForMove(
        ?int $teacherId,
        string $date,
        int $lessonNumber,
        ?int $excludeLessonId,
        ?int $groupId = null,
        ?int $roomId = null,
    ): bool {
        if ($teacherId) {
            $conflictChecker = app(ConflictCheckerService::class);

            if ($conflictChecker->checkTeacherConflict($teacherId, $date, $lessonNumber, $excludeLessonId)) {
                return true;
            }
        }

        if ($groupId) {
            $conflictChecker = app(ConflictCheckerService::class);

            if ($conflictChecker->checkGroupConflict($groupId, $date, $lessonNumber, $excludeLessonId)) {
                return true;
            }
        }

        if ($roomId) {
            $conflictChecker = app(ConflictCheckerService::class);

            if ($conflictChecker->checkRoomConflict($roomId, $date, $lessonNumber, $excludeLessonId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Записывает изменение в аудит-трек.
     *
     * @param  array<string, mixed>  $changes
     */
    private function recordChange(ScheduleLesson $lesson, array $changes, ?string $reason = null, string $type = 'updated'): void
    {
        $before = Arr::only($lesson->getAttributes(), [
            'id', 'version_id', 'date', 'lesson_number', 'group_id',
            'teacher_id', 'room_id', 'discipline_id', 'building_id',
        ]);

        ScheduleChange::create([
            'version_id' => $lesson->version_id,
            'schedule_lesson_id' => $lesson->id,
            'type' => $type,
            'before' => $before,
            'after' => array_merge($before, $changes),
            'reason' => $reason,
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Applies a manual correction. Published lessons remain immutable: the old
     * lesson is cancelled and a linked replacement is created instead.
     *
     * @param  array<string, mixed>  $attributes
     *
     * @throws ValidationException
     */
    public function update(ScheduleLesson $lesson, array $attributes, ?User $user = null, ?string $reason = null): ScheduleLesson
    {
        $attributes = Arr::only($attributes, self::EDITABLE_FIELDS);
        $attributes = $this->normalizeAttributes($lesson, $attributes);

        return DB::transaction(function () use ($lesson, $attributes, $user, $reason): ScheduleLesson {
            $lesson = ScheduleLesson::query()->with('version')->lockForUpdate()->findOrFail($lesson->id);
            $this->ensureAvailable($lesson, $attributes);

            if ($lesson->version->status !== 'published') {
                $before = $this->snapshot($lesson);
                $lesson->update($attributes);

                ScheduleChange::create([
                    'version_id' => $lesson->version_id,
                    'schedule_lesson_id' => $lesson->id,
                    'original_lesson_id' => $lesson->original_lesson_id,
                    'type' => 'updated',
                    'before' => $before,
                    'after' => $this->snapshot($lesson->fresh()),
                    'reason' => $reason,
                    'created_by' => $user?->id,
                ]);

                return $lesson->fresh();
            }

            if (blank($reason)) {
                throw ValidationException::withMessages([
                    'editReason' => 'Укажите причину изменения опубликованного расписания.',
                ]);
            }

            $before = $this->snapshot($lesson);
            $lesson->update(['status' => 'cancelled']);

            $replacement = ScheduleLesson::create(array_merge($before, $attributes, [
                'id' => null,
                'status' => 'published',
                'is_auto_generated' => false,
                'is_replacement' => true,
                'original_lesson_id' => $lesson->id,
                'created_by' => $user?->id,
            ]));

            ScheduleChange::create([
                'version_id' => $lesson->version_id,
                'schedule_lesson_id' => $replacement->id,
                'original_lesson_id' => $lesson->id,
                'type' => 'replacement',
                'before' => $before,
                'after' => $this->snapshot($replacement),
                'reason' => $reason,
                'created_by' => $user?->id,
            ]);

            return $replacement;
        }, attempts: 3);
    }

    /**
     * Применяет набор изменений из MovePlanner одной транзакцией (перенос пары с подгруппами,
     * обмен местами, смена преподавателя/кабинета). Пары сначала «паркуются» вне сетки, чтобы
     * при обмене не сработали уникальные индексы. В опубликованной версии — только по одной
     * паре через замену (update), обмен недоступен.
     *
     * @param  array<int, array{id: int, attributes: array<string, mixed>}>  $operations
     *
     * @throws ValidationException
     */
    public function applyPlan(array $operations, ?User $user = null, ?string $reason = null): void
    {
        if (empty($operations)) {
            return;
        }

        // Во время автодоработки генерации пары шаблона недели не переносятся и не меняются.
        if (MovePlanner::$protectPinned) {
            $touched = array_column(array_filter($operations, fn ($op) => empty($op['create'])
                && array_diff(array_keys($op['attributes'] ?? ['delete' => true]), ['room_id', 'building_id'])), 'id');
            if ($touched && ScheduleLesson::whereIn('id', $touched)->where('is_pinned', true)->exists()) {
                throw ValidationException::withMessages(['plan' => 'Пары шаблона недели не переносятся.']);
            }
        }

        // Новая пара (из подсказок «Добавить пару»).
        $creates = array_values(array_filter($operations, fn ($op) => ! empty($op['create'])));
        if ($creates) {
            DB::transaction(function () use ($creates, $user, $reason): void {
                foreach ($creates as $op) {
                    $attributes = $op['attributes'];
                    $version = ScheduleVersion::findOrFail($attributes['version_id']);
                    if ($version->status === 'published') {
                        throw ValidationException::withMessages(['plan' => 'Расписание опубликовано — сначала переведите его в черновик.']);
                    }
                    $group = Group::find($attributes['group_id']);
                    if (MovePlanner::$protectPinned) {
                        $teacher = Teacher::find($attributes['teacher_id'] ?? null);
                        $date = Carbon::parse($attributes['date']);
                        $budget = app(ScheduleBudgetService::class);
                        if (! $group || ! $teacher || ! $budget->canAdd($version->id, $group, (int) $attributes['discipline_id'], $teacher, $date)) {
                            throw ValidationException::withMessages(['plan' => 'Недостаточно часов нагрузки для добавления пары.']);
                        }
                        $attributes['lesson_type_id'] = $budget->lessonTypeId($version->id, $group, (int) $attributes['discipline_id'], $date);
                        if (! $attributes['lesson_type_id']) {
                            throw ValidationException::withMessages(['plan' => 'Нет остатка часов по типу занятия.']);
                        }
                    }
                    $lesson = ScheduleLesson::create(array_merge($attributes, [
                        'shift' => $group?->shift ?? 1,
                        'lesson_type_id' => $attributes['lesson_type_id'] ?? LessonType::where('code', 'lecture')->value('id'),
                        'status' => 'draft',
                        'is_auto_generated' => false,
                        'created_by' => $user?->id,
                    ]));
                    ScheduleChange::create([
                        'version_id' => $lesson->version_id,
                        'schedule_lesson_id' => $lesson->id,
                        'type' => 'created',
                        'before' => null,
                        'after' => $this->snapshot($lesson),
                        'reason' => $reason,
                        'created_by' => $user?->id,
                    ]);
                }
            }, attempts: 3);
            $operations = array_values(array_filter($operations, fn ($op) => empty($op['create'])));
            if (empty($operations)) {
                return;
            }
        }

        $first = ScheduleLesson::with('version')->findOrFail($operations[0]['id']);

        if ($first->version->status === 'published') {
            $isSwap = count(array_unique(array_map(fn ($op) => ($op['attributes']['date'] ?? '').'|'.($op['attributes']['lesson_number'] ?? ''), $operations))) > 1;
            if ($isSwap) {
                throw ValidationException::withMessages(['plan' => 'Обмен местами в опубликованном расписании недоступен — переносите пары по одной.']);
            }
            foreach ($operations as $op) {
                $this->update(ScheduleLesson::findOrFail($op['id']), $op['attributes'], $user, $reason);
            }

            return;
        }

        DB::transaction(function () use ($operations, $user, $reason): void {
            $lessons = [];
            $before = [];
            foreach (array_values($operations) as $i => $op) {
                $lesson = ScheduleLesson::query()->lockForUpdate()->findOrFail($op['id']);
                $lessons[$op['id']] = $lesson;
                $before[$op['id']] = $this->snapshot($lesson);
                $lesson->update(['lesson_number' => 100 + $i, 'room_id' => null]); // парковка вне сетки
            }
            foreach ($operations as $op) {
                $attributes = Arr::only($op['attributes'], self::EDITABLE_FIELDS);
                $lesson = $lessons[$op['id']];
                $lesson->update(array_merge(['lesson_number' => $before[$op['id']]['lesson_number'], 'room_id' => $before[$op['id']]['room_id']], $attributes));
                ScheduleChange::create([
                    'version_id' => $lesson->version_id,
                    'schedule_lesson_id' => $lesson->id,
                    'original_lesson_id' => $lesson->original_lesson_id,
                    'type' => 'updated',
                    'before' => $before[$op['id']],
                    'after' => $this->snapshot($lesson->fresh()),
                    'reason' => $reason,
                    'created_by' => $user?->id,
                ]);
            }
        }, attempts: 3);
    }

    /**
     * @throws ValidationException
     */
    public function cancel(ScheduleLesson $lesson, ?User $user = null, ?string $reason = null): void
    {
        DB::transaction(function () use ($lesson, $user, $reason): void {
            $lesson = ScheduleLesson::query()->with('version')->lockForUpdate()->findOrFail($lesson->id);
            $before = $this->snapshot($lesson);
            $lesson->update(['status' => 'cancelled']);

            ScheduleChange::create([
                'version_id' => $lesson->version_id,
                'schedule_lesson_id' => $lesson->id,
                'original_lesson_id' => $lesson->original_lesson_id,
                'type' => 'cancelled',
                'before' => $before,
                'after' => null,
                'reason' => $reason,
                'created_by' => $user?->id,
            ]);
        }, attempts: 3);
    }

    public function revert(ScheduleChange $change, ?User $user = null): void
    {
        DB::transaction(function () use ($change, $user): void {
            $change = ScheduleChange::query()->lockForUpdate()->findOrFail($change->id);
            if ($change->reverted_at !== null) {
                return;
            }

            if ($change->type === 'replacement') {
                $change->lesson?->update(['status' => 'cancelled']);
                $change->originalLesson?->update(['status' => 'published']);
            } elseif ($change->type === 'cancelled') {
                $change->lesson?->update(['status' => 'published']);
            } elseif ($change->type === 'updated' && $change->before !== null) {
                $change->lesson?->update(Arr::except($change->before, ['id', 'version_id', 'group_id', 'shift', 'status']));
            }

            $change->update(['reverted_at' => now(), 'reverted_by' => $user?->id]);
        }, attempts: 3);
    }

    /** @param array<string, mixed> $attributes */
    private function normalizeAttributes(ScheduleLesson $lesson, array $attributes): array
    {
        if (array_key_exists('room_id', $attributes)) {
            $roomId = (int) $attributes['room_id'];
            $attributes['room_id'] = $roomId > 0 ? $roomId : null;
            $attributes['building_id'] = $roomId > 0 ? Room::find($roomId)?->building_id : null;
        }

        foreach (['teacher_id', 'discipline_id', 'lesson_type_id'] as $field) {
            if (array_key_exists($field, $attributes)) {
                $attributes[$field] = (int) $attributes[$field] ?: null;
            }
        }

        return $attributes;
    }

    /** @param array<string, mixed> $attributes */
    private function ensureAvailable(ScheduleLesson $lesson, array $attributes): void
    {
        $candidate = array_merge($this->snapshot($lesson), $attributes);
        $query = ScheduleLesson::query()
            ->where('version_id', $lesson->version_id)
            ->whereDate('date', $candidate['date'])
            ->where('lesson_number', $candidate['lesson_number'])
            ->where('status', '!=', 'cancelled')
            ->whereKeyNot($lesson->id);

        if ($candidate['teacher_id'] && (clone $query)->where('teacher_id', $candidate['teacher_id'])->exists()) {
            throw ValidationException::withMessages(['editTeacherId' => 'Преподаватель уже занят в этот слот.']);
        }
        if ($candidate['room_id'] && (clone $query)->where('room_id', $candidate['room_id'])->exists()) {
            throw ValidationException::withMessages(['editRoomId' => 'Аудитория уже занята в этот слот.']);
        }

        // Пара остаётся в своей ячейке (меняется преподаватель / кабинет) — ячейка группы уже
        // была допустимой (в т.ч. параллельные пары подгрупп в один слот).
        $sameCell = Carbon::parse($candidate['date'])->isSameDay(Carbon::parse($lesson->date)) && (int) $candidate['lesson_number'] === (int) $lesson->lesson_number;
        if ($sameCell) {
            return;
        }

        $groupQuery = (clone $query)->where('group_id', $lesson->group_id);
        if ($lesson->subgroup_id !== null) {
            $groupQuery->whereNull('subgroup_id');
        }
        $groupCollision = $groupQuery->exists();
        if ($groupCollision) {
            throw ValidationException::withMessages(['editLessonNumber' => 'У группы уже есть занятие в этот слот.']);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(ScheduleLesson $lesson): array
    {
        return Arr::only($lesson->getAttributes(), [
            'id', 'version_id', 'date', 'lesson_number', 'shift', 'group_id', 'subgroup_id',
            'discipline_id', 'lesson_type_id', 'teacher_id', 'room_id', 'building_id', 'week_type_id',
            'is_auto_generated', 'is_replacement', 'original_lesson_id', 'status', 'notes', 'created_by',
        ]);
    }
}
