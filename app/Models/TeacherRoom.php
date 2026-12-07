<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TeacherRoom extends Model
{
    use RecordsSettingsChanges;

    protected $fillable = [
        'teacher_id',
        'room_id',
        'priority',
        'is_personal',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'is_personal' => 'boolean',
        ];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function auditLabel(): string
    {
        $teacher = Teacher::find($this->teacher_id);

        return 'Аудитория преподавателя '.($teacher?->short_name ?: $teacher?->last_name).': '.(Room::withTrashed()->whereKey($this->room_id)->value('number') ?? '').' (приоритет '.$this->priority.')';
    }
}
