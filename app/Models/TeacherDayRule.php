<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\TeacherDayRules;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * День недели преподавателя: в каких корпусах он в этот день работает и сколько пар максимум.
 * Пустой список корпусов — как в карточке (все его корпуса). in_template — ставить в шаблон недели в этот день.
 */
class TeacherDayRule extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = ['teacher_id', 'weekday', 'building_ids', 'max_pairs', 'in_template'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'building_ids' => 'array', 'max_pairs' => 'integer', 'in_template' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => TeacherDayRules::flush());
        static::deleted(fn () => TeacherDayRules::flush());
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function auditLabel(): string
    {
        $days = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];
        $teacher = Teacher::find($this->teacher_id);

        return 'Корпус по дням: '.($teacher?->short_name ?: $teacher?->last_name).', '.($days[$this->weekday] ?? $this->weekday);
    }
}
