<?php

declare(strict_types=1);

namespace App\Services\Schedule;

use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\Teacher;
use App\Models\TeacherAbsence;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherUnavailability;
use App\Models\User;
use App\Services\Teachers\WorkScheduleService;
use App\Support\SchoolCalendar;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Замены на период отсутствия преподавателя: все его пары за эти дни (опубликованные и
 * черновики) и для каждой — кто может провести её вместо него.
 *
 * Кандидат: работает в этот день и в эту пару (рабочий график), не отсутствует, свободен
 * в этой версии и в опубликованных, не превышает лимиты дня и недели, для очной пары —
 * разрешён в корпусе пары и в этот день не ведёт очные пары в другом корпусе. Выше в списке:
 * кто ведёт эту дисциплину у этой группы → эту дисциплину у других групп → другую дисциплину
 * у этой группы; кто в этот день уже в колледже и встанет вплотную к своим парам (без окна).
 */
class AbsenceReplacementService
{
    public function __construct(
        private ScheduleMutationService $mutator,
        private WorkScheduleService $workSchedules,
    ) {}

    public function create(int $teacherId, string $dateFrom, string $dateTo, string $reason, ?string $note, ?User $user): TeacherAbsence
    {
        [$from, $to] = Carbon::parse($dateFrom)->lte(Carbon::parse($dateTo)) ? [$dateFrom, $dateTo] : [$dateTo, $dateFrom];

        return DB::transaction(function () use ($teacherId, $from, $to, $reason, $note, $user) {
            // Отсутствие видно генератору и подсказкам ручной правки (Teacher::isAvailableOn).
            $unavailability = TeacherUnavailability::create([
                'teacher_id' => $teacherId, 'type' => $reason, 'date_from' => $from, 'date_to' => $to,
                'reason' => TeacherAbsence::REASONS[$reason] ?? $reason, 'all_day' => true,
                'is_approved' => true, 'approved_by' => $user?->id, 'created_by' => $user?->id,
            ]);

            return TeacherAbsence::create([
                'teacher_id' => $teacherId, 'date_from' => $from, 'date_to' => $to, 'reason' => $reason,
                'note' => $note ?: null, 'teacher_unavailability_id' => $unavailability->id, 'created_by' => $user?->id,
            ]);
        });
    }

    /**
     * Изменить период отсутствия (например, вышел раньше). Недоступность для генератора
     * меняется вместе с ним; уже сделанные замены не трогаются — их можно вернуть по одной.
     */
    public function updatePeriod(TeacherAbsence $absence, string $dateFrom, string $dateTo): TeacherAbsence
    {
        [$from, $to] = Carbon::parse($dateFrom)->lte(Carbon::parse($dateTo)) ? [$dateFrom, $dateTo] : [$dateTo, $dateFrom];
        DB::transaction(function () use ($absence, $from, $to) {
            $absence->update(['date_from' => $from, 'date_to' => $to]);
            $absence->unavailability?->update(['date_from' => $from, 'date_to' => $to]);
        });

        return $absence->refresh();
    }

    public function delete(TeacherAbsence $absence): void
    {
        DB::transaction(function () use ($absence) {
            $absence->unavailability?->delete();
            $absence->delete();
        });
    }

    /**
     * Пары отсутствующего преподавателя за период, которые ещё не заменены.
     *
     * @return Collection<int, ScheduleLesson>
     */
    public function pendingLessons(TeacherAbsence $absence): Collection
    {
        $lessons = ScheduleLesson::with(['group', 'discipline', 'room', 'building', 'version'])
            ->where('teacher_id', $absence->teacher_id)
            ->whereDate('date', '>=', $absence->date_from->toDateString())
            ->whereDate('date', '<=', $absence->date_to->toDateString())
            ->where('status', '!=', 'cancelled')
            ->whereHas('version', fn ($q) => $q->whereIn('status', ['published', 'draft']))
            ->orderBy('date')->orderBy('lesson_number')->get();

        // Неделя с опубликованным расписанием — только оно; иначе — самый новый черновик недели
        // (старые черновики той же недели — неактуальные варианты).
        $weekOf = fn ($l) => $l->date->copy()->startOfWeek()->format('Y-m-d');
        $publishedWeeks = $lessons->filter(fn ($l) => $l->version?->status === 'published')->map($weekOf)->unique()->flip();
        $lessons = $lessons->reject(fn ($l) => $l->version?->status === 'draft' && $publishedWeeks->has($weekOf($l)));
        $latestDraft = $lessons->filter(fn ($l) => $l->version?->status === 'draft')
            ->groupBy(fn ($l) => $l->date->copy()->startOfWeek()->format('Y-m-d'))
            ->map(fn ($week) => $week->max('version_id'));

        return $lessons->filter(fn ($l) => $l->version?->status === 'published'
            || (int) $l->version_id === (int) ($latestDraft[$l->date->copy()->startOfWeek()->format('Y-m-d')] ?? 0))->values();
    }

    /**
     * Сделанные замены и отмены этого отсутствия (не отменённые).
     *
     * @return array<int, array<string, mixed>>
     */
    public function doneChanges(TeacherAbsence $absence): array
    {
        $changes = ScheduleChange::where('reason', 'like', '%'.$absence->tag().'%')->whereNull('reverted_at')->orderBy('id')->get();
        $lessonIds = $changes->flatMap(fn ($c) => [$c->schedule_lesson_id, $c->original_lesson_id])->filter()->unique();
        $lessons = ScheduleLesson::withTrashed()->with(['group', 'discipline', 'room', 'teacher', 'version'])->whereIn('id', $lessonIds)->get()->keyBy('id');

        return $changes->map(function (ScheduleChange $change) use ($lessons) {
            $lesson = $lessons[$change->schedule_lesson_id] ?? $lessons[$change->original_lesson_id] ?? null;
            $cancelled = $change->type === 'cancelled';

            return [
                'change_id' => $change->id,
                'date' => $lesson?->date?->format('Y-m-d') ?? ($change->before['date'] ?? ''),
                'lesson_number' => (int) ($lesson?->lesson_number ?? $change->before['lesson_number'] ?? 0),
                'group' => $lesson?->group?->name ?? '',
                'discipline' => $lesson?->discipline?->display_name ?? '',
                'version' => $lesson?->version?->name ?? '',
                'published' => $lesson?->version?->status === 'published',
                'cancelled' => $cancelled,
                'teacher' => $cancelled ? null : ($lesson?->teacher?->short_name ?? ''),
                'room' => $lesson?->is_distance ? 'д/о' : ($lesson?->room?->number ? 'каб. '.$lesson->room->number : ''),
            ];
        })->sortBy(fn ($r) => $r['date'].sprintf('%02d', $r['lesson_number']))->values()->all();
    }

    /**
     * Кандидаты на замену для каждой пары: [lesson_id => [кандидаты]].
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function candidatesFor(TeacherAbsence $absence, Collection $lessons, int $limit = 6): array
    {
        if ($lessons->isEmpty()) {
            return [];
        }
        $lessons = (new EloquentCollection($lessons->all()))->loadMissing('discipline');
        $absence->loadMissing('teacher');
        $context = $this->context($absence, $lessons);
        $result = [];
        foreach ($lessons as $lesson) {
            $result[$lesson->id] = array_slice($this->rank($lesson, $absence, $context), 0, $limit);
        }

        return $result;
    }

    /**
     * Назначить замену: пара переходит к другому преподавателю (в опубликованном расписании —
     * как замена, с отменой исходной пары; в черновике — правка с журналом, её можно откатить).
     */
    public function replace(TeacherAbsence $absence, int $lessonId, int $teacherId, ?User $user): ScheduleLesson
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        abort_unless((int) $lesson->teacher_id === (int) $absence->teacher_id, 422, 'Пара уже не у отсутствующего преподавателя');
        $absence->loadMissing('teacher');
        $absent = $absence->teacher?->short_name ?? '';
        $reason = "Замена ({$absence->reasonLabel()}: {$absent}) {$absence->tag()}";

        return $this->mutator->update($lesson, ['teacher_id' => $teacherId], $user, $reason);
    }

    public function cancel(TeacherAbsence $absence, int $lessonId, ?User $user): void
    {
        $lesson = ScheduleLesson::findOrFail($lessonId);
        abort_unless((int) $lesson->teacher_id === (int) $absence->teacher_id, 422, 'Пара уже не у отсутствующего преподавателя');
        $absence->loadMissing('teacher');
        $absent = $absence->teacher?->short_name ?? '';
        $this->mutator->cancel($lesson, $user, "Пара отменена ({$absence->reasonLabel()}: {$absent}) {$absence->tag()}");
    }

    public function revert(TeacherAbsence $absence, int $changeId, ?User $user): void
    {
        $change = ScheduleChange::findOrFail($changeId);
        abort_unless(str_contains((string) $change->reason, $absence->tag()), 404);
        $this->mutator->revert($change, $user);
    }

    /**
     * Назначить лучших кандидатов на все незаменённые пары (только тех, кто ведёт эту
     * дисциплину или эту группу и встаёт без окна). Возвращает [назначено, осталось].
     *
     * @return array{0: int, 1: int}
     */
    public function autoAssign(TeacherAbsence $absence, ?User $user): array
    {
        $done = 0;
        foreach ($this->pendingLessons($absence) as $lesson) {
            // Кандидаты пересчитываются после каждой замены — занятость меняется.
            $best = $this->candidatesFor($absence, collect([$lesson]), 1)[$lesson->id][0] ?? null;
            if (! $best || ! $best['auto']) {
                continue;
            }
            try {
                $this->replace($absence, $lesson->id, $best['teacher_id'], $user);
                $done++;
            } catch (\Throwable) {
                continue;
            }
        }

        return [$done, $this->pendingLessons($absence)->count()];
    }

    /**
     * Лист замен (xlsx): все пары периода — заменённые, отменённые и оставшиеся без замены.
     */
    public function exportSheet(TeacherAbsence $absence): string
    {
        $absence->loadMissing('teacher');
        $absent = $absence->teacher?->short_name ?? '';
        $rows = [];
        foreach ($this->doneChanges($absence) as $r) {
            $rows[] = [$r['date'], $r['lesson_number'], $r['group'], $r['discipline'], $absent, $r['cancelled'] ? 'пара отменена' : $r['teacher'], $r['room']];
        }
        foreach ($this->pendingLessons($absence) as $l) {
            $rows[] = [$l->date->format('Y-m-d'), (int) $l->lesson_number, $l->group?->name, $l->discipline?->display_name, $absent, 'НЕ НАЗНАЧЕНА',
                $l->is_distance ? 'д/о' : ($l->room?->number ? 'каб. '.$l->room->number : '')];
        }
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Замены');
        $period = $absence->date_from->format('d.m.Y').($absence->date_from->equalTo($absence->date_to) ? '' : ' – '.$absence->date_to->format('d.m.Y'));
        $sheet->setCellValue('A1', "Лист замен: {$absent} ({$absence->reasonLabel()}), {$period}");
        $sheet->mergeCells('A1:G1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->fromArray(['Дата', 'Пара', 'Группа', 'Дисциплина', 'Отсутствует', 'Замена', 'Кабинет'], null, 'A3');
        $sheet->getStyle('A3:G3')->getFont()->setBold(true);
        $line = 4;
        foreach ($rows as $row) {
            $row[0] = Carbon::parse($row[0])->translatedFormat('d.m.Y, D');
            $sheet->fromArray($row, null, 'A'.$line);
            if ($row[5] === 'НЕ НАЗНАЧЕНА') {
                $sheet->getStyle("F{$line}")->getFont()->setBold(true)->getColor()->setRGB('DC2626');
            }
            $line++;
        }
        $sheet->getStyle('A3:G'.max(3, $line - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        foreach (['A' => 18, 'B' => 6, 'C' => 14, 'D' => 42, 'E' => 18, 'F' => 22, 'G' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $path = storage_path('app/zameny-'.$absence->id.'-'.now()->format('His').'.xlsx');
        (new Xlsx($book))->save($path);

        return $path;
    }

    /**
     * Данные для оценки кандидатов: преподаватели, их дисциплины и группы, корпуса, занятость
     * по дням периода (в версиях пар и в опубликованных), отсутствия.
     *
     * @param  Collection<int, ScheduleLesson>  $lessons
     * @return array<string, mixed>
     */
    private function context(TeacherAbsence $absence, Collection $lessons): array
    {
        $from = Carbon::parse($lessons->min('date'))->startOfWeek()->toDateString();
        $to = Carbon::parse($lessons->max('date'))->endOfWeek()->toDateString();
        $versionIds = $lessons->pluck('version_id')->unique()->all();
        $publishedIds = ScheduleVersion::where('status', 'published')->pluck('id')->all();

        $teachers = Teacher::with('department')->where('is_active', true)->where('id', '!=', $absence->teacher_id)->get()->keyBy('id');
        $patterns = $teachers->map(fn (Teacher $t) => $this->workSchedules->teacherPattern($t));

        $disciplines = TeacherDiscipline::with('discipline:id,name')->whereIn('teacher_id', $teachers->keys())->get(['teacher_id', 'discipline_id', 'group_id']);
        $teachesExact = [];
        $teachesName = [];
        $teachesGroup = [];
        foreach ($disciplines as $td) {
            $teachesExact[$td->teacher_id.'|'.$td->discipline_id.'|'.$td->group_id] = true;
            if ($td->discipline?->name) {
                $teachesName[$td->teacher_id.'|'.mb_strtolower(trim($td->discipline->name))] = true;
            }
            if ($td->group_id) {
                $teachesGroup[$td->teacher_id.'|'.$td->group_id] = true;
            }
        }

        $buildings = TeacherBuilding::whereIn('teacher_id', $teachers->keys())->get()->groupBy('teacher_id')
            ->map(fn ($rows) => $rows->pluck('building_id')->map(fn ($id) => (int) $id)->all());

        // Занятость: [version_id][teacher|date] => [slot => [building_id, is_distance]], плюс опубликованные.
        $busy = ScheduleLesson::whereIn('version_id', array_unique(array_merge($versionIds, $publishedIds)))
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->where('status', '!=', 'cancelled')->whereNotNull('teacher_id')
            ->get(['version_id', 'teacher_id', 'date', 'lesson_number', 'building_id', 'is_distance']);
        $byVersion = [];
        $published = [];
        $weekCount = [];
        foreach ($busy as $l) {
            $key = $l->teacher_id.'|'.$l->date->format('Y-m-d');
            $entry = [(int) $l->building_id, (bool) $l->is_distance];
            $byVersion[$l->version_id][$key][(int) $l->lesson_number] = $entry;
            if (in_array($l->version_id, $publishedIds, true)) {
                $published[$key][(int) $l->lesson_number] = $entry;
            }
            $weekCount[$l->version_id][$l->teacher_id.'|'.$l->date->copy()->startOfWeek()->format('Y-m-d')][$l->date->format('Y-m-d').'|'.$l->lesson_number] = true;
        }

        $unavailable = [];
        foreach (TeacherUnavailability::where('is_approved', true)->whereDate('date_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('date_to')->orWhereDate('date_to', '>=', $from))->get() as $u) {
            $day = Carbon::parse($u->date_from);
            $end = Carbon::parse($u->date_to ?? $u->date_from);
            for (; $day->lte($end); $day->addDay()) {
                $unavailable[$u->teacher_id.'|'.$day->format('Y-m-d')] = true;
            }
        }

        return compact('teachers', 'patterns', 'teachesExact', 'teachesName', 'teachesGroup', 'buildings', 'byVersion', 'published', 'weekCount', 'unavailable', 'publishedIds');
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<int, array<string, mixed>>
     */
    private function rank(ScheduleLesson $lesson, TeacherAbsence $absence, array $c): array
    {
        $rows = [];
        foreach ($c['teachers'] as $id => $teacher) {
            $row = $this->assess($lesson, $absence, $c, (int) $id, $teacher);
            // В подсказки — только без нарушений (окно — не нарушение, а минус в очках).
            if ($row['blocker'] === null && $row['issues'] === []) {
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => [$b['score'], $a['name']] <=> [$a['score'], $b['name']]);

        return $rows;
    }

    /**
     * Оценка преподавателя для пары: blocker — назначить нельзя (занят, отсутствует);
     * issues — назначить можно, но с нарушением (не его рабочие пары, лимиты, корпус).
     *
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private function assess(ScheduleLesson $lesson, TeacherAbsence $absence, array $c, int $id, Teacher $teacher): array
    {
        $date = $lesson->date->format('Y-m-d');
        $dow = $lesson->date->dayOfWeekIso;
        $slot = (int) $lesson->lesson_number;
        $weekKey = $lesson->date->copy()->startOfWeek()->format('Y-m-d');
        $disciplineName = mb_strtolower(trim((string) $lesson->discipline?->name));
        $absentDept = $absence->teacher?->department_id;
        $isDistance = (bool) $lesson->is_distance;
        $name = $teacher->short_name ?: $teacher->last_name;

        $key = $id.'|'.$date;
        $day = ($c['byVersion'][$lesson->version_id][$key] ?? []) + ($c['published'][$key] ?? []);
        $blocker = null;
        $issues = [];
        if (isset($day[$slot])) {
            $blocker = "{$name} в эту пару уже ведёт другое занятие";
        } elseif (isset($c['unavailable'][$key])) {
            $blocker = "{$name} в этот день отсутствует";
        }
        $pattern = $c['patterns'][$id] ?? null;
        if ($pattern !== null && ! in_array($slot, $pattern[$dow] ?? [], true)) {
            $issues[] = 'по рабочему графику не работает в эту пару';
        }
        if ($teacher->has_methodical_day && (int) $teacher->methodical_day_of_week === $dow) {
            $issues[] = 'методический день';
        }
        if (count($day) + 1 > $teacher->maxLessonsOn(SchoolCalendar::weekday($date))) {
            $issues[] = 'больше пар в день, чем разрешено';
        }
        $maxWeek = (int) ($teacher->max_hours_per_week ?: 0);
        if ($maxWeek > 0 && (count($c['weekCount'][$lesson->version_id][$id.'|'.$weekKey] ?? []) + 1) * 2 > $maxWeek) {
            $issues[] = "больше {$maxWeek} ч в неделю";
        }
        if (! $isDistance) {
            $allowed = $c['buildings'][$id] ?? [];
            if ($allowed && $lesson->building_id && ! in_array((int) $lesson->building_id, $allowed, true)) {
                $issues[] = 'не работает в этом корпусе';
            }
            if (collect($day)->contains(fn ($e) => ! $e[1] && $e[0] && $lesson->building_id && $e[0] !== (int) $lesson->building_id)) {
                $issues[] = 'в этот день очно в другом корпусе';
            }
        }

        $score = 0;
        $badges = [];
        if (isset($c['teachesExact'][$id.'|'.$lesson->discipline_id.'|'.$lesson->group_id])) {
            $score += 50;
            $badges[] = ['ok', 'ведёт эту дисциплину у группы'];
            $relation = true;
        } elseif ($disciplineName !== '' && isset($c['teachesName'][$id.'|'.$disciplineName])) {
            $score += 30;
            $badges[] = ['ok', 'ведёт эту дисциплину'];
            $relation = true;
        } elseif (isset($c['teachesGroup'][$id.'|'.$lesson->group_id])) {
            $score += 15;
            $badges[] = ['ok', 'ведёт у этой группы'];
            $relation = true;
        } else {
            $badges[] = ['warn', 'не ведёт эту дисциплину'];
            $relation = false;
        }

        $slots = array_keys($day);
        $adjacent = in_array($slot - 1, $slots, true) || in_array($slot + 1, $slots, true);
        $window = false;
        if (! $slots) {
            $score -= 15;
            $badges[] = ['warn', 'в этот день не работает — приедет ради пары'];
        } elseif ($adjacent) {
            $score += 20;
            $badges[] = ['ok', 'в этот день уже ведёт пары, без окна'];
        } else {
            $window = true;
            $score -= 20;
            $badges[] = ['bad', 'будет окно'];
        }
        if ($absentDept && (int) $teacher->department_id === (int) $absentDept) {
            $score += 3;
        }

        return [
            'teacher_id' => $id,
            'name' => $name,
            'department' => (string) ($teacher->department?->short_name ?: $teacher->department?->name ?? ''),
            'day_pairs' => count($day),
            'score' => $score,
            'badges' => $badges,
            'blocker' => $blocker,
            'issues' => $issues,
            // «Принять лучшие» — только тех, кто связан с дисциплиной/группой и без окна.
            'auto' => $relation && ! $window,
        ];
    }

    /**
     * Свой вариант: проверка любого преподавателя для пары (назначить можно, если не занят
     * и не отсутствует; остальное — предупреждения).
     *
     * @return array{blocker: ?string, warnings: array<int, string>}
     */
    public function check(TeacherAbsence $absence, ScheduleLesson $lesson, int $teacherId): array
    {
        $lessons = (new EloquentCollection([$lesson]))->loadMissing('discipline');
        $absence->loadMissing('teacher');
        $context = $this->context($absence, $lessons);
        $teacher = $context['teachers'][$teacherId] ?? Teacher::with('department')->find($teacherId);
        if (! $teacher || (int) $teacherId === (int) $absence->teacher_id) {
            return ['blocker' => 'Выберите другого преподавателя', 'warnings' => []];
        }
        $row = $this->assess($lesson, $absence, $context, $teacherId, $teacher);
        $warnings = $row['issues'];
        foreach ($row['badges'] as [$level, $text]) {
            if ($level !== 'ok') {
                $warnings[] = $text;
            }
        }

        return ['blocker' => $row['blocker'], 'warnings' => $warnings];
    }
}
