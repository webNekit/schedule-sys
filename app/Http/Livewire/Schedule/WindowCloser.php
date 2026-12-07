<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\Group;
use App\Models\ScheduleVersion;
use App\Services\Schedule\ScheduleAnalysisService;
use App\Services\Schedule\WindowCloserService;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class WindowCloser extends Component
{
    public ?int $groupId = null;

    public string $dateFrom = '';

    public string $dateTo = '';

    public array $windows = [];

    public array $analysis = [];

    public bool $showAnalysis = false;

    public bool $showWindows = false;

    public function mount(): void
    {
        $this->authorize('viewAny', ScheduleVersion::class);
        $this->dateFrom = now()->startOfMonth()->format('Y-m-d');
        $this->dateTo = now()->endOfMonth()->format('Y-m-d');
    }

    /**
     * Анализирует группу на наличие проблем.
     */
    public function analyze(ScheduleAnalysisService $analysisService): void
    {
        if (! $this->groupId) {
            $this->dispatch('show-error', message: 'Выберите группу');

            return;
        }

        $this->analysis = $analysisService->analyzeGroup($this->groupId, $this->dateFrom, $this->dateTo);
        $this->showAnalysis = true;
        $this->showWindows = false;
    }

    /**
     * Находит окна с кандидатами.
     */
    public function findWindows(WindowCloserService $closerService): void
    {
        if (! $this->groupId) {
            $this->dispatch('show-error', message: 'Выберите группу');

            return;
        }

        $this->windows = $closerService->findWindowsWithCandidates($this->groupId, $this->dateFrom, $this->dateTo);
        $this->showWindows = true;
        $this->showAnalysis = false;
    }

    /**
     * Автоматически закрывает окно.
     */
    public function closeWindow(
        int $windowIndex,
        int $slotIndex,
        int $teacherId,
        WindowCloserService $closerService,
    ): void {
        if (! isset($this->windows[$windowIndex])) {
            $this->dispatch('show-error', message: 'Окно не найдено');

            return;
        }

        $window = $this->windows[$windowIndex];
        $date = $window['date'];

        if (! isset($window['fillable_slots'][$slotIndex])) {
            $this->dispatch('show-error', message: 'Слот не найден');

            return;
        }

        $slot = $window['fillable_slots'][$slotIndex];
        $lessonNumber = $slot['fillable_slots'][$slotIndex]['slot'] ?? $slot['slot'];

        $result = $closerService->autoCloseWindow($this->groupId, $date, $lessonNumber);

        if ($result['success']) {
            $this->dispatch('show-message', message: "Окно закрыто! Занятие #{$result['lesson_id']}");
            // Перезагружаем данные
            $this->findWindows($closerService);
        } else {
            $this->dispatch('show-error', message: 'Не удалось закрыть окно');
        }
    }

    /**
     * Получает сводку по окнам.
     */
    public function getWindowsSummary(): array
    {
        if (empty($this->windows)) {
            return [
                'total' => 0,
                'fillable' => 0,
                'total_candidates' => 0,
            ];
        }

        return [
            'total' => count($this->windows),
            'fillable' => count($this->windows),
            'total_candidates' => collect($this->windows)->sum('total_candidates'),
        ];
    }

    #[Computed]
    public function getGroupsProperty()
    {
        return Group::where('is_active', true)->orderBy('name')->get();
    }

    public function render(): View|string
    {
        return view('livewire.schedule.window-closer');
    }
}
