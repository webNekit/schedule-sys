<?php

declare(strict_types=1);

use App\Http\Livewire\Curriculum\ControlPoints;
use App\Http\Livewire\Profile\NotificationSettings;
use App\Http\Livewire\Teachers\TeacherWorkloadDashboard;
use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Group;
use App\Models\LessonType;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherPosition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Компоненты рендерятся под preventLazyLoading — фабрики создаём заранее.
    LessonType::firstOrCreate(['code' => 'consultation'], ['name' => 'Консультация']);
    LessonType::firstOrCreate(['code' => 'course_project'], ['name' => 'Курсовой проект']);
    LessonType::firstOrCreate(['code' => 'course_work'], ['name' => 'Курсовая работа']);

    $this->department = Department::factory()->create(['is_active' => true]);
    $specialty = Specialty::factory()->create(['department_id' => $this->department->id]);
    $this->year = AcademicYear::factory()->current()->create();

    $this->group = Group::factory()->create([
        'specialty_id' => $specialty->id,
        'department_id' => $this->department->id,
        'academic_year_id' => $this->year->id,
        'current_course' => 1,
        'is_active' => true,
        'status' => 'active',
    ]);

    $position = TeacherPosition::create(['name' => 'Преподаватель']);
    $this->teacher = Teacher::create([
        'department_id' => $this->department->id,
        'position_id' => $position->id,
        'last_name' => 'Сидоров', 'first_name' => 'Семён', 'short_name' => 'Сидоров С.С.',
        'is_active' => true,
        'max_hours_per_week' => 36,
    ]);
});

it('renders the control points page', function () {
    Livewire::test(ControlPoints::class)
        ->assertOk()
        ->assertViewHas('summary')
        ->assertViewHas('records');
});

it('renders the control points page with no groups at all', function () {
    Group::query()->forceDelete();

    Livewire::test(ControlPoints::class)
        ->assertOk()
        ->assertSet('groupId', null)
        ->assertViewHas('summary', []);
});

it('renders the teacher workload dashboard with the load percentage', function () {
    $component = Livewire::test(TeacherWorkloadDashboard::class)->assertOk();

    $rows = collect($component->get('workloadData'));

    expect($rows)->not->toBeEmpty();

    foreach ($rows as $row) {
        expect($row)->toHaveKey('load_percent')
            ->and($row['load_percent'])->toBeGreaterThanOrEqual(0)
            ->and($row['load_percent'])->toBeLessThanOrEqual(100);
    }
});

it('renders the notification settings page for the current user', function () {
    $user = User::factory()->create([
        'notify_email' => true,
        'notify_telegram' => false,
        'telegram_chat_id' => '12345',
    ]);

    $this->actingAs($user);

    Livewire::test(NotificationSettings::class)
        ->assertOk()
        ->assertSet('notifyEmail', true)
        ->assertSet('notifyTelegram', false)
        ->assertSet('telegramChatId', '12345');
});

it('saves notification settings and keeps the chat id for later re-enabling', function () {
    $user = User::factory()->create(['notify_email' => false, 'notify_telegram' => false]);
    $this->actingAs($user);

    Livewire::test(NotificationSettings::class)
        ->set('notifyEmail', true)
        ->set('notifyTelegram', false)
        ->set('telegramChatId', '999')
        ->call('save')
        ->assertHasNoErrors();

    $fresh = $user->fresh();

    expect($fresh->notify_email)->toBeTrue()
        ->and($fresh->notify_telegram)->toBeFalse()
        // chat_id сохраняем даже при выключенном Telegram — чтобы не терять его
        // и не заставлять пользователя вводить заново при повторном включении.
        ->and($fresh->telegram_chat_id)->toBe('999');
});

it('stores a blank chat id as null', function () {
    $user = User::factory()->create(['telegram_chat_id' => '555']);
    $this->actingAs($user);

    Livewire::test(NotificationSettings::class)
        ->set('telegramChatId', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($user->fresh()->telegram_chat_id)->toBeNull();
});

it('requires a chat id when telegram notifications are enabled', function () {
    $user = User::factory()->create(['notify_telegram' => false]);
    $this->actingAs($user);

    Livewire::test(NotificationSettings::class)
        ->set('notifyTelegram', true)
        ->set('telegramChatId', '')
        ->call('save')
        ->assertHasErrors(['telegramChatId']);

    expect($user->fresh()->notify_telegram)->toBeFalse();
});
