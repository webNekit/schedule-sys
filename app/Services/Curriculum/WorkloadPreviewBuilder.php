<?php

declare(strict_types=1);

namespace App\Services\Curriculum;

use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class WorkloadPreviewBuilder
{
    public function __construct(
        private WorkloadTableReader $reader,
        private CollegeWorkloadImportService $importer,
        private WorkloadPreviewStore $store,
    ) {}

    public function build(string $storedFile): void
    {
        session(['workload_preview_pending' => true, 'workload_preview_error' => null]);
        $previous = $this->store->current();
        if (($previous['storedFile'] ?? '') !== '' && $previous['storedFile'] !== $storedFile) {
            Storage::disk('local')->delete($previous['storedFile']);
        }

        try {
            $table = $this->reader->read(Storage::disk('local')->path($storedFile));
        } catch (Throwable) {
            session([
                'workload_preview_pending' => false,
                'workload_preview_error' => 'Не удалось прочитать файл. Нужна таблица Excel.',
            ]);
            throw new RuntimeException('Не удалось прочитать файл. Нужна таблица Excel.');
        }

        $matches = $table['rows'] === [] ? [] : $this->importer->previewParsed($table['rows']);
        $rows = [];
        $selected = [];
        foreach ($table['rows'] as $index => $row) {
            $row['match'] = $matches[$index];
            $rows[] = $row;
            if (($matches[$index]['ready'] ?? false) && ($matches[$index]['existing'] ?? null) !== 'same') {
                $selected[$index] = true;
            }
        }

        $this->store->save([
            'storedFile' => $storedFile,
            'sheet' => $table['sheet'],
            'headers' => $table['headers'],
            'columns' => $table['columns'],
            'rows' => $rows,
            'selected' => $selected,
            'focus' => $rows === [] ? null : 0,
        ]);
        session(['workload_preview_pending' => false, 'workload_preview_error' => null]);
    }
}
