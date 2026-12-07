<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherPosition;
use App\Services\Schedule\ControlPointsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    LessonType::firstOrCreate(['code' => 'consultation'], ['name' => 'Консультация']);
    LessonType::firstOrCreate(['code' => 'course_project'], ['name' => 'Курсовой проект']);
    LessonType::firstOrCreate(['code' => 'course_work'], ['name' => 'Курсовая работа']);

    $this->department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $this->department->id]);
    $this->year = AcademicYear::factory()->current()->create();

    $this->group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $this->department->id,
        'academic_year_id' => $this->year->id,
        'current_course' => 1,
        'is_active' => true,
        'status' => 'active',
    ]);

    $this->plan = CurriculumPlan::create([
        'name' => 'Учебный план',
        'academic_year_id' => $this->year->id,
        'specialty_id' => $specialty->id,
        'group_id' => $this->group->id,
    ]);

    GroupCurriculumAssignment::create([
        'group_id' => $this->group->id,
        'curriculum_plan_id' => $this->plan->id,
        'academic_year_id' => $this->year->id,
        'course_number' => 1,
        'is_active' => true,
    ]);

    $this->discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $this->plan->id,
        'name' => 'Информатика',
        'code' => 'ОУД.03',
        'is_schedulable' => true,
    ]);

    $this->semester = CurriculumSemester::create([
        'discipline_id' => $this->discipline->id,
        'semester_number' => 1,
        'course_number' => 1,
        'semester_in_course' => 1,
        'hours_total' => 100,
        'hours_lecture' => 60,
        'hours_consultation' => 10,
        'course_project_hours' => 6,
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $this->teacher = Teacher::create([
        'department_id' => $this->department->id,
        'position_id' => $position->id,
        'last_name' => 'Сидоров',
        'first_name' => 'Семён',
        'short_name' => 'Сидоров С.С.',
        'is_active' => true,
    ]);

    $teacherDiscipline = TeacherDiscipline::create([
        'academic_year_id' => $this->year->id,
        'teacher_id' => $this->teacher->id,
        'discipline_id' => $this->discipline->id,
        'group_id' => $this->group->id,
    ]);

    TeacherDisciplineSemester::create([
        'teacher_discipline_id' => $teacherDiscipline->id,
        'curriculum_semester_id' => $this->semester->id,
        'group_id' => $this->group->id,
        'planned_hours' => 10,
        'is_active' => true,
    ]);

    $this->service = app(ControlPointsService::class);
});

it('reads planned hours from the matching plan column', function () {
    expect($this->service->plannedHours($this->semester, 'consultation'))->toBe(10)
        ->and($this->service->plannedHours($this->semester, 'course_project'))->toBe(6)
        ->and($this->service->plannedHours($this->semester, 'course_work'))->toBe(6)
        ->and($this->service->plannedHours($this->semester, 'unknown'))->toBe(0);
});

it('lists control points with planned hours for the group semester', function () {
    $rows = $this->service->summaryForGroup($this->group, 1);

    expect($rows)->toHaveCount(3);

    $consultation = collect($rows)->firstWhere('type_code', 'consultation');
    expect($consultation['planned'])->toBe(10)
        ->and($consultation['conducted'])->toBe(0.0)
        ->and($consultation['remaining'])->toEqual(10)
        ->and($consultation['discipline_name'])->toBe('Информатика');
});

it('records control point hours without touching the group schedule hours', function () {
    $result = $this->service->record(
        $this->group,
        $this->semester->id,
        $this->discipline->id,
        $this->teacher->id,
        'consultation',
        4.0,
        '2026-10-05',
        'Первая консультация',
    );

    expect($result['ok'])->toBeTrue();

    $record = HoursTracking::find($result['id']);
    expect($record)->not->toBeNull()
        ->and($record->schedule_lesson_id)->toBeNull()
        ->and($record->counts_for_group)->toBeFalse()
        ->and((float) $record->hours_conducted)->toBe(4.0)
        ->and($record->notes)->toBe('Первая консультация');

    $consultation = collect($this->service->summaryForGroup($this->group, 1))
        ->firstWhere('type_code', 'consultation');

    expect($consultation['conducted'])->toBe(4.0)
        ->and($consultation['remaining'])->toEqual(6);
});

it('rejects control point hours above the plan', function () {
    $result = $this->service->record(
        $this->group,
        $this->semester->id,
        $this->discipline->id,
        $this->teacher->id,
        'consultation',
        12.0,
        '2026-10-05',
    );

    expect($result['ok'])->toBeFalse()
        ->and($result['message'])->toContain('осталось 10 ч')
        ->and(HoursTracking::count())->toBe(0);
});

it('rejects an unknown control point type and non-positive hours', function () {
    $bad = $this->service->record($this->group, $this->semester->id, $this->discipline->id, $this->teacher->id, 'unknown', 2.0, '2026-10-05');
    $zero = $this->service->record($this->group, $this->semester->id, $this->discipline->id, $this->teacher->id, 'consultation', 0.0, '2026-10-05');

    expect($bad['ok'])->toBeFalse()
        ->and($zero['ok'])->toBeFalse()
        ->and(HoursTracking::count())->toBe(0);
});

it('cancels a recorded control point', function () {
    $result = $this->service->record($this->group, $this->semester->id, $this->discipline->id, $this->teacher->id, 'consultation', 4.0, '2026-10-05');

    expect($this->service->cancel($result['id']))->toBeTrue()
        ->and(HoursTracking::find($result['id'])->is_cancelled)->toBeTrue();

    // Отменённые часы не попадают в сводку.
    $consultation = collect($this->service->summaryForGroup($this->group, 1))
        ->firstWhere('type_code', 'consultation');
    expect($consultation['conducted'])->toBe(0.0);
});

it('does not cancel a record that belongs to a schedule lesson', function () {
    $building = Building::create(['name' => 'Корпус', 'short_name' => 'К', 'is_active' => true]);
    $roomType = RoomType::create(['name' => 'Аудитория']);
    $room = Room::create([
        'building_id' => $building->id, 'room_type_id' => $roomType->id,
        'number' => '101', 'capacity' => 30, 'is_active' => true, 'is_available_for_booking' => true,
    ]);
    $version = ScheduleVersion::create([
        'name' => 'Версия', 'status' => 'published', 'academic_year_id' => $this->year->id,
        'date_from' => '2026-10-05', 'date_to' => '2026-10-11',
    ]);
    $lesson = ScheduleLesson::create([
        'version_id' => $version->id, 'date' => '2026-10-05', 'lesson_number' => 1, 'shift' => 1,
        'group_id' => $this->group->id, 'discipline_id' => $this->discipline->id,
        'lesson_type_id' => $this->service->lessonTypeId('consultation'), 'teacher_id' => $this->teacher->id,
        'room_id' => $room->id, 'building_id' => $building->id, 'status' => 'active',
    ]);

    $record = HoursTracking::create([
        'group_id' => $this->group->id,
        'discipline_id' => $this->discipline->id,
        'teacher_id' => $this->teacher->id,
        'semester_id' => $this->semester->id,
        'academic_year_id' => $this->year->id,
        'lesson_type_id' => $this->service->lessonTypeId('consultation'),
        'date' => '2026-10-05',
        'hours_conducted' => 2,
        'counts_for_group' => true,
        'schedule_lesson_id' => $lesson->id,
    ]);

    expect($this->service->cancel($record->id))->toBeFalse()
        ->and($record->fresh()->is_cancelled)->toBeFalse()
        ->and($this->service->cancel(999999))->toBeFalse();
});

it('returns only control point records of the group', function () {
    $this->service->record($this->group, $this->semester->id, $this->discipline->id, $this->teacher->id, 'course_project', 3.0, '2026-10-06');

    $records = $this->service->recordsForGroup($this->group);

    expect($records)->toHaveCount(1)
        ->and($records->first()->lessonType->code)->toBe('course_project')
        ->and($records->first()->schedule_lesson_id)->toBeNull();
});

it('finds teachers assigned to the semester', function () {
    $teachers = $this->service->teachersForSemester($this->semester->id, $this->group->id);

    expect($teachers->pluck('id')->all())->toBe([$this->teacher->id]);
});
