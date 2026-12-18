<?php

namespace App\Services\Leave;

use App\Models\LeaveCardLine;
use Carbon\CarbonImmutable;

/**
 * One line of the leave card as HRM-41 shows it, typed by HR ($line set) or
 * written by the system ($line null), with the VL and SL balances after it.
 */
final readonly class CardLineView
{
    public function __construct(
        public ?LeaveCardLine $line,
        public CarbonImmutable $period,
        public string $particulars,
        public string $vlEarned,
        public string $vlWithPay,
        public string $vlBalance,
        public string $vlWithoutPay,
        public string $slEarned,
        public string $slWithPay,
        public string $slBalance,
        public string $slWithoutPay,
        public string $remarks,
        public bool $isOpening,
    ) {}
}
