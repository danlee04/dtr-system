<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many roster days a schedule takes: 2 for the 4 PM to 8 AM duty, whose
 * next day is locked in the duty roster and counts as part of it; 1 for every
 * other schedule (HR, 2026-12-02).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->unsignedTinyInteger('days_covered')->default(1)->after('leave_days');
        });
    }

    public function down(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropColumn('days_covered');
        });
    }
};
