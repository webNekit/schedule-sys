<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchoolCalendar;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Особый день календаря: «workday» — перенос рабочего дня (день работает по расписанию
 * дня недели as_weekday, например суббота как понедельник); «short» — другие звонки (bell_profile_id).
 */
class CalendarDay extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = ['date', 'type', 'as_weekday', 'bell_profile_id', 'note'];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'as_weekday' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => SchoolCalendar::flush());
        static::deleted(fn () => SchoolCalendar::flush());
    }

    public function bellProfile(): BelongsTo
    {
        return $this->belongsTo(BellProfile::class);
    }

    public function auditLabel(): string
    {
        return 'Календарь '.$this->date?->format('d.m.Y');
    }
}
