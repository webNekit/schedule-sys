<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchoolCalendar;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BellSchedule extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'name',
        'shift_number',
        'lesson_number',
        'time_start',
        'time_end',
        'break_after_minutes',
        'is_active',
        'sort_order',
        'bell_profile_id',
    ];

    /**
     * Обычные запросы видят только основное расписание звонков (другие — «Сокращённое» и т. п. —
     * назначаются на конкретные дни в календаре и берутся через forDate()).
     */
    protected static function booted(): void
    {
        static::addGlobalScope('bell_profile', function (Builder $query): void {
            $default = BellProfile::cachedDefaultId();
            if ($default) {
                $query->where(fn (Builder $q) => $q->whereNull('bell_schedules.bell_profile_id')->orWhere('bell_schedules.bell_profile_id', $default));
            }
        });
    }

    /** Звонок пары в конкретный день: с учётом особого расписания звонков из календаря. */
    public static function forDate(mixed $date, int $lessonNumber, int $shift = 1): ?self
    {
        $profileId = SchoolCalendar::bellProfileId($date);
        if ($profileId) {
            $bell = static::withoutGlobalScope('bell_profile')->where('bell_profile_id', $profileId)
                ->where('lesson_number', $lessonNumber)->orderByRaw('shift_number = ? desc', [$shift])->first();
            if ($bell) {
                return $bell;
            }
        }

        return static::where('lesson_number', $lessonNumber)->orderByRaw('shift_number = ? desc', [$shift])->first();
    }

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'shift_number' => 'integer',
            'lesson_number' => 'integer',
            'break_after_minutes' => 'integer',
            'sort_order' => 'integer',
            'time_start' => 'datetime:H:i',
            'time_end' => 'datetime:H:i',
        ];
    }

    public function auditLabel(): string
    {
        return 'Звонок: '.$this->lesson_number.' пара ('.($this->name ?: 'смена '.$this->shift_number).')';
    }
}
