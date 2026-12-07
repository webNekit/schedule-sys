<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('schedule_lessons', 'is_service_marker')) {
            Schema::table('schedule_lessons', function (Blueprint $table): void {
                $table->boolean('is_service_marker')->default(false)->after('is_pinned');
                $table->index(['version_id', 'is_service_marker']);
            });
        }

        DB::table('schedule_lessons')
            ->whereNull('teacher_id')
            ->whereNull('room_id')
            ->where('notes', 'like', 'Требуется уточнить практику%')
            ->update(['is_service_marker' => true]);

        DB::table('schedule_lessons')
            ->where('is_distance', true)
            ->update(['building_id' => null, 'room_id' => null]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Keep the marker flag and normalized distance data on rollback.
    }
};
