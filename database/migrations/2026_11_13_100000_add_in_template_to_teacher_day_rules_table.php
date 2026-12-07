<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Ставить в шаблон в этот день»: авторасстановка шаблона недели ставит пары преподавателя только в отмеченные дни.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teacher_day_rules', function (Blueprint $table) {
            $table->boolean('in_template')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('teacher_day_rules', function (Blueprint $table) {
            $table->dropColumn('in_template');
        });
    }
};
