<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\Department;
use App\Models\Group;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\WeekTemplate;
use App\Services\Schedule\WeekTemplateService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * Полотно шаблона недели (/schedule/templates/{id}, отдельная вкладка без меню и шапки):
 * строки — группы × номера пар, столбцы — Пн–Сб.
 * Рисование — в браузере (Alpine), сервер только отвечает данными: дисциплины группы,
 * подсветка ячеек для кисти, поставить / убрать пару, список проблем.
 */
#[Layout('components.layouts.canvas')]
class WeekTemplateEditor extends Component
{
    use AuthorizesRequests;

    public WeekTemplate $template;

    public function mount(WeekTemplate $template): void
    {
        $this->authorize('generate', ScheduleVersion::class);
        $this->template = $template;
    }

    /** @return array<int, array<string, mixed>> */
    #[Renderless]
    public function panel(int $groupId, WeekTemplateService $service): array
    {
        $group = Group::findOrFail($groupId);

        return $service->groupDisciplines($this->template, $group);
    }

    /**
     * Меню пустой ячейки: дисциплины группы, проверенные для неё.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Renderless]
    public function cellOptions(int $groupId, int $dow, int $slot, WeekTemplateService $service): array
    {
        return $service->cellOptions($this->template, $groupId, $dow, $slot);
    }

    /** @return array<int, int> группы, где преподаватель ведёт дисциплины в семестре недели проверки */
    #[Renderless]
    public function teacherGroups(int $teacherId, WeekTemplateService $service): array
    {
        return $service->teacherGroupIds($this->template, $teacherId);
    }

    /**
     * @param  array<string, mixed>  $brush
     * @param  array<int, int>  $groupIds
     * @return array<string, array<string, mixed>>
     */
    #[Renderless]
    public function heat(array $brush, array $groupIds, WeekTemplateService $service): array
    {
        return $service->heat($this->template, $brush, array_map('intval', array_slice($groupIds, 0, 200)));
    }

    /**
     * @param  array<string, mixed>  $brush
     * @return array<string, mixed>
     */
    #[Renderless]
    public function place(array $brush, int $groupId, int $dow, int $slot, bool $force, bool $replace, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $result = $service->place($this->template, $brush, $groupId, $dow, $slot, $force, $replace);
        // Физкультура — сразу сдвоенная пара (1–2, 3–4, …), если вторая ячейка свободна.
        if ($result['ok'] && ($brush['type'] ?? '') === 'pe' && ($brush['double'] ?? true)) {
            $partner = $slot % 2 === 1 ? $slot + 1 : $slot - 1;
            $second = $service->place($this->template, $brush, $groupId, $dow, $partner, $force, false);
            if ($second['ok']) {
                $result['messages'] = array_merge($result['messages'], $second['messages']);
            } elseif (! str_starts_with((string) $second['error'], 'Ячейка уже занята')) {
                $result['messages'][] = ['level' => 'warn', 'text' => 'Вторая пара ('.$partner.') не встала: '.$second['error']];
            }
        }

        return $result + $this->changed($service, $groupId, $result['ok']);
    }

    /** Сводка по физкультуре (вкладка «Физ-ра»). @return array<string, mixed> */
    #[Renderless]
    public function peOverview(WeekTemplateService $service): array
    {
        return $service->peOverview($this->template);
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function clearPe(?int $dow, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $count = $service->clearPe($this->template, $dow ?: null);
        $this->template->refresh();

        return ['ok' => true, 'count' => $count, 'cells' => (object) $service->cells($this->template), 'issues' => $service->issues($this->template),
            'total' => $this->template->lessons()->count(), 'overview' => $service->peOverview($this->template)];
    }

    /** Для окна «Расставить…»: преподаватели физкультуры, ин. языка и отмеченные «Ставить в шаблон». @return array<string, mixed> */
    #[Renderless]
    public function autoFillCandidates(WeekTemplateService $service): array
    {
        return $service->autoFillCandidates($this->template);
    }

    /**
     * Авторасстановка физкультуры / ин. языка выбранных преподавателей.
     *
     * @param  array<int, string>  $kinds
     * @param  array<int, int>  $teacherIds
     * @return array<string, mixed>
     */
    #[Renderless]
    public function autoFill(array $kinds, array $teacherIds, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $kinds = array_values(array_intersect($kinds, ['pe', 'lang', 'marked']));
        $result = $service->autoFill($this->template, $kinds, array_map('intval', $teacherIds));
        $this->template->refresh();

        return $result + ['ok' => true, 'cells' => (object) $service->cells($this->template), 'issues' => $service->issues($this->template),
            'total' => $this->template->lessons()->count(), 'overview' => $service->peOverview($this->template)];
    }

    /** Перенести прежнее «Расписание спорткомплекса» в шаблон. @return array<string, mixed> */
    #[Renderless]
    public function importSportComplex(WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $result = $service->importSportComplex($this->template);
        $this->template->refresh();

        return $result + ['ok' => true, 'cells' => (object) $service->cells($this->template), 'issues' => $service->issues($this->template),
            'total' => $this->template->lessons()->count(), 'overview' => $service->peOverview($this->template)];
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function erase(int $groupId, int $dow, int $slot, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $service->erase($this->template, $groupId, $dow, $slot);

        return ['ok' => true] + $this->changed($service, $groupId, true);
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function clearGroup(int $groupId, ?int $dow, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $service->clearGroup($this->template, $groupId, $dow ?: null);

        return ['ok' => true] + $this->changed($service, $groupId, true);
    }

    /** @return array<string, mixed> */
    #[Renderless]
    public function saveMeta(string $name, string $week, WeekTemplateService $service): array
    {
        $this->authorize('generate', ScheduleVersion::class);
        $name = trim($name);
        $this->template->update([
            'name' => mb_substr($name !== '' ? $name : $this->template->name, 0, 120),
            'week_start' => $week !== '' ? Carbon::parse($week)->startOfWeek()->toDateString() : $this->template->week_start,
        ]);

        return ['name' => $this->template->name, 'week' => $this->template->week_start?->toDateString(), 'issues' => $service->issues($this->template)];
    }

    /**
     * После изменения: ячейки группы, общий счёт и проблемы.
     *
     * @return array<string, mixed>
     */
    private function changed(WeekTemplateService $service, int $groupId, bool $ok): array
    {
        if (! $ok) {
            return [];
        }
        $this->template->refresh();

        return [
            'cells' => $service->cells($this->template, [$groupId]),
            'groupId' => $groupId,
            'issues' => $service->issues($this->template),
            'total' => $this->template->lessons()->count(),
        ];
    }

    public function render(WeekTemplateService $service): mixed
    {
        $groups = $service->groups();

        return view('livewire.schedule.week-template-editor', [
            'payload' => [
                'groups' => $groups,
                'cells' => (object) $service->cells($this->template),
                'issues' => $service->issues($this->template),
                'plan' => (object) $service->planIndex($this->template),
                'departments' => Department::where('is_active', true)->orderBy('name')
                    ->get(['id', 'name', 'short_name'])->map(fn ($d) => ['id' => $d->id, 'name' => $d->short_name ?: $d->name])->values(),
                'teachers' => Teacher::with('department:id,name,short_name')->where('is_active', true)->orderBy('last_name')->get()
                    ->map(fn (Teacher $t) => [
                        'id' => $t->id, 'name' => (string) ($t->short_name ?: $t->last_name),
                        'dept' => (string) ($t->department?->short_name ?: $t->department?->name),
                        'q' => mb_strtolower(trim($t->last_name.' '.$t->first_name.' '.$t->middle_name)),
                    ])->values(),
                'days' => WeekTemplateService::DAYS,
                'name' => $this->template->name,
                'week' => $service->referenceWeek($this->template)->toDateString(),
                'total' => $this->template->lessons()->count(),
            ],
        ])->title('Шаблон недели — '.$this->template->name);
    }
}
