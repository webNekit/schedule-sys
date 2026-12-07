<?php

declare(strict_types=1);

namespace App\Http\Livewire\Schedule;

use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Models\TeacherAbsence;
use App\Services\Schedule\AbsenceReplacementService;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Поиск замен» → «Отсутствие преподавателя»: преподаватель и даты → все его пары за период
 * с кандидатами на замену; принять по одной, «Принять лучшие», отменить пару, откатить замену,
 * выгрузить лист замен.
 */
class AbsenceReplacements extends Component
{
    use AuthorizesRequests;

    #[Url(as: 'absence')]
    public ?int $absenceId = null;

    /** Из карточки преподавателя: ?teacher=ID — преподаватель подставлен в форму, видны его отсутствия. */
    #[Url(as: 'teacher')]
    public string $teacherId = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $reason = 'illness';

    public string $note = '';

    public ?string $notice = null;

    /** «Свой вариант»: пара, для которой выбирают преподавателя вручную, и выбранный преподаватель. */
    public ?int $customLessonId = null;

    public string $customTeacherId = '';

    /** Изменение периода отсутствия. */
    public string $editFrom = '';

    public string $editTo = '';

    public ?string $error = null;

    public function mount(): void
    {
        $this->dateFrom = Carbon::today()->toDateString();
        $this->dateTo = Carbon::today()->toDateString();
    }

    public function createAbsence(AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $this->validate([
            'teacherId' => 'required|integer|exists:teachers,id',
            'dateFrom' => 'required|date',
            'dateTo' => 'required|date',
            'reason' => 'required|in:'.implode(',', array_keys(TeacherAbsence::REASONS)),
        ], [], ['teacherId' => 'преподаватель', 'dateFrom' => 'с', 'dateTo' => 'по']);

        $absence = $service->create((int) $this->teacherId, $this->dateFrom, $this->dateTo, $this->reason, $this->note, auth()->user());
        $this->absenceId = $absence->id;
        $this->editFrom = $absence->date_from->toDateString();
        $this->editTo = $absence->date_to->toDateString();
        $this->teacherId = '';
        $this->note = '';
        $this->flash('Отсутствие добавлено — ниже его пары и кандидаты на замену');
    }

    public function openAbsence(int $id): void
    {
        $this->absenceId = $id;
        $absence = TeacherAbsence::find($id);
        $this->editFrom = $absence?->date_from?->toDateString() ?? '';
        $this->editTo = $absence?->date_to?->toDateString() ?? '';
        $this->customLessonId = null;
        $this->flash();
    }

    public function closeAbsence(): void
    {
        $this->absenceId = null;
        $this->flash();
    }

    public function deleteAbsence(AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        if ($absence = TeacherAbsence::find($this->absenceId)) {
            $service->delete($absence);
        }
        $this->absenceId = null;
        $this->flash('Отсутствие удалено (сделанные замены остались)');
    }

    public function assign(int $lessonId, int $teacherId, AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $absence = TeacherAbsence::findOrFail($this->absenceId);
        try {
            $service->replace($absence, $lessonId, $teacherId, auth()->user());
            $this->flash('Замена назначена: '.(Teacher::find($teacherId)?->short_name ?? ''));
        } catch (ValidationException $e) {
            $this->flash(error: collect($e->errors())->flatten()->first());
        }
    }

    public function openCustom(int $lessonId): void
    {
        $this->customLessonId = $this->customLessonId === $lessonId ? null : $lessonId;
        $this->customTeacherId = '';
    }

    public function assignCustom(AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $absence = TeacherAbsence::findOrFail($this->absenceId);
        $lesson = ScheduleLesson::findOrFail((int) $this->customLessonId);
        if ($this->customTeacherId === '') {
            $this->flash(error: 'Выберите преподавателя');

            return;
        }
        $check = $service->check($absence, $lesson, (int) $this->customTeacherId);
        if ($check['blocker']) {
            $this->flash(error: $check['blocker']);

            return;
        }
        try {
            $service->replace($absence, $lesson->id, (int) $this->customTeacherId, auth()->user());
        } catch (ValidationException $e) {
            $this->flash(error: collect($e->errors())->flatten()->first());

            return;
        }
        $name = Teacher::find((int) $this->customTeacherId)?->short_name ?? '';
        $this->customLessonId = null;
        $this->customTeacherId = '';
        $this->flash('Замена назначена: '.$name.($check['warnings'] ? '. Обратите внимание: '.implode('; ', array_unique($check['warnings'])) : ''));
    }

    public function savePeriod(AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $this->validate(['editFrom' => 'required|date', 'editTo' => 'required|date'], [], ['editFrom' => 'с', 'editTo' => 'по']);
        $absence = $service->updatePeriod(TeacherAbsence::findOrFail($this->absenceId), $this->editFrom, $this->editTo);
        $this->flash('Период изменён: '.$absence->date_from->format('d.m.Y').' – '.$absence->date_to->format('d.m.Y').'. Замены вне периода можно вернуть кнопкой «вернуть».');
    }

    public function cancelLesson(int $lessonId, AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $service->cancel(TeacherAbsence::findOrFail($this->absenceId), $lessonId, auth()->user());
        $this->flash('Пара отменена');
    }

    public function revert(int $changeId, AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        $service->revert(TeacherAbsence::findOrFail($this->absenceId), $changeId, auth()->user());
        $this->flash('Замена отменена — пара вернулась к преподавателю');
    }

    public function autoAssign(AbsenceReplacementService $service): void
    {
        $this->authorize('replace', ScheduleLesson::class);
        [$done, $left] = $service->autoAssign(TeacherAbsence::findOrFail($this->absenceId), auth()->user());
        $this->flash($done
            ? "Назначено замен: {$done}".($left ? ", осталось без замены: {$left} — выберите вручную" : '')
            : 'Подходящих замен без окон не нашлось — выберите вручную');
    }

    private function flash(?string $notice = null, ?string $error = null): void
    {
        $this->notice = $notice;
        $this->error = $error;
    }

    public function render(AbsenceReplacementService $service)
    {
        $absence = $this->absenceId ? TeacherAbsence::with('teacher.department')->find($this->absenceId) : null;
        $pending = $absence ? $service->pendingLessons($absence) : collect();

        return view('livewire.schedule.absence-replacements', [
            'absence' => $absence,
            'pending' => $pending,
            'candidates' => $absence ? $service->candidatesFor($absence, $pending) : [],
            'done' => $absence ? $service->doneChanges($absence) : [],
            'absences' => TeacherAbsence::with('teacher')
                ->when($this->teacherId !== '', fn ($q) => $q->where('teacher_id', (int) $this->teacherId),
                    fn ($q) => $q->whereDate('date_to', '>=', Carbon::today()->subDays(30)->toDateString()))
                ->orderByDesc('date_from')->limit(30)->get(),
            'teacherOptions' => Teacher::with('department')->where('is_active', true)->orderBy('last_name')->orderBy('first_name')->get()
                ->map(fn (Teacher $t) => [
                    'id' => (string) $t->id,
                    'label' => ($t->short_name ?: $t->last_name).($t->department?->short_name ? ' · '.$t->department->short_name : ''),
                    'search' => mb_strtolower(trim($t->last_name.' '.$t->first_name.' '.$t->middle_name)),
                ])->all(),
            'reasons' => TeacherAbsence::REASONS,
        ]);
    }
}
