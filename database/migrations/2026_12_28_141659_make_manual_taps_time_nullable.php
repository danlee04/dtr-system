<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** No time: HR erased a time the device printed that nobody tapped (HR, 2026-12-28). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_taps', function (Blueprint $table) {
            $table->time('time')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The erasures cannot be kept without a time; the printed times show again.
        DB::table('manual_taps')->whereNull('time')->delete();

        Schema::table('manual_taps', function (Blueprint $table) {
            $table->time('time')->nullable(false)->change();
        });
    }
};
