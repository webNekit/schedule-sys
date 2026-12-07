<?php

namespace App\Console\Commands;

use App\Models\ControlForm;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumSemester;
use App\Models\GroupCurriculumAssignment;
use App\Services\Curriculum\ExcelCurriculumParserService;
use Illuminate\Console\Command;

class FixControlFormIds extends Command
{
    protected $signature = 'curriculum:fix-control-forms {--single-group=} {--skip-done=}';

    protected $description = 'Re-parse Excel files and fix control_form_id in curriculum_semesters';

    public function handle(): int
    {
        $controlForms = ControlForm::pluck('id', 'code')->toArray();

        $allFiles = array_merge(
            glob('/Users/nikita/Downloads/1 (1)/*.xlsx'),
            glob('/Users/nikita/Downloads/2/*.xlsx'),
            glob('/Users/nikita/Downloads/3/*.xlsx'),
            glob('/Users/nikita/Downloads/4/*.xlsx'),
        );

        $fileMap = [];
        foreach ($allFiles as $f) {
            $base = basename($f, '.xlsx');
            $base = str_replace('.plx', '', $base);
            $normalized = preg_replace('/\s+/', '-', strtoupper(trim($base)));
            $normalized = preg_replace('/-+/', '-', $normalized);
            $fileMap[$normalized] = $f;
        }

        $assignments = GroupCurriculumAssignment::with('group', 'curriculumPlan')->get();
        $doneGroups = $this->option('skip-done')
            ? json_decode($this->option('skip-done'), true)
            : [];
        $singleGroup = $this->option('single-group');
        $updated = 0;
        $failed = 0;
        $skipped = [];

        foreach ($assignments as $a) {
            $plan = $a->curriculumPlan;
            $gName = $a->group?->name ?? '?';
            $gNameNorm = preg_replace('/-+/', '-', strtoupper(trim($gName)));

            if ($singleGroup && $gName !== $singleGroup) {
                continue;
            }

            if (in_array($gName, $doneGroups)) {
                $skipped[] = $gName.' (done)';

                continue;
            }

            if (! isset($fileMap[$gNameNorm])) {
                $skipped[] = $gName;

                continue;
            }

            $fullPath = $fileMap[$gNameNorm];
            $size = filesize($fullPath);
            if ($size === 0) {
                $skipped[] = $gName.' (empty)';

                continue;
            }

            try {
                $parser = app(ExcelCurriculumParserService::class);
                $parsed = $parser->parseFile($fullPath);
                $count = 0;
                foreach ($parsed['disciplines'] as $discData) {
                    $disc = CurriculumDiscipline::where('curriculum_plan_id', $plan->id)
                        ->where('code', $discData['code'])->first();
                    if (! $disc) {
                        continue;
                    }

                    foreach ($discData['semesters'] as $semData) {
                        $cfCode = $semData['control_form_code'] ?? null;
                        $cfId = $cfCode ? ($controlForms[$cfCode] ?? null) : null;

                        $rows = CurriculumSemester::where('discipline_id', $disc->id)
                            ->where('semester_number', $semData['semester_number'])
                            ->update(['control_form_id' => $cfId]);
                        $count += $rows;
                    }
                }
                unset($parsed);
                gc_collect_cycles();
                $updated += $count;
                $this->line("OK {$gName}: {$count} semesters ({$size} bytes)");
            } catch (\Throwable $e) {
                $failed++;
                $this->error("FAIL {$gName}: {$e->getMessage()}");
            }
        }

        $this->newLine();
        $this->info("Updated: {$updated}, Failed: {$failed}");
        $this->warn('Skipped ('.count($skipped).'): '.implode(', ', $skipped));

        return 0;
    }
}
