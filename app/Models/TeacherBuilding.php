<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\TeacherDayRules;
use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherBuilding extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'teacher_id',
        'building_id',
        'is_primary',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
        ];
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

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function auditLabel(): string
    {
        $teacher = Teacher::find($this->teacher_id);

        return 'Корпус преподавателя '.($teacher?->short_name ?: $teacher?->last_name).': '.(Building::whereKey($this->building_id)->value('name') ?? '');
    }
}
