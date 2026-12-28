<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What a date on an uploaded DTR comes to. The days that are not work days
 * keep DayKind's values, and an entry HR excuses (an OB, a travel order, leave,
 * a CTO or a gate pass) keeps ExceptionType's, so either maps across by value.
 */
enum AttendanceStatus: string implements HasColor, HasLabel
{
    case Present = 'present';
    case Absent = 'absent';
    case Leave = 'leave';
    case Cto = 'cto';
    case OfficialBusiness = 'official_business';
    case TravelOrder = 'travel_order';
    case GatePass = 'gate_pass';
    case RestDay = 'rest_day';
    case Holiday = 'holiday';
    case Suspended = 'suspended';
    case NotEmployed = 'not_employed';
    case NoSchedule = 'no_schedule';
    case Upcoming = 'upcoming';
    case NotComputed = 'not_computed';
    case DutyContinued = 'duty_continued';

    public function getLabel(): string
    {
        return match ($this) {
            self::Present => 'Present',
            self::Absent => 'Absent',
            self::Leave => 'Leave',
            self::Cto => 'CTO',
            self::OfficialBusiness => 'Official business',
            self::TravelOrder => 'Travel order',
            self::GatePass => 'Gate pass',
            self::RestDay => 'Rest day',
            self::Holiday => 'Holiday',
            self::Suspended => 'Suspended',
            self::NotEmployed => 'Not employed',
            self::NoSchedule => 'No schedule',
            self::Upcoming => 'Not yet',
            self::NotComputed => 'Night shift: not computed yet',
            self::DutyContinued => 'Duty from the day before',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Present => 'success',
            self::Absent => 'danger',
            self::Leave, self::Cto, self::OfficialBusiness, self::TravelOrder, self::GatePass => 'info',
            self::NoSchedule, self::NotComputed => 'warning',
            default => 'gray',
        };
    }
}
