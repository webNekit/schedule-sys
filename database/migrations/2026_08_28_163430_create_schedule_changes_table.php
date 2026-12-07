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
        Schema::create('schedule_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('version_id')->constrained('schedule_versions')->cascadeOnDelete();
            $table->foreignId('schedule_lesson_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('original_lesson_id')->nullable()->constrained('schedule_lessons')->nullOnDelete();
            $table->string('type', 30);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reverted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reverted_at')->nullable();
            $table->timestamps();

            $table->index(['version_id', 'created_at']);
            $table->index(['original_lesson_id', 'reverted_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('schedule_changes');
    }
};
