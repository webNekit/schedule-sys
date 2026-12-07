<?php

declare(strict_types=1);

namespace App\Console\Commands\Schedule;

use App\Services\Schedule\SportComplexPlanner;
use Illuminate\Console\Command;

class SportPlanDays extends Command
{
    protected $signature = 'sport:plan-days';

    protected $description = 'Автоматически распределяет дни выезда групп в спорткомплекс (перезаписывает «Расписание спорткомплекса»)';

    public function handle(SportComplexPlanner $planner): int
    {
        $result = $planner->assign();

        $this->components->info("Групп: {$result['groups']}, отмеченных пар: {$result['slots']}");
        foreach ($result['overloaded'] as $line) {
            $this->components->warn($line);
        }
        foreach ($result['skipped'] as $line) {
            $this->components->warn($line);
        }

        return self::SUCCESS;
    }
}
