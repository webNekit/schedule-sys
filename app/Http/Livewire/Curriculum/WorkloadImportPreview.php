<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Services\Curriculum\CollegeWorkloadImportService;
use App\Services\Curriculum\WorkloadPreviewStore;
use App\Services\Curriculum\WorkloadTableReader;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

#[Layout('components.layouts.canvas')]
#[Title('Импорт нагрузки')]
class WorkloadImportPreview extends Component
{
    public string $sheet = '';

    public int $rowCount = 0;

    public int $readyCount = 0;

    public int $selectedCount = 0;

    /** @var list<string> */
    public array $headers = [];

    /** @var array<string, int|string|null> */
    public array $columns = [];

    public ?int $focus = null;

    public string $message = '';

    public bool $missing = false;

    public bool $waiting = false;

    #[Url]
    public bool $wait = false;

    public int $waitTicks = 0;

    #[Url]
    public int $page = 1;

    public ?int $manualDisciplineId = null;

    public function mount(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $this->hydrateFromStore($store, $importer);
    }

    public function checkReady(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $this->waitTicks++;
        $this->hydrateFromStore($store, $importer);
    }

    public function remap(WorkloadTableReader $reader, CollegeWorkloadImportService $importer, WorkloadPreviewStore $store): void
    {
        $preview = $store->current();
        if ($preview === null || $preview['storedFile'] === '' || ! Storage::disk('local')->exists($preview['storedFile'])) {
            $this->missing = true;

            return;
        }
        try {
            $table = $reader->read(Storage::disk('local')->path($preview['storedFile']), $this->columns);
        } catch (Throwable) {
            $this->message = 'Не удалось заново прочитать файл.';

            return;
        }
        $matches = $table['rows'] === [] ? [] : $importer->previewParsed($table['rows']);
        $rows = [];
        $selected = [];
        foreach ($table['rows'] as $index => $row) {
            $row['match'] = $matches[$index];
            $rows[] = $row;
            if (($matches[$index]['ready'] ?? false) && ($matches[$index]['existing'] ?? null) !== 'same') {
                $selected[$index] = true;
            }
        }
        $store->save([
            'storedFile' => $preview['storedFile'],
            'sheet' => $table['sheet'],
            'headers' => $table['headers'],
            'columns' => $table['columns'],
            'rows' => $rows,
            'selected' => $selected,
            'focus' => $rows === [] ? null : 0,
        ]);
        $this->hydrateFromStore($store, $importer);
        $this->page = 1;
        $this->scrollTableTop();
    }

    public function inspect(int $index, WorkloadPreviewStore $store): void
    {
        $preview = $store->current();
        if ($preview === null || ! isset($preview['rows'][$index])) {
            return;
        }
        $preview['focus'] = $index;
        $store->save($preview);
        $this->focus = $index;
        $this->manualDisciplineId = isset($preview['rows'][$index]['match']['discipline_id'])
            ? (int) $preview['rows'][$index]['match']['discipline_id']
            : null;
    }

    public function bindDiscipline(int $disciplineId, WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        if ($disciplineId <= 0 || $this->focus === null) {
            return;
        }
        $preview = $store->current();
        if ($preview === null || ! isset($preview['rows'][$this->focus])) {
            return;
        }
        $planId = (int) ($preview['rows'][$this->focus]['match']['plan_id'] ?? 0);
        $course = isset($preview['rows'][$this->focus]['match']['course']) ? (int) $preview['rows'][$this->focus]['match']['course'] : null;
        $allowed = collect($importer->planSubjects($planId, $course))->contains(fn (array $subject) => $subject['id'] === $disciplineId);
        if ($planId <= 0 || ! $allowed) {
            $this->manualDisciplineId = null;

            return;
        }
        $preview['rows'][$this->focus]['discipline_id'] = $disciplineId;
        $store->save($preview);
        $this->refreshFocusMatch($store, $importer);
        $preview = $store->current();
        if ($preview !== null && ($preview['rows'][$this->focus]['match']['ready'] ?? false) && ($preview['rows'][$this->focus]['match']['existing'] ?? null) !== 'same') {
            $preview['selected'][$this->focus] = true;
            $store->save($preview);
        }
        $this->hydrateFromStore($store, $importer);
        $this->manualDisciplineId = $disciplineId;
    }

    public function toggle(int $index, WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $preview = $store->current();
        if ($preview === null || ! isset($preview['rows'][$index])) {
            return;
        }
        if (! ($preview['rows'][$index]['match']['ready'] ?? false)) {
            return;
        }
        $preview['selected'][$index] = ! ($preview['selected'][$index] ?? false);
        $preview['focus'] = $index;
        $store->save($preview);
        $this->hydrateFromStore($store, $importer);
    }

    public function toggleReady(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $preview = $store->current();
        if ($preview === null) {
            return;
        }
        $ready = [];
        foreach ($preview['rows'] as $index => $row) {
            if (($row['match']['ready'] ?? false) && ($row['match']['existing'] ?? null) !== 'same') {
                $ready[$index] = true;
            }
        }
        $allOn = $ready !== [] && count(array_filter($preview['selected'])) === count($ready)
            && array_diff_key($ready, array_filter($preview['selected'])) === [];
        $preview['selected'] = $allOn ? [] : $ready;
        $store->save($preview);
        $this->hydrateFromStore($store, $importer);
    }

    public function importSelected(CollegeWorkloadImportService $importer, WorkloadPreviewStore $store): void
    {
        $preview = $store->current();
        if ($preview === null) {
            $this->message = 'Сначала загрузите таблицу.';

            return;
        }
        $parsed = [];
        foreach ($preview['selected'] as $index => $on) {
            if (! $on || ! isset($preview['rows'][$index]) || ! ($preview['rows'][$index]['match']['ready'] ?? false)) {
                continue;
            }
            $row = $preview['rows'][$index];
            $parsed[] = [
                'subject' => $row['subject'],
                'group' => $row['group'],
                'teacher' => $row['teacher'],
                'hours_i' => $row['hours_i'],
                'hours_ii' => $row['hours_ii'],
                'discipline_id' => $row['discipline_id'] ?? ($row['match']['discipline_id'] ?? null),
            ];
        }
        if ($parsed === []) {
            $this->message = 'Отметьте строки, которые система узнала.';

            return;
        }
        $result = $importer->importParsed($parsed);
        $this->refreshMatches($store, $importer);
        $this->hydrateFromStore($store, $importer);
        $this->message = 'Назначено: '.$result['assigned'].'. Уже было в системе: '.($result['skipped_existing'] ?? 0).'. Не сопоставлено: '.count($result['unmatched_disciplines']).'.';
    }

    public function nextPage(): void
    {
        $this->page++;
        $this->clampPage();
        $this->scrollTableTop();
    }

    public function previousPage(): void
    {
        $this->page = max(1, $this->page - 1);
        $this->scrollTableTop();
    }

    public function render(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer)
    {
        $this->ensurePlanMatches($store, $importer);
        $preview = $store->current();
        $rows = $preview['rows'] ?? [];
        $size = 50;
        $pages = max(1, (int) ceil(count($rows) / $size));
        $page = min(max(1, $this->page), $pages);
        $this->page = $page;
        $slice = array_slice($rows, ($page - 1) * $size, $size, true);

        return view('livewire.curriculum.workload-import-preview', [
            'pageRows' => $slice,
            'selected' => $preview['selected'] ?? [],
            'page' => $page,
            'pages' => $pages,
            'focusRow' => $this->focus !== null ? ($rows[$this->focus] ?? null) : null,
            'planSubjects' => $this->subjectsForFocus($rows[$this->focus] ?? null, $importer),
            'needsColumns' => $this->headers !== [] && (
                in_array($this->columns['subject'] ?? null, [null, ''], true)
                || in_array($this->columns['teacher'] ?? null, [null, ''], true)
            ),
        ]);
    }

    private function hydrateFromStore(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $this->ensurePlanMatches($store, $importer);
        $preview = $store->current();
        if ($preview === null) {
            $error = (string) (session('workload_preview_error') ?? '');
            $expecting = $error === '' && ((bool) session('workload_preview_pending') || $this->wait);
            $this->waiting = $expecting && $this->waitTicks < 45;
            $this->missing = ! $this->waiting;
            $this->message = (string) (session('workload_preview_error') ?? '');
            $this->headers = [];
            $this->rowCount = 0;

            return;
        }
        $this->waiting = false;
        $this->missing = false;
        $this->sheet = $preview['sheet'];
        $this->headers = $preview['headers'];
        $this->columns = $preview['columns'];
        $this->focus = $preview['focus'];
        if ($this->manualDisciplineId === null && $this->focus !== null) {
            $this->manualDisciplineId = isset($preview['rows'][$this->focus]['match']['discipline_id'])
                ? (int) $preview['rows'][$this->focus]['match']['discipline_id']
                : null;
        }
        $this->rowCount = count($preview['rows']);
        $this->readyCount = count(array_filter($preview['rows'], fn (array $row) => $row['match']['ready'] ?? false));
        $this->selectedCount = count(array_filter($preview['selected']));
        $this->clampPage();
    }

    private function ensurePlanMatches(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $preview = $store->current();
        if ($preview === null || $preview['rows'] === []) {
            return;
        }
        $match = $preview['rows'][0]['match'] ?? [];
        if (is_array($match) && array_key_exists('plan_url', $match) && array_key_exists('existing', $match) && array_key_exists('discipline_id', $match)) {
            return;
        }
        $this->refreshMatches($store, $importer);
    }

    private function refreshFocusMatch(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $preview = $store->current();
        if ($preview === null || $this->focus === null || ! isset($preview['rows'][$this->focus])) {
            return;
        }
        $row = $preview['rows'][$this->focus];
        $matches = $importer->previewParsed([[
            'subject' => (string) ($row['subject'] ?? ''),
            'group' => (string) ($row['group'] ?? ''),
            'teacher' => (string) ($row['teacher'] ?? ''),
            'hours_i' => (int) ($row['hours_i'] ?? 0),
            'hours_ii' => (int) ($row['hours_ii'] ?? 0),
            'discipline_id' => isset($row['discipline_id']) ? (int) $row['discipline_id'] : null,
        ]]);
        $preview['rows'][$this->focus]['match'] = $matches[0] ?? ($row['match'] ?? []);
        $store->save($preview);
    }

    private function refreshMatches(WorkloadPreviewStore $store, CollegeWorkloadImportService $importer): void
    {
        $preview = $store->current();
        if ($preview === null || $preview['rows'] === []) {
            return;
        }
        $parsed = [];
        foreach ($preview['rows'] as $row) {
            $parsed[] = [
                'subject' => (string) ($row['subject'] ?? ''),
                'group' => (string) ($row['group'] ?? ''),
                'teacher' => (string) ($row['teacher'] ?? ''),
                'hours_i' => (int) ($row['hours_i'] ?? 0),
                'hours_ii' => (int) ($row['hours_ii'] ?? 0),
                'discipline_id' => isset($row['discipline_id']) ? (int) $row['discipline_id'] : null,
            ];
        }
        $matches = $importer->previewParsed($parsed);
        foreach ($preview['rows'] as $index => $row) {
            $preview['rows'][$index]['match'] = $matches[$index] ?? ($row['match'] ?? []);
        }
        $store->save($preview);
    }

    /**
     * @param  array<string, mixed>|null  $focusRow
     * @return list<array{id: int, label: string}>
     */
    private function subjectsForFocus(?array $focusRow, CollegeWorkloadImportService $importer): array
    {
        $planId = (int) ($focusRow['match']['plan_id'] ?? 0);
        $existing = $focusRow['match']['existing'] ?? null;
        $discipline = $focusRow['match']['discipline'] ?? null;
        if ($planId <= 0 || ($existing !== 'none' && $discipline)) {
            return [];
        }
        $course = isset($focusRow['match']['course']) ? (int) $focusRow['match']['course'] : null;

        return $importer->planSubjects($planId, $course ?: null);
    }

    private function clampPage(): void
    {
        $pages = max(1, (int) ceil(max(0, $this->rowCount) / 50));
        $this->page = min(max(1, $this->page), $pages);
    }

    private function scrollTableTop(): void
    {
        $this->js('document.getElementById("workload-preview-scroll")?.scrollTo({ top: 0 })');
    }
}
