<?php

namespace App\Console\Commands;

use App\Models\AcademicYear;
use App\Models\Building;
use App\Models\ControlForm;
use App\Models\CurriculumDiscipline;
use App\Models\CurriculumPlan;
use App\Models\CurriculumSemester;
use App\Models\Department;
use App\Models\EducationLevel;
use App\Models\Faculty;
use App\Models\Group;
use App\Models\GroupBuilding;
use App\Models\GroupCurriculumAssignment;
use App\Models\LessonType;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Specialty;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use App\Models\TeacherPosition;
use App\Models\TeacherRoom;
use App\Services\Curriculum\ExcelCurriculumParserService;
use App\Services\Curriculum\GroupWorkloadParserService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class RestoreDatabase extends Command
{
    protected $signature = 'restore:database {--dry-run}';

    protected $description = 'Full database restoration from Excel files';

    public function handle(): int
    {
        set_time_limit(0);
        ini_set('memory_limit', '2G');

        try {
            $this->step1_baseData();
            $this->step2_createGroups();
            $this->step3_importCurriculum();
            $this->step5_importWorkload();
            $this->step6_setupBuildingsAndRooms();

            $this->info('DONE - all steps completed');
        } catch (\Throwable $e) {
            $this->error('FAILED: '.$e->getMessage());
            $this->error($e->getTraceAsString());

            return 1;
        }

        return 0;
    }

    private function step1_baseData(): void
    {
        $this->info('Step 1: Creating base data...');

        // Buildings
        $b1 = Building::firstOrCreate(['name' => 'кр. Нестерова'], [
            'short_name' => 'Нестерова', 'address' => 'ул. Нестерова', 'is_active' => true,
        ]);
        $b2 = Building::firstOrCreate(['name' => 'кр. Шурухина'], [
            'short_name' => 'Шурухина', 'address' => 'ул. Шурухина', 'is_active' => true,
        ]);
        $b3 = Building::firstOrCreate(['name' => 'кр. Технопарк'], [
            'short_name' => 'Технопарк', 'address' => 'Технопарк', 'is_active' => true,
        ]);

        // Remove test building
        Building::where('name', 'Главный корпус')->delete();

        // Control forms
        foreach ([
            'exam' => 'Экзамен', 'test' => 'Зачёт', 'diff_test' => 'Зачёт с оценкой',
            'course_work' => 'Курсовая работа', 'course_project' => 'Курсовой проект',
        ] as $code => $name) {
            ControlForm::firstOrCreate(['code' => $code], ['name' => $name]);
        }

        // Lesson types
        $ltLecture = LessonType::firstOrCreate(['code' => 'lecture'], ['name' => 'Лекция', 'short_name' => 'Лек']);
        $ltPractice = LessonType::firstOrCreate(['code' => 'practice'], ['name' => 'Практика', 'short_name' => 'Пр', 'requires_lab' => true]);
        $ltLab = LessonType::firstOrCreate(['code' => 'lab'], ['name' => 'Лабораторная', 'short_name' => 'Лаб']);
        $ltSport = LessonType::firstOrCreate(['code' => 'sport'], ['name' => 'Физкультура', 'short_name' => 'Физкультура']);
        $ltConsult = LessonType::firstOrCreate(['code' => 'consultation'], ['name' => 'Консультация', 'short_name' => 'Конс']);
        $ltExam = LessonType::firstOrCreate(['code' => 'exam'], ['name' => 'Экзамен', 'short_name' => 'Экз']);
        $ltTest = LessonType::firstOrCreate(['code' => 'test'], ['name' => 'Зачёт', 'short_name' => 'Зач']);
        $ltCourseWork = LessonType::firstOrCreate(['code' => 'course_work'], ['name' => 'Курсовая работа', 'short_name' => 'КР']);
        $ltSelfStudy = LessonType::firstOrCreate(['code' => 'self_study'], ['name' => 'Самостоятельная работа', 'short_name' => 'СР']);
        LessonType::firstOrCreate(['code' => 'edu_practice'], ['name' => 'Учебная практика', 'short_name' => 'УП']);
        LessonType::firstOrCreate(['code' => 'prod_practice'], ['name' => 'Производственная практика', 'short_name' => 'ПП']);
        $ltPracticeWork = LessonType::firstOrCreate(['code' => 'practice_work'], ['name' => 'Производственная практика', 'short_name' => 'ПП']);
        $ltPrep = LessonType::firstOrCreate(['code' => 'prep'], ['name' => 'Подготовка', 'short_name' => 'Подг']);

        // Room types
        $rtLecture = RoomType::firstOrCreate(['name' => 'Учебная аудитория']);
        $rtLab = RoomType::firstOrCreate(['name' => 'Компьютерный класс']);
        $rtSport = RoomType::firstOrCreate(['name' => 'Спортивный зал']);
        $rtSpecial = RoomType::firstOrCreate(['name' => 'Специализированная']);

        // Remove test rooms
        Room::where('building_id', $b1->id)->delete();

        // Rooms for each building
        foreach ([$b1, $b2, $b3] as $b) {
            foreach (range(1, 5) as $num) {
                Room::firstOrCreate(
                    ['number' => "{$num}0{$num}", 'building_id' => $b->id],
                    ['room_type_id' => $rtLecture->id, 'capacity' => 30, 'is_active' => true, 'is_available_for_booking' => true]
                );
            }
            foreach (range(6, 8) as $num) {
                Room::firstOrCreate(
                    ['number' => "{$num}0{$num}", 'building_id' => $b->id],
                    ['room_type_id' => $rtLab->id, 'capacity' => 20, 'is_active' => true, 'is_available_for_booking' => true]
                );
            }
            Room::firstOrCreate(
                ['number' => 'Спортзал', 'building_id' => $b->id],
                ['room_type_id' => $rtSport->id, 'capacity' => 60, 'is_active' => true, 'is_available_for_booking' => true]
            );
        }

        // Teacher positions
        TeacherPosition::firstOrCreate(['name' => 'Преподаватель'], ['is_active' => true]);
        TeacherPosition::firstOrCreate(['name' => 'Старший преподаватель'], ['is_active' => true]);
        TeacherPosition::firstOrCreate(['name' => 'Заведующий кафедрой'], ['is_active' => true]);
        TeacherPosition::firstOrCreate(['name' => 'Мастер производственного обучения'], ['is_active' => true]);

        // Education levels
        EducationLevel::firstOrCreate(['name' => 'Среднее профессиональное'], ['study_years' => 3]);
        EducationLevel::firstOrCreate(['name' => 'Высшее'], ['study_years' => 4]);

        // Faculty + Department
        $faculty = Faculty::firstOrCreate(['name' => 'Основное общее и среднее общее образование'], ['is_active' => true]);
        $department = Department::firstOrCreate(
            ['name' => 'Кафедра профессиональных дисциплин'],
            ['faculty_id' => $faculty->id, 'is_active' => true]
        );

        // Academic year
        AcademicYear::firstOrCreate(['is_current' => true], [
            'name' => '2026-2027',
            'year_start' => 2026, 'year_end' => 2027,
            'date_start' => '2026-09-01', 'date_end' => '2027-06-30',
            'first_semester_start' => '2026-09-01', 'first_semester_end' => '2027-01-31',
            'second_semester_start' => '2027-02-01', 'second_semester_end' => '2027-06-30',
        ]);

        $this->info('  Buildings: '.Building::count().', Rooms: '.Room::count().', ControlForms: '.ControlForm::count());
        $this->info('  LessonTypes: '.LessonType::count().', Positions: '.TeacherPosition::count());
        $this->info('  Step 1 DONE');
    }

    private function step2_createGroups(): void
    {
        $this->info('Step 2: Creating groups...');

        $department = Department::first();
        $faculty = Faculty::first();
        $ay = AcademicYear::where('is_current', true)->first();

        $specialtyNames = [
            'А' => 'Архитектура',
            'БАС' => 'Бизнес-информатика',
            'БД' => 'Базы данных',
            'ВК' => 'Высшая математика',
            'З' => 'Земельно-имущественные отношения',
            'ИБС' => 'Информационные безопасные системы',
            'МХ' => 'Металлурхия',
            'ОДЛ' => 'Общественно-дисциплинарные дисциплины',
            'РП' => 'Радиотехника и приборостроение',
            'СДМ' => 'Средства защиты информации',
            'СП' => 'Строительство и проектирование',
            'СТ' => 'Стандартизация и сертификация',
            'ТО' => 'Техническая эксплуатация',
        ];

        $specialtyCodes = [
            'А' => '07.02.01',
            'БАС' => '09.02.01',
            'БД' => '09.02.03',
            'ВК' => '01.02.01',
            'З' => '21.02.16',
            'ИБС' => '09.02.02',
            'МХ' => '22.02.08',
            'ОДЛ' => '45.02.01',
            'РП' => '20.02.04',
            'СДМ' => '09.02.05',
            'СП' => '08.02.01',
            'СТ' => '10.02.01',
            'ТО' => '20.02.04',
        ];

        // Collect all unique group names from both sources
        $allFiles = array_merge(
            glob('/Users/nikita/Downloads/Нагрузка/*.xlsx'),
            glob('/Users/nikita/Downloads/1 (1)/*.xlsx'),
            glob('/Users/nikita/Downloads/2/*.xlsx'),
            glob('/Users/nikita/Downloads/3/*.xlsx'),
            glob('/Users/nikita/Downloads/4/*.xlsx'),
        );

        $groupNames = [];
        foreach ($allFiles as $f) {
            $base = basename($f, '.xlsx');
            $base = str_replace('.plx', '', $base);
            $base = trim($base);
            if (preg_match('/^([А-Яа-я]+)-(\d+)-(\d+)$/u', $base, $m)) {
                $groupNames[$base] = ['prefix' => $m[1], 'num' => $m[2], 'year_suffix' => $m[3]];
            }
        }

        ksort($groupNames);
        $created = 0;

        foreach ($groupNames as $name => $info) {
            $prefix = $info['prefix'];
            $yearSuffix = (int) $info['year_suffix'];
            $enrollmentYear = 2000 + $yearSuffix;
            $currentYear = 2026;
            $course = $currentYear - $enrollmentYear + 1;
            if ($course < 1) {
                $course = 1;
            }
            if ($course > 4) {
                $course = 4;
            }

            $spName = $specialtyNames[$prefix] ?? $prefix;
            $spCode = $specialtyCodes[$prefix] ?? '00.00.00';

            $specialty = Specialty::firstOrCreate(
                ['code' => $spCode, 'name' => $spName],
                [
                    'department_id' => $department->id,
                    'short_name' => $spName,
                    'study_years' => 3,
                    'study_months' => 10,
                    'is_active' => true,
                ]
            );

            $group = Group::firstOrCreate(
                ['name' => $name],
                [
                    'specialty_id' => $specialty->id,
                    'department_id' => $department->id,
                    'academic_year_id' => $ay->id,
                    'current_course' => $course,
                    'shift' => $course <= 2 ? 1 : 2,
                    'students_count' => 20,
                    'is_active' => true,
                    'status' => 'active',
                ]
            );

            if ($group->wasRecentlyCreated) {
                $group->buildings()->syncWithoutDetaching([Building::first()->id => ['is_primary' => true]]);
                $created++;
            }
        }

        $this->info("  Created {$created} groups, total: ".Group::count());
        $this->info('  Step 2 DONE');
    }

    private function step3_importCurriculum(): void
    {
        $this->info('Step 3: Importing curriculum plans...');

        $parser = app(ExcelCurriculumParserService::class);
        $ay = AcademicYear::where('is_current', true)->first();
        $department = Department::first();

        $allFiles = array_merge(
            glob('/Users/nikita/Downloads/1 (1)/*.xlsx'),
            glob('/Users/nikita/Downloads/2/*.xlsx'),
            glob('/Users/nikita/Downloads/3/*.xlsx'),
            glob('/Users/nikita/Downloads/4/*.xlsx'),
        );

        $fileMap = [];
        foreach ($allFiles as $f) {
            $base = basename($f, '.xlsx');
            $base = str_replace('.plx', '', $base);
            $normalized = preg_replace('/\s+/', '-', strtoupper(trim($base)));
            $normalized = preg_replace('/-+/', '-', $normalized);
            $fileMap[$normalized] = $f;
        }

        $groups = Group::orderBy('name')->get();
        $imported = 0;
        $failed = 0;

        foreach ($groups as $group) {
            $gNameNorm = preg_replace('/-+/', '-', strtoupper(trim($group->name)));

            if (! isset($fileMap[$gNameNorm])) {
                continue;
            }

            // Skip if already imported
            $existingPlan = CurriculumPlan::where('group_id', $group->id)->first();
            if ($existingPlan) {
                $this->line("  SKIP {$group->name}: already has plan");

                continue;
            }

            $fullPath = $fileMap[$gNameNorm];

            try {
                $parsed = $parser->parseFile($fullPath);
                $result = $parser->importToDatabase(
                    $parsed,
                    $group->specialty_id,
                    $ay->id,
                    1,
                    $fullPath,
                    $group->id,
                    $group->current_course,
                );
                $imported += $result['imported'];
                $this->line("  OK {$group->name}: {$result['imported']} disciplines");
                unset($parsed);
                gc_collect_cycles();
            } catch (\Throwable $e) {
                $failed++;
                $this->error("  FAIL {$group->name}: ".$e->getMessage());
                gc_collect_cycles();
            }
        }

        $this->info("  Imported: {$imported} disciplines across ".Group::count()." groups, Failed: {$failed}");
        $this->info('  Step 3 DONE');
    }

    private function step4_fixControlForms(): void
    {
        $this->info('Step 4: Fixing control_form_id...');

        $controlForms = ControlForm::pluck('id', 'code')->toArray();

        $allFiles = array_merge(
            glob('/Users/nikita/Downloads/1 (1)/*.xlsx'),
            glob('/Users/nikita/Downloads/2/*.xlsx'),
            glob('/Users/nikita/Downloads/3/*.xlsx'),
            glob('/Users/nikita/Downloads/4/*.xlsx'),
        );

        $fileMap = [];
        foreach ($allFiles as $f) {
            $base = basename($f, '.xlsx');
            $base = str_replace('.plx', '', $base);
            $normalized = preg_replace('/\s+/', '-', strtoupper(trim($base)));
            $normalized = preg_replace('/-+/', '-', $normalized);
            $fileMap[$normalized] = $f;
        }

        $assignments = GroupCurriculumAssignment::with('group', 'curriculumPlan')->get();
        $updated = 0;

        foreach ($assignments as $a) {
            $plan = $a->curriculumPlan;
            $gName = $a->group?->name ?? '?';
            $gNameNorm = preg_replace('/-+/', '-', strtoupper(trim($gName)));

            if (! isset($fileMap[$gNameNorm]) || ! $plan) {
                continue;
            }

            try {
                $parser = app(ExcelCurriculumParserService::class);
                $parsed = $parser->parseFile($fileMap[$gNameNorm]);
                foreach ($parsed['disciplines'] as $discData) {
                    $disc = CurriculumDiscipline::where('curriculum_plan_id', $plan->id)
                        ->where('code', $discData['code'])->first();
                    if (! $disc) {
                        continue;
                    }
                    foreach ($discData['semesters'] as $semData) {
                        $cfCode = $semData['control_form_code'] ?? null;
                        $cfId = $cfCode ? ($controlForms[$cfCode] ?? null) : null;
                        CurriculumSemester::where('discipline_id', $disc->id)
                            ->where('semester_number', $semData['semester_number'])
                            ->update(['control_form_id' => $cfId]);
                        $updated++;
                    }
                }
                unset($parsed);
            } catch (\Throwable $e) {
                $this->error("  FAIL {$gName}: ".$e->getMessage());
            }
        }

        $this->info("  Updated {$updated} semester records");
        $this->info('  Step 4 DONE');
    }

    private function step5_importWorkload(): void
    {
        $this->info('Step 5: Importing workload (teachers + disciplines)...');

        $parser = app(GroupWorkloadParserService::class);
        $workloadPath = '/Users/nikita/Downloads/Нагрузка';

        $files = collect(File::files($workloadPath))
            ->filter(fn ($f) => in_array(strtolower($f->getExtension()), ['xlsx', 'xls'], true))
            ->sortBy(fn ($f) => $f->getFilename())
            ->values();

        $totalImported = 0;
        $totalTeachers = 0;
        $skipped = 0;

        foreach ($files as $file) {
            $groupName = pathinfo($file->getFilename(), PATHINFO_FILENAME);
            $group = Group::where('name', trim($groupName))->first();

            if (! $group) {
                $skipped++;

                continue;
            }

            try {
                $parsed = $parser->parseFile($file->getPathname(), $group);
                $rows = $parsed['rows'] ?? [];

                $indices = [];
                foreach ($rows as $idx => $row) {
                    if (! ($row['discipline_found'] ?? false)) {
                        continue;
                    }
                    if (array_sum($row['hours'] ?? [0, 0]) === 0) {
                        continue;
                    }
                    $raw = trim($row['teacher_raw'] ?? '');
                    if ($raw === '' || $raw === '—' || $raw === '-') {
                        continue;
                    }
                    $indices[] = $idx;
                }

                if (empty($indices)) {
                    $skipped++;

                    continue;
                }

                $result = $parser->importSelected($group, $parsed, $indices);
                $totalImported += $result['imported'] ?? 0;
                $totalTeachers += $result['created_teachers'] ?? 0;
                $this->line("  OK {$group->name}: {$result['imported']} teacher-disciplines, {$result['created_teachers']} new teachers");
            } catch (\Throwable $e) {
                $this->error("  FAIL {$group->name}: ".$e->getMessage());
            }
        }

        $this->info('  TeacherDisciplines: '.TeacherDiscipline::count().', Teachers: '.Teacher::count());
        $this->info('  Step 5 DONE');
    }

    private function step6_setupBuildingsAndRooms(): void
    {
        $this->info('Step 6: Setting up buildings and rooms...');

        $buildings = Building::all();
        $b1 = Building::where('short_name', 'Нестерова')->first() ?? Building::first();
        $b2 = Building::where('short_name', 'Шурухина')->first() ?? Building::skip(1)->first() ?? Building::first();
        $b3 = Building::where('short_name', 'Технопарк')->first() ?? Building::skip(2)->first() ?? Building::first();

        // Assign buildings to groups (primary building = first)
        $groups = Group::all();
        foreach ($groups as $g) {
            $primaryBuilding = match (true) {
                str_starts_with($g->name, 'А') => $b1,
                str_starts_with($g->name, 'БАС') => $b1,
                str_starts_with($g->name, 'БД') => $b2,
                str_starts_with($g->name, 'ВК') => $b3,
                str_starts_with($g->name, 'З') => $b1,
                str_starts_with($g->name, 'ИБС') => $b2,
                str_starts_with($g->name, 'МХ') => $b3,
                str_starts_with($g->name, 'ОДЛ') => $b1,
                str_starts_with($g->name, 'РП') => $b2,
                str_starts_with($g->name, 'СДМ') => $b2,
                str_starts_with($g->name, 'СП') => $b3,
                str_starts_with($g->name, 'СТ') => $b3,
                str_starts_with($g->name, 'ТО') => $b3,
                default => $b1,
            };
            $g->buildings()->syncWithoutDetaching([$primaryBuilding->id => ['is_primary' => true]]);
        }

        // Assign buildings to teachers based on their disciplines' groups
        $teachers = Teacher::with(['disciplines.group.buildings', 'buildings'])->get();

        foreach ($teachers as $teacher) {
            $teacherBuildingIds = [];
            foreach ($teacher->disciplines as $td) {
                $group = $td->group;
                if (! $group) {
                    continue;
                }
                foreach ($group->buildings as $building) {
                    $teacherBuildingIds[$building->id] = true;
                }
            }
            foreach (array_keys($teacherBuildingIds) as $bid) {
                TeacherBuilding::firstOrCreate([
                    'teacher_id' => $teacher->id,
                    'building_id' => $bid,
                ]);
            }

            // Assign rooms (first available in primary building)
            $primaryBldg = $teacher->buildings->first();
            if ($primaryBldg) {
                $room = Room::where('building_id', $primaryBldg->id)->where('is_active', true)->first();
                if ($room) {
                    TeacherRoom::firstOrCreate([
                        'teacher_id' => $teacher->id,
                        'room_id' => $room->id,
                    ], ['priority' => 1, 'is_personal' => true]);
                }
            }
        }

        $this->info('  TeacherBuildings: '.TeacherBuilding::count().', TeacherRooms: '.TeacherRoom::count());
        $this->info('  GroupBuildings: '.GroupBuilding::count());
        $this->info('  Step 6 DONE');
    }
}
