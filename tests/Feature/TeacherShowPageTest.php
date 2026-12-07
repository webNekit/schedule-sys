<?php

use App\Http\Livewire\Teachers\Show;
use App\Http\Livewire\Teachers\TeacherWorkloadDashboard;
use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\Department;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Models\TeacherRoom;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

it('opens the teacher page with assigned rooms that have no name', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    AcademicYear::factory()->current()->create();
    $department = Department::factory()->create();
    $position = TeacherPosition::create(['name' => 'Преподаватель', 'is_active' => true]);
    $type = RoomType::create(['name' => 'Учебная аудитория', 'short_name' => 'Уч.', 'can_be_shared' => false, 'is_sport_complex' => false]);
    $building = Building::create(['name' => 'Нестерова', 'short_name' => 'Нестерова', 'floors_count' => 1, 'is_active' => true, 'sort_order' => 1]);
    $room = Room::create(['building_id' => $building->id, 'room_type_id' => $type->id, 'number' => '21', 'capacity' => 30, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 1]);

    $teacher = Teacher::create([
        'department_id' => $department->id, 'position_id' => $position->id,
        'last_name' => 'Алексеева', 'first_name' => 'Наталья', 'middle_name' => 'Викторовна',
        'employment_type' => 'main', 'rate' => 1, 'max_hours_per_week' => 36, 'max_lessons_per_day' => 5, 'is_active' => true,
    ]);
    TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $building->id, 'is_primary' => true]);
    $second = Room::create(['building_id' => $building->id, 'room_type_id' => $type->id, 'number' => '23', 'capacity' => 30, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 2]);
    // Две аудитории: ленивая подгрузка типа ловится только на нескольких моделях.
    TeacherRoom::create(['teacher_id' => $teacher->id, 'room_id' => $room->id, 'priority' => 1, 'is_personal' => false]);
    TeacherRoom::create(['teacher_id' => $teacher->id, 'room_id' => $second->id, 'priority' => 2, 'is_personal' => false]);

    $this->withoutVite();
    $this->get(route('teachers.show', $teacher))
        ->assertOk()
        ->assertSee('21 — Учебная аудитория');

    Livewire::test(Show::class, ['teacher' => $teacher])
        ->call('openBuildingForm')
        ->set('selectedBuildingId', $building->id)
        ->assertOk()
        ->assertSee('Уч.');
});

it('shows imported hours without a published schedule and ignores cancelled hours', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['both'];
    $group = $college['groups']['ТЕСТ-1-25'];
    $assignment = TeacherDiscipline::where('teacher_id', $teacher->id)->where('group_id', $group->id)->firstOrFail();
    $semester = $assignment->semesters()->firstOrFail();
    $yearId = AcademicYear::where('is_current', true)->value('id');
    $data = [
        'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id,
        'teacher_id' => $teacher->id, 'semester_id' => $semester->curriculum_semester_id,
        'academic_year_id' => $yearId, 'lesson_type_id' => LessonType::firstOrFail()->id,
        'date' => '2026-10-01', 'hours_conducted' => 2, 'counts_for_group' => true,
    ];
    HoursTracking::create($data + ['is_cancelled' => false]);
    HoursTracking::create($data + ['is_cancelled' => true]);

    $component = Livewire::test(Show::class, ['teacher' => $teacher]);
    $map = $component->viewData('conductedMap');
    $key = $assignment->discipline_id.'-'.$group->id.'-'.$semester->curriculum_semester_id;

    expect((int) $map[$key]->total)->toBe(2);

    $dashboard = Livewire::test(TeacherWorkloadDashboard::class)->call('selectTeacher', $teacher->id);
    $detail = $dashboard->viewData('teacherDetail');
    expect($detail['semester1_conducted'])->toBe(2)
        ->and(collect($dashboard->get('workloadData'))->firstWhere('id', $teacher->id)['conducted_lessons'])->toBe(2);
});
