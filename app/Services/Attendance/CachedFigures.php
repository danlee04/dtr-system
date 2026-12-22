<?php

namespace App\Services\Attendance;

use App\Models\DayException;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\ManualTap;
use App\Models\Office;
use App\Models\RosterEntry;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use App\Services\DashboardFigures;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the month figures held ten minutes (Habitual Tardiness and the
 * dashboard) in step with what a DTR is worked out from: a change to any of
 * these drops the months it can touch, so every page shows it at once
 * (HR, 2026-12-22).
 */
final class CachedFigures
{
    /** @var list<class-string<Model>> */
    private const array MODELS = [
        DtrUpload::class,
        ManualTap::class,
        DayException::class,
        LeaveApplication::class,
        Holiday::class,
        RosterEntry::class,
        ScheduleAssignment::class,
        Schedule::class,
        Employee::class,
        Office::class,
    ];

    public static function watch(): void
    {
        foreach (self::MODELS as $model) {
            $model::saved(self::forgetFor(...));
            $model::deleted(self::forgetFor(...));
        }
    }

    public static function forgetFor(Model $model): void
    {
        $done = [];

        // The dates before the change and after it: an OB moved from October to November changes both months.
        foreach ([$model->getOriginal(...), $model->getAttribute(...)] as $value) {
            [$from, $to] = self::dates($model, $value);

            if ($from === null || isset($done["{$from} {$to}"])) {
                continue;
            }

            $done["{$from} {$to}"] = true;
            // Two days either side: a 24-hour duty runs into the next day, and the next month's first day ends the last one's.
            $first = CarbonImmutable::parse($from)->subDays(2);
            $last = CarbonImmutable::parse($to ?? $from)->addDays(2);

            HabitualTardiness::forget($first, $last);
            DashboardFigures::forget($first, $last);
        }
    }

    /**
     * The first and last date a change to the model can touch; the first is
     * null when it had none (the "before" of a new model).
     *
     * @param  callable(string): mixed  $value
     * @return array{0: mixed, 1: mixed}
     */
    private static function dates(Model $model, callable $value): array
    {
        return match (true) {
            $model instanceof DtrUpload => [$value('period_start'), $value('period_end')],
            $model instanceof DayException, $model instanceof LeaveApplication => [$value('date_from'), $value('date_to')],
            $model instanceof ScheduleAssignment => [$value('effective_from'), $value('effective_to') ?? now()],
            $model instanceof ManualTap, $model instanceof Holiday, $model instanceof RosterEntry => [$value('date'), $value('date')],
            // A schedule, an employee or an office can change any month with a DTR.
            default => [DtrUpload::query()->min('period_start') ?? now(), now()],
        };
    }
}
