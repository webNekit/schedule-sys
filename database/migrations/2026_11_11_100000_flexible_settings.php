<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Гибкие настройки без кода:
 *  - groups.working_days / groups.lesson_numbers — свои дни и пары группы (иначе — по курсу);
 *  - teachers.preferences — пожелания преподавателя (нежелательные пары, свободный день, вес);
 *  - discipline_rules — ограничения дисциплины по названию (для всех групп): дни, пары, лимит в день, тип аудитории;
 *  - rule_profiles — профили правил генератора («Обычная неделя», «Сессия» …);
 *  - settings_changes — журнал изменений настроек с откатом;
 *  - calendar_days — перенос рабочего дня («суббота работает как понедельник»), сокращённый день (звонки);
 *  - bell_profiles + bell_schedules.bell_profile_id — несколько расписаний звонков.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            if (! Schema::hasColumn('groups', 'working_days')) {
                $table->json('working_days')->nullable();
            }
            if (! Schema::hasColumn('groups', 'lesson_numbers')) {
                $table->json('lesson_numbers')->nullable();
            }
        });

        Schema::table('teachers', function (Blueprint $table) {
            if (! Schema::hasColumn('teachers', 'preferences')) {
                $table->json('preferences')->nullable();
            }
        });

        Schema::create('discipline_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name_key')->unique();
            $table->string('title');
            $table->json('allowed_days')->nullable();
            $table->json('allowed_pairs')->nullable();
            $table->unsignedTinyInteger('max_per_day')->nullable();
            $table->boolean('only_double')->default(false);
            $table->foreignId('room_type_id')->nullable()->constrained('room_types')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('rule_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('description')->nullable();
            $table->json('rules');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('settings_changes', function (Blueprint $table) {
            $table->id();
            $table->string('model');
            $table->unsignedBigInteger('model_id')->nullable();
            $table->string('action', 20);
            $table->string('label');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();
            $table->index(['model', 'model_id']);
        });

        Schema::create('bell_profiles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });
        if (! Schema::hasColumn('bell_schedules', 'bell_profile_id')) {
            Schema::table('bell_schedules', function (Blueprint $table) {
                $table->foreignId('bell_profile_id')->nullable()->constrained('bell_profiles')->nullOnDelete();
            });
        }
        $default = DB::table('bell_profiles')->insertGetId(['name' => 'Основное', 'is_default' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('bell_schedules')->whereNull('bell_profile_id')->update(['bell_profile_id' => $default]);

        Schema::create('calendar_days', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('type', 20); // workday — перенос рабочего дня; short — особые звонки
            $table->unsignedTinyInteger('as_weekday')->nullable();
            $table->foreignId('bell_profile_id')->nullable()->constrained('bell_profiles')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_days');
        if (Schema::hasColumn('bell_schedules', 'bell_profile_id')) {
            Schema::table('bell_schedules', fn (Blueprint $table) => $table->dropConstrainedForeignId('bell_profile_id'));
        }
        Schema::dropIfExists('bell_profiles');
        Schema::dropIfExists('settings_changes');
        Schema::dropIfExists('rule_profiles');
        Schema::dropIfExists('discipline_rules');
        Schema::table('teachers', fn (Blueprint $table) => $table->dropColumn('preferences'));
        Schema::table('groups', fn (Blueprint $table) => $table->dropColumn(['working_days', 'lesson_numbers']));
    }
};
