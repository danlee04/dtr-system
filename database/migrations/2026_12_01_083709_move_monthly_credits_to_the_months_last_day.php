<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A month's VL and SL credit is dated its last day now, not the next month's
 * 1st (HR, 2026-12-01): the credits already posted move to the last day of
 * the month they are for. Only the date changes, not the days.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->redate(fn (CarbonImmutable $month): CarbonImmutable => $month->endOfMonth());
    }

    public function down(): void
    {
        $this->redate(fn (CarbonImmutable $month): CarbonImmutable => $month->addMonth());
    }

    /** @param  Closure(CarbonImmutable): CarbonImmutable  $date  the month's first day → the credit's date */
    private function redate(Closure $date): void
    {
        DB::table('leave_ledger_entries')
            ->where('kind', 'monthly_credit')
            ->orderBy('id')
            ->get(['id', 'period'])
            ->each(fn (object $row) => DB::table('leave_ledger_entries')
                ->where('id', $row->id)
                ->update(['posted_on' => $date(CarbonImmutable::createFromFormat('!Y-m', $row->period))->toDateString()]));
    }
};
