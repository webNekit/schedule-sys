<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\DTOs\GenerationResult;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Group;
use App\Models\RuleProfile;
use App\Models\ScheduleVersion;
use App\Models\WeekTemplate;
use App\Services\Notification\ScheduleNotificationService;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use App\Services\Schedule\SchedulingRuleResolver;
use App\Services\Schedule\WeekTemplateService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Rule;
use Livewire\Component;

#[Layout('components.layouts.app')]
class ScheduleGeneratorForm extends Component
{
    #[Rule('required|in:day,week,month,semester')]
    public string $periodType = 'week';

    public int $semester = 1;

    public string $date = '';

    public string $weekStart = '';

    public int $month = 0;

    public int $year = 0;

    public array $selectedGroups = [];

    public bool $allGroups = true;

    public ?int $departmentId = null;

    public array $selectedCourses = [];

    public bool $generating = false;

    public ?int $progress = null;

    public ?array $result = null;

    /** Окно «Расписание создано» с кнопкой «Перейти к расписанию». */
    public bool $showDoneModal = false;

    /**
     * Использовать multi-pass генерацию для максимизации часов и минимизации окон.
     */
    public bool $useMultiPass = true;

    /** Шаблон недели для генерации (его пары ставятся строго), '' — без шаблона. */
    public string $templateId = '';

    public ?string $templateNotice = null;

    /** Профиль правил для этой генерации ('' — текущие правила со страницы «Правила»). */
    public string $ruleProfileId = '';

    public function mount(): void
    {
        $now = Carbon::now();
        $this->weekStart = $now->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        $this->date = $now->format('Y-m-d');
        $this->month = (int) $now->month;
        $this->year = (int) $now->year;
    }

    public function render(): mixed
    {
        return view('livewire.schedule.schedule-generator-form', [
            'templates' => WeekTemplate::withCount(['lessons', 'lessons as groups_count' => fn ($q) => $q->select(DB::raw('count(distinct group_id)'))])
                ->orderByDesc('updated_at')->get(),
            'templateWeek' => $this->templateWeek(),
            'ruleProfiles' => RuleProfile::orderBy('name')->get(['id', 'name', 'description']),
            'departments' => Department::where('is_active', true)
                ->orderBy('name')
                ->get(),
            'groups' => Group::where('is_active', true)
                ->when(
                    $this->departmentId,
                    fn ($q) => $q->where('department_id', $this->departmentId),
                )
                ->when(
                    ! empty($this->selectedCourses),
                    fn ($q) => $q->whereIn('current_course', $this->selectedCourses),
                )
                ->orderBy('name')
                ->get(),
            'availableCourses' => Group::where('is_active', true)
                ->selectRaw('current_course, count(*) as cnt')
                ->groupBy('current_course')
                ->orderBy('current_course')
                ->get(),
        ]);
    }

    /** Неделя, на которую делается генерация, — неделя проверки нового шаблона. */
    public function templateWeek(): string
    {
        return match ($this->periodType) {
            'week' => $this->weekStart ?: Carbon::today()->startOfWeek()->toDateString(),
            'day' => Carbon::parse($this->date ?: 'today')->startOfWeek()->toDateString(),
            'month' => Carbon::create($this->year ?: (int) date('Y'), $this->month ?: (int) date('n'), 1)->startOfWeek()->toDateString(),
            default => Carbon::today()->startOfWeek()->toDateString(),
        };
    }

    public function duplicateTemplate(int $id, WeekTemplateService $service): void
    {
        $copy = $service->duplicate(WeekTemplate::findOrFail($id), auth()->user());
        $this->templateId = (string) $copy->id;
        $this->templateNotice = "Создана копия «{$copy->name}» — она выбрана для генерации";
    }

    public function deleteTemplate(int $id): void
    {
        WeekTemplate::whereKey($id)->delete();
        if ($this->templateId === (string) $id) {
            $this->templateId = '';
        }
        $this->templateNotice = 'Шаблон удалён';
    }

    public function generate(ScheduleGeneratorService $generator): void
    {
        $this->validate();

        set_time_limit(600);
        ini_set('max_execution_time', '600');
        ini_set('memory_limit', '512M');

        $this->generating = true;
        $this->progress = 0;
        $this->result = null;
        $this->showDoneModal = false;

        $groupIds = $this->resolveGroupIds();

        if ($this->templateId !== '' && ($template = WeekTemplate::find((int) $this->templateId))) {
            $generator->usePinnedTemplate(app(WeekTemplateService::class)->rowsForGenerator($template));
        }

        if (($this->departmentId || ! empty($this->selectedCourses) || ! $this->allGroups) && empty($groupIds)) {
            $this->generating = false;
            session()->flash('error', 'Нет активных групп для выбранных фильтров. Проверьте кафедру, курсы и список групп.');

            return;
        }

        // Профиль правил: на время генерации правила берутся из него (страница «Правила» не меняется).
        $profile = $this->ruleProfileId !== '' ? RuleProfile::find((int) $this->ruleProfileId) : null;
        SchedulingRuleResolver::useProfile($profile ? (array) $profile->rules : null);
        try {
            // Multi-pass генерация для максимизации покрытия часов
            if ($this->useMultiPass) {
                $generationResult = $this->generateWithMultiPass(
                    $generator,
                    $groupIds,
                );
            } else {
                $generationResult = $this->generateStandard($generator, $groupIds);
            }
        } finally {
            SchedulingRuleResolver::useProfile(null);
        }
        if ($profile && $generationResult->version) {
            $version = $generationResult->version;
            $version->forceFill(['notes' => trim(($version->notes ? $version->notes.' · ' : '').'Профиль правил «'.$profile->name.'»')])->save();
        }

        $this->progress = 100;

        if ($generationResult->success) {
            $this->result = [
                'success' => true,
                'message' => $generationResult->message,
                'totalLessons' => $generationResult->totalLessons,
                'conflicts' => $generationResult->conflicts,
                'conflictDetails' => $generationResult->conflictDetails,
                'warnings' => $generationResult->warnings,
                'versionId' => $generationResult->version?->id,
            ];

            $this->notifyAboutGeneration($generationResult);
            $this->showDoneModal = true;
        } else {
            $this->result = [
                'success' => false,
                'message' => $generationResult->message,
            ];
        }

        $this->generating = false;

        if ($generationResult->success) {
            session()->flash('message', __('Schedule generated successfully.'));
        } else {
            session()->flash('error', $generationResult->message);
        }
    }

    /**
     * Уведомляет инициатора генерации и коллег по кафедре о результате
     * и о проблемах (много конфликтов / низкое качество).
     */
    private function notifyAboutGeneration(GenerationResult $result): void
    {
        $version = $result->version;
        $user = auth()->user();

        if (! $version || ! $user) {
            return;
        }

        $notifications = app(ScheduleNotificationService::class);

        $notifications->notifyVersionCreated(
            $user,
            $version,
            $result->totalLessons,
            $result->conflicts,
            $result->qualityScore,
        );

        if ($result->conflicts > 0) {
            $errorCount = collect($result->conflictDetails)
                ->where('severity', 'error')
                ->count();

            $notifications->notifyHighConflictCount($user, $version, $result->conflicts, $errorCount);
        }

        if ($result->qualityScore > 0 && $result->qualityScore < 70) {
            $notifications->notifyLowQualityScore($user, $version, $result->qualityScore);
        }
    }

    public function publish(): void
    {
        $versionId = $this->result['versionId'] ?? null;

        if ($versionId === null) {
            return;
        }

        $version = ScheduleVersion::findOrFail($versionId);
        try {
            $version->publish(auth()->id());
        } catch (ValidationException $exception) {
            session()->flash('error', $exception->errors()['publish'][0]);

            return;
        }

        $missing = $version->untrackedLessonCount();
        $this->result['message'] = 'Расписание опубликовано. Часы учтены в нагрузке.'.($missing ? " Без учёта часов: {$missing} занятий; проверьте преподавателя, дисциплину и семестр." : '');

        $user = auth()->user();
        if ($user) {
            app(ScheduleNotificationService::class)->notifyVersionPublished($user, $version);
        }

        session()->flash('message', 'Расписание опубликовано. Часы учтены в нагрузке.');
    }

    public function resetForm(): void
    {
        $this->reset(
            'periodType',
            'date',
            'weekStart',
            'month',
            'year',
            'semester',
            'selectedGroups',
            'selectedCourses',
            'allGroups',
            'departmentId',
            'generating',
            'progress',
            'result',
            'showDoneModal',
        );

        $this->periodType = 'week';
        $this->allGroups = true;

        $now = Carbon::now();
        $this->weekStart = $now->startOfWeek(Carbon::MONDAY)->format('Y-m-d');
        $this->date = $now->format('Y-m-d');
        $this->month = (int) $now->month;
        $this->year = (int) $now->year;
    }

    public function rules(): array
    {
        $base = [
            'periodType' => 'required|in:day,week,month,semester',
            'selectedGroups' => 'required_if:allGroups,false|array',
            'selectedGroups.*' => 'integer|exists:groups,id',
            'selectedCourses' => 'array',
            'selectedCourses.*' => 'integer|between:1,6',
            'templateId' => 'nullable|integer|exists:week_templates,id',
        ];

        return match ($this->periodType) {
            'day' => ['date' => 'required|date'] + $base,
            'week' => ['weekStart' => 'required|date'] + $base,
            'month' => [
                'month' => 'required|integer|between:1,12',
                'year' => 'required|integer|min:2000|max:2100',
            ] + $base,
            'semester' => ['semester' => 'required|integer|in:1,2'] + $base,
            default => $base,
        };
    }

    private function resolveGroupIds(): array
    {
        if (empty($this->selectedCourses) && $this->allGroups && empty($this->selectedGroups) && ! $this->departmentId) {
            return [];
        }

        if (! $this->allGroups && empty($this->selectedGroups)) {
            return [];
        }

        $query = Group::where('is_active', true)->where('status', 'active');

        if ($this->departmentId) {
            $query->where('department_id', $this->departmentId);
        }

        if (! empty($this->selectedCourses)) {
            $query->whereIn('current_course', $this->selectedCourses);
        }

        if (! $this->allGroups && ! empty($this->selectedGroups)) {
            $query->whereIn('id', $this->selectedGroups);
        }

        $ids = $query->pluck('id')->all();

        if ($this->allGroups && empty($this->selectedCourses) && empty($this->departmentId) && empty($ids)) {
            return [];
        }

        return $ids;
    }

    /**
     * Генерация с multi-pass для максимизации покрытия часов.
     *
     * @param  array<int, mixed>  $groupIds
     */
    private function generateWithMultiPass(
        ScheduleGeneratorService $generator,
        array $groupIds,
    ): GenerationResult {
        $multiPass = app(MultiPassScheduleGenerator::class);
        $seed = random_int(1, 999999);

        return match ($this->periodType) {
            'day' => $multiPass->generate(
                $generator,
                Carbon::parse($this->date)->startOfDay(),
                Carbon::parse($this->date)->startOfDay(),
                $groupIds,
                $seed,
            ),
            'week' => $multiPass->generate(
                $generator,
                Carbon::parse($this->weekStart),
                Carbon::parse($this->weekStart)->copy()->endOfWeek(Carbon::SUNDAY),
                $groupIds,
                $seed,
            ),
            'month' => $multiPass->generate(
                $generator,
                Carbon::create($this->year, $this->month, 1)->startOfMonth(),
                Carbon::create($this->year, $this->month, 1)->endOfMonth(),
                $groupIds,
                $seed,
            ),
            'semester' => $multiPass->generate(
                $generator,
                $this->getSemesterStart($this->semester),
                $this->getSemesterEnd($this->semester),
                $groupIds,
                $seed,
            ),
            default => throw new \InvalidArgumentException('Invalid period type.'),
        };
    }

    /**
     * Стандартная генерация без multi-pass.
     *
     * @param  array<int, mixed>  $groupIds
     */
    private function generateStandard(
        ScheduleGeneratorService $generator,
        array $groupIds,
    ): GenerationResult {
        return match ($this->periodType) {
            'day' => $generator->generateForDay(
                date: Carbon::parse($this->date),
                groupIds: $groupIds,
            ),
            'week' => $generator->generateForWeek(
                weekStart: Carbon::parse($this->weekStart),
                groupIds: $groupIds,
            ),
            'month' => $generator->generateForMonth(
                year: $this->year,
                month: $this->month,
                groupIds: $groupIds,
            ),
            'semester' => $generator->generateForSemester(
                semester: $this->semester,
                groupIds: $groupIds,
            ),
            default => throw new \InvalidArgumentException('Invalid period type.'),
        };
    }

    /**
     * Получает дату начала семестра.
     */
    private function getSemesterStart(int $semester): Carbon
    {
        $academicYear = AcademicYear::where('is_current', true)->first();

        $start = $semester === 1
            ? ($academicYear?->first_semester_start ?? $academicYear?->date_start ?? now())
            : ($academicYear?->second_semester_start ?? now()->copy()->addMonths(6));

        return Carbon::parse($start)->startOfWeek(Carbon::MONDAY);
    }

    /**
     * Получает дату конца семестра.
     */
    private function getSemesterEnd(int $semester): Carbon
    {
        $academicYear = AcademicYear::where('is_current', true)->first();

        $end = $semester === 1
            ? ($academicYear?->first_semester_end ?? now()->copy()->addMonths(5))
            : ($academicYear?->second_semester_end ?? $academicYear?->date_end ?? now()->copy()->addMonths(11));

        return Carbon::parse($end)->endOfWeek(Carbon::SUNDAY);
    }
}
