<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One line of a leave card as HR types it: Period, Particulars, the six
 * VL and SL amounts and Remarks. A posted line's ledger rows point to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_card_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_card_id')->constrained()->cascadeOnDelete();
            $table->date('posted_on');
            $table->string('kind', 16);
            $table->string('leave_type', 8)->nullable();
            $table->decimal('days', 7, 3)->default(0);
            $table->string('month', 7)->nullable();
            $table->string('particulars', 120);
            $table->decimal('vl_earned', 7, 3)->default(0);
            $table->decimal('vl_with_pay', 7, 3)->default(0);
            $table->decimal('vl_without_pay', 7, 3)->default(0);
            $table->decimal('sl_earned', 7, 3)->default(0);
            $table->decimal('sl_with_pay', 7, 3)->default(0);
            $table->decimal('sl_without_pay', 7, 3)->default(0);
            $table->string('remarks', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['leave_card_id', 'posted_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_card_lines');
    }
};
