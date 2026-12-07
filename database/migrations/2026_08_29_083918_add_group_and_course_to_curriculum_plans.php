<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('curriculum_plans', function (Blueprint $table) {
            $table->foreignId('group_id')->nullable()->after('academic_year_id')->constrained('groups')->nullOnDelete();
            $table->tinyInteger('course_number')->nullable()->after('group_id');
            $table->index(['specialty_id', 'academic_year_id', 'group_id', 'course_number'], 'curriculum_plans_unique_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('curriculum_plans', function (Blueprint $table) {
            $table->dropIndex('curriculum_plans_unique_idx');
            $table->dropConstrainedForeignId('group_id');
            $table->dropColumn('course_number');
        });
    }
};
