<?php

use App\Http\Livewire\Schedule\AllGroupsSchedule;
use App\Http\Livewire\Schedule\DayShare;
use App\Http\Livewire\Schedule\PublicView;
use App\Http\Livewire\Schedule\ScheduleGeneratorForm;
use App\Http\Livewire\Schedule\ScheduleGrid;
use App\Models\Building;
use App\Models\CurriculumDiscipline;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\LessonType;
use App\Models\Role;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\ScheduleConflict;
use App\Models\ScheduleLesson;
use App\Models\SchedulingRule;
use App\Models\SportComplexSlot;
use App\Models\SystemSetting;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherRoom;
use App\Models\User;
use App\Services\Export\ExcelExportService;
use App\Services\Schedule\ConflictCheckerService;
use App\Services\Schedule\GroupHomeRoomAssigner;
use App\Services\Schedule\GroupMinPairsEnforcer;
use App\Services\Schedule\GroupWindowCompactor;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ParallelLessonMerger;
use App\Services\Schedule\RoomPriorityOptimizer;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\ScheduleMutationService;
use App\Services\Schedule\SportComplexPlanner;
use App\Services\Schedule\TeacherBuildingTransfer;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

it('plans physical education days by shift for every group with PE', function () {
    $college = buildCollege();

    $result = app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    expect($result['groups'])->toBe(2);
    foreach ($college['groups'] as $group) {
        expect(SportComplexSlot::where('group_id', $group->id)->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2]);
    }
});

it('keeps groups and teachers within their allowed buildings, one building per day', function () {
    $college = buildCollege();
    app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    expect($result->success)->toBeTrue();

    $lessons = ScheduleLesson::with('room.roomType', 'discipline')->where('version_id', $result->version->id)->get();
    expect($lessons)->not->toBeEmpty();

    $sportBuildingId = $college['buildings']['Спорткомплекс']->id;
    $academic = $lessons->filter(fn ($l) => $l->building_id && $l->building_id !== $sportBuildingId);

    foreach ($academic as $lesson) {
        $groupAllowed = GroupBuilding::where('group_id', $lesson->group_id)->pluck('building_id')->all();
        expect($groupAllowed)->toContain($lesson->building_id);

        // «д/о» ведётся из дома — корпус преподавателя для неё не важен.
        if ($lesson->teacher_id && ! $lesson->is_distance) {
            $teacherAllowed = TeacherBuilding::where('teacher_id', $lesson->teacher_id)->pluck('building_id')->all();
            expect($teacherAllowed)->toContain($lesson->building_id);
        }
    }

    $academic->groupBy(fn ($l) => $l->group_id.'|'.$l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->pluck('building_id')->unique())->toHaveCount(1));
    $academic->filter(fn ($l) => $l->teacher_id && ! $l->is_distance)
        ->groupBy(fn ($l) => $l->teacher_id.'|'.$l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->pluck('building_id')->unique())->toHaveCount(1));

    // Физкультура — только в спорткомплексе сдвоенным блоком 1–2 пары;
    // в этот день остальные пары группы — только на Нестерова.
    $lessons->filter(fn ($l) => $l->discipline?->category === 'pe')
        ->groupBy(fn ($l) => $l->group_id.'|'.$l->date->format('Y-m-d'))
        ->each(function ($pe, $key) use ($lessons, $sportBuildingId, $college) {
            expect($pe->pluck('building_id')->unique()->all())->toBe([$sportBuildingId]);
            expect($pe->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2]);

            [$groupId, $date] = explode('|', $key);
            $others = $lessons->filter(fn ($l) => $l->group_id === (int) $groupId && $l->date->format('Y-m-d') === $date && $l->building_id !== $sportBuildingId);
            foreach ($others as $other) {
                expect($other->building_id)->toBe($college['buildings']['Нестерова']->id);
            }
        });
});

it('respects the teacher daily and weekly limits', function () {
    buildCollege();
    Teacher::query()->update(['max_hours_per_week' => 10, 'max_lessons_per_day' => 2]);
    SchedulingRule::create(['key' => 'teacher_min_college_pairs', 'scope' => 'global', 'is_enabled' => false, 'params' => ['min' => 2]]);

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $lessons = ScheduleLesson::where('version_id', $result->version->id)->whereNotNull('teacher_id')->get();

    expect($lessons)->not->toBeEmpty();
    $lessons->groupBy(fn ($l) => $l->teacher_id.'|'.$l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->count())->toBeLessThanOrEqual(2));
    $lessons->groupBy('teacher_id')
        ->each(fn ($week) => expect($week->count() * 2)->toBeLessThanOrEqual(10));
});

it('does not treat lessons of other draft versions as busy slots', function () {
    buildCollege();
    $generator = app(ScheduleGeneratorService::class);

    $first = $generator->generateForWeek(Carbon::parse('2026-11-09'), []);
    $firstCount = ScheduleLesson::where('version_id', $first->version->id)->count();

    $second = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $secondCount = ScheduleLesson::where('version_id', $second->version->id)->count();

    expect($firstCount)->toBeGreaterThan(0)
        ->and($secondCount)->toBeGreaterThanOrEqual((int) floor($firstCount * 0.7));
});

it('keeps generating while a published version of other groups occupies the teacher', function () {
    $college = buildCollege();
    $generator = app(ScheduleGeneratorService::class);

    $published = $generator->generateForWeek(Carbon::parse('2026-11-09'), [$college['groups']['ТЕСТ-1-26']->id]);
    $published->version->update(['status' => 'published']);
    $busy = ScheduleLesson::where('version_id', $published->version->id)->whereNotNull('teacher_id')->get();

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$college['groups']['ТЕСТ-1-25']->id]);
    $lessons = ScheduleLesson::where('version_id', $result->version->id)->whereNotNull('teacher_id')->get();

    foreach ($lessons as $lesson) {
        $clash = $busy->first(fn ($b) => $b->teacher_id === $lesson->teacher_id
            && $b->date->format('Y-m-d') === $lesson->date->format('Y-m-d')
            && $b->lesson_number === $lesson->lesson_number);
        expect($clash)->toBeNull();
    }
});

it('never places physical education outside the sport complex block in multipass fill', function () {
    $college = buildCollege();
    app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    $result = app(MultiPassScheduleGenerator::class)->generate(
        app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-14'),
    );

    $pe = ScheduleLesson::with('discipline')->where('version_id', $result->version->id)->get()
        ->filter(fn ($l) => $l->discipline?->category === 'pe');

    expect($pe)->not->toBeEmpty();
    foreach ($pe as $lesson) {
        expect($lesson->building_id)->toBe($college['buildings']['Спорткомплекс']->id)
            ->and($lesson->lesson_number)->toBeIn([1, 2]);
    }
});

it('schedules teachers only on their working days and pairs', function () {
    $college = buildCollege();
    $college['teachers']['both']->update([
        'working_days' => [2, 4],
        'working_lesson_numbers' => ['2' => [1, 2, 3], '4' => [1, 2, 3]],
    ]);

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $lessons = ScheduleLesson::where('version_id', $result->version->id)
        ->where('teacher_id', $college['teachers']['both']->id)->get();

    expect($lessons)->not->toBeEmpty();
    foreach ($lessons as $lesson) {
        expect($lesson->date->dayOfWeekIso)->toBeIn([2, 4])
            ->and($lesson->lesson_number)->toBeIn([1, 2, 3]);
    }
});

it('treats an empty working days list as no restriction', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];
    $teacher->update(['working_days' => [], 'working_lesson_numbers' => []]);

    expect($teacher->fresh()->isAvailableOn(Carbon::parse('2026-11-10'), 3))->toBeTrue();
});

it('puts physical education only on days the PE teacher works', function () {
    $college = buildCollege();
    $college['teachers']['pe']->update([
        'working_days' => [3],
        'working_lesson_numbers' => ['3' => [1, 2, 3, 4, 5]],
    ]);

    app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    expect(SportComplexSlot::pluck('weekday')->unique()->values()->all())->toBe([3]);
});

it('never plans physical education on saturday', function () {
    buildCollege();
    SystemSetting::updateOrCreate(['key' => 'working_days_course_1_2'], ['value' => json_encode([6])]);
    foreach ([1, 2] as $course) {
        SystemSetting::updateOrCreate(['key' => "lesson_numbers_course_{$course}"], ['value' => json_encode(['6' => [1, 2, 3, 4, 5]])]);
    }

    $result = app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    expect(SportComplexSlot::where('weekday', 6)->exists())->toBeFalse()
        ->and($result['skipped'])->toHaveCount(2);
});

it('shows only the code for MDK disciplines in the schedule', function () {
    expect(CurriculumDiscipline::formatScheduleName('МДК.01.01', 'Очень длинное название модуля'))->toBe('МДК.01.01')
        ->and(CurriculumDiscipline::formatScheduleName('СГ.01', 'История России'))->toBe('История России')
        ->and((new CurriculumDiscipline(['code' => 'МДК.02.01', 'name' => 'Длинное']))->display_short_name)->toBe('МДК.02.01');
});

it('counts a parallel foreign language pair once in the weekly load and shows MDK by code', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;

    $first = ScheduleLesson::where('version_id', $versionId)->whereNotNull('teacher_id')->orderBy('date')->orderBy('lesson_number')->firstOrFail();
    ScheduleLesson::create(array_merge($first->only(['date', 'lesson_number', 'shift', 'group_id', 'discipline_id', 'lesson_type_id', 'room_id', 'building_id', 'status']), [
        'version_id' => $versionId,
        'teacher_id' => ($second = collect($college['teachers'])->first(fn ($t) => ! ScheduleLesson::where('version_id', $versionId)
            ->where('teacher_id', $t->id)->whereDate('date', $first->date)->where('lesson_number', $first->lesson_number)->exists()))->id,
        'room_id' => null,
        'is_parallel_secondary' => true,
    ]));

    $slots = ScheduleLesson::where('version_id', $versionId)->where('is_parallel_secondary', false)->get()
        ->unique(fn ($l) => $l->date->format('Y-m-d').'-'.$l->lesson_number)->count();

    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);
    Livewire::withQueryParams(['viewMode' => 'group', 'viewId' => $group->id, 'weekStart' => '2026-11-09'])
        ->test(ScheduleGrid::class, ['version' => (string) $versionId])
        ->assertSeeHtml('font-bold">
                                    '.($slots * 2))
        ->assertDontSee('МДК.01.01 Профмодуль')
        ->assertSee($first->teacher->last_name.' Т. / '.$second->last_name.' Т.');
});

it('merges parallel foreign language subgroups into one card', function () {
    $base = ['group_id' => 1, 'date' => '2026-11-11', 'lesson_number' => 3, 'discipline_id' => 7];
    $merged = ParallelLessonMerger::merge([
        $base + ['id' => 2, 'is_parallel_secondary' => true, 'teacher' => ['last_name' => 'Ульянова', 'first_name' => 'Людмила', 'middle_name' => 'Викторовна'], 'room' => ['number' => '37', 'building' => ['short_name' => 'Нестерова']]],
        $base + ['id' => 1, 'is_parallel_secondary' => false, 'teacher' => ['last_name' => 'Петрунина', 'first_name' => 'Наталия', 'middle_name' => 'Петровна'], 'room' => ['number' => '36', 'building' => ['short_name' => 'Нестерова']]],
        ['id' => 3, 'group_id' => 1, 'date' => '2026-11-11', 'lesson_number' => 4, 'discipline_id' => 8, 'teacher' => null, 'room' => null],
    ]);

    expect($merged)->toHaveCount(2)
        ->and($merged[0]['id'])->toBe(1)
        ->and($merged[0]['merged']['teachers'])->toBe(['Петрунина Н.П.', 'Ульянова Л.В.'])
        ->and($merged[0]['merged']['rooms'])->toBe(['36', '37'])
        ->and($merged[0]['merged']['buildings'])->toBe(['Нестерова'])
        ->and($merged[1])->not->toHaveKey('merged');
});

it('leaves no windows in group days after generation', function () {
    buildCollege();
    app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));

    $result = app(MultiPassScheduleGenerator::class)->generate(
        app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-14'),
    );

    ScheduleLesson::where('version_id', $result->version->id)->get()
        ->groupBy(fn ($l) => $l->group_id.'|'.$l->date->format('Y-m-d'))
        ->each(function ($day) {
            $slots = $day->pluck('lesson_number')->unique()->sort()->values();
            expect($slots->last() - $slots->first() + 1)->toBe($slots->count());
        });
});

it('closes a window by moving the last pair and drops what cannot move', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $rooms = Room::where('building_id', $college['buildings']['Нестерова']->id)->orderBy('id')->pluck('id')->all();
    $disciplines = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'general')->orderBy('sort_order')->get();
    // Пары 1, 2 и 4 — окно на 3-й паре.
    foreach ([[1, 'strict'], [2, 'both'], [4, 'other']] as $i => [$slot, $teacherKey]) {
        ScheduleLesson::create([
            'version_id' => $versionId, 'date' => '2026-11-10', 'lesson_number' => $slot, 'shift' => 1,
            'group_id' => $group->id, 'discipline_id' => $disciplines[$i]->id, 'lesson_type_id' => LessonType::value('id'),
            'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $rooms[$i], 'building_id' => $college['buildings']['Нестерова']->id,
            'status' => 'draft', 'is_auto_generated' => true,
        ]);
    }

    $stats = app(GroupWindowCompactor::class)->compact($versionId);

    $slots = ScheduleLesson::where('version_id', $versionId)->pluck('lesson_number')->sort()->values()->all();
    expect($stats['moved'])->toBe(1)
        ->and($slots)->toBe([1, 2, 3]);
});

it('puts a pair as distance learning when the day building has no free room', function () {
    $college = buildCollege();
    Room::where('building_id', $college['buildings']['Нестерова']->id)->update(['is_active' => false]);
    $group = $college['groups']['ТЕСТ-1-26'];

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $lessons = ScheduleLesson::with('discipline')->where('version_id', $result->version->id)->get()
        ->reject(fn ($l) => $l->discipline?->category === 'pe');

    expect($lessons)->not->toBeEmpty();
    foreach ($lessons as $lesson) {
        expect($lesson->is_distance)->toBeTrue()
            ->and($lesson->room_id)->toBeNull()
            ->and($lesson->building_id)->toBeNull();
    }
});

it('does not use distance learning when the rule is off', function () {
    $college = buildCollege();
    SchedulingRule::create(['key' => 'distance_fallback', 'scope' => 'global', 'is_enabled' => false, 'params' => []]);
    Room::where('building_id', $college['buildings']['Нестерова']->id)->update(['is_active' => false]);

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$college['groups']['ТЕСТ-1-26']->id]);

    expect(ScheduleLesson::where('version_id', $result->version->id)->where('is_distance', true)->exists())->toBeFalse();
});

it('keeps the schedule page state small and still renders lessons after actions', function () {
    $college = buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $teacher = ScheduleLesson::where('version_id', $result->version->id)->whereNotNull('teacher_id')->first()->teacher;

    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $page = Livewire::withQueryParams(['viewMode' => 'department', 'viewId' => 0, 'weekStart' => '2026-11-09'])
        ->test(ScheduleGrid::class, ['version' => (string) $result->version->id])
        ->assertSee($teacher->last_name);

    expect(strlen(json_encode($page->snapshot)))->toBeLessThan(20_000);

    $page->call('nextWeek')->call('previousWeek')->assertSee($teacher->last_name)
        ->call('openExportModal')->assertSee($teacher->last_name);

    expect(strlen(json_encode($page->snapshot)))->toBeLessThan(20_000);
});

it('keeps all-groups, day and public schedule pages light and renders lessons', function () {
    buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $result->version->update(['status' => 'published']);
    $lesson = ScheduleLesson::with('teacher', 'group')->where('version_id', $result->version->id)->whereNotNull('teacher_id')->orderBy('date')->first();

    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $all = Livewire::test(AllGroupsSchedule::class, ['version' => (string) $result->version->id])
        ->assertSee($lesson->teacher->last_name);
    expect(strlen(json_encode($all->snapshot)))->toBeLessThan(20_000);

    $day = Livewire::withQueryParams(['department' => $lesson->group->department_id, 'date' => $lesson->date->format('Y-m-d'), 'version' => $result->version->id])
        ->test(DayShare::class)
        ->assertSee($lesson->teacher->last_name);
    expect(strlen(json_encode($day->snapshot)))->toBeLessThan(20_000);

    $public = Livewire::withQueryParams(['version' => $result->version->id, 'viewMode' => 'group', 'viewId' => $lesson->group_id])
        ->test(PublicView::class)
        ->assertSee($lesson->teacher->last_name)
        ->set('viewId', $lesson->group_id)
        ->assertSee($lesson->teacher->last_name);
    expect(strlen(json_encode($public->snapshot)))->toBeLessThan(20_000);
});

it('puts distance pairs only at the end of a group day', function () {
    $college = buildCollege();
    // На Нестерова одна аудитория — на две группы её не хватает.
    Room::where('building_id', $college['buildings']['Нестерова']->id)->orderBy('id')->skip(1)->take(10)->get()->each->update(['is_active' => false]);
    Room::where('building_id', $college['buildings']['Технопарк']->id)->update(['is_active' => false]);

    $result = app(MultiPassScheduleGenerator::class)->generate(
        app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-14'),
    );
    $lessons = ScheduleLesson::with('discipline')->where('version_id', $result->version->id)->get()
        ->reject(fn ($l) => ! $l->teacher_id && ! $l->room_id);

    expect($lessons)->not->toBeEmpty();
    // «д/о» у группы — только в конце дня: после дистанционной пары очных нет.
    $lessons->groupBy(fn ($l) => $l->group_id.'|'.$l->date->format('Y-m-d'))
        ->each(fn ($day) => expectDistanceOnlyAtEnd($day));
});

it('never leaves a teacher a single in-college pair in a day', function () {
    buildCollege();
    $result = app(MultiPassScheduleGenerator::class)->generate(
        app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-14'),
    );

    ScheduleLesson::where('version_id', $result->version->id)->whereNotNull('teacher_id')->where('is_distance', false)->get()
        ->groupBy(fn ($l) => $l->teacher_id.'|'.$l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->count())->toBeGreaterThanOrEqual(2));
});

it('shows export dates in the export side panel', function () {
    buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);

    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    Livewire::test(ScheduleGrid::class, ['version' => (string) $result->version->id])
        ->call('openExportModal')
        ->assertSee('Выберите дату и файл')
        ->assertSee('09.11')
        ->assertSeeHtml(route('schedule.export.download', [$result->version->id, '2026-11-09', 'senior']))
        ->assertSeeHtml(route('schedule.export.download', [$result->version->id, '2026-11-09', 'first']));
});

it('exports the first course into a separate file and 2-4 courses without it', function () {
    $college = buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $export = app(ExcelExportService::class);

    $read = function (string $path): array {
        $book = IOFactory::load($path);
        $text = [];
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->toArray() as $row) {
                $text[] = implode(' ', array_filter($row));
            }
        }

        return [$book->getSheetCount(), implode("\n", $text)];
    };

    // День с очными парами (генерация случайна — какой-то день у маленькой фикстуры может выйти целиком «д/о»).
    $day = Carbon::parse(ScheduleLesson::where('version_id', $result->version->id)->where('is_distance', false)
        ->whereNotNull('room_id')->orderBy('date')->value('date') ?? '2026-11-10')->format('Y-m-d');
    $firstPath = $export->exportDepartmentGridByDate($result->version->id, $day, 'first');
    // Колонка «№» с номерами пар 1–7 рядом с названием группы.
    $sheet = IOFactory::load($firstPath)->getActiveSheet();
    expect($sheet->getCell('B3')->getValue())->toBe('№')
        ->and(array_map(fn ($r) => (int) $sheet->getCell("B{$r}")->getValue(), range(4, 10)))->toBe(range(1, 7));
    [$firstSheets, $first] = $read($firstPath);
    [, $senior] = $read($export->exportDepartmentGridByDate($result->version->id, $day, 'senior'));

    $firstCourse = Group::where('current_course', 1)->pluck('name');
    $seniorCourse = Group::where('current_course', '>', 1)->pluck('name');

    expect($firstSheets)->toBe(1)
        ->and($first)->toContain('Кафедры:')
        // Кабинет одной строкой: «каб.Н1 Нестерова».
        ->and($first.$senior)->toMatch('/каб\.\S+ (Нестерова|Технопарк)/')
        ->and($first.$senior)->not->toContain('(Нестерова)');
    foreach ($firstCourse as $name) {
        expect($first)->toContain($name)->and($senior)->not->toContain($name);
    }
    foreach ($seniorCourse as $name) {
        expect($senior)->toContain($name)->and($first)->not->toContain($name);
    }
});

it('runs physical education in the own gym of the primary building and never double-books the PE teacher', function () {
    $college = buildCollege();
    $titova = Building::create(['name' => 'Титова', 'short_name' => 'Титова', 'floors_count' => 3, 'is_active' => true, 'sort_order' => 4]);
    $classroom = RoomType::where('name', 'Учебная аудитория')->first();
    $gymType = RoomType::create(['name' => 'Спортивный зал', 'can_be_shared' => false, 'is_sport_complex' => false]);
    foreach (['218', '219', '225'] as $i => $number) {
        Room::create(['building_id' => $titova->id, 'room_type_id' => $classroom->id, 'number' => $number, 'capacity' => 30, 'floor' => 2, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => $i]);
    }
    $gym = Room::create(['building_id' => $titova->id, 'room_type_id' => $gymType->id, 'number' => 'Спортзал', 'capacity' => 60, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 10]);

    $firstYear = $college['groups']['ТЕСТ-1-26'];
    GroupBuilding::where('group_id', $firstYear->id)->delete();
    GroupBuilding::create(['group_id' => $firstYear->id, 'building_id' => $titova->id, 'is_primary' => true]);
    GroupBuilding::create(['group_id' => $firstYear->id, 'building_id' => $college['buildings']['Нестерова']->id, 'is_primary' => false]);
    foreach ($college['teachers'] as $teacher) {
        TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $titova->id, 'is_primary' => false]);
    }

    app(SportComplexPlanner::class)->assign(Carbon::parse('2026-11-09'));
    expect(SportComplexSlot::where('group_id', $firstYear->id)->exists())->toBeFalse()
        ->and(SportComplexSlot::where('group_id', $college['groups']['ТЕСТ-1-25']->id)->exists())->toBeTrue();

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $lessons = ScheduleLesson::with('discipline')->where('version_id', $result->version->id)->get();

    $firstYearPe = $lessons->where('group_id', $firstYear->id)->filter(fn ($l) => $l->discipline?->category === 'pe');
    expect($firstYearPe)->not->toBeEmpty();
    foreach ($firstYearPe as $lesson) {
        expect($lesson->room_id)->toBe($gym->id);
    }
    // Физкультура — не больше одной сдвоенной пары в день.
    $firstYearPe->groupBy(fn ($l) => $l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->pluck('lesson_number')->unique()->count())->toBeLessThanOrEqual(2));

    $lessons->whereNotNull('teacher_id')
        ->groupBy(fn ($l) => $l->teacher_id.'|'.$l->date->format('Y-m-d').'|'.$l->lesson_number)
        ->each(fn ($slot) => expect($slot->count())->toBe(1));
});

it('does not put physical education into a distance day of a group with its own gym', function () {
    $college = buildCollege();
    $titova = Building::create(['name' => 'Титова', 'short_name' => 'Титова', 'floors_count' => 3, 'is_active' => true, 'sort_order' => 4]);
    $gymType = RoomType::create(['name' => 'Спортивный зал', 'can_be_shared' => false, 'is_sport_complex' => false]);
    Room::create(['building_id' => $titova->id, 'room_type_id' => $gymType->id, 'number' => 'Спортзал', 'capacity' => 60, 'floor' => 1, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 1]);

    $group = $college['groups']['ТЕСТ-1-26'];
    GroupBuilding::where('group_id', $group->id)->delete();
    GroupBuilding::create(['group_id' => $group->id, 'building_id' => $titova->id, 'is_primary' => true]);
    foreach ($college['teachers'] as $teacher) {
        TeacherBuilding::create(['teacher_id' => $teacher->id, 'building_id' => $titova->id, 'is_primary' => false]);
    }

    // На Титова нет учебных аудиторий — дни группы уходят в «д/о».
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);

    ScheduleLesson::where('version_id', $result->version->id)->get()
        ->groupBy(fn ($l) => $l->date->format('Y-m-d'))
        ->each(fn ($day) => expectDistanceOnlyAtEnd($day));
});

it('never leaves a group a study day with fewer than three pairs', function () {
    buildCollege();
    SchedulingRule::create(['key' => 'min_lessons_check_weekdays', 'scope' => 'global', 'is_enabled' => true, 'params' => ['days' => [1, 2, 3, 4, 5, 6]]]);
    $result = app(MultiPassScheduleGenerator::class)->generate(
        app(ScheduleGeneratorService::class), Carbon::parse('2026-11-09'), Carbon::parse('2026-11-14'),
    );

    $days = ScheduleLesson::where('version_id', $result->version->id)->get()
        ->reject(fn ($l) => ! $l->teacher_id && ! $l->room_id)
        ->groupBy(fn ($l) => $l->group_id.'|'.$l->date->format('Y-m-d'));

    expect($days)->not->toBeEmpty();
    $days->each(fn ($day) => expect($day->pluck('lesson_number')->unique()->count())->toBeGreaterThanOrEqual(3));
});

it('moves pairs of a short day into other days of the week', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $rooms = Room::where('building_id', $college['buildings']['Нестерова']->id)->orderBy('id')->pluck('id')->all();
    $disciplines = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'general')->orderBy('sort_order')->get();
    $make = fn (string $date, int $slot, string $teacherKey, int $i) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => 1,
        'group_id' => $group->id, 'discipline_id' => $disciplines[$i]->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $rooms[0], 'building_id' => $college['buildings']['Нестерова']->id,
        'status' => 'draft', 'is_auto_generated' => true,
    ]);
    // Вторник — полный день у «both», среда — одна пара у того же преподавателя.
    $make('2026-11-10', 1, 'both', 1);
    $make('2026-11-10', 2, 'both', 3);
    $make('2026-11-10', 3, 'both', 1);
    $make('2026-11-11', 1, 'both', 3);
    // Чтобы на среду некого было добрать: «both» в среду ведёт только 1-ю пару, остальные в среду не работают.
    $college['teachers']['both']->update(['working_days' => [1, 2, 3, 4, 5], 'working_lesson_numbers' => ['1' => [1, 2, 3, 4, 5], '2' => [1, 2, 3, 4, 5], '3' => [1], '4' => [1, 2, 3, 4, 5], '5' => [1, 2, 3, 4, 5]]]);
    foreach (['strict', 'other', 'pe'] as $key) {
        $college['teachers'][$key]->update(['working_days' => [1, 2, 4, 5], 'working_lesson_numbers' => ['1' => [1, 2, 3, 4, 5], '2' => [1, 2, 3, 4, 5], '4' => [1, 2, 3, 4, 5], '5' => [1, 2, 3, 4, 5]]]);
    }

    $stats = app(GroupMinPairsEnforcer::class)->enforce($versionId);

    expect($stats['moved'])->toBe(1)
        ->and(ScheduleLesson::where('version_id', $versionId)->whereDate('date', '2026-11-11')->count())->toBe(0)
        ->and(ScheduleLesson::where('version_id', $versionId)->whereDate('date', '2026-11-10')->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2, 3, 4]);
});

function expectDistanceOnlyAtEnd($day): void
{
    $firstDistance = $day->filter(fn ($l) => $l->is_distance)->min('lesson_number');
    if ($firstDistance === null) {
        expect(true)->toBeTrue();

        return;
    }
    expect($day->filter(fn ($l) => ! $l->is_distance && $l->lesson_number > $firstDistance))->toBeEmpty();
}

it('allows distance pairs at the end of a college day but not a college pair after distance', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $rooms = Room::where('building_id', $college['buildings']['Нестерова']->id)->orderBy('id')->pluck('id')->all();
    $disciplines = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'general')->orderBy('sort_order')->get();
    $make = fn (string $date, int $slot, string $teacherKey, int $i, bool $distance) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => 1,
        'group_id' => $group->id, 'discipline_id' => $disciplines[$i]->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $distance ? null : $rooms[$i],
        'building_id' => $college['buildings']['Нестерова']->id, 'is_distance' => $distance,
        'status' => 'draft', 'is_auto_generated' => false,
    ]);

    // Вторник: очно 1–2, «д/о» 3 — допустимо.
    $make('2026-11-10', 1, 'strict', 0, false);
    $make('2026-11-10', 2, 'strict', 0, false);
    $make('2026-11-10', 3, 'other', 1, true);
    // Среда: «д/о» 1, очно 2–3 — ошибка.
    $make('2026-11-11', 1, 'other', 1, true);
    $make('2026-11-11', 2, 'strict', 0, false);
    $make('2026-11-11', 3, 'strict', 0, false);

    app(ConflictCheckerService::class)->checkVersion($versionId);
    $mixed = ScheduleConflict::where('version_id', $versionId)->where('conflict_type', 'group_day_mixed_distance')->get();
    $distanceLessons = ScheduleLesson::where('version_id', $versionId)->where('is_distance', true)->get();

    expect($mixed)->toHaveCount(1)
        ->and($mixed->first()->date->format('Y-m-d'))->toBe('2026-11-11')
        ->and($distanceLessons->every(fn ($lesson) => $lesson->room_id === null && $lesson->building_id === null))->toBeTrue();
});

it('seats teachers in their priority rooms by swapping rooms within a slot', function () {
    $college = buildCollege();
    // Здесь проверяем только приоритеты кабинетов: правило «1 курс — один кабинет» выключено.
    SchedulingRule::create(['key' => 'group_home_room', 'scope' => 'global', 'is_enabled' => false, 'params' => ['courses' => [1]]]);
    $group = $college['groups']['ТЕСТ-1-26'];
    $other = $college['groups']['ТЕСТ-1-25'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $nesterova = $college['buildings']['Нестерова'];
    [$roomA, $roomB] = Room::where('building_id', $nesterova->id)->orderBy('id')->take(2)->get()->all();
    $owner = $college['teachers']['strict'];
    $guest = $college['teachers']['other'];
    TeacherRoom::create(['teacher_id' => $owner->id, 'room_id' => $roomA->id, 'priority' => 1, 'is_personal' => false]);

    $discipline = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->first();
    $make = fn ($g, $teacher, $room) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => '2026-11-10', 'lesson_number' => 2, 'shift' => 1,
        'group_id' => $g->id, 'discipline_id' => $discipline->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $teacher->id, 'room_id' => $room->id, 'building_id' => $nesterova->id,
        'status' => 'draft', 'is_auto_generated' => true,
    ]);
    $ownerLesson = $make($group, $owner, $roomB);
    $guestLesson = $make($other, $guest, $roomA);

    $changed = app(RoomPriorityOptimizer::class)->optimize($versionId);

    expect($changed)->toBe(1)
        ->and($ownerLesson->fresh()->room_id)->toBe($roomA->id)
        ->and($guestLesson->fresh()->room_id)->toBe($roomB->id);
});

it('reports a group day with more than one doubled physical education pair', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();

    $pe = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'pe')->first();
    $rooms = Room::where('building_id', $college['buildings']['Нестерова']->id)->orderBy('id')->pluck('id')->all();
    foreach ([1, 2, 3] as $i => $slot) {
        ScheduleLesson::create([
            'version_id' => $versionId, 'date' => '2026-11-10', 'lesson_number' => $slot, 'shift' => 1,
            'group_id' => $group->id, 'discipline_id' => $pe->id, 'lesson_type_id' => LessonType::value('id'),
            'teacher_id' => $college['teachers']['strict']->id, 'room_id' => $rooms[$i], 'building_id' => $college['buildings']['Нестерова']->id,
            'status' => 'draft', 'is_auto_generated' => false,
        ]);
    }

    app(ConflictCheckerService::class)->checkVersion($versionId);

    expect(ScheduleConflict::where('version_id', $versionId)->where('conflict_type', 'pe_too_many_per_day')->count())->toBe(1);
});

it('downloads both course files for a date as one zip archive', function () {
    buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $zipPath = app(ExcelExportService::class)->exportCourseFilesZipByDate($result->version->id, '2026-11-10');

    $zip = new ZipArchive;
    $zip->open($zipPath);
    $names = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $names[] = $zip->getNameIndex($i);
    }
    $zip->close();

    expect($names)->toContain('Расписание_2026-11-10_1_курс.xlsx')
        ->and($names)->toContain('Расписание_2026-11-10_2-4_курсы.xlsx');
});

it('lets a teacher move between Titova and Nesterova only over the lunch break', function () {
    $college = buildCollege();
    $titova = Building::create(['name' => 'Титова', 'short_name' => 'Титова', 'floors_count' => 3, 'is_active' => true, 'sort_order' => 4]);
    $nesterova = $college['buildings']['Нестерова']->id;
    $technopark = $college['buildings']['Технопарк']->id;
    $transfer = app(TeacherBuildingTransfer::class);

    // Титова 1–2, Нестерова 3–4 — переезд в обед.
    expect($transfer->dayIsValid([1 => $titova->id, 2 => $titova->id, 3 => $nesterova, 4 => $nesterova]))->toBeTrue()
        ->and($transfer->dayIsValid([3 => $titova->id, 1 => $nesterova, 2 => $nesterova]))->toBeTrue()
        // Переезд не в обед (после 3-й пары) — нельзя.
        ->and($transfer->dayIsValid([1 => $titova->id, 2 => $titova->id, 3 => $titova->id, 4 => $nesterova]))->toBeFalse()
        // Туда и обратно — нельзя.
        ->and($transfer->dayIsValid([1 => $titova->id, 3 => $nesterova, 4 => $titova->id]))->toBeFalse()
        // Другие корпуса — только один за день.
        ->and($transfer->dayIsValid([1 => $technopark, 3 => $nesterova]))->toBeFalse()
        ->and($transfer->fits([1 => $titova->id, 2 => $titova->id], 3, $nesterova))->toBeTrue()
        ->and($transfer->fits([1 => $titova->id, 2 => $titova->id], 3, $technopark))->toBeFalse();

    // Проверка конфликтов: переезд в обед — не ошибка, переезд между парами 3 и 4 — ошибка.
    $group = $college['groups']['ТЕСТ-1-26'];
    $other = $college['groups']['ТЕСТ-1-25'];
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id]);
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();
    $classroom = RoomType::where('name', 'Учебная аудитория')->first();
    $titovaRoom = Room::create(['building_id' => $titova->id, 'room_type_id' => $classroom->id, 'number' => '218', 'capacity' => 30, 'floor' => 2, 'is_active' => true, 'is_available_for_booking' => true, 'sort_order' => 1]);
    $nesterovaRoom = Room::where('building_id', $nesterova)->orderBy('id')->first();
    $discipline = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->first();
    $teacher = $college['teachers']['other'];
    $make = fn (string $date, int $slot, $g, $room) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => $date, 'lesson_number' => $slot, 'shift' => 1,
        'group_id' => $g->id, 'discipline_id' => $discipline->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $teacher->id, 'room_id' => $room->id, 'building_id' => $room->building_id,
        'status' => 'draft', 'is_auto_generated' => false,
    ]);
    foreach ([1, 2] as $slot) {
        $make('2026-11-10', $slot, $group, $titovaRoom);
        $make('2026-11-11', $slot, $group, $titovaRoom);
    }
    $make('2026-11-10', 3, $other, $nesterovaRoom);
    $make('2026-11-11', 3, $group, $titovaRoom);
    $make('2026-11-11', 4, $other, $nesterovaRoom);

    app(ConflictCheckerService::class)->checkVersion($versionId);
    $dates = ScheduleConflict::where('version_id', $versionId)->where('conflict_type', 'teacher_building_conflict')
        ->get()->map(fn ($c) => $c->date->format('Y-m-d'))->all();

    expect($dates)->toBe(['2026-11-11']);
});

it('keeps a first course group in one room for the whole day', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $other = $college['groups']['ТЕСТ-1-25'];

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $assigner = app(GroupHomeRoomAssigner::class);
    ScheduleLesson::with('room.roomType')->where('version_id', $result->version->id)->where('group_id', $group->id)->get()
        ->filter(fn ($l) => $assigner->isHomeLesson($l))
        ->groupBy(fn ($l) => $l->date->format('Y-m-d'))
        ->each(fn ($day) => expect($day->pluck('room_id')->unique())->toHaveCount(1));

    // Ручной случай: пары 1–2 группы в разных кабинетах, второй кабинет в пару 2 занят 2 курсом — обмен.
    $versionId = $result->version->id;
    ScheduleLesson::where('version_id', $versionId)->forceDelete();
    $nesterova = $college['buildings']['Нестерова'];
    [$roomA, $roomB] = Room::where('building_id', $nesterova->id)->orderBy('id')->take(2)->get()->all();
    $discipline = CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $group->id))->where('category', 'general')->first();
    $make = fn ($g, int $slot, $teacherKey, $room) => ScheduleLesson::create([
        'version_id' => $versionId, 'date' => '2026-11-10', 'lesson_number' => $slot, 'shift' => 1,
        'group_id' => $g->id, 'discipline_id' => $discipline->id, 'lesson_type_id' => LessonType::value('id'),
        'teacher_id' => $college['teachers'][$teacherKey]->id, 'room_id' => $room->id, 'building_id' => $nesterova->id,
        'status' => 'draft', 'is_auto_generated' => true,
    ]);
    $first = $make($group, 1, 'strict', $roomA);
    $second = $make($group, 2, 'both', $roomB);
    $make($group, 3, 'both', $roomA);
    $intruder = $make($other, 2, 'other', $roomA);

    app(ConflictCheckerService::class)->checkVersion($versionId);
    expect(ScheduleConflict::where('version_id', $versionId)->where('conflict_type', 'group_home_room')->count())->toBe(1);

    $assigner->assign($versionId);

    expect($first->fresh()->room_id)->toBe($roomA->id)
        ->and($second->fresh()->room_id)->toBe($roomA->id)
        ->and($intruder->fresh()->room_id)->toBe($roomB->id);
});

it('shows a go-to-schedule button after generation without the flickering progress overlay', function () {
    buildCollege();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $component = Livewire::test(ScheduleGeneratorForm::class)
        ->set('weekStart', '2026-11-09')
        ->call('generate')
        ->assertSet('showDoneModal', true)
        ->assertSee('Расписание создано')
        ->assertSee('Перейти к расписанию')
        // Индикатор загрузки — только на генерацию, без @entangle (из-за него экран мерцал).
        ->assertDontSeeHtml('entangle');

    $versionId = $component->get('result')['versionId'];
    $component->assertSeeHtml(route('schedule.view', ['version' => $versionId]))
        ->set('showDoneModal', false)
        ->assertDontSee('Расписание создано')
        ->assertSee('Перейти к расписанию');
});

it('shows all groups as a week canvas and keeps the print view', function () {
    buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $lesson = ScheduleLesson::with('teacher', 'group')->where('version_id', $result->version->id)->whereNotNull('teacher_id')->orderBy('date')->first();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $this->withoutVite();
    $this->get(route('schedule.all-groups', $result->version))
        ->assertOk()
        ->assertSee('Все группы')
        ->assertSee('Преподаватель, дисциплина или кабинет…')
        ->assertSee($lesson->teacher->last_name)
        ->assertSee($lesson->group->name);

    $this->get(route('schedule.all-groups', $result->version).'?print=1')
        ->assertOk()
        ->assertSee('Расписание учебных занятий')
        ->assertSee($lesson->teacher->last_name);

    // Неделя из адреса: на следующей неделе пар нет.
    $this->get(route('schedule.all-groups', $result->version).'?week=2026-11-16')->assertOk()->assertSee('16.11.2026');
});

it('edits the schedule on the all-groups canvas: drag move, options, add, delete, problems', function () {
    buildCollege();
    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $version = $result->version;
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    $page = Livewire::withQueryParams(['week' => '2026-11-09'])->test(AllGroupsSchedule::class, ['version' => (string) $version->id]);
    $lesson = null;
    $target = null;
    foreach (ScheduleLesson::where('version_id', $version->id)->whereNotNull('teacher_id')->where('is_distance', false)->orderBy('date')->orderBy('lesson_number')->get() as $candidate) {
        $heat = $page->instance()->moveHeatmap($candidate->id, app(MovePlanner::class));
        $target = collect($heat)->filter(fn ($cell) => $cell['status'] !== 'bad' && in_array($cell['action'], ['move', 'swap'], true))->keys()->first();
        if ($target !== null) {
            $lesson = $candidate;
            break;
        }
    }
    expect($target)->not->toBeNull();
    [, $date, $slot] = explode('|', $target);
    $moved = $page->instance()->applyPlannedMove($lesson->id, $date, (int) $slot, true, app(MovePlanner::class), app(ScheduleMutationService::class));
    expect($moved['ok'])->toBeTrue()->and((array) $moved['cells'])->not->toBeEmpty()
        ->and($lesson->fresh()->date->format('Y-m-d'))->toBe($date)->and((int) $lesson->fresh()->lesson_number)->toBe((int) $slot);

    // Панель пары: вкладки с вариантами и «почему».
    $panel = $page->instance()->lessonPanel($lesson->id, 'time', app(MovePlanner::class));
    expect($panel['lesson']['group_id'])->toBe((int) $lesson->group_id)->and($panel['options'])->toBeArray();
    expect($page->instance()->lessonPanel($lesson->id, 'why', app(MovePlanner::class))['why'])->not->toBeEmpty();

    // Добавление в пустую ячейку.
    $taken = ScheduleLesson::where('version_id', $version->id)->where('group_id', $lesson->group_id)->get()->map(fn ($l) => $l->date->format('Y-m-d').'|'.$l->lesson_number)->all();
    $free = collect(['2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13'])->crossJoin([1, 2, 3, 4])->first(fn ($c) => ! in_array($c[0].'|'.$c[1], $taken, true));
    $add = $page->instance()->addPanel((int) $lesson->group_id, $free[0], $free[1], app(MovePlanner::class));
    $option = collect($add['options'])->first(fn ($o) => $o['status'] !== 'bad');
    if ($option) {
        $before = ScheduleLesson::where('version_id', $version->id)->count();
        $added = $page->instance()->applyAdd((int) $lesson->group_id, $free[0], $free[1], $option, true, app(MovePlanner::class), app(ScheduleMutationService::class));
        expect($added['ok'])->toBeTrue()->and(ScheduleLesson::where('version_id', $version->id)->count())->toBe($before + 1);
    }

    // Удаление и проблемы недели.
    $removed = $page->instance()->removeLesson($lesson->id, app(ScheduleMutationService::class));
    expect($removed['ok'])->toBeTrue()->and(ScheduleLesson::find($lesson->id))->toBeNull();
    expect($page->instance()->problems(app(MovePlanner::class)))->toHaveKeys(['cells', 'counts', 'list']);

    // Кнопка на странице расписания.
    Livewire::test(ScheduleGrid::class, ['version' => (string) $version->id])->assertSee('Смотреть полностью');
});
