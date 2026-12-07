<?php

use App\Http\Livewire\Schedule\AbsenceReplacements;
use App\Http\Livewire\Schedule\ReplacementFinder;
use App\Models\Role;
use App\Models\ScheduleChange;
use App\Models\ScheduleLesson;
use App\Models\ScheduleVersion;
use App\Models\TeacherAbsence;
use App\Models\TeacherUnavailability;
use App\Models\User;
use App\Services\Schedule\AbsenceReplacementService;
use App\Services\Schedule\ScheduleGeneratorService;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Livewire\Livewire;

/**
 * @return array{0: array<string, mixed>, 1: int, 2: ScheduleLesson}
 */
function absenceSetup(): array
{
    $college = buildCollege();
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create();
    $user->roles()->attach(Role::where('slug', 'admin')->value('id'));
    test()->actingAs($user);
    $versionId = app(ScheduleGeneratorService::class)->generateForWeek(Carbon::parse('2026-11-09'), [])->version->id;
    // Пара преподавателя, у которого в этот день есть кем заменить (любой свободный кандидат).
    $lesson = ScheduleLesson::where('version_id', $versionId)->whereNotNull('teacher_id')->where('status', '!=', 'cancelled')
        ->orderBy('date')->orderBy('lesson_number')->get()
        ->first(function (ScheduleLesson $l) {
            $absence = new TeacherAbsence(['teacher_id' => $l->teacher_id, 'date_from' => $l->date, 'date_to' => $l->date, 'reason' => 'illness']);
            $absence->id = 0;

            return ! empty(app(AbsenceReplacementService::class)->candidatesFor($absence, collect([$l]))[$l->id]);
        });
    expect($lesson)->not->toBeNull();

    return [$college, $versionId, $lesson];
}

it('lists the lessons of an absent teacher with ranked substitutes and replaces one', function () {
    [, , $lesson] = absenceSetup();
    $service = app(AbsenceReplacementService::class);
    $date = $lesson->date->format('Y-m-d');
    $absence = $service->create((int) $lesson->teacher_id, $date, $date, 'illness', 'больничный', auth()->user());

    // Отсутствие видно генератору: преподаватель в этот день недоступен.
    expect(TeacherUnavailability::find($absence->teacher_unavailability_id)?->is_approved)->toBeTrue()
        ->and($absence->teacher->isAvailableOn($date, (int) $lesson->lesson_number))->toBeFalse();

    $pending = $service->pendingLessons($absence);
    expect($pending->pluck('id'))->toContain($lesson->id);
    $candidates = $service->candidatesFor($absence, $pending)[$lesson->id];
    expect($candidates)->not->toBeEmpty()
        ->and(collect($candidates)->pluck('teacher_id'))->not->toContain((int) $lesson->teacher_id);
    // Кандидаты свободны в эту пару.
    foreach ($candidates as $c) {
        expect(ScheduleLesson::where('version_id', $lesson->version_id)->where('teacher_id', $c['teacher_id'])
            ->whereDate('date', $date)->where('lesson_number', $lesson->lesson_number)->where('status', '!=', 'cancelled')->exists())->toBeFalse();
    }

    $substitute = $candidates[0]['teacher_id'];
    $service->replace($absence, $lesson->id, $substitute, auth()->user());
    expect($lesson->fresh()->teacher_id)->toBe($substitute)
        ->and($service->pendingLessons($absence)->pluck('id'))->not->toContain($lesson->id);
    $done = $service->doneChanges($absence);
    expect($done)->toHaveCount(1)->and($done[0]['cancelled'])->toBeFalse();

    // Лист замен.
    $path = $service->exportSheet($absence);
    expect(file_exists($path))->toBeTrue();
    @unlink($path);

    // Откат — пара вернулась к отсутствующему.
    $service->revert($absence, $done[0]['change_id'], auth()->user());
    expect($lesson->fresh()->teacher_id)->toBe($absence->teacher_id)
        ->and($service->doneChanges($absence))->toBeEmpty();

    // Отмена пары.
    $service->cancel($absence, $lesson->id, auth()->user());
    expect($lesson->fresh()->status)->toBe('cancelled')
        ->and(ScheduleChange::where('reason', 'like', '%'.$absence->tag().'%')->whereNull('reverted_at')->count())->toBe(1);
});

it('replaces a lesson of a published schedule as a replacement record', function () {
    [, $versionId, $lesson] = absenceSetup();
    ScheduleVersion::whereKey($versionId)->update(['status' => 'published']);
    ScheduleLesson::where('version_id', $versionId)->update(['status' => 'published']);
    $service = app(AbsenceReplacementService::class);
    $date = $lesson->date->format('Y-m-d');
    $absence = $service->create((int) $lesson->teacher_id, $date, $date, 'business_trip', null, auth()->user());
    $substitute = $service->candidatesFor($absence, collect([$lesson->fresh()]))[$lesson->id][0]['teacher_id'];

    $new = $service->replace($absence, $lesson->id, $substitute, auth()->user());
    expect($lesson->fresh()->status)->toBe('cancelled')
        ->and($new->is_replacement)->toBeTrue()
        ->and($new->teacher_id)->toBe($substitute)
        ->and($new->original_lesson_id)->toBe($lesson->id);
});

it('shows the absence tab and auto-assigns substitutes', function () {
    [, , $lesson] = absenceSetup();
    $date = $lesson->date->format('Y-m-d');

    Livewire::test(ReplacementFinder::class)->set('mode', 'absence')->assertSeeLivewire(AbsenceReplacements::class);

    $component = Livewire::test(AbsenceReplacements::class)
        ->set('teacherId', (string) $lesson->teacher_id)
        ->set('dateFrom', $date)
        ->set('dateTo', $date)
        ->call('createAbsence')
        ->assertSee('Найти замены')
        ->assertSee('Принять лучшие')
        ->call('autoAssign');
    $absence = TeacherAbsence::firstOrFail();
    expect($component->get('absenceId'))->toBe($absence->id);

    $this->get(route('schedule.absences.export', $absence))->assertOk();
});

it('assigns a custom teacher with warnings and blocks a busy one', function () {
    [, , $lesson] = absenceSetup();
    $service = app(AbsenceReplacementService::class);
    $date = $lesson->date->format('Y-m-d');
    $absence = $service->create((int) $lesson->teacher_id, $date, $date, 'illness', null, auth()->user());

    // Занятый в эту пару — нельзя.
    $busy = ScheduleLesson::where('version_id', $lesson->version_id)->whereDate('date', $date)->where('lesson_number', $lesson->lesson_number)
        ->where('teacher_id', '!=', $lesson->teacher_id)->whereNotNull('teacher_id')->value('teacher_id');
    if ($busy) {
        expect($service->check($absence, $lesson, (int) $busy)['blocker'])->toContain('уже ведёт');
    }
    expect($service->check($absence, $lesson, (int) $lesson->teacher_id)['blocker'])->not->toBeNull();

    // Свободный — назначается через «Свой вариант».
    $free = collect($service->candidatesFor($absence, collect([$lesson]))[$lesson->id])->last()['teacher_id'];
    Livewire::test(AbsenceReplacements::class)
        ->set('absenceId', $absence->id)
        ->call('openCustom', $lesson->id)
        ->assertSee('Свой вариант')
        ->set('customTeacherId', (string) $free)
        ->call('assignCustom')
        ->assertSee('Замена назначена');
    expect($lesson->fresh()->teacher_id)->toBe($free);

    // Период можно сократить — недоступность для генератора меняется вместе с ним.
    $service->updatePeriod($absence, '2026-01-05', '2026-01-06');
    expect($absence->fresh()->unavailability->date_to->format('Y-m-d'))->toBe('2026-01-06');
});
