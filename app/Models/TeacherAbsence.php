<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Отсутствие преподавателя на период — его пары за эти дни заменяются (или отменяются).
 */
class TeacherAbsence extends Model
{
    public const REASONS = ['illness' => 'Болезнь', 'business_trip' => 'Командировка', 'vacation' => 'Отпуск', 'other' => 'Другое'];

    protected $fillable = ['teacher_id', 'date_from', 'date_to', 'reason', 'note', 'teacher_unavailability_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
        ];
    }

    public function teacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class);
    }

    public function unavailability(): BelongsTo
    {
        return $this->belongsTo(TeacherUnavailability::class, 'teacher_unavailability_id');
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? (string) $this->reason;
    }

    /** Метка в причине изменений расписания — по ней находятся замены этого отсутствия. */
    public function tag(): string
    {
        return '[отсутствие #'.$this->id.']';
    }
}
