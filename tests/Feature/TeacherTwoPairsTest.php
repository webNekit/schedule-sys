<?php

use App\Models\CurriculumDiscipline;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Services\Schedule\GroupMinPairsEnforcer;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;

/**
 * Сдвоенная пара новому преподавателю сверх недельного лимита группы: чтобы не выйти за лимит,
 * убирается крайняя пара в другом длинном дне группы — только если у её преподавателя
 * остаётся ≥ 2 пар без окна, а у группы ≥ 3 пар.
 */
it('trims an edge pair of a long day so a teacher can get two pairs instead of one', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $versionId = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id])->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $building = $college['buildings']['Нестерова'];
    $rooms = Room::where('building_id', $building->id)->orderBy('id')->pluck('id')->all();
    $disciplines = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'general')->orderBy('sort_order')->get();
    $make = fn (string $date, int $slot, string $teacherKey, int $i) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => 1,
        'group_id' => $group->id, 'discipline_id' => $disciplines[$i]->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $rooms[0], 'building_id' => $building->id,
        'status' => 'draft', 'is_auto_generated' => true,
    ]);
    // Понедельник — 4 пары: у «both» 1–3, у «other» одна 4-я (её убирать нельзя — останется 0).
    $make('2026-11-09', 1, 'both', 1);
    $make('2026-11-09', 2, 'both', 3);
    $make('2026-11-09', 3, 'both', 1);
    $make('2026-11-09', 4, 'other', 0);
    // Вторник — 3 пары: короче нельзя.
    $make('2026-11-10', 1, 'strict', 2);
    $make('2026-11-10', 2, 'strict', 2);
    $make('2026-11-10', 3, 'strict', 2);

    $enforcer = app(GroupMinPairsEnforcer::class);
    expect($enforcer->trimWeek($group, '2026-11-11', $versionId, dryRun: true))->toBeTrue()
        ->and(ScheduleLesson::where('version_id', $versionId)->count())->toBe(7);

    expect($enforcer->trimWeek($group, '2026-11-11', $versionId))->toBeTrue();
    $monday = ScheduleLesson::where('version_id', $versionId)->whereDate('date', '2026-11-09')->pluck('lesson_number')->sort()->values()->all();
    expect($monday)->toBe([2, 3, 4])
        ->and(ScheduleLesson::where('version_id', $versionId)->whereDate('date', '2026-11-10')->count())->toBe(3);

    // Больше убрать нечего: в понедельнике 3 пары, вторник — 3 пары.
    expect($enforcer->trimWeek($group, '2026-11-11', $versionId))->toBeFalse();
});
