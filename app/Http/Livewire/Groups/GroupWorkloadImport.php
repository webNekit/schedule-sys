<?php

declare(strict_types=1);

namespace App\Http\Livewire\Groups;

use App\Models\Group;
use App\Services\Curriculum\GroupWorkloadParserService;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('components.layouts.app')]
class GroupWorkloadImport extends Component
{
    use WithFileUploads;

    public Group $group;

    public $file;

    public array $previewData = [];

    public array $selectedRows = [];

    public bool $showPreview = false;

    public function mount(Group $group): void
    {
        $this->group = $group->load(['specialty', 'academicYear']);
    }

    public function updatedFile(): void
    {
        $this->validateOnly('file');
        $this->showPreview = false;
        $this->previewData = [];
        $this->selectedRows = [];
    }

    public function preview(GroupWorkloadParserService $parser): void
    {
        $this->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:10240',
        ]);

        $path = $this->file->getRealPath();
        $parsed = $parser->parseFile($path, $this->group);

        $this->previewData = $parsed;
        $this->showPreview = true;
        $this->selectedRows = array_keys(array_filter($parsed['rows'], fn ($r) => $r['discipline_found'] && $r['teacher_found']));

        // Store parsed data in session for preview tab
        session(['group_workload_preview_'.$this->group->id => $parsed]);
    }

    public function toggleRow(int $index): void
    {
        if (in_array($index, $this->selectedRows, true)) {
            $this->selectedRows = array_values(array_diff($this->selectedRows, [$index]));
        } else {
            $this->selectedRows[] = $index;
        }
    }

    public function importSelected(GroupWorkloadParserService $parser): void
    {
        if (empty($this->selectedRows)) {
            session()->flash('error', 'Выберите хотя бы одну строку для импорта.');

            return;
        }

        $result = $parser->importSelected($this->group, $this->previewData, $this->selectedRows);

        if ($result['imported'] > 0) {
            session()->flash('message', "Импорт завершён: {$result['imported']} записей, создано преподавателей: {$result['created_teachers']}");
        }
        if (! empty($result['errors'])) {
            session()->flash('error', implode(', ', $result['errors']));
        }

        $this->showPreview = false;
        $this->previewData = [];
        $this->selectedRows = [];
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        return view('livewire.groups.group-workload-import');
    }
}
