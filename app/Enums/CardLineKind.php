<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a line on HR's leave card (HRM-41) records, as HR types it. The
 * kind decides which balance the line moves and from when the system writes
 * that kind of line itself (EARNED LEAVE and T/U from the start date).
 */
enum CardLineKind: string implements HasLabel
{
    case Opening = 'opening';
    case Earned = 'earned';
    case Tardiness = 'tardiness';
    case Leave = 'leave';
    case Returned = 'returned';
    case Monetization = 'monetization';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Opening => 'Opening balance',
            self::Earned => 'Earned leave',
            self::Tardiness => 'Late & undertime',
            self::Leave => 'Leave',
            self::Returned => 'Returned leave',
            self::Monetization => 'Monetization',
            self::Other => 'Other',
        };
    }
}
