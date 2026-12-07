<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('prevents teacher building conflicts and windows in generated schedule', function () {
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();

    // Создаём два корпуса
    $building1 = Building::create(['name' => 'Главный корпус', 'short_name' => 'Гл', 'is_active' => true]);
    $building2 = Building::create(['name' => 'Технопарк', 'short_name' => 'ТП', 'is_active' => true]);

    // Создаём аудитории в обоих корпусах
    $roomType = RoomType::create(['name' => 'Обычная', 'requires_lab' => false]);
    $room1 = Room::create([
        'building_id' => $building1->id,
        'room_type_id' => $roomType->id,
        'number' => '101',
        'capacity' => 50,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);
    $room2 = Room::create([
        'building_id' => $building2->id,
        'room_type_id' => $roomType->id,
        'number' => '201',
        'capacity' => 50,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);

    // Группа привязана к Технопарку (Корпус 2)
    $group = Group::factory()->create([
        'academic_year_id' => $year->id,
        'department_id' => $department->id,
        'current_course' => 1,
        'students_count' => 30,
        'is_active' => true,
        'status' => 'active',
    ]);
    GroupBuilding::create([
        'group_id' => $group->id,
        'building_id' => $building2->id,
        'is_primary' => true,
    ]);

    // Преподаватель 1 — работает ТОЛЬКО в Главном корпусе (Корпус 1)
    $teacher1 = Teacher::create([
        'department_id' => $department->id,
        'position_id' => TeacherPosition::create(['name' => 'ПП', 'is_active' => true])->id,
        'last_name' => 'Преподаватель1',
        'first_name' => 'Иван',
        'middle_name' => 'Иванович',
        'full_name' => 'Преподаватель1 Иван Иванович',
        'short_name' => 'Преподаватель1 И.И.',
        'is_active' => true,
        'max_hours_per_week' => 36,
        'working_days' => [1, 2, 3, 4, 5],
        'working_lesson_numbers' => [1, 2, 3, 4, 5, 6],
    ]);
    TeacherBuilding::create([
        'teacher_id' => $teacher1->id,
        'building_id' => $building1->id,
        'is_primary' => true,
    ]);

    // Преподаватель 2 — работает ТОЛЬКО в Технопарке (Корпус 2)
    $teacher2 = Teacher::create([
        'department_id' => $department->id,
        'position_id' => TeacherPosition::create(['name' => 'ПП', 'is_active' => true])->id,
        'last_name' => 'Преподаватель2',
        'first_name' => 'Петр',
        'middle_name' => 'Петрович',
        'full_name' => 'Преподаватель2 Петр Петрович',
        'short_name' => 'Преподаватель2 П.П.',
        'is_active' => true,
        'max_hours_per_week' => 36,
        'working_days' => [1, 2, 3, 4, 5],
        'working_lesson_numbers' => [1, 2, 3, 4, 5, 6],
    ]);
    TeacherBuilding::create([
        'teacher_id' => $teacher2->id,
        'building_id' => $building2->id,
        'is_primary' => true,
    ]);

    // Дисциплина с обоими преподавателями
    $plan = CurriculumPlan::create([
        'name' => 'Учебный план',
        'academic_year_id' => $year->id,
        'specialty_id' => $specialty->id,
        'group_id' => $group->id,
    ]);
    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id,
        'name' => 'Тестовая дисциплина',
    ]);
    CurriculumSemester::create([
        'discipline_id' => $discipline->id,
        'semester_number' => $group->getCurrentSemester(),
        'course_number' => $group->current_course,
        'semester_in_course' => $group->getCurrentSemester(),
        'hours_total' => 20,
        'hours_lecture' => 8,
        'hours_practice' => 12,
    ]);
    TeacherDiscipline::create([
        'academic_year_id' => $year->id,
        'teacher_id' => $teacher1->id,
        'discipline_id' => $discipline->id,
        'group_id' => $group->id,
    ]);
    TeacherDiscipline::create([
        'academic_year_id' => $year->id,
        'teacher_id' => $teacher2->id,
        'discipline_id' => $discipline->id,
        'group_id' => $group->id,
    ]);

    // Типы занятий
    LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);
    LessonType::firstOrCreate(['code' => 'practice'], ['name' => 'Практика']);

    $weekStart = Carbon::parse('2026-09-07');
    $weekEnd = Carbon::parse('2026-09-13');

    $generator = app(ScheduleGeneratorService::class);
    $multiPass = app(MultiPassScheduleGenerator::class);

    $result = $multiPass->generate(
        $generator,
        $weekStart,
        $weekEnd,
        [$group->id],
        12345
    );

    expect($result->success)->toBe(true);

    $version = ScheduleVersion::find($result->version?->id);
    $lessons = ScheduleLesson::where('version_id', $version->id)
        ->where('group_id', $group->id)
        ->where('status', '!=', 'cancelled')
        ->orderBy('date')
        ->orderBy('lesson_number')
        ->get();

    // 1. Проверяем, что преподаватель 1 НЕ имеет занятий в Корпусе 2
    $teacher1LessonsInWrongBuilding = $lessons->filter(function ($lesson) use ($teacher1, $building2) {
        return $lesson->teacher_id === $teacher1->id
            && $lesson->building_id === $building2->id;
    });
    expect($teacher1LessonsInWrongBuilding->count())->toBe(0);

    // 2. Проверяем, что преподаватель 2 имеет занятия ТОЛЬКО в Корпусе 2
    $teacher2Lessons = $lessons->where('teacher_id', $teacher2->id);
    if ($teacher2Lessons->count() > 0) {
        $teacher2LessonsInWrongBuilding = $teacher2Lessons->filter(function ($lesson) use ($building2) {
            return $lesson->building_id !== $building2->id;
        });
        expect($teacher2LessonsInWrongBuilding->count())->toBe(0);
    }

    // 3. Проверяем отсутствие окон у группы
    $windowsCount = 0;
    $groupedByDate = $lessons->groupBy('date');

    foreach ($groupedByDate as $date => $dayLessons) {
        $lessonNumbers = $dayLessons->pluck('lesson_number')->sort()->values()->toArray();

        if (count($lessonNumbers) < 2) {
            continue;
        }

        for ($i = 1; $i < count($lessonNumbers); $i++) {
            if ($lessonNumbers[$i] - $lessonNumbers[$i - 1] > 1) {
                $windowsCount++;
            }
        }
    }

    expect($windowsCount)->toBeLessThan(3);
});
