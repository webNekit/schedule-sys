<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('curriculum_plans', function (Blueprint $table) {
            try {
                $table->dropUnique('curr_plans_spec_year_course_unique');
            } catch (Throwable $e) {
            }
        });
        Schema::table('curriculum_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('curriculum_plans', 'group_id')) {
                $table->foreignId('group_id')->nullable()->after('academic_year_id')->constrained('groups')->nullOnDelete();
            }
            $table->index(['specialty_id', 'academic_year_id', 'group_id', 'course_number'], 'curriculum_plans_unique_idx');
        });
    }

    public function down(): void
    {
        Schema::table('curriculum_plans', function (Blueprint $table) {
            try {
                $table->dropIndex('curriculum_plans_unique_idx');
            } catch (Throwable $e) {
            }
            if (Schema::hasColumn('curriculum_plans', 'group_id')) {
                try {
                    $table->dropForeign(['group_id']);
                } catch (Throwable $e) {
                }
                $table->dropColumn('group_id');
            }
        });
        Schema::table('curriculum_plans', function (Blueprint $table) {
            $table->unique(['specialty_id', 'academic_year_id', 'course_number'], 'curr_plans_spec_year_course_unique');
        });
    }
};
