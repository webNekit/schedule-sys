<?php

use App\Http\Livewire\Curriculum\Index;
use App\Http\Livewire\Curriculum\TeacherCoverage;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\Role;
use App\Models\TeacherDiscipline;
use App\Models\TeacherDisciplineSemester;
use App\Models\User;
use App\Services\Curriculum\TeacherCoverageService;
use App\Services\Schedule\MovePlanner;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

/**
 * Колледж из фикстуры + у группы ТЕСТ-1-25 дисциплина «Статистика» (40 ч в 3 семестре и 30 ч в 4) без преподавателя.
 *
 * @return array<string, mixed>
 */
function coverageCollege(): array
{
    Carbon::setTestNow('2026-11-05');
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-25'];
    $planId = $group->curriculumPlans()->value('curriculum_plans.id');
    $discipline = CurriculumDiscipline::create(['curriculum_plan_id' => $planId, 'code' => 'ОП.09', 'name' => 'Статистика', 'category' => 'general', 'is_schedulable' => true, 'sort_order' => 20]);
    CurriculumSemester::create(['discipline_id' => $discipline->id, 'course_number' => 2, 'semester_number' => 3, 'semester_in_course' => 1, 'hours_total' => 40, 'hours_practice' => 40]);
    CurriculumSemester::create(['discipline_id' => $discipline->id, 'course_number' => 2, 'semester_number' => 4, 'semester_in_course' => 2, 'hours_total' => 30, 'hours_practice' => 30]);
    // Заголовок ПМ (не в расписание) — не считается.
    $header = CurriculumDiscipline::create(['curriculum_plan_id' => $planId, 'code' => 'ПМ.02', 'name' => 'Профессиональный модуль', 'category' => 'general', 'is_schedulable' => false, 'sort_order' => 21]);
    CurriculumSemester::create(['discipline_id' => $header->id, 'course_number' => 2, 'semester_number' => 3, 'semester_in_course' => 1, 'hours_total' => 100]);

    return $college + compact('group', 'discipline');
}

afterEach(fn () => Carbon::setTestNow());

it('counts assigned and missing hours per specialty and group', function () {
    $c = coverageCollege();
    $service = app(TeacherCoverageService::class);

    $semester = collect($service->overview('semester'))->flatMap(fn ($s) => $s['groups'])->firstWhere('id', $c['group']->id);
    // 4 дисциплины по 64 ч + физкультура 32 ч назначены; «Статистика» 40 ч (3 семестр) — нет.
    expect($semester['assigned'])->toBe(4 * 64 + 32)
        ->and($semester['missing'])->toBe(40)
        ->and(collect($semester['missingDisciplines'])->pluck('name')->all())->toBe(['Статистика']);

    $year = collect($service->overview('year'))->flatMap(fn ($s) => $s['groups'])->firstWhere('id', $c['group']->id);
    expect($year['missing'])->toBe(70)
        ->and($year['missingDisciplines'][0]['semesters'])->toBe([3, 4]);

    $specialty = collect($service->overview('semester'))->first(fn ($s) => collect($s['groups'])->contains('id', $c['group']->id));
    expect($specialty['missing'])->toBe(40)
        ->and($specialty['assigned'])->toBe(collect($specialty['groups'])->sum('assigned'));
});

it('assigns a teacher from the statistics tab into the curriculum tables', function () {
    $c = coverageCollege();
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    $this->actingAs($user);
    $teacher = $c['teachers']['other'];
    $key = $c['group']->id.'_'.$c['discipline']->id;

    Livewire::test(Index::class)
        ->set('tab', 'stats')
        ->assertSeeLivewire(TeacherCoverage::class);

    Livewire::test(TeacherCoverage::class)
        ->call('toggleSpecialty', $c['group']->specialty_id)
        ->call('toggleGroup', $c['group']->id)
        ->assertSee('Статистика')
        ->assertSee('не хватает 40 ч')
        ->set("pick.{$key}", (string) $teacher->id)
        ->assertSee('назначен(а)')
        ->assertSee('не хватает 0 ч');

    // Те же таблицы, что и в учебном плане: назначение на оба полугодия курса, с группой и учебным годом плана.
    $td = TeacherDiscipline::where('discipline_id', $c['discipline']->id)->where('teacher_id', $teacher->id)->firstOrFail();
    expect($td->group_id)->toBe($c['group']->id)
        ->and($td->academic_year_id)->toBe($c['discipline']->curriculumPlan->academic_year_id)
        ->and($td->planned_hours)->toBe(70)
        ->and(TeacherDisciplineSemester::where('teacher_discipline_id', $td->id)->where('is_active', true)->count())->toBe(2);

    // Подсказки ручной правки расписания сразу видят преподавателя.
    expect(app(TeacherCoverageService::class)->overview('year'))->not->toBeEmpty();
    $version = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [$c['group']->id])->version;
    $labels = collect(app(MovePlanner::class)->addOptions($version->id, $c['group']->id, '2026-11-14', 7))->pluck('label');
    expect($labels->contains(fn ($l) => str_contains($l, 'Статистика')))->toBeTrue();
});

it('does not reassign a semester that already has a teacher', function () {
    $c = coverageCollege();
    $service = app(TeacherCoverageService::class);
    expect($service->assign($c['group'], $c['discipline'], $c['teachers']['other']))->toBe([3, 4])
        ->and($service->assign($c['group'], $c['discipline'], $c['teachers']['strict']))->toBe([]);
});

it('names the groups where a starred teacher already teaches the discipline', function () {
    $c = coverageCollege();
    $other = collect($c['groups'])->first(fn ($g) => $g->id !== $c['group']->id);
    $otherPlanId = $other->curriculumPlans()->value('curriculum_plans.id');
    $twin = CurriculumDiscipline::create(['curriculum_plan_id' => $otherPlanId, 'code' => 'ОП.09', 'name' => 'Статистика', 'category' => 'general', 'is_schedulable' => true, 'sort_order' => 20]);
    TeacherDiscipline::create(['teacher_id' => $c['teachers']['both']->id, 'discipline_id' => $twin->id, 'group_id' => $other->id, 'academic_year_id' => $twin->curriculumPlan->academic_year_id, 'is_primary' => true, 'planned_hours' => 0]);

    $first = app(TeacherCoverageService::class)->teacherOptions($c['discipline'])[0];
    expect($first['id'])->toBe((string) $c['teachers']['both']->id)
        ->and($first['label'])->toContain('ведёт эту дисциплину у '.$other->name);
});
