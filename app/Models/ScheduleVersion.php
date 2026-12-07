<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Schedule\HoursTrackingService;
use App\Services\Schedule\SchedulePublicationValidator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ScheduleVersion extends Model
{
    protected $fillable = [
        'name',
        'academic_year_id',
        'department_id',
        'date_from',
        'date_to',
        'period_type',
        'status',
        'generation_type',
        'generated_at',
        'published_at',
        'published_by',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'date_from' => 'date',
            'date_to' => 'date',
            'generated_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function publishedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function lessons(): HasMany
    {
        return $this->hasMany(ScheduleLesson::class, 'version_id');
    }

    public function conflicts(): HasMany
    {
        return $this->hasMany(ScheduleConflict::class, 'version_id');
    }

    public function publish(?int $userId): void
    {
        DB::transaction(function () use ($userId) {
            self::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $slots = $this->lessons()->where('status', '!=', 'cancelled')
                ->whereNotNull('group_id')->get(['group_id', 'date'])
                ->unique(fn ($lesson) => $lesson->group_id.'|'.$lesson->date->toDateString());
            foreach ($slots as $slot) {
                $overlap = HoursTracking::where('group_id', $slot->group_id)
                    ->whereDate('date', $slot->date->toDateString())
                    ->where('is_cancelled', false)
                    ->where(fn ($query) => $query
                        ->where(fn ($historical) => $historical->whereNull('schedule_lesson_id')->where('notes', 'like', 'Excel %'))
                        ->orWhereHas('scheduleLesson.version', fn ($version) => $version->where('status', 'published')->where('id', '!=', $this->id)))
                    ->exists();
                $publishedLesson = ScheduleLesson::where('group_id', $slot->group_id)
                    ->whereDate('date', $slot->date->toDateString())
                    ->where('status', '!=', 'cancelled')
                    ->whereHas('version', fn ($version) => $version->where('status', 'published')->where('id', '!=', $this->id))
                    ->exists();
                if ($overlap || $publishedLesson) {
                    $groupName = Group::whereKey($slot->group_id)->value('name') ?? '#'.$slot->group_id;
                    throw ValidationException::withMessages(['publish' => 'Публикация остановлена: у группы '.$groupName.' уже есть учтённые часы на '.$slot->date->format('d.m.Y').'. Проверьте историческое или опубликованное расписание, чтобы не списать часы дважды.']);
                }
            }
            app(SchedulePublicationValidator::class)->validate($this);

            $this->update([
                'status' => 'published',
                'published_at' => now(),
                'published_by' => $userId,
            ]);

            $this->trackHours();
        });
    }

    public function revertToDraft(): void
    {
        DB::transaction(function () {
            $this->update([
                'status' => 'draft',
                'published_at' => null,
                'published_by' => null,
            ]);

            // Сохраняем историю учёта и исключаем её из активных сумм.
            HoursTracking::whereHas('scheduleLesson', function ($query) {
                $query->where('version_id', $this->id);
            })->where('is_cancelled', false)->update(['is_cancelled' => true, 'notes' => 'Версия возвращена в черновик']);
        });
    }

    public function trackHours(): void
    {
        $academicYearId = $this->academic_year_id ?? AcademicYear::where('is_current', true)->value('id');

        $lessons = $this->lessons()
            ->with(['version', 'group'])
            ->where('status', '!=', 'cancelled')
            ->get();

        $hoursTracking = app(HoursTrackingService::class);

        foreach ($lessons as $lesson) {
            $hoursTracking->trackLesson($lesson, $academicYearId);
        }
    }

    public function untrackedLessonCount(): int
    {
        return $this->lessons()->where('status', '!=', 'cancelled')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('hours_tracking')
                ->whereColumn('hours_tracking.schedule_lesson_id', 'schedule_lessons.id')
                ->where('hours_tracking.is_cancelled', false))
            ->count();
    }

    public function untrackLesson(ScheduleLesson $lesson): void
    {
        HoursTracking::where('schedule_lesson_id', $lesson->id)->where('is_cancelled', false)
            ->update(['is_cancelled' => true, 'notes' => 'Учёт занятия отменён']);
    }
}
