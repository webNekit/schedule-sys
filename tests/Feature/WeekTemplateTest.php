<?php

use App\Http\Livewire\Schedule\ScheduleGeneratorForm;
use App\Http\Livewire\Schedule\WeekTemplateEditor;
use App\Models\CurriculumDiscipline;
use App\Models\Role;
use App\Models\ScheduleLesson;
use App\Models\SportComplexSlot;
use App\Models\User;
use App\Models\WeekTemplate;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\ScheduleRepairPipeline;
use App\Services\Schedule\WeekTemplateService;
use App\Services\Teachers\TeacherDayService;
use App\Support\TeacherDayRules;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

/** Дисциплина группы по коду. */
function templateDiscipline(array $college, string $group, string $code): int
{
    return (int) $college['groups'][$group]->curriculumPlans()->first()?->disciplines()->where('code', $code)->value('id')
        ?: CurriculumDiscipline::whereHas('curriculumPlan', fn ($q) => $q->where('group_id', $college['groups'][$group]->id))->where('code', $code)->value('id');
}

it('places pairs on the template canvas with live checks', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Тест', '2026-11-11');
    expect($template->week_start->toDateString())->toBe('2026-11-09');

    $g1 = $college['groups']['ТЕСТ-1-25'];
    $g2 = $college['groups']['ТЕСТ-1-26'];
    $math1 = templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.01');
    $math2 = templateDiscipline($college, 'ТЕСТ-1-26', 'ОП.01');
    $strict = $college['teachers']['strict']->id;

    // Дисциплины группы с преподавателями (физкультура — отдельно).
    $items = collect($service->groupDisciplines($template, $g1));
    expect($items->firstWhere('id', $math1)['teachers'][0]['id'])->toBe($strict)
        ->and($items->firstWhere('kind', 'pe'))->not->toBeNull();

    $brush = ['type' => 'disc', 'discipline_id' => $math1, 'teacher_id' => $strict];
    $placed = $service->place($template, $brush, $g1->id, 1, 1);
    expect($placed['ok'])->toBeTrue();
    $lesson = $template->lessons()->first();
    expect($lesson->room_id)->not->toBeNull()->and($lesson->building_id)->toBe($college['buildings']['Нестерова']->id);

    // Тот же преподаватель в ту же пару у другой группы — красная ячейка, без Shift не ставится.
    $heat = $service->heat($template->fresh(), ['type' => 'disc', 'discipline_id' => $math2, 'teacher_id' => $strict], [$g2->id]);
    expect($heat["{$g2->id}|1|1"]['s'])->toBe('bad')
        ->and($heat["{$g2->id}|1|2"]['s'])->not->toBe('bad')
        ->and($heat["{$g2->id}|6|1"]['s'])->toBe('off'); // суббота — не учебный день 1 курса
    $blocked = $service->place($template, ['type' => 'disc', 'discipline_id' => $math2, 'teacher_id' => $strict], $g2->id, 1, 1);
    expect($blocked['ok'])->toBeFalse()->and($blocked['error'])->toContain('Так поставить нельзя');

    // Занятая ячейка: замена другой дисциплиной.
    $physics = templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.02');
    $replaced = $service->place($template, ['type' => 'disc', 'discipline_id' => $physics, 'teacher_id' => $college['teachers']['both']->id], $g1->id, 1, 1, false, true);
    expect($replaced['ok'])->toBeTrue()
        ->and($template->lessons()->count())->toBe(1)
        ->and($template->lessons()->first()->discipline_id)->toBe($physics);

    // Физкультура кистью: преподаватель и зал спорткомплекса подбираются сами.
    SportComplexSlot::create(['group_id' => $g1->id, 'weekday' => 2, 'lesson_number' => 1]);
    $pe = $service->place($template, ['type' => 'pe'], $g1->id, 2, 1);
    expect($pe['error'])->toBeNull()->and($pe['ok'])->toBeTrue();
    $peLesson = $template->lessons()->where('day_of_week', 2)->first();
    expect($peLesson->teacher_id)->toBe($college['teachers']['pe']->id)
        ->and($peLesson->building_id)->toBe($college['buildings']['Спорткомплекс']->id);

    expect($service->erase($template, $g1->id, 2, 1))->toBe(1);
});

it('generator puts template pairs strictly and fills only the empty cells', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Строго', '2026-11-09');
    $g1 = $college['groups']['ТЕСТ-1-25'];
    $chem = templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.03');
    $other = $college['teachers']['other']->id;
    // Химия во вторник на 2–3 парах и в четверг на 1 паре.
    foreach ([[2, 2], [2, 3], [4, 1]] as [$dow, $slot]) {
        expect($service->place($template, ['type' => 'disc', 'discipline_id' => $chem, 'teacher_id' => $other], $g1->id, $dow, $slot)['ok'])->toBeTrue();
    }

    $generator = app(ScheduleGeneratorService::class);
    $generator->usePinnedTemplate($service->rowsForGenerator($template));
    $groupIds = collect($college['groups'])->pluck('id')->all();
    $result = $generator->generateForWeek(Carbon::parse('2026-11-09'), $groupIds);
    $versionId = $result->version->id;

    $pinned = ScheduleLesson::where('version_id', $versionId)->where('is_pinned', true)->get();
    expect($pinned)->toHaveCount(3)
        ->and($pinned->map(fn ($l) => $l->date->format('Y-m-d').'|'.$l->lesson_number)->sort()->values()->all())
        ->toBe(['2026-11-10|2', '2026-11-10|3', '2026-11-12|1'])
        ->and($pinned->every(fn ($l) => $l->discipline_id === $chem && $l->teacher_id === $other && $l->group_id === $g1->id))->toBeTrue();

    // Генератор дополнил дни группы, а доработка шаблонные пары не сдвинула.
    $tuesday = ScheduleLesson::where('version_id', $versionId)->where('group_id', $g1->id)->whereDate('date', '2026-11-10')->count();
    expect($tuesday)->toBeGreaterThan(2);
    app(ScheduleRepairPipeline::class)->run($versionId);
    expect(ScheduleLesson::where('version_id', $versionId)->where('is_pinned', true)->get()
        ->map(fn ($l) => $l->date->format('Y-m-d').'|'.$l->lesson_number)->sort()->values()->all())
        ->toBe(['2026-11-10|2', '2026-11-10|3', '2026-11-12|1']);
});

it('uses the selected template for the requested day in both generation modes', function () {
    Carbon::setTestNow('2026-11-09');
    try {
        $college = buildCollege();
        $service = app(WeekTemplateService::class);
        $template = $service->create('День', '2026-11-09');
        $group = $college['groups']['ТЕСТ-1-25'];
        $discipline = templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.03');
        $teacher = $college['teachers']['other']->id;
        foreach ([2, 4] as $weekday) {
            expect($service->place($template, ['type' => 'disc', 'discipline_id' => $discipline, 'teacher_id' => $teacher], $group->id, $weekday, 2)['ok'])->toBeTrue();
        }

        foreach ([false, true] as $multiPass) {
            $generator = app(ScheduleGeneratorService::class);
            $generator->usePinnedTemplate($service->rowsForGenerator($template));
            $date = Carbon::parse('2026-11-10');
            $result = $multiPass
                ? app(MultiPassScheduleGenerator::class)->generate($generator, $date, $date->copy(), [$group->id], 42)
                : $generator->generateForDay($date, [$group->id]);
            $lessons = ScheduleLesson::where('version_id', $result->version->id)->get();
            expect($result->version->date_from->toDateString())->toBe('2026-11-10')
                ->and($result->version->date_to->toDateString())->toBe('2026-11-10')
                ->and($lessons->where('is_pinned', true))->toHaveCount(1)
                ->and($lessons->every(fn ($lesson) => $lesson->date->toDateString() === '2026-11-10'))->toBeTrue();
        }
    } finally {
        Carbon::setTestNow();
    }
});

it('opens the canvas from the generation form and edits it through Livewire', function () {
    $college = buildCollege();
    $this->actingAs(User::factory()->create());

    $this->get(route('schedule.templates.create', ['week' => '2026-11-12']))->assertRedirect();
    $template = WeekTemplate::firstOrFail();
    expect($template->week_start->toDateString())->toBe('2026-11-09');

    Livewire::test(ScheduleGeneratorForm::class)
        ->assertSee('Новый шаблон')
        ->assertSee($template->name)
        ->call('duplicateTemplate', $template->id)
        ->assertSet('templateId', (string) WeekTemplate::max('id'));

    $g1 = $college['groups']['ТЕСТ-1-25'];
    $math = templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.01');
    $component = Livewire::test(WeekTemplateEditor::class, ['template' => $template])
        ->assertSee('Кисти');
    $panel = $component->call('panel', $g1->id)->effects['returns'][0] ?? null;
    expect(collect($panel)->pluck('id'))->toContain($math);

    $component->call('place', ['type' => 'disc', 'discipline_id' => $math, 'teacher_id' => $college['teachers']['strict']->id], $g1->id, 3, 2, false, false);
    expect($template->lessons()->count())->toBe(1);
    $component->call('erase', $g1->id, 3, 2);
    expect($template->lessons()->count())->toBe(0);
});

it('does not silently generate with a missing template', function () {
    $this->actingAs(User::factory()->create());
    Livewire::test(ScheduleGeneratorForm::class)
        ->set('periodType', 'week')->set('weekStart', '2026-11-09')->set('templateId', '999999')
        ->call('generate')->assertHasErrors(['templateId' => 'exists']);
});

it('offers checked options for an empty cell and places pairs with the teacher brush', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Меню', '2026-11-09');
    $g1 = $college['groups']['ТЕСТ-1-25'];
    $g2 = $college['groups']['ТЕСТ-1-26'];
    $strict = $college['teachers']['strict']->id;

    // Меню ячейки: все дисциплины группы с преподавателями, подходящие — сверху.
    $options = collect($service->cellOptions($template, $g1->id, 1, 1));
    expect($options->pluck('did')->unique())->toHaveCount(5)
        ->and($options->first()['status'])->toBe('ok')
        ->and($options->firstWhere('kind', 'pe')['brush']['type'])->toBe('pe');
    $math = $options->first(fn ($o) => $o['brush']['teacher_id'] === $strict);
    expect($service->place($template, $math['brush'], $g1->id, 1, 1)['ok'])->toBeTrue();

    // Тот же преподаватель занят — в меню другой группы его дисциплина красная.
    $busy = collect($service->cellOptions($template->fresh(), $g2->id, 1, 1))->first(fn ($o) => $o['brush']['teacher_id'] === $strict);
    expect($busy['status'])->toBe('bad');

    // Кисть «преподаватель»: его группы и его дисциплина у кликнутой группы.
    expect($service->teacherGroupIds($template, $strict))->toEqualCanonicalizing([$g1->id, $g2->id]);
    $placed = $service->place($template, ['type' => 'teacher', 'teacher_id' => $strict], $g2->id, 1, 2);
    expect($placed['ok'])->toBeTrue();
    $lesson = $template->lessons()->where('group_id', $g2->id)->first();
    expect($lesson->teacher_id)->toBe($strict)
        ->and($lesson->discipline_id)->toBe(templateDiscipline($college, 'ТЕСТ-1-26', 'ОП.01'));
    $heat = $service->heat($template->fresh(), ['type' => 'teacher', 'teacher_id' => $strict], [$g1->id, $g2->id]);
    expect($heat["{$g2->id}|2|1"]['m'][0]['text'])->toContain('Встанет: ');
});

it('sets physical education in the template: double pair in the sport complex, hints and alternation', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Физра', '2026-11-09');
    $a = $college['groups']['ТЕСТ-1-25'];
    $b = $college['groups']['ТЕСТ-1-26'];
    $this->actingAs(User::factory()->create());
    test()->seed(RolesAndPermissionsSeeder::class);
    auth()->user()->roles()->attach(Role::where('slug', 'admin')->value('id'));

    // У основных корпусов групп нет своего спортзала — авто: спорткомплекс.
    expect($service->pePlace($a))->toBe('sk');

    // Кисть ставит сразу сдвоенную пару 1–2 в зале спорткомплекса.
    $editor = Livewire::test(WeekTemplateEditor::class, ['template' => $template]);
    $editor->call('place', ['type' => 'pe', 'double' => true], $a->id, 2, 1, false, false);
    $rows = $template->lessons()->where('group_id', $a->id)->orderBy('lesson_number')->get();
    expect($rows->pluck('lesson_number')->all())->toBe([1, 2])
        ->and($rows->every(fn ($r) => $r->building_id === $college['buildings']['Спорткомплекс']->id))->toBeTrue();

    // Вторая группа того же преподавателя на ту же пару — подсказка «через неделю», жёлтая, не красная.
    $heat = $service->heat($template->fresh(), ['type' => 'pe'], [$b->id]);
    $texts = collect($heat["{$b->id}|2|1"]['m'])->pluck('text')->implode(' | ');
    expect($heat["{$b->id}|2|1"]['s'])->toBe('warn')
        ->and($texts)->toContain('Преподаватель: ')
        ->and($texts)->toContain('будут чередоваться через неделю')
        ->and($texts)->toContain('Физкультуры осталось');
    $editor->call('place', ['type' => 'pe', 'double' => true], $b->id, 2, 1, false, false);

    $overview = $service->peOverview($template->fresh());
    expect(collect($overview['groups'])->firstWhere('id', $a->id)['cells'])->toBe(['Вт 1–2'])
        ->and($overview['teachers'][0]['conflicts'])->toHaveCount(2)
        ->and($overview['teachers'][0]['conflicts'][0]['bad'])->toBeFalse();

    // Генератор: шаблон — источник выездов; на этой неделе встаёт одна группа, вторая — через неделю.
    $generator = app(ScheduleGeneratorService::class);
    $generator->usePinnedTemplate($service->rowsForGenerator($template->fresh()));
    $result = $generator->generateForWeek(Carbon::parse('2026-11-09'), []);
    $pe = ScheduleLesson::where('version_id', $result->version->id)->whereDate('date', '2026-11-10')
        ->whereHas('discipline', fn ($q) => $q->where('category', 'pe'))->get();
    expect($pe->pluck('group_id')->unique())->toHaveCount(1)
        ->and($pe->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2])
        ->and(collect($result->warnings)->contains(fn ($w) => str_contains($w, 'чередование')))->toBeTrue();

    // Очистить физкультуру дня.
    $editor->call('clearPe', 2);
    expect($template->lessons()->count())->toBe(0);
});

it('moves the old sport complex schedule into the template', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Перенос', '2026-11-09');
    $a = $college['groups']['ТЕСТ-1-25'];
    foreach ([1, 2] as $pair) {
        SportComplexSlot::create(['group_id' => $a->id, 'weekday' => 3, 'lesson_number' => $pair]);
    }

    expect($service->peOverview($template)['legacy'])->toBe(2);
    $result = $service->importSportComplex($template);

    expect($result['placed'])->toBe(2)
        ->and(SportComplexSlot::count())->toBe(0)
        ->and($template->lessons()->where('group_id', $a->id)->where('day_of_week', 3)->pluck('lesson_number')->sort()->values()->all())->toBe([1, 2]);
});

it('auto-fills physical education and foreign language by the teachers day rules', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Авто', '2026-11-09');
    $pe = $college['teachers']['pe'];
    // Физрук работает только в среду и четверг — физкультура может встать только туда.
    foreach ([1, 2, 5, 6] as $day) {
        app(TeacherDayService::class)->saveDay($pe, $day, ['works' => false]);
    }
    $chem = CurriculumDiscipline::find(templateDiscipline($college, 'ТЕСТ-1-25', 'ОП.03'));
    $chem->update(['name' => 'Иностранный язык']);

    $candidates = $service->autoFillCandidates($template);
    expect(collect($candidates['pe'])->pluck('id'))->toContain($pe->id)
        ->and(collect($candidates['lang'])->pluck('id'))->toContain($college['teachers']['other']->id);

    $result = $service->autoFill($template, ['pe', 'lang'], []);
    $peRows = $template->lessons()->whereIn('discipline_id', CurriculumDiscipline::where('category', 'pe')->pluck('id'))->get();
    expect($result['placed'])->toBeGreaterThan(0)
        ->and($peRows)->not->toBeEmpty()
        ->and($peRows->pluck('day_of_week')->unique()->diff([3, 4]))->toBeEmpty()
        ->and($peRows->groupBy('group_id')->every(fn ($rows) => $rows->count() === 2 && abs($rows[0]->lesson_number - $rows[1]->lesson_number) === 1))->toBeTrue()
        ->and($template->lessons()->where('discipline_id', $chem->id)->count())->toBeGreaterThan(0)
        ->and(collect($service->issues($template->fresh()))->where('level', 'bad'))->toBeEmpty();

    // Повторный запуск ничего не дублирует.
    $again = $service->autoFill($template->fresh(), ['pe'], [$pe->id]);
    expect($again['placed'])->toBe(0);
});

it('runs the auto-fill from the template editor', function () {
    $college = buildCollege();
    $template = app(WeekTemplateService::class)->create('Авто', '2026-11-09');
    test()->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->create());
    auth()->user()->roles()->attach(Role::where('slug', 'admin')->value('id'));

    $editor = Livewire::test(WeekTemplateEditor::class, ['template' => $template])->assertSee('Расставить…');
    $editor->call('autoFill', ['pe'], [$college['teachers']['pe']->id]);
    expect($template->lessons()->count())->toBeGreaterThan(0);
});

it('auto-fills marked teachers only on their template days with the day pair limit', function () {
    $college = buildCollege();
    $service = app(WeekTemplateService::class);
    $template = $service->create('Отмеченные', '2026-11-09');
    $strict = $college['teachers']['strict'];
    // Математика (strict): ставить в шаблон только в среду, не больше 2 пар.
    app(TeacherDayService::class)->saveDay($strict, 3, ['works' => true, 'pairs' => [], 'buildings' => [], 'max' => 2, 'template' => true]);
    expect(TeacherDayRules::templateDays($strict->id))->toBe([3]);

    $candidates = $service->autoFillCandidates($template);
    expect(collect($candidates['marked'])->firstWhere('id', $strict->id)['days'])->toBe('Ср');

    $result = $service->autoFill($template, ['marked'], [$strict->id]);
    $rows = $template->lessons()->where('teacher_id', $strict->id)->get();
    expect($result['placed'])->toBeGreaterThan(0)
        ->and($rows->pluck('day_of_week')->unique()->values()->all())->toBe([3])
        ->and($rows->pluck('lesson_number')->unique()->count())->toBeLessThanOrEqual(2)
        ->and(collect($service->issues($template->fresh()))->where('level', 'bad'))->toBeEmpty();
});

it('gives the template editor a plan index for searching by teacher or discipline', function () {
    $college = buildCollege();
    $template = app(WeekTemplateService::class)->create('Поиск', '2026-11-09');
    test()->seed(RolesAndPermissionsSeeder::class);
    $this->actingAs(User::factory()->create());
    auth()->user()->roles()->attach(Role::where('slug', 'admin')->value('id'));

    $plan = app(WeekTemplateService::class)->planIndex($template);
    $group = $college['groups']['ТЕСТ-1-25'];
    $strict = $college['teachers']['strict'];
    expect($plan[$group->id])->toContain('математика')
        ->and($plan[$group->id])->toContain(mb_strtolower($strict->short_name ?: $strict->last_name));

    Livewire::test(WeekTemplateEditor::class, ['template' => $template])
        ->assertSee('Преподаватель или дисциплина…')
        ->assertViewHas('payload', fn ($p) => str_contains(((array) $p['plan'])[$group->id] ?? '', 'математика'));
});
