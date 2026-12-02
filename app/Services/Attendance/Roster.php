<?php

namespace App\Services\Attendance;

use App\Models\Employee;
use App\Models\Office;
use App\Models\RosterEntry;
use App\Models\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The duty roster for one month, of one office or of all, as a grid of
 * codes: a schedule's code, OFF for a day off, or blank for no entry (the
 * employee's fixed schedule applies). The day after a two-day code, such as
 * 4 PM to 8 AM, is part of that duty: always blank, and locked on the page
 * (HR, 2026-12-02).
 */
final class Roster
{
    /** Typed in a cell for a rostered day off. */
    public const string OFF = 'OFF';

    /**
     * The rows of the grid: the active employees of the office, or of every
     * office when there is none, surname first.
     *
     * @return EloquentCollection<int, Employee>
     */
    public function employees(?Office $office): EloquentCollection
    {
        return Employee::query()
            ->when($office, fn (Builder $query, Office $office): Builder => $query->whereBelongsTo($office))
            ->where('is_active', true)
            ->with('office')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
    }

    /**
     * Every employee on the grid and every day of the month, '' where there
     * is no entry or the day is part of a two-day duty.
     *
     * @return array<int, array<int, string>> employee id → day of the month → code
     */
    public function read(?Office $office, CarbonImmutable $month): array
    {
        $employees = $this->employees($office);
        $entries = $this->entries($employees->modelKeys(), $month);
        $twoDay = $this->twoDayCodes();
        $carriedIn = $this->carriedInFor($employees->modelKeys(), $month);
        $grid = [];

        foreach ($employees as $employee) {
            $previous = $carriedIn[$employee->id] ?? '';

            foreach (range(1, $month->daysInMonth) as $day) {
                $entry = $entries->get("{$employee->id}.{$day}");

                $grid[$employee->id][$day] = $previous = match (true) {
                    isset($twoDay[$previous]), $entry === null => '',
                    $entry->schedule === null => self::OFF,
                    default => $entry->schedule->code,
                };
            }
        }

        return $grid;
    }

    /**
     * The codes of the schedules that take the next day too, active or not,
     * so an older month still locks.
     *
     * @return array<string, string> code → "4:00 PM – 8:00 AM"
     */
    public function twoDayCodes(): array
    {
        return Schedule::query()
            ->where('days_covered', 2)
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (Schedule $schedule): array => [$schedule->code => $schedule->hours])
            ->all();
    }

    /**
     * The two-day codes on the previous month's last day, each of which takes
     * this month's first.
     *
     * @return array<int, string> employee id → code
     */
    public function carriedIn(?Office $office, CarbonImmutable $month): array
    {
        return $this->carriedInFor($this->employees($office)->modelKeys(), $month);
    }

    /**
     * Saves the cells sent for the month, ignoring case and spaces: a code
     * sets that schedule, OFF a day off, and a blank cell removes the entry.
     * Every cell is checked first, and nothing is saved while one is wrong.
     * Only the cells sent change, so a row the page never showed keeps its
     * month; cells for anyone not on the grid (outside the office, when there
     * is one, or inactive), or for days the month does not have, are ignored.
     * The day after a two-day code, typed or saved, is blank whatever it holds,
     * so its entry is removed, sent or not; after the month's last day, that is
     * the next month's first, which may have been typed ahead.
     *
     * @param  array<int|string, mixed>  $cells  employee id → day → typed code
     * @return int the number of entries added, changed or removed
     *
     * @throws ValidationException keyed cells.{employee id}.{day}
     */
    public function save(?Office $office, CarbonImmutable $month, array $cells): int
    {
        $month = $month->startOfMonth();
        // Every schedule's code, active or not, so an older month still saves.
        $codes = Schedule::query()->pluck('id', 'code');
        $employees = $this->employees($office)
            ->filter(fn (Employee $employee): bool => is_array($cells[$employee->id] ?? null));
        $entries = $this->entries($employees->modelKeys(), $month);
        $twoDay = $this->twoDayCodes();
        $carriedIn = $this->carriedInFor($employees->modelKeys(), $month);

        /** @var array<string, array{employee_id: int, date: CarbonImmutable, schedule_id: int|null}> $set */
        $set = [];
        /** @var list<string> $remove */
        $remove = [];
        /** @var list<int> $nextMonthsFirst employees whose last day holds a two-day code */
        $nextMonthsFirst = [];
        $errors = [];

        foreach ($employees as $employee) {
            $row = $cells[$employee->id];
            // The code before each day as it will be saved, which tells whether a two-day duty takes the day.
            $previous = $carriedIn[$employee->id] ?? '';

            foreach (range(1, $month->daysInMonth) as $day) {
                $key = "{$employee->id}.{$day}";

                if (isset($twoDay[$previous])) {
                    $remove[] = $key;
                    $previous = '';

                    continue;
                }

                if (! array_key_exists($day, $row)) {
                    $entry = $entries->get($key);
                    $previous = $entry === null ? '' : ($entry->schedule?->code ?? self::OFF);

                    continue;
                }

                $typed = is_scalar($row[$day]) ? trim((string) $row[$day]) : '';
                $code = $previous = mb_strtoupper($typed);
                $date = $month->setDay($day);

                if ($code === '') {
                    $remove[] = $key;
                } elseif ($code === self::OFF || $codes->has($code)) {
                    $set[$key] = [
                        'employee_id' => $employee->id,
                        'date' => $date,
                        'schedule_id' => $code === self::OFF ? null : (int) $codes->get($code),
                    ];
                } else {
                    $errors["cells.{$key}"] = "\"{$typed}\" for {$employee->full_name} on {$date->format('M j')} is not a schedule code.";
                }
            }

            if (isset($twoDay[$previous])) {
                $nextMonthsFirst[] = $employee->id;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // Through the model, one row at a time, so the activity log sees each
        // change, and only where the cell differs from what is stored.
        return DB::transaction(function () use ($set, $remove, $entries, $nextMonthsFirst, $month): int {
            $changes = 0;

            if ($nextMonthsFirst !== []) {
                RosterEntry::query()
                    ->whereIn('employee_id', $nextMonthsFirst)
                    ->whereDate('date', $month->addMonth())
                    ->get()
                    ->each(function (RosterEntry $entry) use (&$changes): void {
                        $entry->delete();
                        $changes++;
                    });
            }

            foreach ($remove as $key) {
                if ($entries->has($key)) {
                    $entries->get($key)->delete();
                    $changes++;
                }
            }

            foreach ($set as $key => $wanted) {
                $entry = $entries->get($key);

                if ($entry === null) {
                    RosterEntry::create($wanted);
                    $changes++;
                } elseif ($entry->schedule_id !== $wanted['schedule_id']) {
                    $entry->update(['schedule_id' => $wanted['schedule_id']]);
                    $changes++;
                }
            }

            return $changes;
        });
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, string> employee id → the two-day code on the day before the month
     */
    private function carriedInFor(array $employeeIds, CarbonImmutable $month): array
    {
        return RosterEntry::query()
            ->with('schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('date', $month->startOfMonth()->subDay())
            ->whereHas('schedule', fn (Builder $query): Builder => $query->where('days_covered', 2))
            ->get()
            ->mapWithKeys(fn (RosterEntry $entry): array => [$entry->employee_id => $entry->schedule->code])
            ->all();
    }

    /**
     * The month's entries for these employees, keyed "employee id.day".
     *
     * @param  list<int>  $employeeIds
     * @return Collection<string, RosterEntry>
     */
    private function entries(array $employeeIds, CarbonImmutable $month): Collection
    {
        return RosterEntry::query()
            ->with('schedule')
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('date', '>=', $month->startOfMonth())
            ->whereDate('date', '<=', $month->endOfMonth())
            ->get()
            ->keyBy(fn (RosterEntry $entry): string => "{$entry->employee_id}.{$entry->date->day}");
    }
}
