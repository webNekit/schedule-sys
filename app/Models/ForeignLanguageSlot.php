<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ForeignLanguageSlot extends Model
{
    protected $fillable = ['teacher_id', 'discipline_id', 'building_id', 'group_id', 'weekday', 'lesson_number', 'is_active'];

    protected function casts(): array
    {
        return ['weekday' => 'integer', 'lesson_number' => 'integer', 'is_active' => 'boolean'];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function discipline(): BelongsTo
    {
        return $this->belongsTo(CurriculumDiscipline::class, 'discipline_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }
}
