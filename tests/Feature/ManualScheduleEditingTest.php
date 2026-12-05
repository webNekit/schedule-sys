<?php

use App\Http\Livewire\Schedule\AllGroupsSchedule;
use App\Http\Livewire\Schedule\ScheduleGrid;
use App\Models\CurriculumDiscipline;
use App\Models\LessonType;
use App\Models\Role;
use App\Models\Room;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\TeacherRoom;
use App\Models\User;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\ScheduleIssueResolver;
use App\Services\Schedule\TeacherDistanceBlockFixer;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

/**
 * Неделя 2 курса (ТЕСТ-1-25, Нестерова): вт и ср по 3 пары (1–3) у трёх преподавателей.
 *
 * @return array<string, mixed>
 */
function manualWeek(): array
{
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $nesterova = $college['buildings']['Нестерова'];
    $rooms = Room::where('building_id', $nesterova->id)->orderBy('id')->get()->all();
    $disciplines = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))
        ->where('category', 'general')->orderBy('sort_order')->get()->all();

    $lessons = [];
    foreach (['2026-11-10', '2026-11-11'] as $date) {
        foreach ([[1, 'strict', 0], [2, 'both', 1], [3, 'other', 2]] as [$slot, $teacherKey, $i]) {
            $lessons[$date][$slot] = ScheduleLesson::create([
                'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => 1,
                'group_id' => $group->id, 'discipline_id' => $disciplines[$i]->id, 'lesson_type_id' => LessonType::value('id'),
                'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $rooms[$i]->id, 'building_id' => $nesterova->id,
                'status' => 'draft', 'is_auto_generated' => false,
            ]);
        }
    }

    return compact('college', 'group', 'versionId', 'lessons', 'rooms', 'disciplines');
}

it('colours the week for a dragged pair: windows and short days are red, a swap is offered', function () {
    $week = manualWeek();
    $lesson = $week['lessons']['2026-11-10'][3];
    $groupId = $week['group']->id;
    $heat = app(MovePlanner::class)->heatmap($lesson->id);

    // Вт 3 → Вт 5: окно на 4-й паре.
    expect($heat["{$groupId}|2026-11-10|5"]['status'])->toBe('bad')
        // Вт 3 → Ср 4: во вторнике останется 2 пары.
        ->and($heat["{$groupId}|2026-11-11|4"]['status'])->toBe('bad')
        ->and(collect($heat["{$groupId}|2026-11-11|4"]['messages'])->pluck('text')->implode(' '))->toContain('меньше 3 пар')
        // Вт 3 ↔ Вт 1 — обмен местами.
        ->and($heat["{$groupId}|2026-11-10|1"]['action'])->toBe('swap')
        ->and($heat["{$groupId}|2026-11-10|3"]['action'])->toBe('same')
        // Суббота — не по графику 2 курса.
        ->and($heat["{$groupId}|2026-11-14|1"]['status'])->toBe('bad');
});

it('reports a busy teacher and a free room when planning changes', function () {
    $week = manualWeek();
    $lesson = $week['lessons']['2026-11-10'][1];
    $planner = app(MovePlanner::class);

    // «Двухкорпусный» во вторник на 1-й паре уже ведёт у другой группы.
    $other = $week['college']['groups']['ТЕСТ-1-26'];
    ScheduleLesson::create([
        'version_id' => $week['versionId'], 'date' => '2026-11-10', 'lesson_number' => 1, 'shift' => 1,
        'group_id' => $other->id, 'discipline_id' => CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $other->id))->value('id'),
        'lesson_type_id' => LessonType::value('id'), 'teacher_id' => $week['college']['teachers']['both']->id,
        'room_id' => $week['rooms'][2]->id, 'building_id' => $week['rooms'][2]->building_id, 'status' => 'draft', 'is_auto_generated' => false,
    ]);
    $busy = app(MovePlanner::class)->plan($lesson->id, ['type' => 'teacher', 'teacher_id' => $week['college']['teachers']['both']->id]);
    expect($busy['status'])->toBe('bad');

    // Свободный кабинет — можно, кабинет преподавателя помечен.
    $free = Room::create(['building_id' => $week['rooms'][0]->building_id, 'room_type_id' => $week['rooms'][0]->room_type_id, 'number' => 'Н9', 'capacity' => 30, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 9]);
    TeacherRoom::create(['teacher_id' => $lesson->teacher_id, 'room_id' => $free->id, 'priority' => 1, 'is_personal' => false]);
    $rooms = app(MovePlanner::class)->roomOptions($lesson->id);
    expect($rooms)->not->toBeEmpty();
    $own = collect($rooms)->firstWhere('room_id', $free->id);
    expect($own)->not->toBeNull()->and($own['hint'])->toContain('приоритет 1');
});

it('swaps two pairs by drag and drop and applies a red move after confirmation', function () {
    $week = manualWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $first = $week['lessons']['2026-11-10'][1];
    $third = $week['lessons']['2026-11-10'][3];

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']]);

    // Красный ход (окно) сначала требует отдельного подтверждения.
    $component->call('applyPlannedMove', $third->id, '2026-11-10', 5, false)
        ->assertReturned(fn ($result) => ($result['needConfirm'] ?? false) === true);
    expect($third->fresh()->lesson_number)->toBe(3);

    // Диспетчер подтверждает действие в красной плашке.
    $component->call('applyPlannedMove', $third->id, '2026-11-10', 5, true);
    expect($third->fresh()->lesson_number)->toBe(5);

    // Возвращаем пару в исходную ячейку, чтобы проверить обмен отдельно.
    $component->call('applyPlannedMove', $third->id, '2026-11-10', 3, true);
    expect($third->fresh()->lesson_number)->toBe(3);

    // Обмен 1 ↔ 3.
    $component->call('applyPlannedMove', $third->id, '2026-11-10', 1, true);
    expect($third->fresh()->lesson_number)->toBe(1)
        ->and($first->fresh()->lesson_number)->toBe(3);
});

it('asks for confirmation before a red move on the all-groups canvas', function () {
    $week = manualWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $third = $week['lessons']['2026-11-10'][3];
    $page = Livewire::withQueryParams(['week' => '2026-11-09'])
        ->test(AllGroupsSchedule::class, ['version' => (string) $week['versionId']]);

    $page->call('applyPlannedMove', $third->id, '2026-11-10', 5, false)
        ->assertReturned(fn ($result) => ($result['needConfirm'] ?? false) === true);
    expect($third->fresh()->lesson_number)->toBe(3);

    $page->call('applyPlannedMove', $third->id, '2026-11-10', 5, true)
        ->assertReturned(fn ($result) => ($result['ok'] ?? false) === true);
    expect($third->fresh()->lesson_number)->toBe(5);
});

it('opens the smart replacement panel with options and applies one', function () {
    $week = manualWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $lesson = $week['lessons']['2026-11-11'][3];
    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->call('openSmart', $lesson->id)
        ->assertSet('smartTab', 'time')
        ->assertSee('Редактировать вручную');

    $options = $component->get('smartOptions');
    expect($options)->not->toBeEmpty();
    expect(collect($options)->pluck('status')->unique()->all())->not->toContain('bad');

    // Вторник 4-я пара: у вторника станет 4 пары, в среде — 2 → красный, такого варианта в списке нет.
    $index = collect($options)->search(fn ($o) => $o['date'] === '2026-11-10' && $o['slot'] === 4);
    expect($index)->toBeFalse();

    // Обмен со 2-й парой среды — зелёный или жёлтый, применяется.
    $index = collect($options)->search(fn ($o) => $o['date'] === '2026-11-11' && $o['slot'] === 1);
    expect($index)->not->toBeFalse();
    $component->call('selectSmartOption', $index)
        ->assertSet('smartPreviewKey', "{$week['group']->id}|2026-11-11|1")
        ->call('applySmart')
        ->assertSet('smartLessonId', null);

    expect($lesson->fresh()->lesson_number)->toBe(1);
});

it('maps current problems of the week to grid cells', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;

    // Окно во вторник: 3-я пара уезжает на 5-ю.
    $week['lessons']['2026-11-10'][3]->update(['lesson_number' => 5]);

    $map = app(MovePlanner::class)->problemMap($week['versionId'], '2026-11-09', [$groupId]);

    expect($map['counts']['bad'])->toBeGreaterThanOrEqual(1)
        ->and($map['cells']["{$groupId}|2026-11-10|5"]['status'])->toBe('bad')
        // Пустая пара-окно тоже подсвечена.
        ->and($map['cells'])->toHaveKey("{$groupId}|2026-11-10|3")
        ->and(collect($map['cells']["{$groupId}|2026-11-10|3"]['messages'])->pluck('text')->implode(' '))->toContain('окно на 3–4 паре')
        // Список проблем по порядку, с ячейкой для «Перейти».
        ->and(collect($map['list'])->firstWhere('level', 'bad')['key'])->toStartWith("{$groupId}|2026-11-10|")
        // Среда: у каждого преподавателя одна пара за день — теперь это ошибка (минимум 2 пары, даже «д/о»).
        ->and($map['cells']["{$groupId}|2026-11-11|1"]['status'])->toBe('bad')
        ->and(collect($map['cells']["{$groupId}|2026-11-11|1"]['messages'])->pluck('text')->implode(' '))->toContain('одна пара за день');
});

it('returns the problem map from the grid and shows the problems button', function () {
    $week = manualWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->set('viewMode', 'group')
        ->set('viewId', $week['group']->id)
        ->set('weekStart', '2026-11-09')
        ->assertSee('Показать проблемы');

    $map = $component->instance()->problemMap(app(MovePlanner::class));
    expect($map)->toHaveKeys(['cells', 'counts']);
});

it('suggests disciplines for an empty cell by teacher availability and adds the chosen one', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;
    $college = $week['college'];

    // «Строгий» не работает по четвергам.
    $college['teachers']['strict']->update(['working_days' => [1, 2, 3, 5]]);

    // Вторник, 4 пара: продолжение дня без окна.
    $options = app(MovePlanner::class)->addOptions($week['versionId'], $groupId, '2026-11-10', 4);
    expect($options)->not->toBeEmpty();
    $statuses = collect($options)->mapWithKeys(fn ($o) => [$o['teacher_id'] => $o['status']]);
    // «other» ведёт 3 пару — 4-я продолжает его день (без окна и исправляет «одну пару за день»).
    expect($statuses[$college['teachers']['other']->id])->not->toBe('bad')
        ->and(collect($options)->first()['hint'])->toContain('осталось');

    // Сверху — рекомендованные алгоритмом (без нарушений, с объяснением), дальше остальные.
    $recommended = collect($options)->where('recommended', true);
    expect($recommended)->not->toBeEmpty()
        ->and($recommended->count())->toBeLessThanOrEqual(3)
        ->and(collect($options)->first()['recommended'] ?? false)->toBeTrue()
        ->and($recommended->pluck('status')->unique()->all())->not->toContain('bad')
        ->and($recommended->first()['why'])->not->toBeEmpty()
        ->and(collect($options)->slice($recommended->count())->where('recommended', true))->toBeEmpty();
    // Преподаватель, который уже в колледже во вторник, получает пометку об этом.
    expect(collect($options)->firstWhere('teacher_id', $college['teachers']['other']->id)['present'])->toBeTrue();

    // Четверг, 1 пара: «Строгий» в этот день не работает.
    $thu = collect(app(MovePlanner::class)->addOptions($week['versionId'], $groupId, '2026-11-12', 1))->firstWhere('teacher_id', $college['teachers']['strict']->id);
    expect($thu['status'])->toBe('bad')
        ->and(collect($thu['messages'])->pluck('text')->implode(' '))->toContain('не работает');

    // Вторник, 6 пара — окно на 4–5 паре.
    $gap = collect(app(MovePlanner::class)->addOptions($week['versionId'], $groupId, '2026-11-10', 6))->firstWhere('teacher_id', $college['teachers']['both']->id);
    expect($gap['status'])->toBe('bad');

    // Через сетку: «+ Добавить» → вариант → «Добавить».
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->call('openAddSmart', '2026-11-10', 4, $groupId)
        ->assertSet('smartMode', 'add')
        ->assertSee('Добавить пару')
        ->assertSee('Рекомендовано')
        ->assertSee('подобрано алгоритмом')
        ->assertSee('Все дисциплины группы');
    $index = collect($component->get('smartOptions'))->search(fn ($o) => $o['status'] !== 'bad');
    expect($index)->not->toBeFalse();
    // Кнопка «Добавить» — прямо в выбранной карточке.
    $component->call('selectSmartOption', $index)->assertSeeHtml('wire:click.stop="applySmart"')->assertDontSeeHtml('wire:click="applySmart"')->assertSeeHtml('smart-opt is-selected')->assertSeeHtml('wire:island="smart"');
    $component->call('applySmart')->assertSet('smartAdd', null);

    $added = ScheduleLesson::where('version_id', $week['versionId'])->where('group_id', $groupId)->whereDate('date', '2026-11-10')->where('lesson_number', 4)->first();
    expect($added)->not->toBeNull()
        ->and($added->teacher_id)->not->toBeNull()
        ->and($added->room_id)->not->toBeNull();
});

it('adds a pair by double click on a suggested option', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->call('openAddSmart', '2026-11-11', 4, $groupId);
    $index = collect($component->get('smartOptions'))->search(fn ($o) => $o['status'] !== 'bad');
    $component->call('applySmartOption', $index)->assertSet('smartAdd', null);

    expect(ScheduleLesson::where('version_id', $week['versionId'])->where('group_id', $groupId)->whereDate('date', '2026-11-11')->where('lesson_number', 4)->exists())->toBeTrue();
});

it('confirms a warned smart addition before creating the pair', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->call('openAddSmart', '2026-11-10', 6, $groupId);
    $index = collect($component->get('smartOptions'))->search(fn ($o) => $o['teacher_id'] === $week['college']['teachers']['both']->id);
    expect($index)->not->toBeFalse()
        ->and($component->get('smartOptions')[$index]['status'])->toBe('bad');

    $component->call('selectSmartOption', $index)
        ->call('applySmart')
        ->assertSet('smartConfirmPending', true)
        ->assertSet('smartAdd.group_id', $groupId);
    expect(ScheduleLesson::where('version_id', $week['versionId'])->where('group_id', $groupId)->whereDate('date', '2026-11-10')->where('lesson_number', 6)->exists())->toBeFalse();

    $component->call('applySmart')->assertSet('smartAdd', null);
    expect(ScheduleLesson::where('version_id', $week['versionId'])->where('group_id', $groupId)->whereDate('date', '2026-11-10')->where('lesson_number', 6)->exists())->toBeTrue();
});

it('replaces the discipline of a pair from the «Замена» tab', function () {
    $week = manualWeek();
    $lesson = $week['lessons']['2026-11-10'][2];
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $options = app(MovePlanner::class)->replaceOptions($lesson->id);
    expect($options)->not->toBeEmpty()
        // Текущая дисциплина не предлагается.
        ->and(collect($options)->pluck('discipline_id'))->not->toContain($lesson->discipline_id);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->call('openSmart', $lesson->id)
        ->call('setSmartTab', 'replace')
        ->assertSet('smartTab', 'replace')
        ->assertSee('Замена');
    $index = collect($component->get('smartOptions'))->search(fn ($o) => $o['status'] !== 'bad');
    expect($index)->not->toBeFalse();
    $option = $component->get('smartOptions')[$index];
    $component->call('selectSmartOption', $index)->assertSee('Заменить');
    $component->call('applySmart')->assertSet('smartLessonId', null);

    $lesson->refresh();
    expect($lesson->discipline_id)->toBe($option['discipline_id'])
        ->and($lesson->teacher_id)->toBe($option['teacher_id'])
        ->and($lesson->lesson_number)->toBe(2)
        ->and($lesson->room_id)->not->toBeNull()
        ->and(ScheduleChange::where('schedule_lesson_id', $lesson->id)->where('type', 'updated')->exists())->toBeTrue();
});

it('treats exceeding a teacher weekly cap as a warning in manual editing', function () {
    $week = manualWeek();
    $lesson = $week['lessons']['2026-11-10'][1];
    $week['college']['teachers']['other']->update(['max_hours_per_week' => 4]); // уже 2 пары (4 ч) — третья превысит

    $plan = app(MovePlanner::class)->plan($lesson->id, ['type' => 'teacher', 'teacher_id' => $week['college']['teachers']['other']->id]);
    $cap = collect($plan['messages'])->first(fn ($m) => str_contains($m['text'], 'ч в неделю'));
    expect($cap)->not->toBeNull()
        ->and($cap['level'])->toBe('warn');
});

it('adds a pair from the teacher view: groups and disciplines of that teacher', function () {
    $week = manualWeek();
    $teacher = $week['college']['teachers']['other']; // ведёт Вт 3 пару — 4-я без окна
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->set('viewMode', 'teacher')
        ->call('openAddSmartForTeacher', '2026-11-10', 4, $teacher->id)
        ->assertSet('smartMode', 'add')
        ->assertSee('Добавить пару');
    $options = collect($component->get('smartOptions'));
    expect($options)->not->toBeEmpty()
        ->and($options->every(fn ($o) => $o['teacher_id'] === $teacher->id && $o['group_id'] > 0))->toBeTrue();

    $index = $options->search(fn ($o) => $o['status'] !== 'bad' && $o['group_id'] === $week['group']->id);
    expect($index)->not->toBeFalse();
    $component->call('applySmartOption', $index)->assertSet('smartAdd', null);

    $added = ScheduleLesson::where('version_id', $week['versionId'])->where('group_id', $week['group']->id)
        ->whereDate('date', '2026-11-10')->where('lesson_number', 4)->first();
    expect($added)->not->toBeNull()->and($added->teacher_id)->toBe($teacher->id);
});

it('does not crash the old add form in the teacher view when the group cell is taken', function () {
    $week = manualWeek();
    $teacher = $week['college']['teachers']['strict'];
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    // Раньше id преподавателя уходил как id группы и вставка падала на уникальном индексе ячейки.
    Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->set('viewMode', 'teacher')
        ->call('addLesson', '2026-11-10', 1, $teacher->id)
        ->assertOk()
        // Свободная у преподавателя пара: пара создаётся у свободной группы этого преподавателя, не по id преподавателя.
        ->call('addLesson', '2026-11-10', 5, $teacher->id)
        ->assertOk();

    expect(ScheduleLesson::where('version_id', $week['versionId'])->whereDate('date', '2026-11-10')->where('lesson_number', 1)->count())->toBe(1);
    $draft = ScheduleLesson::where('version_id', $week['versionId'])->whereDate('date', '2026-11-10')->where('lesson_number', 5)->first();
    expect($draft)->not->toBeNull()->and($draft->teacher_id)->toBe($teacher->id);
});

it('builds the week calendar for the «Подробнее» window of a problem', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;
    $teacher = $week['college']['teachers']['both'];
    // Окно у преподавателя «both»: ставим его же на Вт 5 пару другой дисциплиной (2 пара — его, 3–4 пустые).
    ScheduleLesson::create([
        'version_id' => $week['versionId'], 'date' => '2026-11-10', 'lesson_number' => 5, 'shift' => 1,
        'group_id' => $week['college']['groups']['ТЕСТ-1-26']->id, 'discipline_id' => $week['disciplines'][0]->id,
        'lesson_type_id' => LessonType::value('id'), 'teacher_id' => $teacher->id, 'is_distance' => true,
        'status' => 'draft', 'is_auto_generated' => false,
    ]);
    $planner = app(MovePlanner::class);

    $item = collect($planner->problemMap($week['versionId'], '2026-11-09')['list'])->first(fn ($i) => str_contains($i['text'], 'окно'));
    expect($item)->not->toBeNull()
        ->and($item['entity'])->toBe(['type' => 'teacher', 'id' => $teacher->id]);

    $calendar = $planner->entityCalendar($week['versionId'], '2026-11-09', 'teacher', $teacher->id);
    $cells = (array) $calendar['cells'];
    expect($calendar['title'])->toBe($teacher->short_name ?: $teacher->last_name)
        ->and($calendar['days'])->toHaveCount(6)
        ->and($cells['2026-11-10|2']['items'][0]['who'])->toBe($week['group']->name)
        ->and($cells['2026-11-10|3']['gap'] ?? false)->toBeTrue()
        ->and(collect($calendar['issues'])->pluck('text')->implode(' '))->toContain('окно');

    $group = $planner->entityCalendar($week['versionId'], '2026-11-09', 'group', $groupId);
    expect(collect($group['days'])->firstWhere('date', '2026-11-14')['workday'])->toBeFalse() // суббота у 2 курса — выходной
        ->and(collect($group['days'])->firstWhere('date', '2026-11-10')['pairs'])->toBe(3);

    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);
    Livewire::test(ScheduleGrid::class, ['version' => (string) $week['versionId']])
        ->assertSeeHtml('openCal(item.entity)')
        ->call('problemCalendar', 'teacher', $teacher->id)
        ->assertReturned(fn ($r) => $r['type'] === 'teacher' && $r['id'] === $teacher->id);
});

it('keeps a teacher «д/о» in one block: flags and fixes «д/о» between in-college pairs', function () {
    $week = manualWeek();
    $teacher = $week['college']['teachers']['both']; // Вт 2 пара у ТЕСТ-1-25 — очно
    $junior = $week['college']['groups']['ТЕСТ-1-26'];
    $base = ['version_id' => $week['versionId'], 'date' => '2026-11-10', 'shift' => 1, 'discipline_id' => $week['disciplines'][1]->id,
        'lesson_type_id' => LessonType::value('id'), 'teacher_id' => $teacher->id, 'status' => 'draft', 'is_auto_generated' => false];
    $distance = ScheduleLesson::create($base + ['lesson_number' => 3, 'group_id' => $junior->id, 'is_distance' => true, 'building_id' => $week['rooms'][0]->building_id]);
    ScheduleLesson::create($base + ['lesson_number' => 4, 'group_id' => $week['group']->id, 'room_id' => $week['rooms'][1]->id, 'building_id' => $week['rooms'][1]->building_id]);

    expect(TeacherDistanceBlockFixer::segments(['college', 'distance', 'college']))->toBe(3)
        ->and(TeacherDistanceBlockFixer::segments(['distance', 'college', 'college']))->toBe(2);

    $texts = collect(app(MovePlanner::class)->problemMap($week['versionId'], '2026-11-09')['list'])->pluck('text');
    expect($texts->contains(fn ($t) => str_contains($t, '«д/о» между очными парами')))->toBeTrue();

    $fixer = app(TeacherDistanceBlockFixer::class);
    expect($fixer->fix($week['versionId']))->toBeGreaterThan(0)
        ->and($fixer->lastUnfixed)->toBe(0);

    $distance->refresh();
    expect($distance->is_distance)->toBeFalse()->and($distance->room_id)->not->toBeNull();
    $texts = collect(app()->make(MovePlanner::class)->problemMap($week['versionId'], '2026-11-09')['list'])->pluck('text');
    expect($texts->contains(fn ($t) => str_contains($t, '«д/о» между очными парами')))->toBeFalse();
});

it('flags teacher windows and single-pair days as errors and the resolver removes them', function () {
    $week = manualWeek();
    $groupId = $week['group']->id;
    $planner = app(MovePlanner::class);
    $keys = fn () => collect(app()->make(MovePlanner::class)->problemMap($week['versionId'], '2026-11-09')['list'])
        ->map(fn ($i) => explode('|', $i['issue'])[0].'|'.$i['level']);

    // В фикстуре у каждого преподавателя по одной паре в день (Вт и Ср) — ошибка «одна пара за день».
    expect($keys())->toContain('t0|bad');
    // Окно у преподавателя — ошибка (раньше было предупреждением).
    $teacher = $week['college']['teachers']['both'];
    $move = $planner->plan($week['lessons']['2026-11-11'][2]->id, ['type' => 'move', 'date' => '2026-11-10', 'slot' => 4]);
    expect(collect($move['messages'])->contains(fn ($m) => ($m['key'] ?? '') === "tw|{$teacher->id}|2026-11-10" && $m['level'] === 'bad'))->toBeTrue();

    $before = $keys()->filter(fn ($k) => str_ends_with($k, '|bad'))->count();
    $resolver = app(ScheduleIssueResolver::class);
    expect($resolver->resolve($week['versionId'], 60))->toBeGreaterThan(0);
    $after = $keys()->filter(fn ($k) => str_ends_with($k, '|bad'));
    expect($after->count())->toBeLessThan($before)
        // У групп ошибок не появилось.
        ->and($after->filter(fn ($k) => str_starts_with($k, 'g'))->count())->toBe(0);
});
