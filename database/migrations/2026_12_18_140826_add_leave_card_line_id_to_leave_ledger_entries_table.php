<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The leave card line a ledger row was written for; its rows go with it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_ledger_entries', function (Blueprint $table) {
            $table->foreignId('leave_card_line_id')->nullable()->after('dtr_upload_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('leave_ledger_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('leave_card_line_id');
        });
    }
};
