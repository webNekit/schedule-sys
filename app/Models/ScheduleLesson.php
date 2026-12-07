<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ScheduleLesson extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'version_id',
        'date',
        'lesson_number',
        'shift',
        'group_id',
        'subgroup_id',
        'is_parallel_secondary',
        'is_distance',
        'is_pinned',
        'is_service_marker',
        'discipline_id',
        'lesson_type_id',
        'teacher_id',
        'room_id',
        'building_id',
        'week_type_id',
        'is_auto_generated',
        'is_replacement',
        'original_lesson_id',
        'status',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_auto_generated' => 'boolean',
            'is_distance' => 'boolean',
            'is_pinned' => 'boolean',
            'is_service_marker' => 'boolean',
            'is_replacement' => 'boolean',
            'is_parallel_secondary' => 'boolean',
            'date' => 'date',
            'lesson_number' => 'integer',
            'shift' => 'integer',
        ];
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(ScheduleVersion::class, 'version_id');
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

    public function lessonType(): BelongsTo
    {
        return $this->belongsTo(LessonType::class);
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

    public function weekType(): BelongsTo
    {
        return $this->belongsTo(WeekType::class);
    }

    public function originalLesson(): BelongsTo
    {
        return $this->belongsTo(__CLASS__, 'original_lesson_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeForDate(Builder $query, $date): Builder
    {
        return $query->whereDate('date', $date);
    }

    public function scopeForGroup(Builder $query, $groupId): Builder
    {
        return $query->where('group_id', $groupId);
    }

    public function scopeForTeacher(Builder $query, $teacherId): Builder
    {
        return $query->where('teacher_id', $teacherId);
    }

    public function scopeForRoom(Builder $query, $roomId): Builder
    {
        return $query->where('room_id', $roomId);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->whereHas('version', function (Builder $q) {
            $q->where('status', 'published');
        });
    }

    public function isServiceMarker(): bool
    {
        return (bool) $this->is_service_marker
            || (! $this->teacher_id && ! $this->room_id && str_starts_with((string) $this->notes, 'Требуется уточнить практику'));
    }

    public function getTimeStartAttribute(): string
    {
        // Звонки дня: особое расписание из календаря (сокращённый день) или основное.
        $bellSchedule = BellSchedule::forDate($this->date, (int) $this->lesson_number, (int) ($this->shift ?: 1));

        return $bellSchedule?->time_start?->format('H:i') ?? '';
    }

    public function getTimeEndAttribute(): string
    {
        $bellSchedule = BellSchedule::forDate($this->date, (int) $this->lesson_number, (int) ($this->shift ?: 1));

        return $bellSchedule?->time_end?->format('H:i') ?? '';
    }
}
