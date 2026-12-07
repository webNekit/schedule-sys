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
        if (! Schema::hasColumn('curriculum_practices', 'discipline_id')) {
            Schema::table('curriculum_practices', function (Blueprint $table): void {
                $table->foreignId('discipline_id')
                    ->nullable()
                    ->after('curriculum_plan_id')
                    ->constrained('curriculum_disciplines')
                    ->nullOnDelete();

                $table->index(['curriculum_plan_id', 'discipline_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Practice bindings are user data. Keep the column on rollback to avoid data loss.
    }
};
