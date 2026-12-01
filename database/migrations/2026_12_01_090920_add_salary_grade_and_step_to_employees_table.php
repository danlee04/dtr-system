<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each employee's salary grade (1 to 33) and step (1 to 8), set by HR; their
 * monthly salary is read from the year's salary schedule by them (HR,
 * 2026-12-01). Blank for job order and contract of service staff.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->unsignedTinyInteger('salary_grade')->nullable()->after('position');
            $table->unsignedTinyInteger('salary_step')->nullable()->after('salary_grade');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['salary_grade', 'salary_step']);
        });
    }
};
