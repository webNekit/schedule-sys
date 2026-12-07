<?php

use App\Http\Livewire\Rooms\BuildingTeachers;
use App\Http\Livewire\Rooms\RoomManagement;
use App\Http\Livewire\Rooms\TeacherDays;
use App\Models\Room;
use App\Models\TeacherBuilding;
use App\Models\TeacherRoom;
use App\Services\Teachers\TeacherBuildingService;
use Livewire\Livewire;

/** Корпуса преподавателя: [название => основной?]. */
function teacherBuildings(int $teacherId): array
{
    return TeacherBuilding::with('building')->where('teacher_id', $teacherId)->get()
        ->mapWithKeys(fn ($l) => [$l->building->name => (bool) $l->is_primary])->sortKeys()->all();
}

it('moves, adds, removes teachers between buildings and keeps one primary building', function () {
    $college = buildCollege();
    $service = app(TeacherBuildingService::class);
    ['Технопарк' => $tp, 'Нестерова' => $ns, 'Спорткомплекс' => $sk] = $college['buildings'];
    $both = $college['teachers']['both']->id; // Технопарк (основной) + Нестерова
    $strict = $college['teachers']['strict']->id; // только Нестерова

    $overview = $service->overview();
    $nsCard = collect($overview['buildings'])->firstWhere('id', $ns->id);
    expect(collect($nsCard['teachers'])->pluck('id'))->toContain($both, $strict);

    // Кабинет в Технопарке снимается вместе с корпусом.
    TeacherRoom::create(['teacher_id' => $both, 'room_id' => Room::where('building_id', $tp->id)->value('id'), 'priority' => 1]);

    // Перевод из основного Технопарка в Спорткомплекс: Нестерова остаётся, основным становится Спорткомплекс.
    expect($service->move([$both], $tp->id, $sk->id))->toBe(1);
    expect(teacherBuildings($both))->toBe(['Нестерова' => false, 'Спорткомплекс' => true])
        ->and(TeacherRoom::where('teacher_id', $both)->count())->toBe(0);

    // Добавить ещё корпус — основной не меняется.
    $service->add([$strict], $tp->id);
    expect(teacherBuildings($strict))->toBe(['Нестерова' => true, 'Технопарк' => false]);

    // Убрать основной — основным становится оставшийся.
    $service->remove([$strict], $ns->id);
    expect(teacherBuildings($strict))->toBe(['Технопарк' => true]);

    // «Только этот корпус» и «Без корпуса».
    $service->move([$both], null, $tp->id);
    expect(teacherBuildings($both))->toBe(['Технопарк' => true]);
    $service->move([$both], $tp->id, 0);
    expect(teacherBuildings($both))->toBe([])
        ->and(collect($service->overview()['free'])->pluck('id'))->toContain($both);

    $service->makePrimary($strict, $ns->id);
    expect(teacherBuildings($strict))->toBe(['Нестерова' => true, 'Технопарк' => false]);
});

it('shows the teachers-by-building tab on the rooms page', function () {
    $college = buildCollege();
    Livewire::withQueryParams(['tab' => 'teachers'])->test(RoomManagement::class)
        ->assertSee('Преподаватели и корпуса')
        ->assertSeeLivewire(TeacherDays::class);

    $other = $college['teachers']['other']->id;
    Livewire::test(BuildingTeachers::class)
        ->assertViewHas('buildings', fn ($b) => collect($b)->pluck('name')->contains('Нестерова'))
        ->call('moveTeachers', [$other], $college['buildings']['Технопарк']->id, $college['buildings']['Спорткомплекс']->id)
        ->assertSee('переведён в «Спорткомплекс»')
        ->assertSet('highlightId', $college['buildings']['Спорткомплекс']->id);
    expect(teacherBuildings($other))->toBe(['Нестерова' => false, 'Спорткомплекс' => true]);
});

it('sets preferred and possible rooms of a teacher in a building', function () {
    $college = buildCollege();
    $service = app(TeacherBuildingService::class);
    ['Технопарк' => $tp, 'Нестерова' => $ns] = $college['buildings'];
    $strict = $college['teachers']['strict']->id; // только Нестерова
    [$n1, $n2, $n3] = Room::where('building_id', $ns->id)->orderBy('id')->pluck('id')->all();
    $t1 = Room::where('building_id', $tp->id)->value('id');
    TeacherRoom::create(['teacher_id' => $strict, 'room_id' => $n3, 'priority' => 1]);

    // Предпочитаемая — 1, возможная — 2, прежняя аудитория корпуса снята; чужие корпуса не принимаются.
    expect($service->setRooms($strict, $ns->id, [$n1], [$n2, $n1, $t1]))->toBe(['preferred' => 1, 'possible' => 1]);
    expect(TeacherRoom::where('teacher_id', $strict)->pluck('priority', 'room_id')->all())->toBe([$n1 => 1, $n2 => 2]);

    $card = collect($service->overview()['buildings'])->firstWhere('id', $ns->id);
    $row = collect($card['teachers'])->firstWhere('id', $strict);
    expect($row['pref'])->toBe([$n1])->and($row['can'])->toBe([$n2])
        ->and(collect($card['rooms'])->firstWhere('id', $n1)['pref'])->toContain($college['teachers']['strict']->short_name ?: 'Строгий');

    // Аудитория в корпусе, которого у преподавателя нет, — корпус добавляется.
    $service->setRooms($strict, $tp->id, [$t1], []);
    expect(teacherBuildings($strict))->toBe(['Нестерова' => true, 'Технопарк' => false]);

    Livewire::test(BuildingTeachers::class)->call('saveRooms', $strict, $ns->id, [], [])->assertSee('предпочитаемых аудиторий — 0');
    expect(TeacherRoom::where('teacher_id', $strict)->whereIn('room_id', [$n1, $n2])->count())->toBe(0);
});
