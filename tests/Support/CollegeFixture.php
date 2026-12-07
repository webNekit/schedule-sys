<?php

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\GroupCurriculumAssignment;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\SchedulingRule;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\TeacherPosition;
use Database\Seeders\LessonTypesSeeder;

/**
 * Небольшой колледж: Технопарк, Нестерова, Спорткомплекс; группа 2 курса
 * (Технопарк основной + Нестерова) и группа 1 курса (только Нестерова).
 *
 * @return array<string, mixed>
 */
function buildCollege(): array
{
    test()->seed(LessonTypesSeeder::class);

    $year = AcademicYear::factory()->current()->create([
        'name' => '2026-2027', 'year_start' => 2026, 'year_end' => 2027,
        'date_start' => '2026-09-01', 'date_end' => '2027-06-30',
        'first_semester_start' => '2026-09-01', 'first_semester_end' => '2026-12-31',
        'second_semester_start' => '2027-01-11', 'second_semester_end' => '2027-06-30',
    ]);
    $department = Department::factory()->create();
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $position = TeacherPosition::create(['name' => 'Преподаватель', 'is_active' => true]);

    $classroom = RoomType::create(['name' => 'Учебная аудитория', 'can_be_shared' => false, 'is_sport_complex' => false]);
    $sportType = RoomType::create(['name' => 'Спорткомплекс', 'can_be_shared' => false, 'is_sport_complex' => true]);

    $buildings = [];
    foreach (['Технопарк', 'Нестерова', 'Спорткомплекс'] as $i => $name) {
        $buildings[$name] = Building::create(['name' => $name, 'short_name' => $name, 'floors_count' => 1, 'is_active' => true, 'sort_order' => $i]);
    }
    foreach (['Технопарк', 'Нестерова'] as $name) {
        foreach ([1, 2, 3] as $n) {
            Room::create(['building_id' => $buildings[$name]->id, 'room_type_id' => $classroom->id, 'number' => mb_substr($name, 0, 1).$n, 'capacity' => 30, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => $n]);
        }
    }
    Room::create(['building_id' => $buildings['Спорткомплекс']->id, 'room_type_id' => $sportType->id, 'number' => 'Зал 1', 'capacity' => 30, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 1]);

    SchedulingRule::create(['key' => 'building_rotation', 'scope' => 'global', 'is_enabled' => true, 'params' => ['strategy' => 'primary_only']]);
    SchedulingRule::create(['key' => 'sport_complex_day', 'scope' => 'global', 'is_enabled' => true, 'params' => ['companion_buildings' => ['Нестерова'], 'shift1_pairs' => [1, 2], 'shift2_pairs' => [3, 4], 'max_groups_per_teacher_slot' => 2]]);
    SchedulingRule::create(['key' => 'room_capacity', 'scope' => 'global', 'is_enabled' => false, 'severity' => 'soft', 'params' => []]);

    $makeTeacher = function (string $lastName, array $buildingNames) use ($department, $position, $buildings): Teacher {
        $teacher = Teacher::create([
            'department_id' => $department->id, 'position_id' => $position->id,
            'last_name' => $lastName, 'first_name' => 'Тест', 'employment_type' => 'main', 'rate' => 1,
            'max_hours_per_week' => 36, 'min_lessons_per_day' => 0, 'max_lessons_per_day' => 5,
            'has_methodical_day' => false, 'is_active' => true,
        ]);
        foreach ($buildingNames as $i => $name) {
            TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $buildings[$name]->id, 'is_primary' => $i === 0]);
        }

        return $teacher;
    };

    $teachers = [
        'strict' => $makeTeacher('Строгий', ['Нестерова']),
        'both' => $makeTeacher('Двухкорпусный', ['Технопарк', 'Нестерова']),
        'other' => $makeTeacher('Второй', ['Технопарк', 'Нестерова']),
        'pe' => $makeTeacher('Физрук', ['Технопарк', 'Нестерова', 'Спорткомплекс']),
    ];

    $groups = [];
    foreach ([['ТЕСТ-1-25', 2, 1, ['Технопарк', 'Нестерова']], ['ТЕСТ-1-26', 1, 1, ['Нестерова']]] as [$name, $course, $shift, $groupBuildings]) {
        $enrollment = 2026 - $course + 1;
        $group = Group::create([
            'specialty_id' => $specialty->id, 'department_id' => $department->id, 'academic_year_id' => $year->id,
            'name' => $name, 'current_course' => $course, 'students_count' => 25, 'shift' => $shift,
            'status' => 'active', 'enrollment_year' => $enrollment, 'enrollment_date' => "{$enrollment}-09-01", 'is_active' => true,
        ]);
        foreach ($groupBuildings as $i => $buildingName) {
            GroupBuilding::create(['group_id' => $group->id, 'building_id' => $buildings[$buildingName]->id, 'is_primary' => $i === 0]);
        }

        $plan = CurriculumPlan::create(['specialty_id' => $specialty->id, 'academic_year_id' => $year->id, 'name' => "План {$name}", 'group_id' => $group->id, 'course_number' => $course, 'is_active' => true]);
        GroupCurriculumAssignment::create(['group_id' => $group->id, 'curriculum_plan_id' => $plan->id, 'academic_year_id' => $year->id, 'course_number' => $course, 'is_active' => true]);
        $semester = $course * 2 - 1;

        $disciplines = [
            ['ОП.01', 'Математика', 'general', 'strict', 64],
            ['ОП.02', 'Физика', 'general', 'both', 64],
            ['ОП.03', 'Химия', 'general', 'other', 64],
            ['МДК.01.01', 'Профмодуль', 'general', 'both', 64],
            ['СГ.04', 'Физическая культура', 'pe', 'pe', 32],
        ];
        foreach ($disciplines as $i => [$code, $title, $category, $teacherKey, $hours]) {
            $discipline = CurriculumDiscipline::create(['curriculum_plan_id' => $plan->id, 'code' => $code, 'name' => $title, 'category' => $category, 'is_schedulable' => true, 'sort_order' => $i]);
            $semesterRow = CurriculumSemester::create(['discipline_id' => $discipline->id, 'course_number' => $course, 'semester_number' => $semester, 'semester_in_course' => 1, 'hours_total' => $hours, 'hours_practice' => $hours]);
            $td = TeacherDiscipline::create(['teacher_id' => $teachers[$teacherKey]->id, 'discipline_id' => $discipline->id, 'group_id' => $group->id, 'academic_year_id' => $year->id, 'is_primary' => true, 'planned_hours' => $hours, 'actual_hours' => 0]);
            TeacherDisciplineSemester::create(['teacher_discipline_id' => $td->id, 'curriculum_semester_id' => $semesterRow->id, 'planned_hours' => $hours, 'is_active' => true, 'sort_order' => 1, 'group_id' => $group->id]);
        }

        $groups[$name] = $group;
    }

    return compact('buildings', 'teachers', 'groups');
}
