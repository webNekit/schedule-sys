<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsSettingsChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SportComplexSlot extends Model
{
    use RecordsSettingsChanges;

    protected $table = 'sport_complex_schedule';

    protected $fillable = [
        'weekday',
        'lesson_number',
        'group_id',
    ];

    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
            'lesson_number' => 'integer',
            'group_id' => 'integer',
        ];
    }

    public function auditLabel(): string
    {
        $days = [1 => 'Пн', 2 => 'Вт', 3 => 'Ср', 4 => 'Чт', 5 => 'Пт', 6 => 'Сб'];

        return 'Спорткомплекс: '.(Group::whereKey($this->group_id)->value('name') ?? '').', '.($days[$this->weekday] ?? $this->weekday).' '.$this->lesson_number.' пара';
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
