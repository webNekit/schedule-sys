<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Решение 06.11.2026: дисциплину можно ставить у группы дважды и более за день —
 * выключаем пользовательское правило «Не повторять дисциплину дважды в день».
 * Рабочие дни курсов хранились строкой «[1,2,3]» с типом string — помечаем их как json.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('custom_scheduling_rules')) {
            DB::table('custom_scheduling_rules')
                ->where('name', 'Не повторять дисциплину дважды в день')
                ->update(['is_enabled' => false, 'updated_at' => now()]);
        }
        if (Schema::hasTable('system_settings')) {
            DB::table('system_settings')
                ->whereIn('key', ['working_days_course_1_2', 'working_days_course_3_4'])
                ->where('type', '!=', 'json')
                ->where('value', 'like', '[%')
                ->update(['type' => 'json', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('custom_scheduling_rules')) {
            DB::table('custom_scheduling_rules')
                ->where('name', 'Не повторять дисциплину дважды в день')
                ->update(['is_enabled' => true, 'updated_at' => now()]);
        }
    }
};
