<?php

declare(strict_types=1);

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Notification;
use App\Models\ScheduleVersion;
use App\Models\User;
use App\Services\Notification\ScheduleNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('services.telegram.bot_token', null);
    Mail::spy();

    $this->department = Department::factory()->create(['is_active' => true]);
    $this->year = AcademicYear::factory()->current()->create();

    $this->user = User::factory()->create([
        'department_id' => $this->department->id,
        'notify_email' => false,
        'notify_telegram' => false,
    ]);

    $this->version = ScheduleVersion::create([
        'name' => 'Неделя 07.09',
        'status' => 'draft',
        'academic_year_id' => $this->year->id,
        'date_from' => '2026-09-07',
        'date_to' => '2026-09-13',
    ]);

    $this->service = app(ScheduleNotificationService::class);
});

it('stores a notification for the user and returns it', function () {
    $notification = $this->service->notify(
        $this->user,
        'schedule_generated',
        'Заголовок',
        'Текст сообщения',
        $this->version->id,
        ScheduleVersion::class,
    );

    expect($notification)->toBeInstanceOf(Notification::class)
        ->and($notification->user_id)->toBe($this->user->id)
        ->and($notification->is_read)->toBeFalse()
        ->and($notification->data['related_id'])->toBe($this->version->id)
        ->and($notification->data['related_type'])->toBe(ScheduleVersion::class);

    expect(Notification::where('user_id', $this->user->id)->count())->toBe(1);
});

it('stores a notification without related data when none is given', function () {
    $notification = $this->service->notify($this->user, 'info', 'Заголовок', 'Текст');

    expect($notification->data)->toBeNull();
});

it('duplicates the notification to external channels when the user opted in', function () {
    $this->user->update(['notify_email' => true, 'email' => 'dispatcher@college.ru']);

    $this->service->notify($this->user, 'info', 'Заголовок', 'Текст');

    Mail::shouldHaveReceived('raw')->once();
});

it('does not touch external channels when the user opted out', function () {
    $this->service->notify($this->user, 'info', 'Заголовок', 'Текст');

    Mail::shouldNotHaveReceived('raw');
});

it('describes a generated version in the notification text', function () {
    $this->service->notifyVersionCreated($this->user, $this->version, 120, 3, 85);

    $notification = Notification::first();

    expect($notification->type)->toBe('schedule_generated')
        ->and($notification->title)->toBe('Расписание сгенерировано')
        ->and($notification->message)->toContain('120 занятий')
        ->and($notification->message)->toContain('3 конфликтов')
        ->and($notification->message)->toContain('качество 85%');
});

it('notifies about publication, conflicts and low quality', function () {
    $this->service->notifyVersionPublished($this->user, $this->version);
    $this->service->notifyHighConflictCount($this->user, $this->version, 12, 5);
    $this->service->notifyLowQualityScore($this->user, $this->version, 42);

    $types = Notification::pluck('type')->all();

    expect($types)->toEqualCanonicalizing(['schedule_published', 'high_conflicts', 'low_quality'])
        ->and(Notification::where('type', 'high_conflicts')->first()->message)->toContain('12 конфликтов')
        ->and(Notification::where('type', 'low_quality')->first()->message)->toContain('42%');
});

it('broadcasts a notification to every user of the department', function () {
    $colleague = User::factory()->create(['department_id' => $this->department->id]);
    $outsider = User::factory()->create(['department_id' => null]);

    $this->service->notifyDepartmentUsers(
        $this->department->id,
        'schedule_changed',
        'Изменения',
        'Расписание изменилось',
    );

    expect(Notification::pluck('user_id')->all())->toEqualCanonicalizing([
        $this->user->id,
        $colleague->id,
    ])
        ->and(Notification::where('user_id', $outsider->id)->exists())->toBeFalse();
});

it('groups a hours deficit report by group', function () {
    $report = [
        ['group_name' => 'ИСП-1', 'discipline_name' => 'Информатика', 'remaining_hours' => 6],
        ['group_name' => 'ИСП-1', 'discipline_name' => 'История', 'remaining_hours' => 4],
        ['group_name' => 'ИСП-2', 'discipline_name' => 'Математика', 'remaining_hours' => 10],
    ];

    $this->service->notifyHoursDeficit($report, $this->department->id);

    expect(Notification::count())->toBe(2)
        ->and(Notification::where('title', 'like', '%ИСП-1%')->first()->message)->toContain('10 часов')
        ->and(Notification::where('title', 'like', '%ИСП-1%')->first()->message)->toContain('Информатика, История');
});

it('does nothing for an empty deficit report', function () {
    $this->service->notifyHoursDeficit([], $this->department->id);

    expect(Notification::count())->toBe(0);
});

it('marks notifications as read', function () {
    $first = $this->service->notify($this->user, 'info', 'Первое', 'Текст');
    $second = $this->service->notify($this->user, 'info', 'Второе', 'Текст');

    expect($this->service->getUnreadNotifications($this->user))->toHaveCount(2);

    $this->service->markAsRead($this->user, $first->id);

    expect($this->service->getUnreadNotifications($this->user)->pluck('id')->all())->toBe([$second->id]);

    $this->service->markAsRead($this->user);

    expect($this->service->getUnreadNotifications($this->user))->toHaveCount(0);
});

it('marks the whole department as read', function () {
    $colleague = User::factory()->create(['department_id' => $this->department->id]);
    $this->service->notify($this->user, 'info', 'Первое', 'Текст');
    $this->service->notify($colleague, 'info', 'Второе', 'Текст');

    expect($this->service->markDepartmentAsRead($this->department->id))->toBe(2)
        ->and(Notification::where('is_read', false)->count())->toBe(0);
});

it('cleans up old notifications', function () {
    $fresh = $this->service->notify($this->user, 'info', 'Новое', 'Текст');

    $old = Notification::create([
        'user_id' => $this->user->id,
        'type' => 'info',
        'title' => 'Старое',
        'message' => 'Текст',
        'is_read' => false,
    ]);
    // created_at вне fillable — проставляем напрямую.
    $old->forceFill(['created_at' => now()->subDays(45)])->save();

    expect($this->service->cleanupOldNotifications(30))->toBe(1)
        ->and(Notification::find($old->id))->toBeNull()
        ->and(Notification::find($fresh->id))->not->toBeNull();
});
