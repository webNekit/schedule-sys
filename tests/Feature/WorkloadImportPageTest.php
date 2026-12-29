<?php

declare(strict_types=1);

use App\Http\Livewire\Curriculum\WorkloadImport;
use App\Http\Livewire\Curriculum\WorkloadImportPreview;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\TeacherDiscipline;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

it('previews a workload table and imports only the checked recognized row', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $teacher = $college['teachers']['strict'];
    $teacher->update(['full_name' => 'Строгий Тест']);
    $user = User::factory()->create(['is_active' => true]);

    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setCellValue('A1', 'Группа');
    $sheet->setCellValue('B1', 'Преподаватель');
    $sheet->setCellValue('C1', 'Предмет');
    $sheet->setCellValue('D1', 'Часы I полугодие');
    $sheet->setCellValue('A2', $group->name);
    $sheet->setCellValue('B2', 'Строгий Тест');
    $sheet->setCellValue('C2', 'Математика');
    $sheet->setCellValue('D2', 18);
    $sheet->setCellValue('A3', $group->name);
    $sheet->setCellValue('B3', 'Неизвестный Преподаватель');
    $sheet->setCellValue('C3', 'Математика');
    $sheet->setCellValue('D3', 10);
    $path = tempnam(sys_get_temp_dir(), 'workload-page').'.xlsx';
    (new Xlsx($book))->save($path);

    try {
        $upload = UploadedFile::fake()->createWithContent('нагрузка.xlsx', file_get_contents($path));
        Livewire::actingAs($user)
            ->test(WorkloadImport::class)
            ->assertSee('Импорт нагрузки')
            ->set('file', $upload)
            ->assertSet('uploadReady', true)
            ->call('preview')
            ->assertSet('showModal', false)
            ->assertSet('previewUrl', route('curriculum.workload.preview'))
            ->assertDontSee('Что поняла система');

        $this->actingAs($user)
            ->post(route('curriculum.workload.preview.store'))
            ->assertRedirect(route('curriculum.workload.preview'));

        $plan = CurriculumPlan::query()->where('group_id', $group->id)->where('is_active', true)->first();

        Livewire::actingAs($user)
            ->test(WorkloadImportPreview::class)
            ->assertSee('Математика')
            ->assertSee('Система узнала группу, дисциплину и преподавателя')
            ->assertSee('Учебный план')
            ->assertSee('План ТЕСТ-1-26')
            ->assertSee(route('curriculum.show', $plan), false)
            ->assertSee('target="_blank"', false)
            ->assertSee('Нагрузка уже есть в системе, часы другие')
            ->assertSee('workload-status-hours', false)
            ->call('inspect', 1)
            ->assertSee('Преподаватель не найден')
            ->assertSee('План ТЕСТ-1-26')
            ->call('inspect', 0)
            ->call('toggle', 0)
            ->assertSee('Отмечено: 0')
            ->call('toggle', 0)
            ->assertSet('focus', 0)
            ->assertSee('Отмечено: 1')
            ->call('importSelected')
            ->assertSee('Назначено:')
            ->assertSee('Такая нагрузка уже есть в системе')
            ->assertSee('workload-status-same', false);

        expect(TeacherDiscipline::query()
            ->where('group_id', $group->id)
            ->where('teacher_id', $teacher->id)
            ->whereHas('discipline', fn ($query) => $query->where('name', 'Математика'))
            ->value('planned_hours'))->toBe(18);
    } finally {
        @unlink($path);
    }
});

it('shows the workload import link after the curriculum menu', function () {
    $user = User::factory()->create(['is_active' => true]);

    $this->actingAs($user)
        ->get(route('curriculum.workload'))
        ->assertOk()
        ->assertSee('Импорт нагрузки')
        ->assertSee('Выбрать файл');

    $this->actingAs($user)
        ->get(route('curriculum.workload.preview', ['wait' => 1]))
        ->assertOk()
        ->assertSee('Таблица разбирается');

    $this->actingAs($user)
        ->get(route('curriculum.index'))
        ->assertSee('Импорт нагрузки')
        ->assertSee(route('curriculum.workload'), false);
});

it('lets the user point columns when the table headers are unfamiliar', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $teacher = $college['teachers']['strict'];
    $teacher->update(['full_name' => 'Строгий Тест']);
    $user = User::factory()->create(['is_active' => true]);

    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setCellValue('A1', 'Название');
    $sheet->setCellValue('B1', 'Поток');
    $sheet->setCellValue('C1', 'Кто ведёт');
    $sheet->setCellValue('D1', 'Нагрузка');
    $sheet->setCellValue('A2', 'Математика');
    $sheet->setCellValue('B2', $group->name);
    $sheet->setCellValue('C2', 'Строгий Тест');
    $sheet->setCellValue('D2', 12);
    $path = tempnam(sys_get_temp_dir(), 'workload-map').'.xlsx';
    (new Xlsx($book))->save($path);

    try {
        $upload = UploadedFile::fake()->createWithContent('другая.xlsx', file_get_contents($path));
        Livewire::actingAs($user)
            ->test(WorkloadImport::class)
            ->set('file', $upload)
            ->assertSet('uploadReady', true)
            ->call('preview')
            ->assertSet('previewUrl', route('curriculum.workload.preview'));

        Livewire::actingAs($user)
            ->test(WorkloadImportPreview::class)
            ->assertSee('Укажите колонки предмета и преподавателя')
            ->set('columns.subject', 1)
            ->set('columns.group', 2)
            ->set('columns.teacher', 3)
            ->set('columns.hours', 4)
            ->call('remap')
            ->assertSee('Система узнала группу, дисциплину и преподавателя')
            ->assertSee('Строгий Тест')
            ->assertSee('План ТЕСТ-1-26')
            ->assertSee('В системе');
    } finally {
        @unlink($path);
    }
});

it('lets the admin bind an unmatched workload row to a plan subject', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $teacher = $college['teachers']['strict'];
    $teacher->update(['full_name' => 'Строгий Тест']);
    $user = User::factory()->create(['is_active' => true]);
    $discipline = CurriculumDiscipline::query()
        ->where('name', 'Математика')
        ->whereHas('curriculumPlan', fn ($query) => $query->where('group_id', $group->id))
        ->firstOrFail();

    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setCellValue('A1', 'Группа');
    $sheet->setCellValue('B1', 'Преподаватель');
    $sheet->setCellValue('C1', 'Предмет');
    $sheet->setCellValue('D1', 'Часы I полугодие');
    $sheet->setCellValue('A2', $group->name);
    $sheet->setCellValue('B2', 'Строгий Тест');
    $sheet->setCellValue('C2', 'Экзамен по модулю без часов');
    $sheet->setCellValue('D2', 14);
    $path = tempnam(sys_get_temp_dir(), 'workload-bind').'.xlsx';
    (new Xlsx($book))->save($path);

    try {
        $upload = UploadedFile::fake()->createWithContent('связь.xlsx', file_get_contents($path));
        Livewire::actingAs($user)
            ->test(WorkloadImport::class)
            ->set('file', $upload)
            ->call('preview');

        Livewire::actingAs($user)
            ->test(WorkloadImportPreview::class)
            ->assertSee('Дисциплина не найдена в плане группы')
            ->assertSee('Поиск предмета в учебном плане')
            ->assertSee('Указать предмет вручную')
            ->assertSee('ОП.01 Математика')
            ->assertDontSee('<select wire:model.live="manualDisciplineId"', false)
            ->call('bindDiscipline', $discipline->id)
            ->assertSee('Система узнала группу, дисциплину и преподавателя')
            ->assertSee('ОП.01 Математика')
            ->assertSet('manualDisciplineId', $discipline->id)
            ->call('importSelected')
            ->assertSee('Назначено:');

        expect(TeacherDiscipline::query()
            ->where('group_id', $group->id)
            ->where('teacher_id', $teacher->id)
            ->where('discipline_id', $discipline->id)
            ->value('planned_hours'))->toBe(14);
    } finally {
        @unlink($path);
    }
});

it('moves the workload preview to the next page of rows', function () {
    $college = buildCollege();
    $group = $college['groups']['ТЕСТ-1-26'];
    $teacher = $college['teachers']['strict'];
    $teacher->update(['full_name' => 'Строгий Тест']);
    $user = User::factory()->create(['is_active' => true]);

    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setCellValue('A1', 'Группа');
    $sheet->setCellValue('B1', 'Преподаватель');
    $sheet->setCellValue('C1', 'Предмет');
    $sheet->setCellValue('D1', 'Часы I полугодие');
    for ($i = 1; $i <= 51; $i++) {
        $sheet->setCellValue('A'.($i + 1), $group->name);
        $sheet->setCellValue('B'.($i + 1), 'Строгий Тест');
        $sheet->setCellValue('C'.($i + 1), 'Строка '.$i);
        $sheet->setCellValue('D'.($i + 1), 12);
    }
    $path = tempnam(sys_get_temp_dir(), 'workload-page-next').'.xlsx';
    (new Xlsx($book))->save($path);

    try {
        $upload = UploadedFile::fake()->createWithContent('страницы.xlsx', file_get_contents($path));
        Livewire::actingAs($user)
            ->test(WorkloadImport::class)
            ->set('file', $upload)
            ->call('preview');

        Livewire::actingAs($user)
            ->test(WorkloadImportPreview::class)
            ->assertSee('1 / 2')
            ->assertViewHas('pageRows', fn (array $rows) => ($rows[0]['subject'] ?? null) === 'Строка 1' && count($rows) === 50)
            ->call('nextPage')
            ->assertSet('page', 2)
            ->assertSee('2 / 2')
            ->assertSee('Строка 51')
            ->assertViewHas('pageRows', fn (array $rows) => ($rows[50]['subject'] ?? null) === 'Строка 51' && count($rows) === 1)
            ->call('previousPage')
            ->assertSet('page', 1)
            ->assertSee('1 / 2')
            ->assertViewHas('pageRows', fn (array $rows) => ($rows[0]['subject'] ?? null) === 'Строка 1' && count($rows) === 50);
    } finally {
        @unlink($path);
    }
});
