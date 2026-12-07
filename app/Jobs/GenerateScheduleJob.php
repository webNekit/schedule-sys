<?php

namespace App\Jobs;

use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class GenerateScheduleJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public string $periodType,
        public array $payload,
        public array $groupIds,
        public int $userId,
    ) {}

    public function handle(ScheduleGeneratorService $generator): void
    {
        set_time_limit(600);

        $result = match ($this->periodType) {
            'day' => $generator->generateForDay(Carbon::parse($this->payload['date']), $this->groupIds),
            'week' => $generator->generateForWeek(Carbon::parse($this->payload['weekStart']), $this->groupIds),
            'month' => $generator->generateForMonth((int) $this->payload['year'], (int) $this->payload['month'], $this->groupIds),
            'semester' => $generator->generateForSemester((int) $this->payload['semester'], $this->groupIds),
            default => null,
        };

        if ($result && ! $result->success) {
            Log::warning('GenerateScheduleJob failed: '.$result->message);
        }
    }
}
