<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Шаблон недели: пары, которые диспетчер расставил вручную на полотне (без дат).
 * week_start — неделя, по которой проверяются семестр, часы и отсутствия при расстановке.
 */
class WeekTemplate extends Model
{
    protected $fillable = ['name', 'week_start', 'created_by'];

    protected function casts(): array
    {
        return [
            'week_start' => 'date',
        ];
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(WeekTemplateLesson::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
