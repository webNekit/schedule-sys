<?php

use App\Http\Livewire\Curriculum\Index;
use App\Http\Livewire\Curriculum\PlanProgress;
use App\Http\Livewire\Curriculum\ShowPlan;
use App\Http\Livewire\Curriculum\TeacherWeekLoad;
use App\Http\Livewire\Groups\Show as GroupShow;
use App\Http\Livewire\Schedule\AbsenceReplacements;
use App\Http\Livewire\Teachers\Show as TeacherShow;
use App\Http\Livewire\Teachers\TeacherWorkloadDashboard;
use App\Models\CurriculumPlan;
use App\Models\HoursTracking;
use App\Models\LessonType;
use App\Models\Role;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherDiscipline;
use App\Models\User;
use App\Services\Curriculum\CurriculumProgressService;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Teachers\TeacherWeekLoadService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

afterEach(fn () => Carbon::setTestNow());

it('includes imported hours in plan progress without assuming earlier hours', function () {
    Carbon::setTestNow('2026-11-12');
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $teacher = $college['teachers']['strict'];
    $assignment = TeacherDiscipline::where('teacher_id', $teacher->id)->where('group_id', $group->id)->firstOrFail();
    $semester = $assignment->semesters()->firstOrFail();
    $attributes = [
        'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id, 'teacher_id' => $teacher->id,
        'semester_id' => $semester->curriculum_semester_id, 'academic_year_id' => $assignment->academic_year_id,
        'lesson_type_id' => LessonType::firstOrFail()->id, 'date' => '2026-10-01',
        'hours_conducted' => 2, 'notes' => 'Excel test.xlsx | Sheet!A1',
    ];
    HoursTracking::create($attributes + ['is_cancelled' => false, 'counts_for_group' => true]);
    HoursTracking::create($attributes + ['is_cancelled' => false, 'counts_for_group' => false]);
    HoursTracking::create($attributes + ['is_cancelled' => true, 'counts_for_group' => true]);

    $data = app(CurriculumProgressService::class)->overview(null, Carbon::parse('2026-11-12'));
    $row = collect(collect($data['specialties'])->flatMap(fn ($specialty) => $specialty['groups'])->firstWhere('id', $group->id)['disciplines'])->firstWhere('id', $assignment->discipline_id);
    expect($row['done'])->toBe(2)->and($row['scheduled'])->toBe(2)
        ->and($data['period']['assumedShare'])->toBe(0.0);
});

it('shows a teacher with imported hours even without a planned assignment', function () {
    Carbon::setTestNow('2026-11-12');
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $assignment = TeacherDiscipline::where('group_id', $group->id)->firstOrFail();
    $semester = $assignment->semesters()->firstOrFail();
    $teacher = Teacher::create([
        'department_id' => $group->department_id,
        'position_id' => $college['teachers']['strict']->position_id,
        'last_name' => 'Исторический', 'first_name' => 'И.', 'full_name' => 'Исторический И.',
    ]);
    HoursTracking::create([
        'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id, 'teacher_id' => $teacher->id,
        'semester_id' => $semester->curriculum_semester_id, 'academic_year_id' => $assignment->academic_year_id,
        'lesson_type_id' => LessonType::firstOrFail()->id, 'date' => '2026-10-01',
        'hours_conducted' => 2, 'counts_for_group' => true, 'is_cancelled' => false, 'notes' => 'Excel test.xlsx | Sheet!A1',
    ]);

    $plan = CurriculumPlan::findOrFail($group->curriculumPlans()->value('curriculum_plans.id'));
    $rows = Livewire::test(ShowPlan::class, ['plan' => $plan])->instance()->teacherWorkloadContactHours;
    expect($rows[$teacher->id]['conducted'])->toBe(2);
    $detail = Livewire::test(TeacherWorkloadDashboard::class)->call('selectTeacher', $teacher->id)->viewData('teacherDetail');
    expect($detail['semester1_conducted'])->toBe(2)
        ->and($detail['semester1']->first()['planned'])->toBeNull();
    $show = Livewire::test(TeacherShow::class, ['teacher' => $teacher]);
    expect($show->viewData('workloads')->first()->exists)->toBeFalse()
        ->and($show->viewData('totalHoursGrand'))->toBe(0);
});

it('shows the same published hours on the teacher, group and curriculum pages', function () {
    Carbon::setTestNow('2026-11-01');
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $teacher = $college['teachers']['strict'];
    $assignment = TeacherDiscipline::where('group_id', $group->id)->where('teacher_id', $teacher->id)->firstOrFail();
    $semesterId = $assignment->semesters()->firstOrFail()->curriculum_semester_id;
    $version = ScheduleVersion::create([
        'name' => 'Тест', 'status' => 'draft', 'academic_year_id' => $assignment->academic_year_id,
        'date_from' => '2026-11-09', 'date_to' => '2026-11-15',
    ]);
    $lesson = ScheduleLesson::create([
        'version_id' => $version->id, 'date' => '2026-11-10', 'lesson_number' => 1, 'shift' => 1,
        'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id,
        'teacher_id' => $teacher->id, 'lesson_type_id' => LessonType::where('code', 'lecture')->firstOrFail()->id,
        'status' => 'active',
    ]);
    $version->publish(User::factory()->create()->id);

    $groupHours = Livewire::test(GroupShow::class, ['group' => $group])->viewData('accountedHours');
    $teacherHours = Livewire::test(TeacherShow::class, ['teacher' => $teacher])->viewData('conductedMap');
    $plan = CurriculumPlan::findOrFail($group->curriculumPlans()->value('curriculum_plans.id'));
    $planHours = Livewire::test(ShowPlan::class, ['plan' => $plan])->instance()->teacherWorkloadContactHours;
    $key = $assignment->discipline_id.'-'.$group->id.'-'.$semesterId;
    expect((int) $groupHours[$semesterId])->toBe(2)
        ->and((int) $teacherHours[$key]->total)->toBe(2)
        ->and($planHours[$teacher->id]['conducted'])->toBe(2);

    HoursTracking::create([
        'group_id' => $group->id, 'discipline_id' => $assignment->discipline_id,
        'teacher_id' => $college['teachers']['other']->id, 'semester_id' => $semesterId,
        'academic_year_id' => $assignment->academic_year_id, 'lesson_type_id' => $lesson->lesson_type_id,
        'date' => '2026-11-10', 'hours_conducted' => 2, 'counts_for_group' => false, 'is_cancelled' => false,
    ]);
    expect((int) Livewire::test(GroupShow::class, ['group' => $group])->viewData('accountedHours')[$semesterId])->toBe(2);

    $lesson->update(['status' => 'cancelled']);
    expect(Livewire::test(GroupShow::class, ['group' => $group])->viewData('accountedHours')->get($semesterId, 0))->toBe(0);
});

/** @return array{0: array<string, mixed>, 1: int} */
function publishedWeek(): array
{
    Carbon::setTestNow('2026-11-12');
    $college = buildCollege();
    $versionId = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version->id;
    ScheduleVersion::findOrFail($versionId)->publish(User::factory()->create()->id);
    ScheduleLesson::where('version_id', $versionId)->update(['status' => 'published']);

    return [$college, $versionId];
}

it('counts conducted and scheduled hours per discipline from published schedules only', function () {
    [, $versionId] = publishedWeek();
    $lesson = ScheduleLesson::where('version_id', $versionId)->where('is_parallel_secondary', false)->whereNotNull('teacher_id')->orderBy('date')->first();
    $cells = fn (bool $untilToday) => ScheduleLesson::where('version_id', $versionId)->where('group_id', $lesson->group_id)
        ->where('discipline_id', $lesson->discipline_id)->where('is_parallel_secondary', false)->whereNotNull('teacher_id')
        ->when($untilToday, fn ($q) => $q->whereDate('date', '<=', '2026-11-12'))
        ->get()->unique(fn ($l) => $l->date->format('Y-m-d').'|'.$l->lesson_number)->count();

    $service = app(CurriculumProgressService::class);
    $start = $service->period(Carbon::parse('2026-11-12'))['start'];
    // Учёт с начала полугодия — считаются только пары системы.
    $data = $service->overview(null, Carbon::parse('2026-11-12'), $start);
    $group = collect($data['specialties'])->flatMap(fn ($s) => $s['groups'])->firstWhere('id', $lesson->group_id);
    $row = collect($group['disciplines'])->firstWhere('id', $lesson->discipline_id);

    expect($row['done'])->toBe($cells(true) * 2)
        ->and($row['scheduled'])->toBe($cells(false) * 2)
        ->and($row['plan'])->toBeGreaterThan(0)
        ->and($row['expected'])->toBe((int) round($row['plan'] * $data['period']['progress']))
        ->and($row['diff'])->toBe($row['done'] - $row['expected']);

    // По умолчанию считаются только фактически учтённые часы без предположений за прошлые даты.
    $byDefault = $service->overview(null, Carbon::parse('2026-11-12'));
    expect($byDefault['period']['from']->format('Y-m-d'))->toBe('2026-09-01');
    $defaultRow = collect(collect($byDefault['specialties'])->flatMap(fn ($s) => $s['groups'])->firstWhere('id', $lesson->group_id)['disciplines'])->firstWhere('id', $lesson->discipline_id);
    expect($defaultRow['done'])->toBe($cells(true) * 2 + (int) round($row['plan'] * $byDefault['period']['assumedShare']));

    // Черновики не считаются.
    ScheduleVersion::findOrFail($versionId)->revertToDraft();
    $draft = $service->overview(null, Carbon::parse('2026-11-12'), $start);
    $row = collect(collect($draft['specialties'])->flatMap(fn ($s) => $s['groups'])->firstWhere('id', $lesson->group_id)['disciplines'])->firstWhere('id', $lesson->discipline_id);
    expect($row['done'])->toBe(0);
});

it('builds the teacher × week heatmap and flags weeks above the limit', function () {
    [$college, $versionId] = publishedWeek();
    $teacher = $college['teachers']['both'];
    $pairs = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacher->id)->get()
        ->unique(fn ($l) => $l->date->format('Y-m-d').'|'.$l->lesson_number)->count();
    $teacher->update(['max_hours_per_week' => max(2, $pairs * 2 - 2)]);

    $grid = app(TeacherWeekLoadService::class)->grid(null, Carbon::parse('2026-11-12'));
    $index = collect($grid['weeks'])->search(fn ($w) => $w['start'] === '2026-11-09');
    $row = collect($grid['rows'])->firstWhere('id', $teacher->id);

    expect($index)->not->toBeFalse()
        ->and($grid['weeks'][$index]['current'])->toBeTrue()
        ->and($row['weeks'][$index]['hours'])->toBe($pairs * 2)
        ->and($row['weeks'][$index]['version'])->toBe($versionId)
        ->and($row['over'])->toBe($pairs > 1 ? 1 : 0);
});

it('shows the progress and week load tabs', function () {
    publishedWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);

    Livewire::test(Index::class)->set('tab', 'progress')->assertSeeLivewire(PlanProgress::class);
    Livewire::test(Index::class)->set('tab', 'load')->assertSeeLivewire(TeacherWeekLoad::class);
    Livewire::test(PlanProgress::class)->assertSee('полугодие')->set('onlyProblems', true)->assertOk();
    Livewire::test(TeacherWeekLoad::class)->assertSee('Итого')->set('sort', 'over')->assertOk();
});

it('shows conducted hours on the curriculum plan from published schedules', function () {
    [$college, $versionId] = publishedWeek();
    Carbon::setTestNow('2026-11-14');
    // Публикация через модель — заполняет учёт часов (HoursTracking).
    ScheduleVersion::whereKey($versionId)->update(['status' => 'draft']);
    $version = ScheduleVersion::findOrFail($versionId);
    $version->publish(User::factory()->create()->id);

    $group = $college['groups']['ТЕСТ-1-25'];
    $plan = CurriculumPlan::findOrFail($group->curriculumPlans()->value('curriculum_plans.id'));
    $this->actingAs(User::factory()->create());
    $rows = Livewire::test(ShowPlan::class, ['plan' => $plan])->instance()->teacherWorkloadContactHours;
    $teacherId = array_key_first($rows);
    $expected = ScheduleLesson::where('version_id', $versionId)->where('teacher_id', $teacherId)->where('group_id', $group->id)
        ->where('status', '!=', 'cancelled')->count() * 2;

    expect($rows[$teacherId]['conducted'])->toBe($expected)
        ->and($rows[$teacherId]['conducted'])->toBeLessThan($rows[$teacherId]['planned'] + 1);
});

it('links progress rows to the group, its curriculum plan, teachers and the schedule', function () {
    [$college, $versionId] = publishedWeek();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);
    $group = $college['groups']['ТЕСТ-1-25'];
    $planId = $group->curriculumPlans()->value('curriculum_plans.id');
    $teacher = $college['teachers']['both'];

    Livewire::test(PlanProgress::class)
        ->call('toggleSpecialty', $group->specialty_id)
        ->call('toggleGroup', $group->id)
        ->assertSeeHtml(route('groups.show', $group->id))
        ->assertSeeHtml(route('curriculum.show', $planId))
        ->assertSeeHtml('viewMode=group&amp;viewId='.$group->id);

    // Карточка преподавателя: расписание недели, нагрузка, отсутствия.
    $this->get(route('teachers.show', $teacher))->assertOk()
        ->assertSee('Нагрузка по неделям')
        ->assertSee('Отсутствие и замены');
    Livewire::withQueryParams(['teacher' => (string) $teacher->id])
        ->test(AbsenceReplacements::class)
        ->assertSet('teacherId', (string) $teacher->id);
});

it('shows the latest draft on the week load heatmap when nothing is published', function () {
    Carbon::setTestNow('2026-11-12');
    buildCollege();
    $versionId = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version->id;

    $grid = app(TeacherWeekLoadService::class)->grid(null, Carbon::parse('2026-11-12'), true, $versionId);
    expect($grid['rows'])->not->toBeEmpty()
        ->and(app(TeacherWeekLoadService::class)->grid(null, Carbon::parse('2026-11-12'))['rows'])->toBeEmpty();

    Livewire::test(TeacherWeekLoad::class)->assertSee('показан последний черновик #'.$versionId)->assertDontSee('пар нет');
});
