<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Models\CurriculumDiscipline;
use App\Models\Department;
use App\Models\Group;
use App\Models\Teacher;
use App\Services\Curriculum\TeacherCoverageService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Статистика» на странице учебных планов: специальность → группа → дисциплины без
 * преподавателя с выбором преподавателя (сразу сохраняется в учебный план).
 */
class TeacherCoverage extends Component
{
    #[Url(as: 'period')]
    public string $scope = 'semester';

    #[Url(as: 'dept')]
    public ?int $departmentId = null;

    #[Url(as: 'missing')]
    public bool $onlyMissing = true;

    /** @var array<int, bool> */
    public array $expandedSpecialties = [];

    /** @var array<int, bool> */
    public array $expandedGroups = [];

    /** Выбор преподавателя: ключ «группа_дисциплина» → id преподавателя. @var array<string, string> */
    public array $pick = [];

    /** Назначенные на этой странице — показываются зелёной строкой в группе. @var array<string, array{group_id: int, teacher: string, discipline: string}> */
    public array $justAssigned = [];

    public ?string $notice = null;

    public function toggleSpecialty(int $id): void
    {
        $this->expandedSpecialties[$id] = ! ($this->expandedSpecialties[$id] ?? false);
    }

    public function toggleGroup(int $id): void
    {
        $this->expandedGroups[$id] = ! ($this->expandedGroups[$id] ?? false);
    }

    public function updatedScope(string $value): void
    {
        $this->scope = in_array($value, TeacherCoverageService::SCOPES, true) ? $value : 'semester';
        unset($this->overview);
    }

    public function updatedDepartmentId(): void
    {
        unset($this->overview);
    }

    /** Выбрали преподавателя в селекте — сразу назначаем. */
    public function updatedPick(mixed $value, string $key): void
    {
        $coverage = app(TeacherCoverageService::class);
        if (! $value || ! preg_match('/^(\d+)_(\d+)$/', $key, $m)) {
            return;
        }
        $group = Group::findOrFail((int) $m[1]);
        $discipline = CurriculumDiscipline::with('curriculumPlan')->findOrFail((int) $m[2]);
        $teacher = Teacher::findOrFail((int) $value);

        $semesters = $coverage->assign($group, $discipline, $teacher);
        unset($this->pick[$key], $this->overview);

        $name = $teacher->short_name ?: $teacher->last_name;
        $this->justAssigned[$key] = ['group_id' => $group->id, 'teacher' => $name, 'discipline' => $discipline->display_name];
        $this->notice = $semesters
            ? "{$name} назначен(а): {$discipline->display_short_name} — {$group->name} (".implode(' и ', $semesters).' семестр)'
            : "У {$group->name} по «{$discipline->display_short_name}» преподаватель уже назначен";
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function overview(): array
    {
        return app(TeacherCoverageService::class)->overview($this->scope, $this->departmentId);
    }

    /**
     * Варианты преподавателей для открытой группы (по дисциплине).
     *
     * @return array<int, array{id: string, label: string, search: string}>
     */
    public function teacherOptions(int $disciplineId): array
    {
        static $cache = [];
        $discipline = CurriculumDiscipline::find($disciplineId);

        return $discipline ? ($cache[$disciplineId] ??= app(TeacherCoverageService::class)->teacherOptions($discipline)) : [];
    }

    public function render(): mixed
    {
        $specialties = $this->overview;
        if ($this->onlyMissing) {
            // Специальность, где только что назначили преподавателя, не прячем — видно подтверждение.
            $touched = array_column($this->justAssigned, 'group_id');
            $specialties = array_values(array_filter($specialties, fn ($s) => $s['missing'] > 0
                || collect($s['groups'])->contains(fn ($g) => in_array($g['id'], $touched, true))));
        }
        $totals = ['assigned' => array_sum(array_column($specialties, 'assigned')), 'missing' => array_sum(array_column($specialties, 'missing'))];

        return view('livewire.curriculum.teacher-coverage', [
            'specialties' => $specialties,
            'totals' => $totals,
            'departments' => Department::where('is_active', true)->whereHas('specialties')->orderBy('name')->get(['id', 'name', 'short_name']),
        ]);
    }
}
