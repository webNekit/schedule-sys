<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Group;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Services\Schedule\ScheduleMutationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function mutationLesson(string $status = 'draft'): ScheduleLesson
{
    $year = AcademicYear::factory()->current()->create();
    $group = Group::factory()->create(['academic_year_id' => $year->id]);
    $version = ScheduleVersion::create([
        'name' => 'Неделя для правок',
        'academic_year_id' => $year->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
        'status' => $status,
    ]);

    return ScheduleLesson::create([
        'version_id' => $version->id,
        'date' => '2026-09-08',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $group->id,
        'status' => $status,
    ]);
}

it('keeps the published lesson immutable when a dispatcher moves it', function () {
    $lesson = mutationLesson('published');

    $replacement = app(ScheduleMutationService::class)->update($lesson, [
        'date' => '2026-09-09',
        'lesson_number' => 2,
    ], reason: 'Перенос из-за мероприятия');

    expect($lesson->fresh()->status)->toBe('cancelled')
        ->and($replacement->status)->toBe('published')
        ->and($replacement->original_lesson_id)->toBe($lesson->id)
        ->and($replacement->date->toDateString())->toBe('2026-09-09')
        ->and(ScheduleChange::query()->where('type', 'replacement')->count())->toBe(1);
});

it('can revert a published replacement without deleting its history', function () {
    $lesson = mutationLesson('published');
    $replacement = app(ScheduleMutationService::class)->update($lesson, [
        'lesson_number' => 2,
    ], reason: 'Больничный');
    $change = ScheduleChange::where('schedule_lesson_id', $replacement->id)->firstOrFail();

    app(ScheduleMutationService::class)->revert($change);

    expect($lesson->fresh()->status)->toBe('published')
        ->and($replacement->fresh()->status)->toBe('cancelled')
        ->and($change->fresh()->reverted_at)->not->toBeNull();
});

it('updates a draft lesson in place and records an audit entry', function () {
    $lesson = mutationLesson();

    $updated = app(ScheduleMutationService::class)->update($lesson, [
        'date' => '2026-09-10',
    ], reason: 'Уточнение сетки');

    expect($updated->id)->toBe($lesson->id)
        ->and($updated->date->toDateString())->toBe('2026-09-10')
        ->and(ScheduleChange::query()->where('type', 'updated')->count())->toBe(1);
});
