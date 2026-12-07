<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ScheduleLesson;
use App\Models\Teacher;
use App\Models\TeacherBuilding;
use App\Models\TeacherDiscipline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MergeTeachers extends Command
{
    protected $signature = 'teachers:merge {--keep= : ID of teacher to keep}
                           {--remove= : ID of teacher to remove}
                           {--preview : Preview changes without applying}
                           {--all : Find all potential duplicates}';

    protected $description = 'Объединение дубликатов преподавателей';

    public function handle(): int
    {
        $preview = $this->option('preview');
        $keep = (int) $this->option('keep');
        $remove = (int) $this->option('remove');
        $findAll = $this->option('all');

        if ($findAll) {
            return $this->findPotentialDuplicates();
        }

        if (! $keep || ! $remove) {
            $this->error('Используйте:');
            $this->info('  php artisan teachers:merge --keep=1 --remove=2  — объединить');
            $this->info('  php artisan teachers:merge --all                — найти дубликаты');
            $this->info('  php artisan teachers:merge --keep=1 --remove=2 --preview  — показать изменения');

            return Command::FAILURE;
        }

        $this->merge($keep, $remove, $preview);

        return Command::SUCCESS;
    }

    private function findPotentialDuplicates(): int
    {
        $this->info('=== Поиск потенциальных дубликатов преподавателей ===');
        $this->line('');

        // 1. Мангуш/Мангушев/Манг
        $this->warn('📋 ГРУППА 1: Мангуш/Мангушев/Манг (ОДИН человек)');
        $mangushev = Teacher::whereIn('id', [134, 142, 143])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $mangushev->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('✅ Рекомендация: оставить ID 143 (Мангушев), удалить 134, 142');
        $this->line('');

        // 2. Арнаутов/Арнутов
        $this->warn('📋 ГРУППА 2: Арнаутов/Арнутов (возможно ОДИН человек)');
        $arnaudov = Teacher::whereIn('id', [2, 129])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $arnaudov->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Арнаутов А.В. и Арнутов Н. — один человек?');
        $this->line('');

        // 3. Артемова/Артёмова
        $this->warn('📋 ГРУППА 3: Артемова/Артёмова (возможно ОДИН человек)');
        $artemova = Teacher::whereIn('id', [5, 104])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $artemova->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Артёмова О.И. и Артемова Н. — один человек?');
        $this->line('');

        // 4. Дрозд/Дроздов
        $this->warn('📋 ГРУППА 4: Дрозд/Дроздов (возможно ОДИН человек)');
        $drozd = Teacher::whereIn('id', [109, 110])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $drozd->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Дрозд Н. и Дроздов Н. — один человек?');
        $this->line('');

        // 5. Гусева/Гусеева
        $this->warn('📋 ГРУППА 5: Гусева/Гусеева (возможно ОДИН человек)');
        $guseva = Teacher::whereIn('id', [43, 115])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $guseva->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Гусеева И.А. и Гусева Н. — один человек?');
        $this->line('');

        // 6. Ткачев/Ткаченко/Ткачук
        $this->warn('📋 ГРУППА 6: Ткачев/Ткаченко/Ткачук (разные люди)');
        $tkachev = Teacher::whereIn('id', [3, 31, 53])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $tkachev->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('✓ Это РАЗНЫЕ люди — не объединять');
        $this->line('');

        // 7. Петрунина/Петухова
        $this->warn('📋 ГРУППА 7: Петрунина/Петухова (разные люди)');
        $petrova = Teacher::whereIn('id', [12, 25])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $petrova->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('✓ Это РАЗНЫЕ люди — не объединять');
        $this->line('');

        // 8. Кузмин/Кузубова/Кузьминов
        $this->warn('📋 ГРУППА 8: Кузмин/Кузубова/Кузьминов (разные люди)');
        $kuz = Teacher::whereIn('id', [27, 82, 139])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $kuz->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('✓ Это РАЗНЫЕ люди — не объединять');
        $this->line('');

        // 9. Романова/Романовна
        $this->warn('📋 ГРУППА 9: Романова/Романовна (возможно ОДИН человек)');
        $romanova = Teacher::whereIn('id', [16, 114])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $romanova->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Романовна М.С. и Романова Н. — один человек?');
        $this->line('');

        // 10. Сафр/Сафронкина
        $this->warn('📋 ГРУППА 10: Сафр/Сафронкина (возможно ОДИН человек)');
        $safr = Teacher::whereIn('id', [111, 121])->get();
        $this->table(
            ['ID', 'Фамилия', 'Имя', 'Short Name'],
            $safr->map(fn ($t) => [
                $t->id,
                $t->last_name,
                $t->first_name,
                $t->short_name,
            ])->toArray()
        );
        $this->line('⚠️  Проверьте: Сафр Н. и Сафронкина Н. — один человек?');
        $this->line('');

        $this->info('✅ Поиск завершён!');

        return Command::SUCCESS;
    }

    private function merge(int $keepId, int $removeId, bool $preview): void
    {
        $keep = Teacher::find($keepId);
        $remove = Teacher::find($removeId);

        if (! $keep || ! $remove) {
            $this->error('Преподаватель не найден.');

            return;
        }

        $this->info('=== Объединение преподавателей ===');
        $this->line("Оставить: {$keep->id} - {$keep->short_name}");
        $this->line("Удалить: {$remove->id} - {$remove->short_name}");
        $this->line('');

        if ($preview) {
            $this->info('📋 ПРЕДПРОСМОТР (изменения не будут применены):');
            $this->line('');

            $tdCount = TeacherDiscipline::where('teacher_id', $removeId)->count();
            $tbCount = TeacherBuilding::where('teacher_id', $removeId)->count();
            $slCount = ScheduleLesson::where('teacher_id', $removeId)->count();
            $htCount = DB::table('hours_tracking')->where('teacher_id', $removeId)->count();

            $this->line("  → teacher_disciplines: {$tdCount} записей");
            $this->line("  → teacher_buildings: {$tbCount} записей");
            $this->line("  → schedule_lessons: {$slCount} записей");
            $this->line("  → hours_tracking: {$htCount} записей");

            return;
        }

        if (! $this->confirm('⚠️  Вы уверены? Это действие нельзя отменить.')) {
            $this->info('Отменено пользователем.');

            return;
        }

        DB::beginTransaction();
        try {
            // 1. Перенос teacher_disciplines
            $tdCount = TeacherDiscipline::where('teacher_id', $removeId)
                ->update(['teacher_id' => $keepId]);

            // 2. Перенос teacher_buildings
            $tbCount = TeacherBuilding::where('teacher_id', $removeId)
                ->update(['teacher_id' => $keepId]);

            // 3. Перенос schedule_lessons
            $slCount = ScheduleLesson::where('teacher_id', $removeId)
                ->update(['teacher_id' => $keepId]);

            // 4. Перенос hours_tracking
            $htCount = DB::table('hours_tracking')
                ->where('teacher_id', $removeId)
                ->update(['teacher_id' => $keepId]);

            // 5. Обновляем teacher_discipline_semesters через teacher_disciplines
            $tdsUpdated = 0;
            $disciplines = TeacherDiscipline::where('teacher_id', $keepId)->get();
            foreach ($disciplines as $discipline) {
                $tdsUpdated += DB::table('teacher_discipline_semesters')
                    ->where('teacher_discipline_id', $discipline->id)
                    ->update(['updated_at' => now()]);
            }

            // 6. Удаляем дубликат
            $remove->delete();

            DB::commit();

            $this->info('✅ Преподаватели успешно объединены!');
            $this->line('');
            $this->info('Перенесено записей:');
            $this->line("  ✓ teacher_disciplines: {$tdCount}");
            $this->line("  ✓ teacher_buildings: {$tbCount}");
            $this->line("  ✓ schedule_lessons: {$slCount}");
            $this->line("  ✓ hours_tracking: {$htCount}");
        } catch (\Exception $e) {
            DB::rollBack();
            $this->error('❌ Ошибка: '.$e->getMessage());
        }
    }
}
