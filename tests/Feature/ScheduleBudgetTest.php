<?php

declare(strict_types=1);

use App\Models\CurriculumPractice;
use App\Models\CurriculumSemester;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\ScheduleConflict;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SystemSetting;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherRoom;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\GroupMinPairsEnforcer;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\RoomPriorityOptimizer;
use App\Services\Schedule\ScheduleBudgetService;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\SchedulePublicationValidator;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Carbon::setTestNow('2026-11-09');
    $this->college = buildCollege();
    $this->group = $this->college['groups']['ТЕСТ-1-25'];
    $this->teacher = $this->college['teachers']['strict'];
    $this->assignment = TeacherDiscipline::where('group_id', $this->group->id)->where('teacher_id', $this->teacher->id)->firstOrFail();
    $this->load = $this->assignment->semesters()->firstOrFail();
    $this->semester = $this->load->curriculumSemester;
    $this->budget = app(ScheduleBudgetService::class);
    $this->version = ScheduleVersion::create(['name' => 'Budget', 'status' => 'draft', 'academic_year_id' => $this->assignment->academic_year_id, 'date_from' => '2026-11-09', 'date_to' => '2027-01-31']);
    $room = Room::where('building_id', $this->college['buildings']['Нестерова']->id)->firstOrFail();
    $this->attributes = ['version_id' => $this->version->id, 'group_id' => $this->group->id, 'discipline_id' => $this->assignment->discipline_id, 'teacher_id' => $this->teacher->id, 'date' => '2026-11-09', 'lesson_number' => 1, 'shift' => 1, 'room_id' => $room->id, 'building_id' => $room->building_id, 'lesson_type_id' => LessonType::where('code', 'practice')->value('id'), 'status' => 'draft', 'is_auto_generated' => true];
});

afterEach(function () {
    Carbon::setTestNow();
    ConflictCheckerService::clearVersionScope();
});

it('reserves teacher hours in the draft even when the group has hours left', function () {
    $this->load->update(['planned_hours' => 2]);
    ScheduleLesson::create($this->attributes);
    expect($this->budget->remainingGroup($this->version->id, $this->group, $this->assignment->discipline_id, now()))->toBe(62)
        ->and($this->budget->canAdd($this->version->id, $this->group, $this->assignment->discipline_id, $this->teacher, now()))->toBeFalse();
    $place = new ReflectionMethod(MultiPassScheduleGenerator::class, 'tryPlaceLesson');
    expect($place->invoke(app(MultiPassScheduleGenerator::class), $this->version, $this->group, $this->assignment->discipline, '2026-11-09', 2))->toBeFalse();
    expect(ScheduleLesson::count())->toBe(1);
});

it('does not reserve a full pair when only one hour remains', function () {
    $this->load->update(['planned_hours' => 1]);
    expect($this->budget->canAdd($this->version->id, $this->group, $this->assignment->discipline_id, $this->teacher, now()))->toBeFalse();
});

it('separates draft reservations across the configured semester boundary', function () {
    ScheduleLesson::create($this->attributes);
    $second = CurriculumSemester::create(['discipline_id' => $this->assignment->discipline_id, 'semester_number' => 4, 'course_number' => 2, 'semester_in_course' => 2, 'hours_total' => 4, 'hours_practice' => 4]);
    TeacherDisciplineSemester::create(['teacher_discipline_id' => $this->assignment->id, 'group_id' => $this->group->id, 'curriculum_semester_id' => $second->id, 'planned_hours' => 4, 'is_active' => true]);
    $date = Carbon::parse('2027-01-11');
    expect($this->budget->remainingGroup($this->version->id, $this->group, $this->assignment->discipline_id, $date))->toBe(4)
        ->and($this->budget->remainingTeacher($this->version->id, $this->group, $this->assignment->discipline_id, $this->teacher, $date))->toBe(4);
});

it('counts subgroup teachers individually and a group pair once', function () {
    ScheduleLesson::create($this->attributes);
    $other = $this->college['teachers']['other'];
    $td = TeacherDiscipline::create(['teacher_id' => $other->id, 'group_id' => $this->group->id, 'discipline_id' => $this->assignment->discipline_id, 'academic_year_id' => $this->assignment->academic_year_id]);
    TeacherDisciplineSemester::create(['teacher_discipline_id' => $td->id, 'curriculum_semester_id' => $this->semester->id, 'group_id' => $this->group->id, 'planned_hours' => 64, 'is_active' => true]);
    ScheduleLesson::create(array_replace($this->attributes, ['teacher_id' => $other->id, 'room_id' => null, 'is_parallel_secondary' => true]));
    expect($this->budget->remainingGroup($this->version->id, $this->group, $this->assignment->discipline_id, now()))->toBe(62)
        ->and($this->budget->remainingTeacher($this->version->id, $this->group, $this->assignment->discipline_id, $other, now()))->toBe(62)
        ->and($this->budget->remainingWeek($this->version->id, $this->group, now()))->toBe(34);
});

it('counts historical hours towards the remaining weekly capacity', function () {
    HoursTracking::create(['group_id' => $this->group->id, 'discipline_id' => $this->assignment->discipline_id, 'teacher_id' => $this->teacher->id, 'semester_id' => $this->semester->id, 'academic_year_id' => $this->assignment->academic_year_id, 'date' => '2026-11-09', 'hours_conducted' => 36, 'lesson_type_id' => $this->attributes['lesson_type_id'], 'counts_for_group' => true, 'is_cancelled' => false]);
    expect($this->budget->canAdd($this->version->id, $this->group, $this->assignment->discipline_id, $this->teacher, Carbon::parse('2026-11-10')))->toBeFalse();
});

it('does not add a double during repairs beyond the teacher assignment', function () {
    $this->load->update(['planned_hours' => 2]);
    TeacherDisciplineSemester::where('id', '!=', $this->load->id)->update(['planned_hours' => 0]);
    $method = new ReflectionMethod(GroupMinPairsEnforcer::class, 'addDoubleAt');
    expect($method->invoke(app(GroupMinPairsEnforcer::class), $this->group, '2026-11-09', [1, 2], false, $this->college['buildings']['Нестерова']->id, $this->version->id))->toBeFalse();
    expect(ScheduleLesson::count())->toBe(0);
});

it('reports malformed lessons and budget excess without modifying stored data', function () {
    $this->load->update(['planned_hours' => 0]);
    ScheduleLesson::create($this->attributes);
    ScheduleLesson::create(array_replace($this->attributes, ['lesson_number' => 2, 'teacher_id' => null, 'discipline_id' => null]));
    $conflict = ScheduleConflict::create(['version_id' => $this->version->id, 'date' => '2026-11-09', 'conflict_type' => 'existing', 'severity' => 'warning', 'description' => 'Keep me', 'is_resolved' => false]);
    $issues = app(ConflictCheckerService::class)->checkVersionForRange($this->version->id, persist: false);
    expect(collect($issues)->pluck('conflict_type'))->toContain('incomplete_lesson', 'teacher_hours_exceeded');
    expect(fn () => $this->version->publish(null))->toThrow(ValidationException::class);
    expect($this->version->fresh()->status)->toBe('draft')->and(HoursTracking::count())->toBe(0)
        ->and(ScheduleLesson::withTrashed()->count())->toBe(2)->and($conflict->fresh()->description)->toBe('Keep me');
});

it('keeps generated schedules within all group and teacher budgets after repairs', function () {
    $this->load->update(['planned_hours' => 4]);
    $result = app(MultiPassScheduleGenerator::class)->generate(app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-15'), [$this->group->id], 42);
    $issues = app(SchedulePublicationValidator::class)->accountingIssues($result->version);
    expect($issues)->toBeEmpty();
    expect($result->version->lessons()->where('teacher_id', $this->teacher->id)->count())->toBeLessThanOrEqual(2);
    expect($result->version->lessons()->whereNotNull('teacher_id')->count())->toBeGreaterThan(0);
});

it('initializes lesson types for the first multi pass and respects a partial week', function () {
    $result = app(MultiPassScheduleGenerator::class)->generate(app(ScheduleGeneratorService::class), Carbon::parse('2026-11-11'), Carbon::parse('2026-11-13'), [$this->group->id], 42);
    $rows = $result->version->lessons()->with('lessonType')->get();
    expect($rows)->not->toBeEmpty();
    expect($rows->every(fn ($lesson) => $lesson->date->betweenIncluded(Carbon::parse('2026-11-11'), Carbon::parse('2026-11-13'))))->toBeTrue();
    expect($rows->pluck('lessonType.code')->unique()->values()->all())->toBe(['practice']);
});

it('retains conflict history when checks are repeated', function () {
    ScheduleLesson::create(array_replace($this->attributes, ['teacher_id' => null]));
    $checker = app(ConflictCheckerService::class);
    $checker->checkVersion($this->version->id);
    $ids = ScheduleConflict::pluck('id')->all();
    $checker->checkVersion($this->version->id);
    expect(ScheduleConflict::whereIn('id', $ids)->count())->toBe(count($ids))
        ->and(ScheduleConflict::count())->toBe(count($ids));
});

it('rejects theory additions on a practice day even when budgets are available', function () {
    CurriculumPractice::create(['curriculum_plan_id' => $this->assignment->discipline->curriculum_plan_id, 'course_number' => 2, 'type' => 'edu_practice', 'symbol' => 'У', 'start_date' => '2026-11-09', 'end_date' => '2026-11-13']);
    expect($this->budget->canAdd($this->version->id, $this->group, $this->assignment->discipline_id, $this->teacher, now()))->toBeFalse();
    $plan = app(MovePlanner::class)->planAddLesson($this->version->id, $this->group->id, '2026-11-09', 1, $this->assignment->discipline_id, $this->teacher->id);
    expect($plan['status'])->toBe('bad')->and($plan['operations'])->toBeEmpty();
});

it('preserves pinned rooms and retired records during room optimization', function () {
    $pinned = ScheduleLesson::create($this->attributes + ['is_pinned' => true]);
    $retired = ScheduleLesson::create(array_replace($this->attributes, ['lesson_number' => 2]));
    $retired->delete();
    $preferred = Room::where('building_id', $this->attributes['building_id'])->where('id', '!=', $this->attributes['room_id'])->firstOrFail();
    TeacherRoom::create(['teacher_id' => $this->teacher->id, 'room_id' => $preferred->id, 'priority' => 1]);
    app(RoomPriorityOptimizer::class)->optimize($this->version->id);
    expect($pinned->fresh()->room_id)->toBe($this->attributes['room_id']);
    expect(ScheduleLesson::withTrashed()->find($retired->id))->not->toBeNull();
});

it('fills gaps between pinned lessons before ordinary days consume available teachers', function () {
    ScheduleLesson::create($this->attributes + ['is_pinned' => true]);
    ScheduleLesson::create(array_replace($this->attributes, ['lesson_number' => 4, 'is_pinned' => true]));
    app(GroupMinPairsEnforcer::class)->completePinnedDays($this->version->id);
    expect($this->version->lessons()->orderBy('lesson_number')->pluck('lesson_number')->all())->toBe([1, 2, 3, 4]);
    expect($this->version->lessons()->where('is_pinned', true)->count())->toBe(2);
    expect(app(SchedulePublicationValidator::class)->accountingIssues($this->version))->toBeEmpty();
});

it('refuses to publish an empty schedule', function () {
    expect(fn () => $this->version->publish(null))->toThrow(ValidationException::class);
    expect($this->version->fresh()->status)->toBe('draft')->and(HoursTracking::count())->toBe(0);
});

it('checks resources against other published group schedules before publication', function () {
    ScheduleLesson::create($this->attributes);
    $published = ScheduleVersion::create(['name' => 'Published', 'status' => 'published', 'academic_year_id' => $this->assignment->academic_year_id, 'date_from' => '2026-11-09', 'date_to' => '2026-11-15']);
    ScheduleLesson::create(array_replace($this->attributes, ['version_id' => $published->id, 'group_id' => $this->college['groups']['ТЕСТ-1-26']->id]));
    $issues = app(SchedulePublicationValidator::class)->accountingIssues($this->version);
    expect(collect($issues)->pluck('conflict_type'))->toContain('published_resource_overlap');
});

it('moves an existing pair from a long day when the weekly budget cannot fill a short day', function () {
    SystemSetting::updateOrCreate(['key' => 'weekly_hours_total'], ['value' => '14', 'type' => 'integer', 'group' => 'schedule']);
    foreach ([['2026-11-09', [1, 2, 3, 4, 5]], ['2026-11-13', [4, 5]]] as [$date, $slots]) {
        foreach ($slots as $slot) {
            ScheduleLesson::create(array_replace($this->attributes, ['date' => $date, 'lesson_number' => $slot, 'is_pinned' => $date === '2026-11-13']));
        }
    }
    $method = new ReflectionMethod(GroupMinPairsEnforcer::class, 'rebalanceShortDay');
    expect($method->invoke(app(GroupMinPairsEnforcer::class), $this->group, '2026-11-13', $this->version->id, 3))->toBe(1);
    expect($this->version->lessons()->whereDate('date', '2026-11-13')->count())->toBe(3)
        ->and($this->version->lessons()->count())->toBe(7);
});
