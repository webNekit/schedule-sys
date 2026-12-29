<?php

declare(strict_types=1);

namespace App\Http\Livewire\Curriculum;

use App\Services\Curriculum\WorkloadPreviewBuilder;
use Illuminate\Http\UploadedFile;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;

#[Layout('components.layouts.app')]
class WorkloadImport extends Component
{
    use WithFileUploads;

    public ?UploadedFile $file = null;

    public bool $showModal = true;

    public bool $uploadReady = false;

    public string $error = '';

    public string $previewUrl = '';

    public function openModal(): void
    {
        $this->showModal = true;
        $this->error = '';
    }

    public function closeModal(): void
    {
        $this->showModal = false;
    }

    public function updatedFile(): void
    {
        $this->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:12288',
        ]);
        session(['workload_upload_path' => $this->file->store('workload-imports', 'local')]);
        $this->uploadReady = true;
        $this->error = '';
    }

    public function preview(WorkloadPreviewBuilder $builder): void
    {
        $path = session('workload_upload_path');
        if (! is_string($path) || $path === '') {
            $this->error = 'Сначала выберите файл.';

            return;
        }
        try {
            $builder->build($path);
        } catch (RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }
        $this->previewUrl = route('curriculum.workload.preview');
        $this->showModal = false;
    }

    public function render()
    {
        return view('livewire.curriculum.workload-import');
    }
}
