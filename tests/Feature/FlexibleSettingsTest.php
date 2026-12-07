<?php

use App\Http\Livewire\Admin\CalendarManager;
use App\Http\Livewire\Admin\DataTools;
use App\Http\Livewire\Admin\DisciplineRules;
use App\Http\Livewire\Admin\SchedulingRules;
use App\Http\Livewire\Admin\SettingsJournal;
use App\Http\Livewire\Admin\SportComplexSchedule;
use App\Http\Livewire\Groups\ScheduleOverrides;
use App\Http\Livewire\Schedule\VersionCompare;
use App\Http\Livewire\Teachers\PreferencesEditor;
use App\Models\BellProfile;
use App\Models\BellSchedule;
use App\Models\CalendarDay;
use App\Models\DisciplineRule;
use App\Models\Group;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\RuleProfile;
use App\Models\ScheduleLesson;
use App\Models\SchedulingRule;
use App\Models\SettingsChange;
use App\Models\SportComplexSlot;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Schedule\LessonExplainer;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\SchedulingRuleResolver;
use App\Services\Schedule\VersionQualityService;
use App\Services\Settings\DirectoryExcelService;
use App\Services\Settings\SettingsJournalService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

function flexibleAdmin(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    test()->actingAs($user);

    return $user;
}

/** @return Collection<int, ScheduleLesson> */
function weekLessons(int $versionId, string $discipline = ''): Collection
{
    return ScheduleLesson::with('discipline')->where('version_id', $versionId)->whereNotNull('discipline_id')->get()
        ->filter(fn ($l) => $discipline === '' || $l->discipline?->name === $discipline)->values();
}

it('keeps a discipline inside its allowed days and pairs when generating', function () {
    buildCollege();
    DisciplineRule::create(['name_key' => DisciplineRule::keyFor('Математика'), 'title' => 'Математика', 'allowed_days' => [2, 4], 'allowed_pairs' => [1, 2, 3], 'max_per_day' => 2]);

    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version;
    $math = weekLessons($version->id, 'Математика');

    expect($math)->not->toBeEmpty();
    foreach ($math as $lesson) {
        expect(Carbon::parse($lesson->date)->dayOfWeekIso)->toBeIn([2, 4])
            ->and((int) $lesson->lesson_number)->toBeLessThanOrEqual(3);
    }
    foreach ($math->groupBy(fn ($l) => $l->group_id.'|'.$l->date) as $day) {
        expect($day->count())->toBeLessThanOrEqual(2);
    }
});

it('ignores discipline constraints when the rule is switched off in a rule profile', function () {
    buildCollege();
    DisciplineRule::create(['name_key' => DisciplineRule::keyFor('Математика'), 'title' => 'Математика', 'allowed_days' => [6]]);
    $rows = SchedulingRule::all()->map(fn ($r) => $r->only(['key', 'scope', 'scope_id', 'is_enabled', 'severity', 'params']))->all();
    $rows[] = ['key' => 'discipline_rules', 'scope' => 'global', 'scope_id' => null, 'is_enabled' => false, 'severity' => 'hard', 'params' => []];

    SchedulingRuleResolver::useProfile($rows);
    try {
        expect((new SchedulingRuleResolver)->isEnabled('discipline_rules'))->toBeFalse();
        $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version;
    } finally {
        SchedulingRuleResolver::useProfile(null);
    }
    expect(weekLessons($version->id, 'Математика')->filter(fn ($l) => Carbon::parse($l->date)->dayOfWeekIso !== 6))->not->toBeEmpty()
        ->and((new SchedulingRuleResolver)->isEnabled('discipline_rules'))->toBeTrue();
});

it('uses the group own days and pairs instead of the course settings', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $group->update(['working_days' => [1, 3, 5], 'lesson_numbers' => [1 => [1, 2, 3], 3 => [1, 2, 3], 5 => [1, 2, 3]]]);

    expect($group->fresh()->getWorkingDays())->toBe([1, 3, 5]);
    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id])->version;
    $lessons = weekLessons($version->id)->where('group_id', $group->id);

    expect($lessons)->not->toBeEmpty();
    foreach ($lessons as $lesson) {
        expect(Carbon::parse($lesson->date)->dayOfWeekIso)->toBeIn([1, 3, 5])
            ->and((int) $lesson->lesson_number)->toBeLessThanOrEqual(3);
    }
});

it('works a transferred saturday as monday and skips a holiday', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26']; // 1 курс: Пн–Пт
    CalendarDay::create(['date' => '2026-11-14', 'type' => 'workday', 'as_weekday' => 1]);
    Holiday::create(['date' => '2026-11-10', 'name' => 'Тестовый праздник', 'year' => 2026]);

    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$group->id])->version;
    $dates = weekLessons($version->id)->where('group_id', $group->id)->map(fn ($l) => Carbon::parse($l->date)->toDateString())->unique();

    expect($dates)->toContain('2026-11-14')
        ->and($dates)->not->toContain('2026-11-10');
});

it('scores teacher preferences and saves them from the teacher card', function () {
    $college = buildCollege();
    $teacher = $college['teachers']['strict'];

    Livewire::test(PreferencesEditor::class, ['teacher' => $teacher])
        ->call('toggle', 1, 1)
        ->set('freeDay', 5)
        ->set('weight', 3);

    $teacher->refresh();
    expect($teacher->preferences['avoid'][1])->toBe([1])
        ->and($teacher->preferencePenalty(1, 1))->toBe(3)
        ->and($teacher->preferencePenalty(1, 2))->toBe(0)
        ->and($teacher->preferencePenalty(5, 2))->toBe(3);
});

it('edits discipline rules, group overrides and rule profiles from the admin pages', function () {
    $college = buildCollege();
    flexibleAdmin();

    $key = DisciplineRule::keyFor('Математика');
    Livewire::test(DisciplineRules::class)
        ->assertSee('Математика')
        ->call('edit', $key)
        ->call('toggle', 'allowed_days', 2)
        ->set('form.only_double', true)
        ->call('save')
        ->assertSee('только сдвоенной');
    expect(DisciplineRule::where('name_key', $key)->first())->allowed_days->toBe([2])->only_double->toBeTrue();

    $group = $college['groups']['ТЕСТ-1-25'];
    Livewire::test(ScheduleOverrides::class, ['group' => $group])
        ->set('editing', true)
        ->call('toggleDay', 6)
        ->call('save')
        ->assertSee('Свои для группы');
    expect($group->fresh()->getWorkingDays())->toContain(6);

    Livewire::test(SchedulingRules::class)
        ->set('scope', 'department')
        ->assertSet('scopeId', $group->department_id)
        ->set('rows.discipline_rules.is_enabled', false)
        ->call('saveRule', 'discipline_rules')
        ->assertSee('≠ умолчания')
        ->set('profileName', 'Сессия')
        ->call('saveProfile');
    expect(SchedulingRule::where('key', 'discipline_rules')->where('scope', 'department')->value('is_enabled'))->toBeFalse()
        ->and(RuleProfile::where('name', 'Сессия')->first()->rules)->toBeArray()->not->toBeEmpty()
        ->and((new SchedulingRuleResolver)->isEnabled('discipline_rules', $group))->toBeFalse()
        ->and((new SchedulingRuleResolver)->isEnabled('discipline_rules'))->toBeTrue();

    $this->get(route('admin.discipline-rules'))->assertOk();
    $this->get(route('admin.scheduling-rules'))->assertOk()->assertSee('Профили правил');
});

it('records settings changes and reverts them', function () {
    buildCollege();
    flexibleAdmin();
    $rule = DisciplineRule::create(['name_key' => 'химия', 'title' => 'Химия', 'max_per_day' => 1]);
    $rule->update(['max_per_day' => 3]);

    $change = SettingsChange::where('model', DisciplineRule::class)->where('action', 'updated')->latest('id')->firstOrFail();
    app(SettingsJournalService::class)->revert($change);
    expect($rule->fresh()->max_per_day)->toBe(1)->and($change->fresh()->reverted_at)->not->toBeNull();

    $rule->fresh()->delete();
    $deleted = SettingsChange::where('model', DisciplineRule::class)->where('action', 'deleted')->latest('id')->firstOrFail();
    Livewire::test(SettingsJournal::class)->assertSee('Химия')->call('revert', $deleted->id)->assertSee('Откачено');
    expect(DisciplineRule::where('name_key', 'химия')->value('max_per_day'))->toBe(1);
});

it('exports directories to excel and imports changes with a preview', function () {
    $college = buildCollege();
    flexibleAdmin();
    $teacher = $college['teachers']['strict'];
    $service = app(DirectoryExcelService::class);

    $path = $service->export();
    $book = IOFactory::load($path);
    $sheet = $book->getSheetByName('Преподаватели');
    $row = null;
    for ($r = 2; $r <= $sheet->getHighestDataRow(); $r++) {
        if ((int) $sheet->getCell('A'.$r)->getValue() === $teacher->id) {
            $row = $r;
        }
    }
    expect($row)->not->toBeNull()->and((string) $sheet->getCell('H'.$row)->getValue())->toContain('Нестерова');
    $sheet->setCellValue('D'.$row, 'Пн, Вт, Ср');
    $sheet->setCellValue('F'.$row, '3');
    $sheet->setCellValue('H'.$row, 'Нестерова*, Технопарк');
    $sheet->setCellValue('K'.$row, 'Пн:1; Пт:5,6');
    $groups = $book->getSheetByName('Группы');
    $groups->setCellValue('F2', 'Пн:1-3; Ср:1-3');
    $rules = $book->getSheetByName('Ограничения дисциплин');
    $rules->fromArray(['Физика', 'Вт, Чт', '1-2', '', 'да', '', 'тест'], null, 'A2');
    IOFactory::createWriter($book, 'Xlsx')->save($path);

    $preview = $service->preview($path);
    expect($preview['total'])->toBe(3)
        ->and($preview['sheets']['Преподаватели']['errors'])->toBe([]);

    $service->apply($preview['sheets']);
    $teacher->refresh();
    expect($teacher->working_days)->toBe([1, 2, 3])
        ->and($teacher->max_lessons_per_day)->toBe(3)
        ->and($teacher->preferences['avoid'])->toEqual([1 => [1], 5 => [5, 6]])
        ->and($teacher->buildings()->count())->toBe(2)
        ->and(DisciplineRule::where('name_key', 'физика')->first())->allowed_pairs->toBe([1, 2])->only_double->toBeTrue();
    expect(Group::where('is_active', true)->orderBy('name')->first()->getWorkingDays())->toBe([1, 3]);
    @unlink($path);

    Livewire::test(DataTools::class)->assertSee('Скачать справочники')->set('tab', 'backups')->assertSee('SQLite');
});

it('measures version quality and explains a lesson', function () {
    buildCollege();
    flexibleAdmin();
    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version;

    $metrics = app(VersionQualityService::class)->metrics($version);
    expect($metrics['lessons'])->toBeGreaterThan(0)
        ->and($metrics['score'])->toBeBetween(0, 100)
        ->and($metrics['categories'])->toHaveKeys(['windows', 'conflicts', 'preferences']);

    Livewire::test(VersionCompare::class)->set('qualityIds', [$version->id])->call('measure')->assertSee('Оценка');

    $lesson = ScheduleLesson::where('version_id', $version->id)->whereNotNull('teacher_id')->firstOrFail();
    $sections = app(LessonExplainer::class)->explain($lesson->id);
    expect(collect($sections)->pluck('title'))->toContain('Откуда пара', 'Почему этот преподаватель', 'Проверка');
});

it('manages the calendar and bell profiles, and uses a short-day bell schedule', function () {
    buildCollege();
    flexibleAdmin();
    foreach (range(1, 4) as $n) {
        BellSchedule::create(['name' => "{$n} пара", 'shift_number' => 1, 'lesson_number' => $n, 'time_start' => sprintf('%02d:00', 7 + $n * 2), 'time_end' => sprintf('%02d:30', 8 + $n * 2), 'is_active' => true, 'sort_order' => $n]);
    }

    Livewire::test(CalendarManager::class)
        ->set('month', '2026-11')
        ->call('selectDay', '2026-11-14')
        ->set('day.kind', 'workday')
        ->set('day.as_weekday', 1)
        ->call('saveDay')
        ->assertSee('раб. как Пн')
        ->set('tab', 'bells')
        ->set('newProfileName', 'Сокращённое')
        ->call('createProfile')
        ->set('bells.1.time_start', '08:00')
        ->set('bells.1.time_end', '08:45')
        ->call('saveBells')
        ->assertSee('Сокращённое');

    $short = BellProfile::where('name', 'Сокращённое')->firstOrFail();
    expect(CalendarDay::whereDate('date', '2026-11-14')->value('as_weekday'))->toBe(1)
        ->and(BellSchedule::where('lesson_number', 1)->first()->time_start->format('H:i'))->toBe('09:00');

    CalendarDay::create(['date' => '2026-11-12', 'type' => 'short', 'bell_profile_id' => $short->id]);
    $lesson = new ScheduleLesson(['date' => '2026-11-12', 'lesson_number' => 1, 'shift' => 1]);
    $normal = new ScheduleLesson(['date' => '2026-11-11', 'lesson_number' => 1, 'shift' => 1]);
    expect($lesson->time_start)->toBe('08:00')->and($normal->time_start)->toBe('09:00');

    $this->get(route('admin.calendar'))->assertOk();
    $this->get(route('admin.settings-journal'))->assertOk();
    $this->get(route('admin.data'))->assertOk();
});

it('opens system settings when per-day pairs are stored as a json object string', function () {
    buildCollege();
    flexibleAdmin();
    SystemSetting::updateOrCreate(['key' => 'lesson_numbers_course_1'], ['value' => '{"1":[1,2,3],"2":[1,2]}', 'type' => 'string', 'is_editable' => true, 'group' => 'schedule', 'label' => 'Пары 1 курса']);
    SystemSetting::updateOrCreate(['key' => 'working_days_course_1_2'], ['value' => '[1,2,3,4,5]', 'type' => 'json', 'is_editable' => true, 'group' => 'schedule', 'label' => 'Дни 1–2 курса']);

    $this->get(route('admin.settings'))->assertOk()->assertSee('Гибкая настройка генерации')->assertSee('Номера пар по курсам');
});

it('paints, pastes and clears the sport complex schedule', function () {
    $college = buildCollege();
    flexibleAdmin();
    $group = $college['groups']['ТЕСТ-1-25'];
    $other = $college['groups']['ТЕСТ-1-26'];

    $component = Livewire::test(SportComplexSchedule::class)
        ->call('pick', $group->id)
        ->call('paint', 2, 1);
    expect(SportComplexSlot::where('group_id', $group->id)->where('weekday', 2)->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2]);

    $component->call('paint', 2, 2);
    expect(SportComplexSlot::where('group_id', $group->id)->count())->toBe(0);

    $component->set('paste.3-3', 'тест-1-26, НЕТ-ТАКОЙ')->call('pasteInto', 3, 3)
        ->assertSee('Не нашёл группы: НЕТ-ТАКОЙ');
    expect(SportComplexSlot::where('group_id', $other->id)->where('weekday', 3)->pluck('lesson_number')->sort()->values()->all())->toBe([3, 4]);

    $component->call('paint', 4, 1)->call('clearDay', 3);
    expect(SportComplexSlot::where('weekday', 3)->count())->toBe(0)
        ->and(SportComplexSlot::count())->toBe(2);

    $component->call('clearAll');
    expect(SportComplexSlot::count())->toBe(0)
        ->and(SettingsChange::where('model', SportComplexSlot::class)->where('action', 'deleted')->count())->toBeGreaterThan(0);

    $this->get(route('admin.settings'))->assertOk()->assertSee('Физкультура в спорткомплексе');
    $this->get(route('admin.scheduling-rules'))->assertOk()->assertSee('только проверка')->assertDontSee('Ин.язык — фикс ячейки');
});

it('places sport complex PE first and alternates groups competing for one teacher', function () {
    $college = buildCollege();
    $a = $college['groups']['ТЕСТ-1-25'];
    $b = $college['groups']['ТЕСТ-1-26'];
    // Обе группы — один преподаватель физкультуры, одна и та же пара вторника: встанет одна.
    foreach ([$a, $b] as $group) {
        foreach ([1, 2] as $pair) {
            SportComplexSlot::create(['group_id' => $group->id, 'weekday' => 2, 'lesson_number' => $pair]);
        }
    }

    $result = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), []);
    $pe = ScheduleLesson::with('room.roomType')->where('version_id', $result->version->id)
        ->whereHas('discipline', fn ($q) => $q->where('category', 'pe'))->get();
    $tuesday = $pe->filter(fn ($l) => $l->date->toDateString() === '2026-11-10' && $l->room?->roomType?->is_sport_complex);

    expect($tuesday->pluck('group_id')->unique())->toHaveCount(1)
        ->and($tuesday->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2])
        ->and($tuesday->every(fn ($l) => $l->is_pinned))->toBeTrue()
        ->and(collect($result->warnings)->contains(fn ($w) => str_contains($w, 'Физкультура')))->toBeTrue();

    // Страница спорткомплекса предупреждает: у преподавателя 2 группы на паре — через неделю.
    flexibleAdmin();
    Livewire::test(SportComplexSchedule::class)->assertSee('2 гр. — через неделю');
});
