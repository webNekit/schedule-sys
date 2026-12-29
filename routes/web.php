<?php

declare(strict_types=1);

use App\Http\Livewire\Admin\CalendarManager;
use App\Http\Livewire\Admin\CustomRules;
use App\Http\Livewire\Admin\DataTools;
use App\Http\Livewire\Admin\DeleteDataChecklist;
use App\Http\Livewire\Admin\DepartmentManager;
use App\Http\Livewire\Admin\DisciplineRules;
use App\Http\Livewire\Admin\ForeignLanguageManager;
use App\Http\Livewire\Admin\RoleManager;
use App\Http\Livewire\Admin\RoomTypeManager;
use App\Http\Livewire\Admin\SchedulingRules;
use App\Http\Livewire\Admin\SettingsJournal;
use App\Http\Livewire\Admin\SpecialtyManager;
use App\Http\Livewire\Admin\SystemSettings;
use App\Http\Livewire\Admin\TeacherPositionManager;
use App\Http\Livewire\Admin\UserManager;
use App\Http\Livewire\Auth\Login;
use App\Http\Livewire\Curriculum\AcademicPeriodsManager;
use App\Http\Livewire\Curriculum\ControlPoints;
use App\Http\Livewire\Curriculum\CurriculumImportForm;
use App\Http\Livewire\Curriculum\WorkloadImport;
use App\Http\Livewire\Curriculum\WorkloadImportPreview;
use App\Http\Livewire\Curriculum\Index as CurriculumIndex;
use App\Http\Livewire\Curriculum\ShowPlan;
use App\Http\Livewire\Dashboard;
use App\Http\Livewire\Groups\GroupTeacherAssignment;
use App\Http\Livewire\Groups\GroupWorkloadPreview;
use App\Http\Livewire\Groups\Index as GroupsIndex;
use App\Http\Livewire\Groups\Show as GroupsShow;
use App\Http\Livewire\Profile\NotificationSettings;
use App\Http\Livewire\Rooms\Index as RoomsIndex;
use App\Http\Livewire\Rooms\RoomManagement;
use App\Http\Livewire\Schedule\AllGroupsSchedule;
use App\Http\Livewire\Schedule\DayInspector;
use App\Http\Livewire\Schedule\DayShare as ScheduleDayShare;
use App\Http\Livewire\Schedule\Index as ScheduleIndex;
use App\Http\Livewire\Schedule\MonitoringHeatmap;
use App\Http\Livewire\Schedule\PublicView as SchedulePublicView;
use App\Http\Livewire\Schedule\ReplacementFinder;
use App\Http\Livewire\Schedule\ScheduleGeneratorForm;
use App\Http\Livewire\Schedule\ScheduleGrid;
use App\Http\Livewire\Schedule\VersionCompare;
use App\Http\Livewire\Schedule\WeekTemplateEditor;
use App\Http\Livewire\Schedule\WindowCloser;
use App\Http\Livewire\Teachers\Index as TeachersIndex;
use App\Http\Livewire\Teachers\Show as TeachersShow;
use App\Http\Livewire\Teachers\TeacherAssignment;
use App\Http\Livewire\Teachers\TeacherWorkloadDashboard;
use App\Http\Livewire\Teachers\WorkSchedules;
use App\Models\ScheduleVersion;
use App\Models\TeacherAbsence;
use App\Services\Export\ExcelExportService;
use App\Services\Schedule\AbsenceReplacementService;
use App\Services\Schedule\WeekTemplateService;
use App\Services\Settings\DatabaseBackupService;
use App\Services\Settings\DirectoryExcelService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/schedule/shared', SchedulePublicView::class)->name('schedule.shared');
Route::get('/schedule/day', ScheduleDayShare::class)->name('schedule.day');

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
});

Route::middleware('auth')->group(function () {
    Route::get('/logout', function () {
        auth()->logout();

        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');

    Route::get('/', Dashboard::class)->name('dashboard');
    Route::get('/profile/notifications', NotificationSettings::class)->name('profile.notifications');
    Route::get('/groups', GroupsIndex::class)->name('groups.index');
    Route::get('/groups/{group}/workload/preview', GroupWorkloadPreview::class)->name('groups.workload.preview');
    Route::get('/groups/{group}/teachers', GroupTeacherAssignment::class)->name('groups.teachers');
    Route::get('/groups/{group}', GroupsShow::class)->name('groups.show');
    Route::get('/teachers', TeachersIndex::class)->name('teachers.index');
    Route::get('/teachers/workload', TeacherWorkloadDashboard::class)->name('teachers.workload');
    Route::get('/teachers/workload/export', function (Request $request) {
        $filePath = app(ExcelExportService::class)->exportTeachingJournal(
            $request->integer('department') ?: null,
            $request->integer('year') ?: null,
        );

        return response()->download($filePath, 'Журнал_вычитки.xlsx')->deleteFileAfterSend();
    })->name('teachers.workload.export');
    Route::get('/teachers/assignments', TeacherAssignment::class)->name('teachers.assignments');
    Route::get('/work-schedules', WorkSchedules::class)->name('work-schedules.index');
    Route::get('/teachers/{teacher}', TeachersShow::class)->name('teachers.show');
    Route::get('/schedule', ScheduleIndex::class)->name('schedule.index');
    Route::get('/schedule/export/{version}/{date}/{courses?}', function (ScheduleVersion $version, string $date, ?string $courses = null) {
        $export = app(ExcelExportService::class);
        $filePath = $courses === 'both'
            ? $export->exportCourseFilesZipByDate($version->id, $date)
            : $export->exportDepartmentGridByDate($version->id, $date, $courses);
        $fileName = 'Расписание_'.basename($filePath);

        return response()->download($filePath, $fileName)->deleteFileAfterSend();
    })->whereIn('courses', ['first', 'senior', 'both'])->name('schedule.export.download');
    Route::get('/curriculum', CurriculumIndex::class)->name('curriculum.index');
    Route::get('/curriculum/academic-periods', AcademicPeriodsManager::class)->name('curriculum.periods');
    Route::get('/curriculum/control-points', ControlPoints::class)->name('curriculum.control-points');
    Route::get('/curriculum/import', CurriculumImportForm::class)->name('curriculum.import');
    Route::get('/curriculum/workload', WorkloadImport::class)->name('curriculum.workload');
    Route::get('/curriculum/workload/preview', WorkloadImportPreview::class)->name('curriculum.workload.preview');
    Route::post('/curriculum/workload/preview', function (\App\Services\Curriculum\WorkloadPreviewBuilder $builder) {
        $path = session('workload_upload_path');
        abort_unless(is_string($path) && $path !== '', 404);
        try {
            $builder->build($path);
        } catch (\RuntimeException) {
            return redirect()->route('curriculum.workload.preview');
        }

        return redirect()->route('curriculum.workload.preview');
    })->name('curriculum.workload.preview.store');
    Route::get('/curriculum/{plan}', ShowPlan::class)->name('curriculum.show');
    Route::get('/rooms', RoomsIndex::class)->name('rooms.index');
    Route::get('/schedule/generate', ScheduleGeneratorForm::class)->name('schedule.generate');
    Route::get('/schedule/templates/create', function (Request $request, WeekTemplateService $service) {
        abort_unless(auth()->user()?->can('generate', ScheduleVersion::class), 403);
        $week = $request->string('week')->toString() ?: null;
        $template = $service->create('Шаблон от '.now()->format('d.m.Y H:i'), $week, auth()->user());

        return redirect()->route('schedule.templates.edit', $template);
    })->name('schedule.templates.create');
    Route::get('/schedule/templates/{template}', WeekTemplateEditor::class)->name('schedule.templates.edit');
    Route::get('/schedule/view/{version?}', ScheduleGrid::class)->name('schedule.view');
    Route::get('/schedule/all-groups/{version?}', AllGroupsSchedule::class)->name('schedule.all-groups');
    Route::get('/schedule/monitoring', MonitoringHeatmap::class)->name('schedule.monitoring');
    Route::get('/schedule/inspector', DayInspector::class)->name('schedule.inspector');
    Route::get('/schedule/replacements', ReplacementFinder::class)->name('schedule.replacements');
    Route::get('/schedule/absences/{absence}/export', function (TeacherAbsence $absence, AbsenceReplacementService $service) {
        $name = 'Замены '.($absence->teacher?->short_name ?? '').' '.$absence->date_from->format('d.m').'.xlsx';

        return response()->download($service->exportSheet($absence), $name)->deleteFileAfterSend();
    })->name('schedule.absences.export');
    Route::get('/schedule/window-closer', WindowCloser::class)->name('schedule.window-closer');
    Route::get('/schedule/compare', VersionCompare::class)->name('schedule.compare');
    Route::get('/rooms/manage', RoomManagement::class)->name('rooms.manage');

    Route::middleware('permission:admin.access')->group(function () {
        Route::get('/admin/roles', RoleManager::class)->name('admin.roles');
        Route::get('/admin/users', UserManager::class)->name('admin.users');
        Route::get('/admin/delete-data', DeleteDataChecklist::class)->name('admin.delete-data');
        Route::get('/admin/settings', SystemSettings::class)->name('admin.settings');
        Route::get('/admin/scheduling-rules', SchedulingRules::class)->name('admin.scheduling-rules');
        Route::get('/admin/custom-rules', CustomRules::class)->name('admin.custom-rules');
        Route::get('/admin/departments', DepartmentManager::class)->name('admin.departments');
        Route::get('/admin/specialties', SpecialtyManager::class)->name('admin.specialties');
        Route::get('/admin/positions', TeacherPositionManager::class)->name('admin.positions');
        Route::get('/admin/room-types', RoomTypeManager::class)->name('admin.room-types');
        Route::get('/admin/foreign-language', ForeignLanguageManager::class)->name('admin.foreign-language');
        Route::get('/admin/discipline-rules', DisciplineRules::class)->name('admin.discipline-rules');
        Route::get('/admin/settings-journal', SettingsJournal::class)->name('admin.settings-journal');
        Route::get('/admin/calendar', CalendarManager::class)->name('admin.calendar');
        Route::get('/admin/data', DataTools::class)->name('admin.data');
        Route::get('/admin/data/export', function (DirectoryExcelService $service) {
            return response()->download($service->export(), 'Справочники '.now()->format('d.m.Y').'.xlsx')->deleteFileAfterSend();
        })->name('admin.data.export');
        Route::get('/admin/backups/{name}', function (string $name, DatabaseBackupService $service) {
            return response()->download($service->path($name), $name);
        })->where('name', '[^/]+')->name('admin.backups.download');
    });
});
