<?php

use App\Models\CurriculumDiscipline;

it('shows MDK and practice codes in the schedule name', function () {
    expect(CurriculumDiscipline::formatScheduleName('МДК.01.01', 'Разработка кода'))->toBe('МДК.01.01')
        ->and(CurriculumDiscipline::formatScheduleName('УП.05', 'Учебная практика'))->toBe('УП.05')
        ->and(CurriculumDiscipline::formatScheduleName('ПП.05', 'Производственная практика'))->toBe('ПП.05')
        ->and(CurriculumDiscipline::formatScheduleName('ПП.05.01', 'Производственная практика'))->toBe('ПП.05.01')
        ->and(CurriculumDiscipline::formatScheduleName('ОП.01', 'Математика'))->toBe('Математика')
        ->and(CurriculumDiscipline::formatScheduleName('ПДП', 'Преддипломная практика'))->toBe('Преддипломная практика')
        ->and(CurriculumDiscipline::formatDisplayName('УП.05', 'Учебная практика'))->toBe('УП.05 Учебная практика');
});
