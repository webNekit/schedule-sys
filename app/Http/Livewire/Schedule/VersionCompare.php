<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\ScheduleVersion;
use App\Services\Schedule\ScheduleVersionDiffService;
use App\Services\Schedule\VersionQualityService;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Компонент сравнения версий расписания.
 */
#[Layout('components.layouts.app')]
class VersionCompare extends Component
{
    public ?int $versionAId = null;

    public ?int $versionBId = null;

    public array $diff = [];

    public array $groupStats = [];

    public bool $showDiff = false;

    /** Версии для сравнения качества (песочница), до 4. @var array<int, int> */
    public array $qualityIds = [];

    /** @var array<int, array<string, mixed>> */
    public array $quality = [];

    public function mount(): void
    {
        $this->authorize('viewAny', ScheduleVersion::class);
    }

    public function compare(): void
    {
        if (! $this->versionAId || ! $this->versionBId) {
            $this->dispatch('show-error', message: 'Выберите обе версии для сравнения.');

            return;
        }

        if ($this->versionAId === $this->versionBId) {
            $this->dispatch('show-error', message: 'Выберите разные версии.');

            return;
        }

        $diffService = app(ScheduleVersionDiffService::class);
        $this->diff = $diffService->diff($this->versionAId, $this->versionBId);
        $this->groupStats = $diffService->getChangesByGroup($this->versionAId, $this->versionBId);
        $this->showDiff = true;
    }

    /** Метрики качества выбранных версий (до 4) — какая из них лучше. */
    public function measure(VersionQualityService $service): void
    {
        $ids = array_slice(array_values(array_unique(array_map('intval', $this->qualityIds))), 0, 4);
        if (! $ids && $this->versionAId && $this->versionBId) {
            $ids = [$this->versionAId, $this->versionBId];
        }
        if (! $ids) {
            $this->dispatch('show-error', message: 'Отметьте версии для сравнения качества.');

            return;
        }
        set_time_limit(300);
        $this->quality = ScheduleVersion::whereIn('id', $ids)->get()
            ->sortBy(fn ($v) => array_search($v->id, $ids, true))
            ->map(fn (ScheduleVersion $v) => $service->metrics($v))->values()->all();
    }

    #[Computed]
    public function getVersionsProperty()
    {
        return ScheduleVersion::orderBy('created_at', 'desc')
            ->limit(20)
            ->get();
    }

    public function render(): View|string
    {
        return view('livewire.schedule.version-compare');
    }
}
