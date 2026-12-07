<?php

use App\Http\Livewire\Teachers\WorkSchedules;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Teachers\WorkScheduleService;
use Livewire\Livewire;

/**
 * @param  array<int, int>|null  $days
 * @param  array<int|string, array<int, int>>|array<int, int>|null  $lessons
 */
function wsTeacher(string $lastName, ?array $days, ?array $lessons, ?int $departmentId = null): Teacher
{
    return Teacher::create([
        'last_name' => $lastName, 'first_name' => 'Анна',
        'department_id' => $departmentId ?? (Department::first() ?? Department::factory()->create())->id,
        'position_id' => (TeacherPosition::first() ?? TeacherPosition::create(['name' => 'Преподаватель', 'is_active' => true]))->id,
        'is_active' => true, 'working_days' => $days, 'working_lesson_numbers' => $lessons,
    ]);
}

/** @return array<int, array<int, int>> */
function wsShift(array $days, array $pairs): array
{
    return array_fill_keys($days, $pairs);
}

beforeEach(function () {
    AcademicYear::factory()->current()->create();
});

it('groups teachers by identical days and pairs and names the groups', function () {
    $first = wsShift([1, 2, 3, 4, 5], [1, 2, 3, 4, 5]);
    $second = wsShift([2, 3, 4, 5], [3, 4, 5, 6, 7]) + [6 => [1, 2, 3, 4, 5]];
    wsTeacher('Иванова', [1, 2, 3, 4, 5], $first);
    wsTeacher('Петрова', [1, 2, 3, 4, 5], $first);
    wsTeacher('Сидорова', [2, 3, 4, 5, 6], $second);
    wsTeacher('Ткаченко', null, null);
    // Старый плоский формат пар: одинаковые пары на все рабочие дни — тот же график.
    wsTeacher('Орлова', [1, 2, 3, 4, 5], [1, 2, 3, 4, 5]);

    $overview = app(WorkScheduleService::class)->overview();

    expect(collect($overview['schedules'])->pluck('name')->all())->toBe(['Пн–Пт · 1–5', 'Вт–Пт 3–7, Сб 1–5'])
        ->and(collect($overview['schedules'][0]['teachers'])->pluck('name')->all())->toHaveCount(3)
        ->and(collect($overview['free'])->pluck('id')->all())->toHaveCount(1)
        ->and(WorkSchedule::count())->toBe(2);
});

it('changes the grid for every teacher of the schedule and merges equal schedules', function () {
    $service = app(WorkScheduleService::class);
    $a = wsTeacher('Иванова', [1, 2], wsShift([1, 2], [1, 2, 3]));
    $b = wsTeacher('Петрова', [1, 2], wsShift([1, 2], [1, 2, 3]));
    $c = wsTeacher('Сидорова', [1, 2, 3, 4, 5], wsShift([1, 2, 3, 4, 5], [1, 2, 3, 4, 5]));
    $service->createMissing();
    $small = WorkSchedule::where('pattern_key', $service->key(wsShift([1, 2], [1, 2, 3])))->firstOrFail();

    $result = $service->updatePattern($small, wsShift([1, 2, 3], [1, 2, 3, 4]));
    expect($result['merged'])->toBeFalse()
        ->and($result['teachers'])->toBe(2)
        ->and($result['schedule']->name)->toBe('Пн–Ср · 1–4')
        ->and($a->refresh()->working_days)->toBe([1, 2, 3])
        ->and($b->refresh()->working_lesson_numbers)->toBe(['1' => [1, 2, 3, 4], '2' => [1, 2, 3, 4], '3' => [1, 2, 3, 4]])
        ->and($a->isAvailableOn('2026-11-11', 4))->toBeTrue() // среда, 4 пара
        ->and($a->isAvailableOn('2026-11-11', 5))->toBeFalse();

    // Та же сетка, что у другого графика, — объединение.
    $result = $service->updatePattern($small->refresh(), wsShift([1, 2, 3, 4, 5], [1, 2, 3, 4, 5]));
    expect($result['merged'])->toBeTrue()
        ->and(WorkSchedule::count())->toBe(1)
        ->and($service->teachersOf($result['schedule']->pattern_key)->pluck('id')->sort()->values()->all())->toBe(collect([$a->id, $b->id, $c->id])->sort()->values()->all());
});

it('creates a new schedule automatically when a teacher gets unique days in his card', function () {
    $teacher = wsTeacher('Иванова', [1, 2, 3, 4, 5], wsShift([1, 2, 3, 4, 5], [1, 2, 3, 4, 5]));
    Livewire::test(WorkSchedules::class)->assertSee('Пн–Пт · 1–5');
    expect(WorkSchedule::count())->toBe(1);

    // Поменяли дни в карточке преподавателя — на странице появился новый график.
    $teacher->update(['working_days' => [1, 2], 'working_lesson_numbers' => wsShift([1, 2], [1, 2, 3, 4, 5])]);
    Livewire::test(WorkSchedules::class)
        ->assertSee('Пн, Вт · 1–5')
        ->assertSee('для них созданы графики');
    expect(WorkSchedule::count())->toBe(2);
});

it('moves teachers between schedules, renames, deletes and opens the page', function () {
    $this->actingAs(User::factory()->create());
    $dept = Department::factory()->create();
    $a = wsTeacher('Иванова', [1, 2, 3, 4, 5], wsShift([1, 2, 3, 4, 5], [1, 2, 3, 4, 5]), $dept->id);
    $b = wsTeacher('Петрова', null, null, $dept->id);
    app(WorkScheduleService::class)->createMissing();
    $first = WorkSchedule::firstOrFail();

    $component = Livewire::test(WorkSchedules::class)
        ->call('moveTeachers', [$b->id], $first->id)
        ->assertSee('Преподаватель переведён');
    expect($b->refresh()->working_days)->toBe([1, 2, 3, 4, 5]);

    $component->call('createSchedule', wsShift([2, 3, 4, 5, 6], [3, 4, 5]), 'Вторая смена')
        ->assertSee('Создан график «Вторая смена»');
    $second = WorkSchedule::where('name', 'Вторая смена')->firstOrFail();
    expect($second->auto_name)->toBeFalse();

    $component->call('moveTeachers', [$a->id, $b->id], $second->id);
    expect($a->refresh()->working_lesson_numbers)->toBe(['2' => [3, 4, 5], '3' => [3, 4, 5], '4' => [3, 4, 5], '5' => [3, 4, 5], '6' => [3, 4, 5]]);

    $component->call('rename', $first->id, 'Первая смена');
    expect($first->refresh()->name)->toBe('Первая смена');

    // Удаление графика с преподавателями — переводит их в «Без ограничений».
    $component->call('deleteSchedule', $second->id, 0)->assertSee('удалён');
    expect($a->refresh()->working_days)->toBeNull()
        ->and($b->refresh()->working_lesson_numbers)->toBeNull()
        ->and(WorkSchedule::find($second->id))->toBeNull();

    // Пустая сетка — ошибка.
    $component->call('savePattern', $first->id, [])->assertSee('Отметьте хотя бы одну пару');

    $this->get(route('work-schedules.index'))->assertOk()->assertSee('Рабочий график')->assertSee('Первая смена');
});
