<?php

declare(strict_types=1);

namespace App\Console\Commands\Curriculum;

use App\Services\Curriculum\CollegeWorkloadImportService;
use Illuminate\Console\Command;

class ImportCollegeWorkload extends Command
{
    protected $signature = 'curriculum:import-college-workload
        {path? : Файл нагрузки xlsx}
        {--dry-run : Разобрать без записи}
        {--all-plans : Подставлять и планы без привязки к группе}
        {--practices : Перенести только фамилии с учебной и производственной практики}';

    protected $description = 'Распределяет преподавателей по семестрам из сводной нагрузки колледжа';

    public function handle(CollegeWorkloadImportService $importer): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '1G');

        $path = $this->argument('path') ?: '/Users/nikita/Downloads/Нагрузка 2026-2027.xlsx';
        if (! is_file($path)) {
            $this->error("Файл не найден: {$path}");

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $this->info(($dry ? '[DRY-RUN] ' : '').'Файл: '.$path);

        $result = $importer->import($path, $dry, ! (bool) $this->option('all-plans'), (bool) $this->option('practices'));

        $this->table(
            ['Показатель', 'Значение'],
            [
                ['Строк в файле', $result['rows']],
                ['Назначений преподаватель+дисциплина', $result['assigned']],
                ['Уже было в системе', $result['skipped_existing'] ?? 0],
                ['Создано преподавателей', $result['created_teachers']],
                ['Без ФИО', $result['skipped_no_teacher']],
                ['Нулевые часы', $result['skipped_zero_hours']],
                ['Неизвестные шифры групп', count($result['unmatched_groups'])],
                ['Группы без своего плана', count($result['no_plan'])],
                ['Не сопоставлены дисциплины или семестры', count($result['unmatched_disciplines'])],
            ],
        );

        if ($result['unmatched_groups'] !== []) {
            $this->warn('Шифры, которых нет среди групп:');
            foreach (array_slice($result['unmatched_groups'], 0, 30, true) as $cipher => $n) {
                $this->line("  {$cipher} ({$n})");
            }
        }
        if ($result['no_plan'] !== []) {
            $this->warn('Группы без учебного плана с group_id:');
            foreach (array_slice($result['no_plan'], 0, 30, true) as $name => $n) {
                $this->line("  {$name} ({$n})");
            }
        }
        if ($result['unmatched_disciplines'] !== []) {
            $this->warn('Не сопоставлены дисциплины или семестры (первые 40)');
            foreach (array_slice($result['unmatched_disciplines'], 0, 40) as $row) {
                $this->line("  {$row['group']}: {$row['subject']}");
            }
        }

        return self::SUCCESS;
    }
}
