<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Рабочий график: сетка «день недели → разрешённые пары». Преподаватели с такой же
 * сеткой (working_days / working_lesson_numbers) входят в график.
 *
 * @property array<int|string, array<int, int>> $pattern
 */
class WorkSchedule extends Model
{
    protected $fillable = ['name', 'pattern', 'pattern_key', 'color', 'auto_name', 'sort_order'];

    protected function casts(): array
    {
        return [
            'pattern' => 'array',
            'auto_name' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
