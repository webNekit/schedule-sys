<?php

use App\Http\Livewire\Admin\SystemSettings;
use App\Models\AcademicYear;
use App\Models\SystemSetting;
use Livewire\Livewire;

it('opens system settings when working days are stored as a string list', function () {
    AcademicYear::factory()->current()->create();
    // Так рабочие дни лежали в базе пользователя: значение «[1,2,3,4,5]», тип string.
    SystemSetting::create(['key' => 'working_days_course_1_2', 'value' => '[1,2,3,4,5]', 'type' => 'string', 'group' => 'schedule', 'label' => 'Рабочие дни 1–2 курса', 'is_editable' => true]);
    SystemSetting::create(['key' => 'working_days_course_3_4', 'value' => '[2,3,4,5,6]', 'type' => 'string', 'group' => 'schedule', 'label' => 'Рабочие дни 3–4 курса', 'is_editable' => true]);

    $component = Livewire::test(SystemSettings::class)
        ->assertOk()
        ->assertSee('Рабочие дни')
        ->assertSet('settings.working_days_course_1_2.value', [1, 2, 3, 4, 5]);

    // Снимаем субботу у 3–4 курса — сохраняется списком JSON.
    $component->call('toggleWorkingDay', 'working_days_course_3_4', 6, false);
    $setting = SystemSetting::where('key', 'working_days_course_3_4')->first();
    expect(json_decode($setting->value, true))->toBe([2, 3, 4, 5])
        ->and($setting->type)->toBe('json');
});
