<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * The months a month dropdown lists (HR, 2026-12-01): every month of this
 * year, January to December, and whatever other months the screen needs (an
 * earlier month with data, next month's roster), newest first. A dropdown,
 * never a typed month.
 */
final class MonthOptions
{
    /**
     * @param  iterable<string>  $extra  more months as "2026-10"
     * @return array<string, string> "2026-10" → "October 2026"
     */
    public static function options(iterable $extra = []): array
    {
        $year = CarbonImmutable::today()->year;
        $months = array_map(fn (int $month): string => sprintf('%d-%02d', $year, $month), range(1, 12));

        foreach ($extra as $month) {
            if (is_string($month) && CarbonImmutable::hasFormat($month, 'Y-m')) {
                $months[] = $month;
            }
        }

        $options = [];

        foreach (array_unique($months) as $month) {
            $options[$month] = CarbonImmutable::createFromFormat('!Y-m', $month)->format('F Y');
        }

        krsort($options);

        return $options;
    }
}
