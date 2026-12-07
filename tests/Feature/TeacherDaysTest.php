<?php

use App\Http\Livewire\Rooms\BuildingTeachers;
use App\Http\Livewire\Rooms\RoomManagement;
use App\Http\Livewire\Rooms\TeacherDays;
use App\Http\Livewire\Teachers\Show;
use App\Models\Role;
use App\Models\Room;
use App\Models\ScheduleLesson;
use App\Models\TeacherBuilding;
use App\Models\TeacherDayRule;
use App\Models\TeacherRoom;
use App\Models\User;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\WeekTemplateService;
use App\Services\Teachers\TeacherDayService;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

it('saves a teacher day: working pairs, building and pair limit', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['both'];
    $nesterova = $college['buildings']['Нестерова']->id;
    $service = app(TeacherDayService::class);

    $service->saveDay($teacher, 3, ['works' => true, 'pairs' => [3, 4], 'buildings' => [$nesterova], 'max' => 2]);
    $service->saveDay($teacher->fresh(), 1, ['works' => false]);
    $week = $service->week($teacher->fresh());

    expect($week[1]['works'])->toBeFalse()
        ->and($week[3])->toMatchArray(['works' => true, 'pairs' => [3, 4], 'buildings' => [$nesterova], 'max' => 2])
        ->and($week[2]['works'])->toBeTrue()
        ->and($teacher->fresh()->isScheduledToWork(3, 5))->toBeFalse()
        ->and($teacher->fresh()->isScheduledToWork(1, 1))->toBeFalse()
        ->and(TeacherDayRules::allowedBuildings($teacher->id, 3))->toBe([$nesterova])
        ->and(TeacherDayRules::allowedBuildings($teacher->id, 2))->toContain($college['buildings']['Технопарк']->id)
        ->and($teacher->fresh()->maxLessonsOn(3))->toBe(2);

    // Снять особый корпус и предел — правило дня удаляется.
    $service->saveDay($teacher->fresh(), 3, ['works' => true, 'pairs' => [3, 4], 'buildings' => [], 'max' => null]);
    expect(TeacherDayRule::where('teacher_id', $teacher->id)->count())->toBe(0);
});

it('generates lessons only in the teacher building of the day and within the day limit', function () {
    $college = buildCollege();
    $both = $college['teachers']['both'];
    $other = $college['teachers']['other'];
    $nesterova = $college['buildings']['Нестерова']->id;
    $service = app(TeacherDayService::class);
    // Понедельник и среда — только Нестерова; в четверг «Второй» не работает.
    foreach ([1, 3] as $day) {
        $service->saveDay($both->fresh(), $day, ['works' => true, 'pairs' => [], 'buildings' => [$nesterova], 'max' => null]);
    }
    $service->saveDay($other->fresh(), 4, ['works' => false]);

    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version;
    $lessons = ScheduleLesson::where('version_id', $version->id)->get();

    $bothMonWed = $lessons->where('teacher_id', $both->id)->filter(fn ($l) => in_array($l->date->dayOfWeekIso, [1, 3], true) && ! $l->is_distance);
    expect($bothMonWed->pluck('building_id')->unique()->filter()->values()->all())->toBeIn([[], [$nesterova]])
        ->and($lessons->where('teacher_id', $other->id)->filter(fn ($l) => $l->date->dayOfWeekIso === 4))->toBeEmpty();
});

it('shows the teachers-by-day tab and edits a cell', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    $titova = $college['buildings']['Технопарк']->id;

    Livewire::withQueryParams(['tab' => 'days'])->test(RoomManagement::class)->assertSee('Преподаватели и корпуса')
        ->assertSeeLivewire(TeacherDays::class)->assertDontSeeLivewire(BuildingTeachers::class);
    Livewire::test(TeacherDays::class)
        ->call('edit', $teacher->id, 2)
        ->set('form.buildings', [])
        ->call('toggle', 'buildings', $titova)
        ->set('form.max', 3)
        ->call('save')
        ->assertSee('не больше 3 пар');
    expect(TeacherDayRule::where('teacher_id', $teacher->id)->where('weekday', 2)->first())->building_ids->toBe([$titova])->max_pairs->toBe(3);
});

it('does not put a template pair into a building the teacher does not work in that day', function () {
    $college = buildCollege();
    $pe = $college['teachers']['pe'];
    $group = $college['groups']['ТЕСТ-1-25'];
    $templates = app(WeekTemplateService::class);
    $template = $templates->create('Физра', '2026-11-09');
    expect($templates->place($template, ['type' => 'pe', 'place' => 'sk'], $group->id, 2, 1)['ok'])->toBeTrue();

    // Во вторник физрук работает только в Технопарке — пара в спорткомплексе не ставится.
    app(TeacherDayService::class)->saveDay($pe, 2, ['works' => true, 'pairs' => [], 'buildings' => [$college['buildings']['Технопарк']->id], 'max' => null]);
    $issues = collect($templates->issues($template->fresh()))->pluck('text')->implode(' | ');
    expect($issues)->toContain('в этот день работает только в');

    $generator = app(ScheduleGeneratorService::class);
    $generator->usePinnedTemplate($templates->rowsForGenerator($template->fresh()));
    $result = $generator->generateForWeek(Carbon::parse('2026-11-09'), []);
    expect(ScheduleLesson::where('version_id', $result->version->id)->where('is_pinned', true)->count())->toBe(0)
        ->and(collect($result->warnings)->contains(fn ($w) => str_contains($w, 'Корпус по дням')))->toBeTrue();
});

it('shows the card buildings on days without a day rule', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    TeacherBuilding::where('teacher_id', $teacher->id)->delete();
    TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $college['buildings']['Технопарк']->id, 'is_primary' => true]);

    $week = app(TeacherDayService::class)->week($teacher);
    expect($week[1]['buildings'])->toBe([])->and($week[1]['general'])->toBe([$college['buildings']['Технопарк']->id]);
    Livewire::test(TeacherDays::class)->set('search', $teacher->last_name)
        ->assertSee($college['buildings']['Технопарк']->short_name ?: $college['buildings']['Технопарк']->name)
        ->assertDontSee('все корпуса');
});

it('toggles the usual buildings from the day grid and shows special days on the teacher card', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    $tp = $college['buildings']['Технопарк']->id;
    $had = TeacherBuilding::where('teacher_id', $teacher->id)->where('building_id', $tp)->exists();

    Livewire::test(TeacherDays::class)->call('toggleGeneral', $teacher->id, $tp)->assertSee($had ? 'снят корпус' : 'добавлен корпус');
    expect(TeacherBuilding::where('teacher_id', $teacher->id)->where('building_id', $tp)->exists())->toBe(! $had);

    app(TeacherDayService::class)->saveDay($teacher, 3, ['works' => true, 'pairs' => [3, 4], 'buildings' => [$tp], 'max' => 2]);
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);
    Livewire::test(Show::class, ['teacher' => $teacher])
        ->assertSee('Особые дни:')->assertSee('Корпуса по дням недели');
});

it('opens a day with the usual buildings checked and keeps it «as usual» when unchanged', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    $tp = $college['buildings']['Технопарк']->id;
    TeacherBuilding::where('teacher_id', $teacher->id)->delete();
    TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $tp, 'is_primary' => true]);

    Livewire::test(TeacherDays::class)->call('edit', $teacher->id, 2)->assertSet('form.buildings', [$tp])->call('save');
    expect(TeacherDayRule::where('teacher_id', $teacher->id)->count())->toBe(0);

    // Фильтр по корпусу: преподаватель с особым днём в Нестерова виден в фильтре «Нестерова».
    $ns = $college['buildings']['Нестерова']->id;
    app(TeacherDayService::class)->saveDay($teacher, 3, ['works' => true, 'pairs' => [], 'buildings' => [$ns], 'max' => null]);
    $names = Livewire::test(TeacherDays::class)->set('buildingId', (string) $ns)->viewData('rows');
    expect(collect($names)->pluck('teacher.id'))->toContain($teacher->id);
});

it('edits main and extra rooms of a teacher from the grid', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    $tp = $college['buildings']['Технопарк'];
    $rooms = Room::where('building_id', $tp->id)->orderBy('id')->take(2)->get();
    TeacherRoom::where('teacher_id', $teacher->id)->delete();

    Livewire::test(TeacherDays::class)->set('search', $teacher->last_name)
        ->call('editRooms', $teacher->id)->assertSee('аудитории')
        ->call('cycleRoom', $rooms[0]->id)
        ->call('cycleRoom', $rooms[1]->id)->call('cycleRoom', $rooms[1]->id)
        ->call('saveRooms')
        ->assertSee('основных 1, дополнительных 1')
        ->assertSee('ауд.:');
    $saved = TeacherRoom::where('teacher_id', $teacher->id)->pluck('priority', 'room_id');
    expect((int) $saved[$rooms[0]->id])->toBe(1)->and((int) $saved[$rooms[1]->id])->toBe(2);

    // Снять: основная → дополнительная → не его.
    Livewire::test(TeacherDays::class)->call('editRooms', $teacher->id)
        ->call('cycleRoom', $rooms[0]->id)->call('cycleRoom', $rooms[0]->id)->call('saveRooms');
    expect(TeacherRoom::where('teacher_id', $teacher->id)->pluck('room_id')->all())->toBe([$rooms[1]->id]);
});

it('saves the «put into template» tick even without a special building', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];

    Livewire::test(TeacherDays::class)->call('edit', $teacher->id, 3)->set('form.template', true)->call('save')
        ->assertSee('в шаблон');
    $rule = TeacherDayRule::where('teacher_id', $teacher->id)->where('weekday', 3)->first();
    expect($rule->in_template)->toBeTrue()->and($rule->building_ids)->toBeNull()
        ->and(TeacherDayRules::hasDayBuildings($teacher->id, 3))->toBeFalse();

    Livewire::test(TeacherDays::class)->call('edit', $teacher->id, 3)->assertSet('form.template', true)->set('form.template', false)->call('save');
    expect(TeacherDayRule::where('teacher_id', $teacher->id)->count())->toBe(0);
});
