<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Group;
use App\Services\Curriculum\GroupWorkloadParserService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;

class BulkImportWorkloadCommand extends Command
{
    protected $signature = 'workload:bulk-import {path? : Путь к папке с Excel} {--dry-run : Только превью без записи} {--all : Импортировать все строки с дисциплиной, даже с пустым преподавателем}';

    protected $description = 'Массовый импорт нагрузки из папки Excel по группам (имя файла = имя группы)';

    public function handle(GroupWorkloadParserService $parser): int
    {
        $path = $this->argument('path') ?: '/Users/nikita/Downloads/Нагрузка';
        $dryRun = (bool) $this->option('dry-run');
        $importAll = (bool) $this->option('all');

        if (! is_dir($path)) {
            $this->error("Папка не найдена: {$path}");

            return self::FAILURE;
        }

        $files = collect(File::files($path))
            ->filter(fn ($f) => in_array(strtolower($f->getExtension()), ['xlsx', 'xls'], true))
            ->sortBy(fn ($f) => $f->getFilename())
            ->values();

        if ($files->isEmpty()) {
            $this->warn("В {$path} нет xlsx/xls файлов");

            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY-RUN] ' : '')."Найдено файлов: {$files->count()} в {$path}");
        $totalImported = 0;
        $totalCreatedTeachers = 0;
        $totalErrors = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $filename = $file->getFilename();
            $groupName = pathinfo($filename, PATHINFO_FILENAME);
            $groupName = trim($groupName);

            $group = Group::where('name', $groupName)->first();
            if (! $group) {
                $group = $this->tryFindGroupFromExcelHeader($file->getPathname());
            }
            if (! $group) {
                $this->warn("⊘ {$filename} — группа '{$groupName}' не найдена в БД, пропуск");
                $skipped++;

                continue;
            }

            $this->line("→ {$filename} → группа {$group->name} (id={$group->id}, курс {$group->current_course})");

            try {
                $parsed = $parser->parseFile($file->getPathname(), $group);
            } catch (\Throwable $e) {
                $this->error('  ✗ Ошибка парсинга: '.$e->getMessage());
                $totalErrors++;

                continue;
            }

            $rows = $parsed['rows'] ?? [];
            if (empty($rows)) {
                $this->warn('  ⊘ Нет строк для импорта');
                $skipped++;

                continue;
            }

            $indices = [];
            foreach ($rows as $idx => $row) {
                if (! ($row['discipline_found'] ?? false)) {
                    continue;
                }
                if (array_sum($row['hours'] ?? [0, 0]) === 0) {
                    continue;
                }
                $raw = trim($row['teacher_raw'] ?? '');
                if (! $importAll && ($raw === '' || $raw === '—' || $raw === '-')) {
                    continue;
                }
                $indices[] = $idx;
            }

            $disciplineMissing = count(array_filter($rows, fn ($r) => ! ($r['discipline_found'] ?? false)));
            $hoursZero = count(array_filter($rows, fn ($r) => array_sum($r['hours'] ?? [0, 0]) === 0));

            $this->line('  План: '.($parsed['plan']['name'] ?? 'не найден').' | строк: '.count($rows).' | к импорту: '.count($indices)." | без дисциплины: {$disciplineMissing} | без часов: {$hoursZero}");

            if (empty($indices)) {
                $this->warn('  ⊘ Нет валидных строк для импорта (все без дисциплины/часов/преподавателя)');

                continue;
            }

            if ($dryRun) {
                foreach ($indices as $idx) {
                    $r = $rows[$idx];
                    $this->line("    [{$idx}] {$r['subject']} | {$r['teacher_label']} | ".implode('/', $r['hours'])." | {$r['status_comment']}");
                }

                continue;
            }

            try {
                $result = $parser->importSelected($group, $parsed, $indices);
                $imported = $result['imported'] ?? 0;
                $created = $result['created_teachers'] ?? 0;
                $errors = $result['errors'] ?? [];
                $totalImported += $imported;
                $totalCreatedTeachers += $created;
                $totalErrors += count($errors);
                $this->info("  ✓ Импортировано: {$imported}, новых преподавателей: {$created}".(empty($errors) ? '' : ' | ошибок: '.count($errors)));
                foreach (array_slice($errors, 0, 3) as $err) {
                    $this->warn("    ! {$err}");
                }
            } catch (\Throwable $e) {
                $this->error('  ✗ Ошибка импорта: '.$e->getMessage());
                $totalErrors++;
            }
        }

        $this->newLine();
        $this->info("Готово. Импортировано записей: {$totalImported}, создано преподавателей: {$totalCreatedTeachers}, ошибок: {$totalErrors}, пропущено файлов: {$skipped}");

        return self::SUCCESS;
    }

    private function tryFindGroupFromExcelHeader(string $filePath): ?Group
    {
        try {
            $spreadsheet = IOFactory::load($filePath);
            $sheet = $spreadsheet->getSheet(0);
            $rows = $sheet->toArray(null, true, true, false);
            for ($r = 0; $r < min(5, count($rows)); $r++) {
                $line = implode(' ', array_map(fn ($v) => trim((string) ($v ?? '')), $rows[$r]));
                if (preg_match('/Группа\s+([А-Яа-я0-9\-\/]+)/iu', $line, $m)) {
                    $name = trim($m[1]);
                    $group = Group::where('name', $name)->first();
                    if ($group) {
                        return $group;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }
}
