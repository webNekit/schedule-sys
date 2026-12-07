<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Пара шаблона недели: группа, день недели (1 = Пн … 6 = Сб), номер пары; у ин. языка —
 * по строке на подгруппу.
 */
class WeekTemplateLesson extends Model
{
    protected $fillable = [
        'week_template_id', 'group_id', 'day_of_week', 'lesson_number', 'subgroup_id',
        'discipline_id', 'teacher_id', 'room_id', 'building_id',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'lesson_number' => 'integer',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(WeekTemplate::class, 'week_template_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function subgroup(): BelongsTo
    {
        return $this->belongsTo(Subgroup::class);
    }

    public function discipline(): BelongsTo
    {
        return $this->belongsTo(CurriculumDiscipline::class, 'discipline_id');
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
