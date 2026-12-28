<?php

namespace App\Services\Attendance;

use App\Enums\AttendanceStatus;
use App\Enums\DayKind;
use App\Enums\DtrSlot;
use App\Enums\HolidayType;
use App\Enums\LeaveApplicationStatus;
use App\Enums\LeaveCoverage;
use App\Models\DayException;
use App\Models\DtrDay;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveApplication;
use App\Models\ManualTap;
use App\Models\RosterEntry;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * Late and undertime for each date of an uploaded DTR, against the schedule
 * the app has for that date. Nothing is stored: the figures follow the
 * schedules, holidays and leave as they stand, so fixing a schedule fixes
 * the month without uploading it again.
 *
 * HR's rule for now: a day with any tap is a day at work. A missing tap is
 * listed for HR to look at and costs nothing, except a missing time in, which
 * is undertime for the first half until HR fills it (HR, 2026-11-20), and a
 * missing time out, the last half's (HR, 2026-12-28); a duty's time out on the
 * next month's DTR is not missing until that DTR is uploaded. Late is
 * read from the arrivals there are, and undertime from the departures. A half of the day with no
 * tap at all, while the other half has one, is undertime for all its hours
 * (HR, 2026-11-18). A work day with no tap at all, and no leave filed, is
 * absent, and undertime for all its hours too, so the CSC conversion charges
 * it (HR, 2026-11-18); when HR marks the DTR final, that part comes off SL
 * first, then VL (HR, 2026-11-19).
 *
 * Flexitime, for an employee HR checked, on an 8–5 day: late only after 9:00,
 * and the time out due is 9 hours after the time in, counted from 7:00 to
 * 9:00 (8:00 when there is none), so 4:00 to 6:00. The break stays 12–1, and
 * an untapped half or an absent day keeps its 8–5 hours (HR, 2026-11-19). A
 * morning-only day, the afternoon on leave or an OB, is late after 8:00 as on
 * 8–5 (HR, 2026-11-23). A Monday is always 8–5, flexitime or not (the office's
 * policy, 2026-11-23).
 *
 * The DTR's columns are the slots: A.M. Arrival and Departure for the first
 * half of the day, P.M. for the second. O.T. is not read. A time HR copied
 * in from the signed DTR fills a blank, or corrects a time the device got
 * wrong (HR, 2026-11-18).
 */
final class DtrCalculator
{
    /** What each tap is called, in the order of the day. */
    private const TAPS = [
        2 => [['time in', 'lunch out'], ['lunch in', 'time out']],
        1 => [['time in', 'time out']],
    ];

    /** The column HR fills for each tap in TAPS. A one-block day's taps are read from A.M. arrival and P.M. departure first. */
    private const SLOTS = [
        2 => [[DtrSlot::AmArrival, DtrSlot::AmDeparture], [DtrSlot::PmArrival, DtrSlot::PmDeparture]],
        1 => [[DtrSlot::AmArrival, DtrSlot::PmDeparture]],
    ];

    /** @var array<int, list<string>> schedule id => its times; see timesOf() */
    private array $timesOf = [];

    public function __construct(private ScheduleResolver $resolver) {}

    public function compute(DtrUpload $upload): ComputedDtr
    {
        // Late and undertime come off VL, so only staff who earn leave credits are computed (HR, 2026-11-03).
        if (! $upload->isComputed()) {
            return new ComputedDtr([]);
        }

        return $this->computeWith($upload, $this->inputs(new Collection([$upload])));
    }

    /**
     * Computes many DTRs with one read of each kind of input for them all,
     * not one per DTR, and keeps each result on its DTR for computed(): the
     * Monthly Summary and the dashboard compute a whole month at once
     * (2026-11-24). The DTRs need their employee and days loaded.
     *
     * @param  Collection<int, DtrUpload>  $uploads
     */
    public function computeMany(Collection $uploads): void
    {
        $computed = $uploads->filter(fn (DtrUpload $upload): bool => $upload->isComputed());

        if ($computed->isEmpty()) {
            return;
        }

        $inputs = $this->inputs($computed);

        foreach ($computed as $upload) {
            $upload->useComputed($this->computeWith($upload, $inputs));
        }
    }

    /**
     * What the DTRs are judged with, read once for them all, from the day
     * before the first DTR to the day after the last; per employee where it is
     * theirs.
     *
     * @param  Collection<int, DtrUpload>  $uploads  computed ones, with their employee
     * @return array{roster: SupportCollection<int, SupportCollection<int, RosterEntry>>, assignments: SupportCollection<int, SupportCollection<int, ScheduleAssignment>>, holidays: Collection<int, Holiday>, covers: SupportCollection<int, SupportCollection<int, array{0: LeaveApplication|DayException, 1: AttendanceStatus}>>, taps: SupportCollection<int, SupportCollection<int, ManualTap>>, nextRows: SupportCollection<string, DtrDay>, nextUploads: Collection<int, DtrUpload>}
     */
    private function inputs(Collection $uploads): array
    {
        $employeeIds = $uploads->pluck('employee_id')->unique()->values()->all();
        $from = $uploads->min(fn (DtrUpload $upload): string => $upload->period_start->toDateString());
        $to = $uploads->max(fn (DtrUpload $upload): string => $upload->period_end->toDateString());
        $before = CarbonImmutable::parse($from)->subDay();
        $after = CarbonImmutable::parse($to)->addDay();
        $nextDates = $uploads->map(fn (DtrUpload $upload): string => $upload->period_end->toImmutable()->addDay()->toDateString())->unique();

        return [
            'roster' => RosterEntry::query()
                ->whereIn('employee_id', $employeeIds)
                // A day earlier still: a two-day duty on it takes $before (ScheduleResolver).
                ->whereDate('date', '>=', $before->subDay())
                ->whereDate('date', '<=', $after)
                ->with('schedule')
                ->get()
                ->groupBy('employee_id'),
            'assignments' => ScheduleAssignment::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('effective_from', '<=', $after)
                ->where(fn (Builder $query): Builder => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $before))
                ->with('schedule')
                ->get()
                ->groupBy('employee_id'),
            'holidays' => Holiday::query()
                ->whereDate('date', '>=', $before)
                ->whereDate('date', '<=', $after)
                ->get(),
            // Leave, OBs and travel orders, each with what it makes of the days it covers.
            'covers' => LeaveApplication::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('status', LeaveApplicationStatus::standing())
                ->whereDate('date_from', '<=', $to)
                ->whereDate('date_to', '>=', $from)
                ->get()
                ->map(fn (LeaveApplication $application): array => [$application, AttendanceStatus::Leave])
                ->concat(DayException::query()
                    ->whereIn('employee_id', $employeeIds)
                    ->whereDate('date_from', '<=', $to)
                    ->whereDate('date_to', '>=', $from)
                    ->get()
                    ->map(fn (DayException $exception): array => [$exception, AttendanceStatus::from($exception->type->value)]))
                ->groupBy(fn (array $cover): int => $cover[0]->employee_id),
            'taps' => ManualTap::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('date', '>=', $from)
                ->whereDate('date', '<=', $after)
                ->get()
                ->groupBy('employee_id'),
            // A 24-hour duty on a DTR's last day ends on the next month's DTR, once that is uploaded.
            'nextRows' => DtrDay::query()
                ->where(fn (Builder $query): Builder => $nextDates->reduce(fn (Builder $query, string $date): Builder => $query->orWhereDate('date', $date), $query))
                ->whereHas('dtrUpload', fn (Builder $query): Builder => $query->whereIn('employee_id', $employeeIds))
                ->with('dtrUpload:id,employee_id')
                ->get()
                ->keyBy(fn (DtrDay $row): string => "{$row->dtrUpload->employee_id} {$row->date->toDateString()}"),
            // Whether that DTR is in at all: one with no row for the date still has the time out missing.
            'nextUploads' => DtrUpload::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereDate('period_start', '<=', $after)
                ->whereDate('period_end', '>=', $nextDates->min())
                ->get(['id', 'employee_id', 'period_start', 'period_end']),
        ];
    }

    /** @param  array{roster: SupportCollection<int, SupportCollection<int, RosterEntry>>, assignments: SupportCollection<int, SupportCollection<int, ScheduleAssignment>>, holidays: Collection<int, Holiday>, covers: SupportCollection<int, SupportCollection<int, array{0: LeaveApplication|DayException, 1: AttendanceStatus}>>, taps: SupportCollection<int, SupportCollection<int, ManualTap>>, nextRows: SupportCollection<string, DtrDay>, nextUploads: Collection<int, DtrUpload>}  $inputs */
    private function computeWith(DtrUpload $upload, array $inputs): ComputedDtr
    {
        $employee = $upload->employee;
        $from = $upload->period_start->toImmutable();
        $to = $upload->period_end->toImmutable();
        $rows = $upload->days->keyBy(fn (DtrDay $day): string => $day->date->toDateString());
        $after = $to->addDay();
        $rows->put($after->toDateString(), $inputs['nextRows']->get("{$employee->id} {$after->toDateString()}"));
        $nextUploaded = $inputs['nextUploads']->contains(fn (DtrUpload $next): bool => $next->employee_id === $employee->id
            && $next->period_start->lte($after) && $next->period_end->gte($after));

        $covers = $inputs['covers']->get($employee->id) ?? new SupportCollection;

        $suspensions = $inputs['holidays']
            ->filter(fn (Holiday $holiday): bool => $holiday->type === HolidayType::Suspension && $holiday->suspension_starts_at !== null)
            ->mapWithKeys(fn (Holiday $holiday): array => [$holiday->date->toDateString() => self::minute($holiday->suspension_starts_at)]);

        $filled = ($inputs['taps']->get($employee->id) ?? new SupportCollection)
            ->groupBy(fn (ManualTap $tap): string => $tap->date->toDateString());

        $days = [];
        // The day before and after too: a 24-hour duty ends the next morning, and a duty after it runs on from it.
        $resolvedDays = $this->resolver->daysFrom(
            $employee,
            $from->subDay(),
            $to->addDay(),
            $inputs['roster']->get($employee->id) ?? new SupportCollection,
            $inputs['assignments']->get($employee->id) ?? new SupportCollection,
            $inputs['holidays'],
        );

        [$first, $last] = [$from->toDateString(), $to->toDateString()];

        foreach ($resolvedDays as $date => $resolved) {
            if ($date < $first || $date > $last) {
                continue;
            }

            $day = CarbonImmutable::parse($date);
            $previous = $day->subDay()->toDateString();
            $next = $day->addDay()->toDateString();
            $days[$date] = $this->day(
                $employee,
                $day,
                $resolved,
                self::columns($rows->get($date), $filled->get($date)),
                $covers,
                $suspensions->get($date),
                self::columns($rows->get($next), $filled->get($next)),
                continuesFrom: $this->runsOn($resolvedDays[$previous] ?? null, $resolved),
                continuesInto: $this->runsOn($resolved, $resolvedDays[$next] ?? null),
                nextAwaited: $date === $last && ! $nextUploaded,
            );
        }

        return new ComputedDtr($days);
    }

    /**
     * Each time column of the date: as HR filled, corrected or erased it, or else as printed.
     *
     * @param  ?SupportCollection<int, ManualTap>  $filled
     * @return array<string, ?string> slot => "08:14" or "08:14:00"
     */
    private static function columns(?DtrDay $row, ?SupportCollection $filled): array
    {
        $columns = [];

        foreach (DtrSlot::cases() as $slot) {
            $tap = $filled?->firstWhere('slot', $slot);
            $columns[$slot->value] = $tap !== null ? $tap->time : $row?->{$slot->value};
        }

        // Read only for a 24-hour duty's time in, which came printed there once (HR, 2026-11-24).
        $columns['ot_arrival'] = $row?->ot_arrival;

        return $columns;
    }

    /**
     * @param  array<string, ?string>  $columns  slot => time
     * @param  SupportCollection<int, array{0: LeaveApplication|DayException, 1: AttendanceStatus}>  $covers
     * @param  array<string, ?string>  $nextColumns  the next date's, where an overnight shift's time out is printed
     * @param  bool  $continuesFrom  the day before was a duty that ran on into this one's start, so its time in needs no tap
     * @param  bool  $continuesInto  this duty runs on into the next day's, so its time out needs no tap
     * @param  bool  $nextAwaited  the next date's DTR is not uploaded yet, so an overnight time out is not known
     */
    private function day(Employee $employee, CarbonImmutable $date, ResolvedDay $resolved, array $columns, SupportCollection $covers, ?int $suspendedAt, array $nextColumns = [], bool $continuesFrom = false, bool $continuesInto = false, bool $nextAwaited = false): ComputedDay
    {
        if ($resolved->kind !== DayKind::WorkDay) {
            return new ComputedDay(AttendanceStatus::from($resolved->kind->value));
        }

        if ($date->isAfter(CarbonImmutable::today())) {
            return new ComputedDay(AttendanceStatus::Upcoming);
        }

        $times = $this->timesOf($resolved->schedule);
        $start = self::minute($times[0]);
        $offsets = ScheduleTimes::offsets($times);

        $overnight = $start + end($offsets) >= ScheduleTimes::DAY;

        // shortcut: an overnight shift with a break is not computed; which columns hold its taps is not known until a DTR shows one.
        if ($overnight && count($offsets) !== 2) {
            return new ComputedDay(AttendanceStatus::NotComputed);
        }

        // Each half of the day: its expected in and out, as minutes of the day, and the DTR's taps for it.
        $halves = [];

        foreach (array_chunk($offsets, 2) as $index => [$in, $out]) {
            $halves[$index] = ['in' => $start + $in, 'out' => $start + $out];
        }

        $taps = match (true) {
            // A 24-hour duty (HR, 2026-11-24): in on its date, in any arrival column (one came printed under O.T.);
            // out the next morning, on the next date's row, or where HR filled the day's own time out.
            $overnight => [[$columns['am_arrival'] ?? $columns['pm_arrival'] ?? $columns['ot_arrival'], $nextColumns['am_departure'] ?? $columns['pm_departure']]],
            count($halves) === 2 => [[$columns['am_arrival'], $columns['am_departure']], [$columns['pm_arrival'], $columns['pm_departure']]],
            default => [[$columns['am_arrival'] ?? $columns['pm_arrival'], $columns['pm_departure'] ?? $columns['am_departure']]],
        };

        // A duty run on into the next with no tap between them (HR, 2026-11-24): this one ends, and the next begins, on time.
        if ($continuesInto && $taps[0][1] === null) {
            $taps[0][1] = self::time(($start + end($offsets)) % ScheduleTimes::DAY);
        }

        if ($continuesFrom && $taps[0][0] === null) {
            $taps[0][0] = self::time($halves[0]['in']);
        }

        $covered = $this->covered(count($halves), $date, $covers);
        $away = $this->awayTimes($halves, $covered);

        if (count($covered) === count($halves)) {
            return new ComputedDay($covered[0], awayTimes: $away);
        }

        // Flexitime: late only after 9:00, and out 9 hours after a time in counted from 7:00 to 9:00;
        // 8:00 when there is none, or the morning is on an OB or leave (HR, 2026-11-19). Never on a Monday (the office's policy, 2026-11-23).
        if (self::isFlexi($employee->flexitime, $times) && ! $date->isMonday()) {
            $arrived = isset($covered[0]) || $taps[0][0] === null ? 480 : self::minute($taps[0][0]);

            // A morning-only day, the afternoon on leave, an OB, a TO or a gate pass (HR, 2026-11-23), or suspended from 1:00 (HR, 2026-11-24): late after 8:00, as on 8–5.
            if (! isset($covered[1]) && ($suspendedAt === null || $suspendedAt > $halves[1]['in'])) {
                $halves[0]['lateAfter'] = 540;
            }

            $halves[1]['dueOut'] = min(540, max(420, $arrived)) + 540;
        }

        $halves = array_diff_key($halves, $covered);
        $note = implode(', ', array_map(
            fn (int $half, AttendanceStatus $status): string => $status->getLabel().($half === 0 ? ' (morning)' : ' (afternoon)'),
            array_keys($covered),
            $covered,
        )) ?: null;

        $halves = $this->cutBySuspension($halves, $suspendedAt);

        if ($halves === []) {
            return new ComputedDay(AttendanceStatus::Suspended, awayTimes: $away);
        }

        $scheduledHalves = count($taps);
        $scheduled = $this->scheduleTimes($halves, $scheduledHalves);
        $tapped = array_filter(array_keys($halves), fn (int $index): bool => $taps[$index][0] !== null || $taps[$index][1] !== null);

        if ($tapped === []) {
            $fillable = array_merge(...array_map(fn (int $index): array => self::SLOTS[$scheduledHalves][$index], array_keys($halves)));

            // Undertime for all the hours not covered, 8 on 8–5, 10 on the four-day week (HR, 2026-11-18); that part of the CSC days comes off SL first, then VL (HR, 2026-11-19).
            $minutes = array_sum(array_map(fn (array $half): int => $half['out'] - $half['in'], $halves));

            // A 24-hour duty missed is three days, all its hours (HR, 2026-11-24), at a work day's eight.
            $absent = $overnight ? $minutes / 480 : count($halves) / $scheduledHalves;

            return new ComputedDay(AttendanceStatus::Absent, undertime: $minutes, undertimeCount: 1, absent: $absent, note: $note, fillable: $fillable, awayTimes: $away, absentMinutes: $minutes, scheduleTimes: $scheduled);
        }

        [$late, $lateCount, $undertime, $undertimeCount, $missing, $fillable] = [0, 0, 0, 0, [], []];

        foreach ($halves as $index => $half) {
            [$arrived, $left] = $taps[$index];
            [$arrivedName, $leftName] = self::TAPS[$scheduledHalves][$index];
            [$arrivedSlot, $leftSlot] = self::SLOTS[$scheduledHalves][$index];

            // A half with no tap at all, while the other has one, is undertime for all its hours (HR, 2026-11-18);
            // so is the first half with no time in, until HR fills it: undertime, not late, since a missing tap is no proof of a late arrival (HR, 2026-11-20);
            // and the last half with no time out, unless that is on the next month's DTR, not uploaded yet (HR, 2026-12-28).
            if (($arrived === null && $left === null)
                || ($index === 0 && $arrived === null)
                || ($index === $scheduledHalves - 1 && $left === null && ! ($overnight && $nextAwaited))) {
                $undertime += $half['out'] - $half['in'];
                $undertimeCount++;
            }

            if ($arrived === null) {
                $missing[] = $arrivedName;
                $fillable[] = $arrivedSlot;
            } elseif (($minutes = self::minute($arrived) - ($half['lateAfter'] ?? $half['in'])) > 0) {
                $late += $minutes;
                $lateCount++;
            }

            // shortcut: an overnight shift's time out is always read as the next morning's, a same-day early leave HR types into the day's own time out too; ask HR if one happens.
            if ($left === null) {
                $missing[] = $leftName;
                $fillable[] = $leftSlot;
            } elseif (($minutes = ($half['dueOut'] ?? $half['out']) - self::minute($left) - ($overnight ? ScheduleTimes::DAY : 0)) > 0) {
                $undertime += $minutes;
                $undertimeCount++;
            }
        }

        return new ComputedDay(AttendanceStatus::Present, $late, $lateCount, $undertime, $undertimeCount, missing: $missing, note: $note, fillable: $fillable, awayTimes: $away, scheduleTimes: $scheduled);
    }

    /**
     * The schedule's time for each slot of the halves left to judge, the
     * departure being the time out due (on flexitime, or cut by a suspension).
     *
     * @param  array<int, array{in: int, out: int, dueOut?: int}>  $halves
     * @return array<string, string>
     */
    private function scheduleTimes(array $halves, int $scheduledHalves): array
    {
        $times = [];

        foreach ($halves as $index => $half) {
            [$inSlot, $outSlot] = self::SLOTS[$scheduledHalves][$index];
            $times[$inSlot->value] = self::time($half['in']);
            $times[$outSlot->value] = self::time($half['dueOut'] ?? $half['out']);
        }

        return $times;
    }

    /**
     * The schedule's times for each part of the day on an OB, travel order,
     * gate pass or CTO, which the DTR shows in its blanks, as the paper form does
     * (HR, 2026-11-19; a gate pass too, 2026-11-23; a CTO, 2026-12-28). Leave
     * gets none: the employee was not at work.
     *
     * @param  array<int, array{in: int, out: int}>  $halves
     * @param  array<int, AttendanceStatus>  $covered
     * @return array<string, array{time: string, status: AttendanceStatus}>
     */
    private function awayTimes(array $halves, array $covered): array
    {
        $away = [];

        foreach ($covered as $index => $status) {
            if (! in_array($status, [AttendanceStatus::OfficialBusiness, AttendanceStatus::TravelOrder, AttendanceStatus::GatePass, AttendanceStatus::Cto], true)) {
                continue;
            }

            [$inSlot, $outSlot] = self::SLOTS[count($halves)][$index];
            $away[$inSlot->value] = ['time' => self::time($halves[$index]['in']), 'status' => $status];
            $away[$outSlot->value] = ['time' => self::time($halves[$index]['out']), 'status' => $status];
        }

        return $away;
    }

    /** Minutes since midnight as "08:00"; past midnight, the next day's. */
    private static function time(int $minutes): string
    {
        $minutes %= ScheduleTimes::DAY;

        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * Whether $duty is an overnight shift with no break that ends when $after's
     * work begins, as a 24-hour duty from 8:00 before an 8:00 to 4:00 duty.
     */
    private function runsOn(?ResolvedDay $duty, ?ResolvedDay $after): bool
    {
        if ($duty?->kind !== DayKind::WorkDay || $after?->kind !== DayKind::WorkDay) {
            return false;
        }

        $times = $this->timesOf($duty->schedule);
        $offsets = ScheduleTimes::offsets($times);
        $end = self::minute($times[0]) + end($offsets);

        return count($offsets) === 2 && $end >= ScheduleTimes::DAY && $end - ScheduleTimes::DAY === self::minute($this->timesOf($after->schedule)[0]);
    }

    /**
     * A schedule's times, read once per schedule: reading a model's
     * attributes is slow next to the rest, and a month of a hundred DTRs asks
     * about six times a date (2026-11-24). By id, as schedules do not change
     * while a month is computed.
     *
     * @return list<string>
     */
    private function timesOf(Schedule $schedule): array
    {
        if ($schedule->getKey() === null) {
            return $schedule->times();
        }

        return $this->timesOf[$schedule->getKey()] ??= $schedule->times();
    }

    /**
     * What covers each half of the day: leave, an OB, a travel order or a gate pass. A
     * half-day entry covers its half; on a one-block day it covers the whole
     * block. The first entry found for a half names it.
     *
     * shortcut: a one-block day is not split at its midpoint for a half day, as the spec says; split it when such schedules are in use.
     *
     * @param  SupportCollection<int, array{0: LeaveApplication|DayException, 1: AttendanceStatus}>  $covers
     * @return array<int, AttendanceStatus> half => what covers it
     */
    private function covered(int $halfCount, CarbonImmutable $date, SupportCollection $covers): array
    {
        $covered = [];

        foreach ($covers as [$entry, $status]) {
            if ($entry->date_from->greaterThan($date) || $entry->date_to->lessThan($date)) {
                continue;
            }

            $halves = match (true) {
                $halfCount === 2 && $entry->coverage === LeaveCoverage::FirstHalf => [0],
                $halfCount === 2 && $entry->coverage === LeaveCoverage::SecondHalf => [1],
                default => range(0, $halfCount - 1),
            };

            $covered += array_fill_keys($halves, $status);
        }

        return $covered;
    }

    /**
     * A suspension at 3:00 PM ends the day then: a half that starts at or
     * after it is dropped, and one that runs past it ends there.
     *
     * @param  array<int, array{in: int, out: int}>  $halves
     * @return array<int, array{in: int, out: int}>
     */
    private function cutBySuspension(array $halves, ?int $suspendedAt): array
    {
        if ($suspendedAt === null) {
            return $halves;
        }

        $cut = [];

        foreach ($halves as $index => $half) {
            if ($half['in'] < $suspendedAt) {
                // Flexitime's time out due ends at the suspension too.
                $cut[$index] = [
                    ...$half,
                    'out' => min($half['out'], $suspendedAt),
                    ...(isset($half['dueOut']) ? ['dueOut' => min($half['dueOut'], $suspendedAt)] : []),
                ];
            }
        }

        return $cut;
    }

    /**
     * Whether flexitime applies: HR checked the employee, and the day's
     * schedule is 8:00–12:00 and 1:00–5:00, the only one it is granted on.
     */
    public static function isFlexiDay(Employee $employee, Schedule $schedule): bool
    {
        return self::isFlexi($employee->flexitime, $schedule->times());
    }

    /** @param  list<string>  $times */
    private static function isFlexi(bool $flexitime, array $times): bool
    {
        return $flexitime && self::minute($times[0]) === 480 && ScheduleTimes::offsets($times) === [0, 240, 300, 540];
    }

    /** "08:14" or "08:14:00" as minutes since midnight. */
    private static function minute(string $time): int
    {
        [$hours, $minutes] = array_map(intval(...), explode(':', $time));

        return $hours * 60 + $minutes;
    }
}
