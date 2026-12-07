<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('lesson_types')) {
            return;
        }

        $now = now();
        foreach ([
            ['name' => 'Учебная практика', 'short_name' => 'УП', 'code' => 'edu_practice', 'color' => '#8B5CF6'],
            ['name' => 'Производственная практика', 'short_name' => 'ПП', 'code' => 'prod_practice', 'color' => '#EC4899'],
        ] as $type) {
            if (! DB::table('lesson_types')->where('code', $type['code'])->exists()) {
                DB::table('lesson_types')->insert(
                    $type + ['requires_lab' => false, 'is_control_form' => false, 'created_at' => $now, 'updated_at' => $now],
                );
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Seeded lesson types are retained to avoid deleting data on rollback.
    }
};
