<?php

declare(strict_types=1);

use App\Http\Livewire\Admin\SchedulingRules;
use App\Http\Livewire\Schedule\ConflictChecker;
use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\Department;
use App\Models\Group;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\SchedulingRule;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Services\Schedule\SchedulingRuleResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $this->department->id]);
    $this->year = AcademicYear::factory()->current()->create();

    $this->building = Building::create(['name' => 'Корпус', 'short_name' => 'К', 'is_active' => true]);
    $this->computerType = RoomType::create(['name' => 'Компьютерный класс']);
    $this->plainType = RoomType::create(['name' => 'Учебная аудитория']);

    $this->computerRoom = Room::create([
        'building_id' => $this->building->id, 'room_type_id' => $this->computerType->id,
        'number' => '201', 'capacity' => 40, 'is_active' => true, 'is_available_for_booking' => true,
    ]);
    $this->plainRoom = Room::create([
        'building_id' => $this->building->id, 'room_type_id' => $this->plainType->id,
        'number' => '202', 'capacity' => 40, 'is_active' => true, 'is_available_for_booking' => true,
    ]);

    $this->group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $this->department->id,
        'academic_year_id' => $this->year->id,
        'current_course' => 1,
        'students_count' => 25,
        'is_active' => true,
        'status' => 'active',
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $this->teacher = Teacher::create([
        'department_id' => $this->department->id,
        'position_id' => $position->id,
        'last_name' => 'Сидоров', 'first_name' => 'Семён', 'short_name' => 'Сидоров С.С.',
        'is_active' => true,
    ]);

    $plan = CurriculumPlan::create([
        'name' => 'План', 'academic_year_id' => $this->year->id,
        'specialty_id' => $specialty->id, 'group_id' => $this->group->id,
    ]);

    $this->discipline = CurriculumDiscipline::create([
        'curriculum_plan_id' => $plan->id,
        'name' => 'Информатика',
        'required_room_type_id' => $this->computerType->id,
    ]);

    $this->lessonType = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция']);

    $this->version = ScheduleVersion::create([
        'name' => 'Версия', 'status' => 'draft', 'academic_year_id' => $this->year->id,
        'date_from' => '2026-09-07', 'date_to' => '2026-09-13',
    ]);
});

/** Урок на 1-й паре 07.09.2026 в указанной аудитории. */
function conflictLesson(object $ctx, int $roomId): ScheduleLesson
{
    return ScheduleLesson::create([
        'version_id' => $ctx->version->id,
        'date' => '2026-09-07',
        'lesson_number' => 1,
        'shift' => 1,
        'group_id' => $ctx->group->id,
        'discipline_id' => $ctx->discipline->id,
        'lesson_type_id' => $ctx->lessonType->id,
        'teacher_id' => $ctx->teacher->id,
        'room_id' => $roomId,
        'building_id' => $ctx->building->id,
        'status' => 'active',
    ]);
}

it('exposes the room type rule with a default and lets it be disabled per group', function () {
    $resolver = new SchedulingRuleResolver;
    $resolver->load();

    expect($resolver->isEnabled('room_type_match'))->toBeTrue()
        ->and($resolver->severity('room_type_match'))->toBe('hard');

    Livewire::test(SchedulingRules::class)
        ->set('scope', 'group')
        ->set('scopeId', $this->group->id)
        ->set('rows.room_type_match.is_enabled', false)
        ->call('saveRule', 'room_type_match');

    $resolver = new SchedulingRuleResolver;
    $resolver->load();

    expect($resolver->isEnabled('room_type_match', $this->group))->toBeFalse()
        // Глобальный уровень не затронут.
        ->and($resolver->isEnabled('room_type_match'))->toBeTrue();
});

it('shows the room type rule in the admin interface with a label and description', function () {
    $component = Livewire::test(SchedulingRules::class);

    expect($component->instance()->isConstraint('room_type_match'))->toBeTrue()
        ->and(SchedulingRules::LABELS)->toHaveKey('room_type_match')
        ->and(SchedulingRules::DESCRIPTIONS)->toHaveKey('room_type_match')
        ->and(SchedulingRules::GUIDE)->toHaveKey('room_type_match');

    $component->assertSee('Профиль аудитории');
});

it('flags a room type mismatch in the live conflict checker', function () {
    $lesson = conflictLesson($this, $this->plainRoom->id);

    Livewire::test(ConflictChecker::class, ['lessonId' => $lesson->id])
        ->call('check')
        ->assertSet('hasConflicts', true);

    $types = collect(Livewire::test(ConflictChecker::class, ['lessonId' => $lesson->id])
        ->call('check')
        ->get('conflicts'))->pluck('type');

    expect($types)->toContain('room_type_mismatch');
});

it('does not flag a mismatch in the live checker when the room type matches', function () {
    $lesson = conflictLesson($this, $this->computerRoom->id);

    $conflicts = Livewire::test(ConflictChecker::class, ['lessonId' => $lesson->id])
        ->call('check')
        ->get('conflicts');

    expect(collect($conflicts)->pluck('type'))->not->toContain('room_type_mismatch');
});

it('respects the disabled room type rule in the live checker', function () {
    // Правило отключено глобально — живая проверка не должна ругаться.
    SchedulingRule::create([
        'key' => 'room_type_match', 'scope' => 'global', 'scope_id' => null,
        'is_enabled' => false, 'severity' => 'hard', 'params' => [],
    ]);

    $lesson = conflictLesson($this, $this->plainRoom->id);

    $conflicts = Livewire::test(ConflictChecker::class, ['lessonId' => $lesson->id])
        ->call('check')
        ->get('conflicts');

    expect(collect($conflicts)->pluck('type'))->not->toContain('room_type_mismatch');
});
