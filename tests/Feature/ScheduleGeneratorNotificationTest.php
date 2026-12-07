<?php

declare(strict_types=1);

use App\DTOs\GenerationResult;
use App\Http\Livewire\Schedule\ScheduleGeneratorForm;
use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\Group;
use App\Models\GroupCurriculumAssignment;
use App\Models\LessonType;
use App\Models\Notification;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleVersion;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Models\User;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('restricts all groups to the chosen department', function () {
    $fixture = generatorFormFixture();
    $otherDepartment = Department::factory()->create(['is_active' => true]);
    Group::factory()->create(['department_id' => $otherDepartment->id, 'is_active' => true, 'status' => 'active']);
    $generator = Mockery::mock(ScheduleGeneratorService::class);
    $generator->shouldReceive('generateForWeek')->once()
        ->withArgs(fn ($weekStart, $groupIds) => $groupIds === [$fixture['group']->id])
        ->andReturn(GenerationResult::fail('Тест'));
    $this->instance(ScheduleGeneratorService::class, $generator);
    $this->actingAs(User::factory()->create());

    Livewire::test(ScheduleGeneratorForm::class)
        ->set('useMultiPass', false)->set('periodType', 'week')->set('weekStart', '2026-09-07')
        ->set('allGroups', true)->set('departmentId', $fixture['department']->id)->call('generate');
});

it('passes only the selected date to multi-pass day generation', function () {
    $fixture = generatorFormFixture();
    $multiPass = Mockery::mock(MultiPassScheduleGenerator::class);
    $multiPass->shouldReceive('generate')->once()
        ->withArgs(fn ($generator, $start, $end, $groups) => $start->toDateString() === '2026-09-09' && $end->toDateString() === '2026-09-09')
        ->andReturn(GenerationResult::fail('Тест'));
    $this->instance(MultiPassScheduleGenerator::class, $multiPass);
    $this->actingAs(User::factory()->create());

    Livewire::test(ScheduleGeneratorForm::class)
        ->set('periodType', 'day')->set('date', '2026-09-09')->set('allGroups', false)
        ->set('selectedGroups', [$fixture['group']->id])->call('generate');
});

/**
 * Минимальный стенд, пригодный для генерации недели расписания.
 */
function generatorFormFixture(): array
{
    $department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $department->id]);
    $year = AcademicYear::factory()->current()->create();

    $building = Building::create(['name' => 'Корпус', 'short_name' => 'К', 'is_active' => true]);
    $roomType = RoomType::create(['name' => 'Аудитория']);
    $room = Room::create([
        'building_id' => $building->id, 'room_type_id' => $roomType->id,
        'number' => '101', 'capacity' => 40, 'is_active' => true, 'is_available_for_booking' => true,
    ]);

    $group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $department->id,
        'academic_year_id' => $year->id,
        'current_course' => 1,
        'students_count' => 25,
        'is_active' => true,
        'status' => 'active',
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $teacher = Teacher::create([
        'department_id' => $department->id, 'position_id' => $position->id,
        'last_name' => 'Сидоров', 'first_name' => 'Семён', 'short_name' => 'Сидоров С.С.',
        'is_active' => true, 'max_hours_per_week' => 36,
        'working_days' => [1, 2, 3, 4, 5], 'working_lesson_numbers' => [1, 2, 3, 4, 5, 6],
    ]);

    $plan = CurriculumPlan::create([
        'name' => 'План', 'academic_year_id' => $year->id,
        'specialty_id' => $specialty->id, 'group_id' => $group->id,
    ]);

    GroupCurriculumAssignment::create([
        'group_id' => $group->id, 'curriculum_plan_id' => $plan->id,
        'academic_year_id' => $year->id, 'course_number' => 1, 'is_active' => true,
    ]);

    $discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id, 'name' => 'Информатика', 'is_schedulable' => true,
    ]);

    CurriculumSemester::create([
        'discipline_id' => $discipline->id, 'semester_number' => 1, 'course_number' => 1,
        'semester_in_course' => 1, 'hours_total' => 10, 'hours_lecture' => 10,
    ]);

    TeacherDiscipline::create([
        'academic_year_id' => $year->id, 'teacher_id' => $teacher->id,
        'discipline_id' => $discipline->id, 'group_id' => $group->id,
    ]);

    LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);

    return compact('group', 'teacher', 'year', 'department', 'building', 'room');
}

it('notifies the initiator after a successful generation', function () {
    Mail::spy();
    $f = generatorFormFixture();

    $user = User::factory()->create([
        'department_id' => $f['department']->id,
        'notify_email' => true,
    ]);
    $this->actingAs($user);

    Livewire::test(ScheduleGeneratorForm::class)
        ->set('periodType', 'week')
        ->set('weekStart', '2026-09-07')
        ->set('allGroups', false)
        ->set('selectedGroups', [$f['group']->id])
        ->call('generate');

    $notification = Notification::where('user_id', $user->id)
        ->where('type', 'schedule_generated')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->title)->toBe('Расписание сгенерировано');

    // Внешние каналы задействованы, так как пользователь включил email.
    Mail::shouldHaveReceived('raw')->once();
});

it('notifies about publication through the generator form', function () {
    Mail::spy();
    $f = generatorFormFixture();

    $user = User::factory()->create(['department_id' => $f['department']->id, 'notify_email' => false]);
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGeneratorForm::class)
        ->set('periodType', 'week')
        ->set('weekStart', '2026-09-07')
        ->set('allGroups', false)
        ->set('selectedGroups', [$f['group']->id])
        ->call('generate');

    $versionId = $component->get('result')['versionId'] ?? null;
    expect($versionId)->not->toBeNull();

    $component->call('publish');

    $published = Notification::where('user_id', $user->id)
        ->where('type', 'schedule_published')
        ->first();

    expect($published)->not->toBeNull()
        ->and($published->data['related_id'])->toBe($versionId)
        ->and(ScheduleVersion::find($versionId)->status)->toBe('published');
});

it('does not notify when the generation produces no version', function () {
    Mail::spy();
    generatorFormFixture();

    $user = User::factory()->create(['notify_email' => true]);
    $this->actingAs($user);

    // Ни одна группа не выбрана и фильтры не заданы — генерация идёт «по всем»,
    // поэтому проверяем отсутствие уведомлений у пустого состояния.
    Notification::query()->delete();

    Livewire::test(ScheduleGeneratorForm::class)
        ->set('periodType', 'month')
        ->set('month', 13) // невалидный месяц — генерация не запускается
        ->call('generate')
        ->assertHasErrors(['month']);

    expect(Notification::count())->toBe(0);
});
