<?php

namespace App\Services\Leave;

use App\Models\Employee;

/**
 * What an employee's leave credits are worth in pesos, for their dashboard
 * (HR, 2026-12-01), by HR's formula S × D × CF: S their monthly salary (from
 * the year's Salary Schedule by their grade and step), D the days, CF the
 * constant factor 0.0481927, HR's Terminal Leave Benefit formula. Three ways:
 *
 * - Regular: VL alone, once the employee has 15 days, keeping 5, at most 30
 *   days a year.
 * - Special: half of VL and SL together, for health, calamity, education or
 *   debts, with the agency head's approval.
 * - Terminal leave: all of VL and SL, paid on retiring or leaving.
 *
 * The rules come from CSC MC No. 41, s. 1998, Rule XVI, Secs. 22–23, as a
 * secondary source sums them up; HR has the final word on a request.
 * shortcut: S is today's salary, not the highest ever received, and the 30
 * days a year do not count days already monetized; track both if HR asks.
 */
final class Monetization
{
    public const string CONSTANT_FACTOR = '0.0481927';

    /** VL an employee must have before a regular monetization. */
    private const string REGULAR_MINIMUM = '15';

    /** VL kept after a regular monetization. */
    private const string REGULAR_KEPT = '5';

    /** The most VL days a regular monetization takes in a year. */
    private const string REGULAR_MAXIMUM = '30';

    /**
     * @param  array<string, string>  $balances  leave type code → days, as LeaveLedger::balances() gives them
     * @return array{salary: ?string, rows: list<array{kind: string, eligible: bool, days: ?string, amount: ?string}>}
     */
    public static function for(Employee $employee, array $balances): array
    {
        $salary = $employee->monthlySalary();
        $vl = self::atLeastZero($balances['VL'] ?? '0');
        $sl = self::atLeastZero($balances['SL'] ?? '0');

        $regularEligible = bccomp($vl, self::REGULAR_MINIMUM, 3) >= 0;
        $regularDays = $regularEligible ? self::min(bcsub($vl, self::REGULAR_KEPT, 3), self::REGULAR_MAXIMUM) : null;
        $specialDays = bcdiv(bcadd($vl, $sl, 3), '2', 3);
        $terminalDays = bcadd($vl, $sl, 3);

        return [
            'salary' => $salary,
            'rows' => [
                ['kind' => 'regular', 'eligible' => $regularEligible, 'days' => $regularDays, 'amount' => self::amount($salary, $regularDays)],
                ['kind' => 'special', 'eligible' => true, 'days' => $specialDays, 'amount' => self::amount($salary, $specialDays)],
                ['kind' => 'terminal', 'eligible' => true, 'days' => $terminalDays, 'amount' => self::amount($salary, $terminalDays)],
            ],
        ];
    }

    /** S × D × CF to the centavo, half up; null without a salary or days. */
    private static function amount(?string $salary, ?string $days): ?string
    {
        if ($salary === null || $days === null) {
            return null;
        }

        return bcadd(bcmul(bcmul($salary, $days, 6), self::CONSTANT_FACTOR, 10), '0.005', 2);
    }

    private static function atLeastZero(string $days): string
    {
        return bccomp($days, '0', 3) < 0 ? '0.000' : bcadd($days, '0', 3);
    }

    private static function min(string $a, string $b): string
    {
        return bccomp($a, $b, 3) <= 0 ? bcadd($a, '0', 3) : bcadd($b, '0', 3);
    }
}
