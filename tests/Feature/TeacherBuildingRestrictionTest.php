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
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Services\Schedule\MultiPassScheduleGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('teacher building restriction works correctly', function () {
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();

    // Создаём два корпуса
    $building1 = Building::create(['name' => 'Корпус 1', 'short_name' => 'К1', 'is_active' => true]);
    $building2 = Building::create(['name' => 'Корпус 2 (Технопарк)', 'short_name' => 'ТП', 'is_active' => true]);

    // Создаём аудитории в обоих корпусах
    $roomType = RoomType::create(['name' => 'Обычная', 'requires_lab' => false]);
    $room1 = Room::create([
        'building_id' => $building1->id,
        'room_type_id' => $roomType->id,
        'number' => '101',
        'capacity' => 40,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);
    $room2 = Room::create([
        'building_id' => $building2->id,
        'room_type_id' => $roomType->id,
        'number' => '201',
        'capacity' => 40,
        'is_active' => true,
        'is_available_for_booking' => true,
    ]);

    // Группа привязана к Корпусу 2 (Технопарк)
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

    // Преподаватель 1 — работает ТОЛЬКО в Корпусе 1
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

    // Преподаватель 2 — работает ТОЛЬКО в Корпусе 2 (Технопарк)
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
        'hours_total' => 10,
        'hours_lecture' => 4,
        'hours_practice' => 6,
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

    // Тестируем логику выбора корпуса
    $multiPass = app(MultiPassScheduleGenerator::class);
    $reflection = new ReflectionClass($multiPass);

    // Тестируем pickBuildingForGroupDay - должен вернуть корпус группы (Технопарк)
    $groupBuildingMethod = $reflection->getMethod('pickBuildingForGroupDay');
    $groupBuilding = $groupBuildingMethod->invoke($multiPass, $group, Carbon::parse('2026-09-07'));
    expect($groupBuilding->id)->toBe($building2->id); // Группа в Технопарке

    // Тестируем checkTeacherBuildingRestriction
    $checkMethod = $reflection->getMethod('checkTeacherBuildingRestriction');

    // Преподаватель 1 (только Корпус 1) НЕ должен работать в Корпусе 2 (Технопарк)
    $result1 = $checkMethod->invoke($multiPass, $teacher1, $building2->id);
    expect($result1)->toBeFalse();

    // Преподаватель 1 ДОЛЖЕН работать в Корпусе 1
    $result2 = $checkMethod->invoke($multiPass, $teacher1, $building1->id);
    expect($result2)->toBeTrue();

    // Преподаватель 2 (только Корпус 2) ДОЛЖЕН работать в Корпусе 2 (Технопарк)
    $result3 = $checkMethod->invoke($multiPass, $teacher2, $building2->id);
    expect($result3)->toBeTrue();

    // Преподаватель 2 НЕ должен работать в Корпусе 1
    $result4 = $checkMethod->invoke($multiPass, $teacher2, $building1->id);
    expect($result4)->toBeFalse();

    // Преподаватель без привязки к корпусу ДОЛЖЕН работать в любом корпусе
    $teacherNoBuilding = Teacher::create([
        'department_id' => $department->id,
        'position_id' => TeacherPosition::create(['name' => 'ПП', 'is_active' => true])->id,
        'last_name' => 'БезКорпуса',
        'first_name' => 'Алексей',
        'middle_name' => 'Сергеевич',
        'full_name' => 'БезКорпуса Алексей Сергеевич',
        'short_name' => 'БезКорпуса А.С.',
        'is_active' => true,
        'max_hours_per_week' => 36,
        'working_days' => [1, 2, 3, 4, 5],
        'working_lesson_numbers' => [1, 2, 3, 4, 5, 6],
    ]);
    $result5 = $checkMethod->invoke($multiPass, $teacherNoBuilding, $building1->id);
    expect($result5)->toBeTrue(); // Без привязки - может работать везде
    $result6 = $checkMethod->invoke($multiPass, $teacherNoBuilding, $building2->id);
    expect($result6)->toBeTrue(); // Без привязки - может работать везде
});
