<?php

declare(strict_types=1);

namespace App\Http\Livewire\Admin;

use App\Services\Settings\DatabaseBackupService;
use App\Services\Settings\DirectoryExcelService;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Управление → «Данные»: справочники в Excel (выгрузить, загрузить с предпросмотром) и
 * резервные копии базы (создать, скачать, загрузить, восстановить).
 */
#[Layout('components.layouts.app')]
class DataTools extends Component
{
    use WithFileUploads;

    #[Url(as: 'tab')]
    public string $tab = 'excel';

    /** @var TemporaryUploadedFile|null */
    public $excelFile = null;

    /** @var TemporaryUploadedFile|null */
    public $backupFile = null;

    /** @var array<string, mixed>|null */
    public ?array $preview = null;

    public string $backupNote = '';

    public ?string $notice = null;

    public ?string $error = null;

    public function updatedExcelFile(DirectoryExcelService $service): void
    {
        $this->resetMessages();
        $this->validate(['excelFile' => 'required|file|mimes:xlsx|max:10240'], [], ['excelFile' => 'файл']);
        try {
            $this->preview = $service->preview($this->excelFile->getRealPath());
        } catch (\Throwable $e) {
            $this->preview = null;
            $this->error = 'Не удалось прочитать файл: '.$e->getMessage();
        }
    }

    public function applyExcel(DirectoryExcelService $service): void
    {
        $this->resetMessages();
        if (! $this->preview) {
            return;
        }
        try {
            $count = $service->apply($this->preview['sheets']);
            $this->notice = "Применено изменений: {$count}. Всё записано в «Журнал настроек».";
            $this->preview = null;
            $this->excelFile = null;
        } catch (\Throwable $e) {
            $this->error = 'Ошибка при применении (ничего не изменено): '.$e->getMessage();
        }
    }

    public function cancelExcel(): void
    {
        $this->preview = null;
        $this->excelFile = null;
    }

    public function createBackup(DatabaseBackupService $service): void
    {
        $this->resetMessages();
        try {
            $name = $service->create(trim($this->backupNote) ?: 'вручную');
            $this->backupNote = '';
            $this->notice = "Копия создана: {$name}";
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    public function uploadBackup(DatabaseBackupService $service): void
    {
        $this->resetMessages();
        $this->validate(['backupFile' => 'required|file|max:512000'], [], ['backupFile' => 'файл копии']);
        try {
            $name = $service->import($this->backupFile->getRealPath(), $this->backupFile->getClientOriginalName());
            $this->backupFile = null;
            $this->notice = "Копия загружена: {$name}. Чтобы вернуть базу к ней — «Восстановить».";
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    public function restoreBackup(string $name, DatabaseBackupService $service): void
    {
        $this->resetMessages();
        try {
            $before = $service->restore($name);
            $this->notice = "База восстановлена из «{$name}». Состояние до восстановления сохранено в «{$before}».";
        } catch (\Throwable $e) {
            $this->error = 'Не удалось восстановить: '.$e->getMessage();
        }
    }

    public function deleteBackup(string $name, DatabaseBackupService $service): void
    {
        $this->resetMessages();
        try {
            $service->delete($name);
            $this->notice = "Копия «{$name}» удалена";
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }
    }

    private function resetMessages(): void
    {
        $this->notice = null;
        $this->error = null;
    }

    public function render(DatabaseBackupService $backups)
    {
        return view('livewire.admin.data-tools', [
            'backupsSupported' => $backups->supported(),
            'backups' => $backups->supported() ? $backups->list() : [],
        ]);
    }
}
