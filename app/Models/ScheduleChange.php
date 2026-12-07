<?php

namespace App\Models;

use Database\Factories\ScheduleChangeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduleChange extends Model
{
    /** @use HasFactory<ScheduleChangeFactory> */
    use HasFactory;

    protected $fillable = [
        'version_id',
        'schedule_lesson_id',
        'original_lesson_id',
        'type',
        'before',
        'after',
        'reason',
        'created_by',
        'reverted_by',
        'reverted_at',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'reverted_at' => 'datetime',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(ScheduleVersion::class);
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(ScheduleLesson::class, 'schedule_lesson_id');
    }

    public function originalLesson(): BelongsTo
    {
        return $this->belongsTo(ScheduleLesson::class, 'original_lesson_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function revertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reverted_by');
    }
}
