<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use Illuminate\Validation\ValidationException;

final class SchedulePublicationValidator
{
    public function __construct(private ScheduleBudgetService $budget) {}

    public function validate(ScheduleVersion $version): void
    {
        $issues = app(ConflictCheckerService::class)->checkVersionForRange($version->id, persist: false);
        $errors = collect($issues)->where('severity', 'error')->pluck('description')->unique()->values();
        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages(['publish' => 'Публикация остановлена: '.$errors->take(8)->implode('; ').($errors->count() > 8 ? '; и ещё '.($errors->count() - 8).' ошибок. Откройте проверку расписания.' : '')]);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function accountingIssues(ScheduleVersion $version): array
    {
        $lessons = $version->lessons()->with(['group.academicYear', 'teacher', 'discipline', 'lessonType'])
            ->where('status', '!=', 'cancelled')->orderBy('date')->get();
        $issues = [];
        if ($lessons->isEmpty()) {
            return [[
                'version_id' => $version->id, 'conflict_type' => 'empty_schedule', 'severity' => 'error',
                'date' => $version->date_from?->toDateString() ?? now()->toDateString(),
                'description' => 'В версии нет занятий. Публиковать нечего.', 'is_resolved' => false,
            ]];
        }
        $add = function (ScheduleLesson $lesson, string $type, string $description) use (&$issues, $version): void {
            $issues[] = [
                'version_id' => $version->id, 'conflict_type' => $type, 'severity' => 'error',
                'date' => $lesson->date->toDateString(), 'lesson_number' => $lesson->lesson_number,
                'group_id' => $lesson->group_id, 'teacher_id' => $lesson->teacher_id,
                'discipline_id' => $lesson->discipline_id, 'description' => $description,
                'suggestion' => 'Проверьте нагрузку, календарь и назначение преподавателя.', 'is_resolved' => false,
            ];
        };
        foreach ($lessons as $lesson) {
            $label = ($lesson->group?->name ?? 'Группа не указана').' '.$lesson->date->format('d.m.Y').', пара '.$lesson->lesson_number;
            if ($lesson->isServiceMarker()) {
                $add($lesson, 'unresolved_practice', $label.': календарный день практики не привязан к одной дисциплине и преподавателю.');

                continue;
            }
            if (! $lesson->group || ! $lesson->discipline || ! $lesson->teacher || ! $lesson->lessonType) {
                $add($lesson, 'incomplete_lesson', $label.': не заполнены дисциплина, преподаватель или тип занятия.');
            }
            $date = $lesson->date->toDateString();
            if (($lesson->teacher_id && PublishedScheduleBusy::teacherBusy($lesson->teacher_id, $date, $lesson->lesson_number, $version->id))
                || ($lesson->room_id && in_array($lesson->room_id, PublishedScheduleBusy::roomIds($date, $lesson->lesson_number, $version->id), true))) {
                $add($lesson, 'published_resource_overlap', $label.': преподаватель или кабинет уже занят в опубликованном расписании другой группы.');
            }
            if (($version->date_from && $lesson->date->lt($version->date_from)) || ($version->date_to && $lesson->date->gt($version->date_to))) {
                $add($lesson, 'outside_period', $label.': занятие вне периода версии.');
            }
        }
        $complete = $lessons->filter(fn ($lesson) => $lesson->group && $lesson->discipline && $lesson->teacher && $lesson->lessonType);
        foreach ($complete->groupBy(fn ($lesson) => $lesson->group_id.'|'.$lesson->discipline_id.'|'.$lesson->group->getCurrentSemester($lesson->date)) as $rows) {
            $lesson = $rows->first();
            $remaining = $this->budget->remainingGroup($version->id, $lesson->group, $lesson->discipline_id, $lesson->date);
            if ($remaining < 0) {
                $add($lesson, 'group_hours_exceeded', $lesson->group->name.', '.$lesson->discipline->name.': превышен остаток дисциплины на '.abs($remaining).' ч.');
            }
            foreach ($rows->groupBy('teacher_id') as $teacherRows) {
                $teacherLesson = $teacherRows->first();
                $remaining = $this->budget->remainingTeacher($version->id, $lesson->group, $lesson->discipline_id, $teacherLesson->teacher, $lesson->date);
                if ($remaining < 0) {
                    $add($teacherLesson, 'teacher_hours_exceeded', $lesson->group->name.', '.$teacherLesson->teacher->short_name.', '.$lesson->discipline->name.': превышен остаток назначения на '.abs($remaining).' ч.');
                }
            }
        }
        foreach ($complete->groupBy(fn ($lesson) => $lesson->group_id.'|'.$lesson->date->copy()->startOfWeek()->toDateString()) as $rows) {
            $lesson = $rows->first();
            $remaining = $this->budget->remainingWeek($version->id, $lesson->group, $lesson->date);
            if ($remaining < 0) {
                $add($lesson, 'group_week_budget_exceeded', $lesson->group->name.': превышен недельный лимит на '.abs($remaining).' ч. с учётом уже выданных часов.');
            }
        }

        foreach ($complete->groupBy(fn ($lesson) => $lesson->teacher_id.'|'.$lesson->date->copy()->startOfWeek()->toDateString()) as $rows) {
            $lesson = $rows->first();
            $remaining = $this->budget->remainingTeacherWeek($version->id, $lesson->teacher, $lesson->date);
            if ($remaining < 0) {
                $add($lesson, 'teacher_week_budget_exceeded', $lesson->teacher->short_name.': превышен недельный лимит преподавателя на '.abs($remaining).' ч. с учётом опубликованного расписания.');
            }
        }

        return $issues;
    }
}
