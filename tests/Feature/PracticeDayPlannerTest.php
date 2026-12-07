<?php

declare(strict_types=1);

use App\Models\CurriculumPractice;
use App\Models\TeacherDiscipline;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\PracticeDayPlanner;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;

it('uses the agreed daily practice norms including production Monday transfer', function (int $course, string $type, array $expected) {
    $planner = app(PracticeDayPlanner::class);
    $monday = Carbon::parse('2026-11-09');
    foreach ($expected as $offset => $pairs) {
        expect($planner->pairsForDay($course, $type, $monday->copy()->addDays($offset)))->toBe($pairs);
    }
})->with([
    [2, 'edu_practice', [4, 4, 4, 3, 3, 0, 0]],
    [2, 'prod_practice', [4, 4, 4, 3, 3, 0, 0]],
    [3, 'edu_practice', [0, 3, 3, 4, 4, 4, 0]],
    [4, 'prod_practice', [4, 3, 3, 4, 4, 0, 0]],
]);

it('places a complete unambiguous practice day with teachers and pair hours', function () {
    Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $td = TeacherDiscipline::where('group_id', $group->id)->where('teacher_id', $college['teachers']['strict']->id)->firstOrFail();
        $td->discipline->update(['code' => 'УП.01', 'category' => 'practice']);
        CurriculumPractice::create(['curriculum_plan_id' => $td->discipline->curriculum_plan_id, 'course_number' => 2, 'type' => 'edu_practice', 'symbol' => 'У', 'start_date' => '2026-11-09', 'end_date' => '2026-11-13']);
        $result = app(ScheduleGeneratorService::class)->generateForDay(Carbon::parse('2026-11-09'), [$group->id]);
        $rows = $result->version->lessons()->get();
        expect($rows)->toHaveCount(4)->and($rows->pluck('teacher_id')->unique()->all())->toBe([$td->teacher_id])
            ->and($rows->pluck('discipline_id')->unique()->all())->toBe([$td->discipline_id]);
        expect($result->totalLessons)->toBe(4);
    } finally {
        Carbon::setTestNow();
        ConflictCheckerService::clearVersionScope();
    }
});

it('uses an explicitly bound non-schedulable practice discipline', function () {
    Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $td = TeacherDiscipline::where('group_id', $group->id)->where('teacher_id', $college['teachers']['strict']->id)->firstOrFail();
        $td->discipline->update(['code' => 'УП.01', 'category' => 'practice', 'is_schedulable' => false]);
        CurriculumPractice::create([
            'curriculum_plan_id' => $td->discipline->curriculum_plan_id,
            'discipline_id' => $td->discipline_id,
            'course_number' => 2,
            'type' => 'edu_practice',
            'symbol' => 'У',
            'start_date' => '2026-11-09',
            'end_date' => '2026-11-13',
        ]);

        $result = app(ScheduleGeneratorService::class)->generateForDay(Carbon::parse('2026-11-09'), [$group->id]);
        $rows = $result->version->lessons()->get();

        expect($rows)->toHaveCount(4)
            ->and($rows->pluck('discipline_id')->unique()->all())->toBe([$td->discipline_id])
            ->and($rows->pluck('teacher_id')->unique()->all())->toBe([$td->teacher_id])
            ->and($rows->pluck('is_service_marker')->filter())->toBeEmpty();
    } finally {
        Carbon::setTestNow();
        ConflictCheckerService::clearVersionScope();
    }
});

it('does not silently assign the first practice when the calendar is ambiguous', function () {
    Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $group = $college['groups']['ТЕСТ-1-25'];
        $rows = TeacherDiscipline::with('discipline')->where('group_id', $group->id)->take(2)->get();
        foreach ($rows as $i => $row) {
            $row->discipline->update(['code' => 'УП.0'.($i + 1), 'category' => 'practice']);
        }
        CurriculumPractice::create(['curriculum_plan_id' => $rows->first()->discipline->curriculum_plan_id, 'course_number' => 2, 'type' => 'edu_practice', 'symbol' => 'У', 'start_date' => '2026-11-09', 'end_date' => '2026-11-13']);
        $result = app(ScheduleGeneratorService::class)->generateForDay(Carbon::parse('2026-11-09'), [$group->id]);
        expect($result->warnings)->not->toBeEmpty();
        expect($result->version->lessons()->whereNotNull('discipline_id')->count())->toBe(0);
        expect(collect($result->conflictDetails)->pluck('conflict_type'))->toContain('unresolved_practice');
    } finally {
        Carbon::setTestNow();
        ConflictCheckerService::clearVersionScope();
    }
});
