<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\Group;
use App\Services\Schedule\MultiPassScheduleGenerator;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class GenerateScheduleCommand extends Command
{
    protected $signature = 'schedule:generate-multipass {--semester=1} {--seed=}';

    protected $description = 'Генерация расписания на семестр (MultiPass: основной проход + добор часов)';

    public function handle(ScheduleGeneratorService $generator, MultiPassScheduleGenerator $multiPass): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '2G');

        $semester = (int) $this->option('semester');
        $seed = $this->option('seed') ? (int) $this->option('seed') : random_int(1, 999999);
        $groupIds = Group::where('is_active', true)->pluck('id')->all();

        $this->info("Generating schedule for semester {$semester} (seed={$seed}), groups=".count($groupIds));

        $result = $multiPass->generate(
            $generator,
            $this->getSemesterStart($semester),
            $this->getSemesterEnd($semester),
            $groupIds,
            $seed,
        );

        if ($result->success) {
            $this->info("SUCCESS: {$result->message}");
            $this->info("Lessons: {$result->totalLessons}, Conflicts: {$result->conflicts}");
            if (! empty($result->conflictDetails)) {
                foreach (array_slice($result->conflictDetails, 0, 10) as $cd) {
                    $this->warn('  Conflict: '.(is_array($cd) ? implode(' ', $cd) : $cd));
                }
            }
            if (! empty($result->warnings)) {
                foreach (array_slice($result->warnings, 0, 10) as $w) {
                    $this->warn("  Warning: {$w}");
                }
            }
            $this->info("Version ID: {$result->version?->id}");
        } else {
            $this->error("FAILED: {$result->message}");
        }

        return $result->success ? 0 : 1;
    }

    private function getSemesterStart(int $semester): Carbon
    {
        $ay = AcademicYear::where('is_current', true)->first();
        $start = $semester === 1
            ? ($ay?->first_semester_start ?? $ay?->date_start ?? now())
            : ($ay?->second_semester_start ?? now()->copy()->addMonths(6));

        return Carbon::parse($start)->startOfWeek(Carbon::MONDAY);
    }

    private function getSemesterEnd(int $semester): Carbon
    {
        $ay = AcademicYear::where('is_current', true)->first();
        $end = $semester === 1
            ? ($ay?->first_semester_end ?? now()->copy()->addMonths(5))
            : ($ay?->second_semester_end ?? $ay?->date_end ?? now()->copy()->addMonths(11));

        return Carbon::parse($end)->endOfWeek(Carbon::SUNDAY);
    }
}
