<?php

namespace App\Services\Leave;

use App\Enums\CardLineKind;
use App\Enums\EmploymentStatus;
use App\Enums\LeaveApplicationStatus;
use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

/**
 * Posts what the calendar owes: each month's VL and SL credit on its last
 * day (HR, 2026-12-01; the 1st of the next month before); on 31 December the forced leave not taken and the SPL and
 * Wellness that lapse; on 1 January the new year's SPL and Wellness. Every
 * row carries a posting key that is unique in the database, so a second run,
 * or two runs at once, post nothing twice, and a PC that was off catches up
 * with each row on the date it was due.
 */
final class LeavePosting
{
    /** VL on 31 December at or above which the forced-leave rule applies. */
    private const string FORCED_LEAVE_THRESHOLD = '10';

    /** The VL days a year an employee must take, or lose. */
    private const string FORCED_LEAVE_DAYS = '5';

    /** @var array<string, string> leave type code → days granted every 1 January */
    private const array YEARLY_GRANT = ['SPL' => '3.000', 'WL' => '5.000'];

    /**
     * LEAVE_START_DATE as a date, or null while it is blank or not the 1st of
     * a month.
     */
    public static function configuredStart(): ?CarbonImmutable
    {
        $start = config('leave.start_date');

        if (! is_string($start) || ! CarbonImmutable::hasFormat($start, 'Y-m-d')) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $start);

        return $date->day === 1 ? $date : null;
    }

    /**
     * The CSC credit for a month: 1.25 × (days of service − days without
     * pay) ÷ 30, to three places, half up. Worked in thousandths of a day,
     * where it is (S − L) ÷ 24, so the rounding is exact.
     */
    public static function creditFor(int $serviceDays, string $daysWithoutPay = '0'): string
    {
        $thousandths = intdiv(max(0, $serviceDays * 1000 - (int) bcmul($daysWithoutPay, '1000', 0)) + 12, 24);

        return bcdiv((string) $thousandths, '1000', 3);
    }

    /**
     * Posts only the periods after the last one posted. Who earns is judged
     * when a period is posted: there is no history of status or of the
     * active flag, so re-judging an old month by today's values would
     * credit a job order appointed in June, or an employee reactivated, for
     * months they did not earn. Later changes go through adjustments.
     *
     * Monthly credits first, so a catch-up run has December's credit in
     * place before it reads the balance on 31 December. The start date's own
     * year has no grant: its SPL and Wellness come from the opening balance.
     * Each period is posted in one transaction, so a run that dies midway
     * never leaves a period half posted behind the mark.
     *
     * @return int the number of rows inserted
     */
    public function post(CarbonImmutable $start, CarbonImmutable $today): int
    {
        // Read only when something is due: screens call this on every visit.
        $employees = null;
        $posted = 0;

        for ($month = $this->firstUnpostedMonth($start); $month->endOfMonth()->startOfDay()->lessThanOrEqualTo($today); $month = $month->addMonth()) {
            $employees ??= $this->employees();
            $posted += DB::transaction(fn (): int => $this->postMonthlyCredits($employees, $month));
        }

        for ($year = $this->firstOpenYear($start); CarbonImmutable::create($year + 1, 1, 1)->lessThanOrEqualTo($today); $year++) {
            $employees ??= $this->employees();
            $posted += DB::transaction(fn (): int => $this->postYearEnd($employees, $year) + $this->postYearlyGrant($employees, $year + 1));
        }

        return $posted;
    }

    /**
     * Posts what is due today, when LEAVE_START_DATE is set. Anything that
     * checks a balance calls it first, so the PC's first hour after being
     * off never checks against a ledger that is missing a month's credit.
     */
    public function catchUp(): int
    {
        $start = self::configuredStart();

        return $start === null ? 0 : $this->post($start, CarbonImmutable::today());
    }

    /**
     * Gives an employee added after months were posted those months'
     * credits, and the year's SPL and Wellness grant, as their posting would
     * have. The posting judged the employees on the books then, and this one
     * was not yet (HR, 2026-12-18). Only with a hire date: without one, the
     * months they served are not known. The start date's own year has no
     * grant: its SPL and Wellness come from the opening balance. Called
     * once, when the employee is added.
     *
     * @return int the number of rows inserted
     */
    public function creditPostedMonths(Employee $employee): int
    {
        $start = self::configuredStart();
        $last = LeaveLedgerEntry::query()->where('kind', LedgerKind::MonthlyCredit)->max('period');

        if ($start === null || $last === null || $employee->date_hired === null || ! $employee->is_active || ! $employee->employment_status?->earnsLeaveCredits()) {
            return 0;
        }

        $posted = 0;

        for ($month = $start->startOfMonth(); $month->format('Y-m') <= $last; $month = $month->addMonth()) {
            $posted += $this->postMonthlyCredits(new Collection([$employee]), $month);
        }

        $granted = LeaveLedgerEntry::query()->where('kind', LedgerKind::YearlyGrant)->max('period');

        if ($granted !== null && (int) $granted > $start->year) {
            $posted += $this->postYearlyGrant(new Collection([$employee]), (int) $granted);
        }

        return $posted;
    }

    /** A year is closed once its end is posted, which is when the next year's grant is. */
    public function isYearClosed(int $year): bool
    {
        return LeaveLedgerEntry::query()
            ->where('kind', LedgerKind::YearlyGrant)
            ->where('period', '>', (string) $year)
            ->exists();
    }

    /**
     * The year's SPL and Wellness grant for these employees, as 1 January
     * gives it. Posting a leave card gives the year it covers, which the
     * system never granted when the card's year began before the start.
     *
     * @param  SupportCollection<int, Employee>  $employees
     */
    public function grantYear(SupportCollection $employees, int $year): int
    {
        return $this->postYearlyGrant(Collection::make($employees->all()), $year);
    }

    /**
     * Takes back the year's forced leave and lapse of these employees, so
     * they can be posted again from what changed.
     *
     * @param  SupportCollection<int, Employee>  $employees
     */
    public function clearYearEnd(SupportCollection $employees, int $year): void
    {
        LeaveLedgerEntry::query()
            ->whereIn('employee_id', $employees->pluck('id')->all())
            ->whereIn('kind', [LedgerKind::ForcedLeave, LedgerKind::Lapse])
            ->where('period', (string) $year)
            ->delete();
    }

    /**
     * Posts the year's forced leave and lapse again for these employees,
     * when the year is closed: a leave card typed or a leave filed after 31
     * December changes the VL taken and the SPL and Wellness left.
     *
     * @param  SupportCollection<int, Employee>  $employees
     */
    public function repostYearEnd(SupportCollection $employees, int $year): int
    {
        if (! $this->isYearClosed($year)) {
            return 0;
        }

        $this->clearYearEnd($employees, $year);

        return $this->postYearEnd(Collection::make($employees->all()), $year);
    }

    /** The month after the last credited one, never before the start. */
    private function firstUnpostedMonth(CarbonImmutable $start): CarbonImmutable
    {
        $last = LeaveLedgerEntry::query()->where('kind', LedgerKind::MonthlyCredit)->max('period');

        return $last === null
            ? $start->startOfMonth()
            : CarbonImmutable::createFromFormat('!Y-m', $last)->addMonth()->max($start->startOfMonth());
    }

    /** A grant for year G is posted with year G − 1's end, so G is the first open year. */
    private function firstOpenYear(CarbonImmutable $start): int
    {
        $last = LeaveLedgerEntry::query()->where('kind', LedgerKind::YearlyGrant)->max('period');

        return $last === null ? $start->year : max((int) $last, $start->year);
    }

    /**
     * Forced leave and the lapse, dated 31 December and read from the
     * balances on that date, whichever day the run happens.
     *
     * @param  Collection<int, Employee>  $employees
     */
    private function postYearEnd(Collection $employees, int $year): int
    {
        $lastDay = CarbonImmutable::create($year, 12, 31);
        $balances = $this->balancesOn($lastDay);
        $taken = $this->vlTakenIn($year);
        $period = (string) $year;
        $rows = [];

        foreach ($employees as $employee) {
            if (! $this->earnsOn($employee, $lastDay)) {
                continue;
            }

            $vacation = $balances[$employee->id][LeaveType::Vacation->value] ?? '0';
            $shortfall = bcsub(self::FORCED_LEAVE_DAYS, $taken[$employee->id] ?? '0', 3);

            if (bccomp($vacation, self::FORCED_LEAVE_THRESHOLD, 3) >= 0 && bccomp($shortfall, '0', 3) > 0) {
                $rows[] = $this->row(
                    $employee, LeaveType::Vacation, $lastDay, bcsub('0', $shortfall, 3),
                    LedgerKind::ForcedLeave, $period, "forced:{$employee->id}:{$year}",
                );
            }

            foreach ([LeaveType::SpecialPrivilege, LeaveType::Wellness] as $type) {
                $remaining = $balances[$employee->id][$type->value] ?? '0';

                if (bccomp($remaining, '0', 3) > 0) {
                    $rows[] = $this->row(
                        $employee, $type, $lastDay, bcsub('0', $remaining, 3),
                        LedgerKind::Lapse, $period, "lapse:{$employee->id}:{$type->value}:{$year}",
                    );
                }
            }
        }

        return $this->insert($rows);
    }

    /** @param  Collection<int, Employee>  $employees */
    private function postYearlyGrant(Collection $employees, int $year): int
    {
        $firstDay = CarbonImmutable::create($year, 1, 1);
        $rows = [];

        foreach ($employees as $employee) {
            if (! $this->earnsOn($employee, $firstDay)) {
                continue;
            }

            foreach (self::YEARLY_GRANT as $code => $days) {
                $rows[] = $this->row(
                    $employee, LeaveType::from($code), $firstDay, $days,
                    LedgerKind::YearlyGrant, (string) $year, "grant:{$employee->id}:{$code}:{$year}",
                );
            }
        }

        return $this->insert($rows);
    }

    /**
     * Every employee's balances on a date, in one query.
     *
     * @return array<int, array<string, string>> employee id → leave type code → days
     */
    private function balancesOn(CarbonImmutable $date): array
    {
        $balances = [];

        $totals = LeaveLedgerEntry::query()
            ->whereDate('posted_on', '<=', $date)
            ->selectRaw('employee_id, leave_type, sum(days) as total')
            ->groupBy('employee_id', 'leave_type')
            ->toBase()
            ->get();

        foreach ($totals as $total) {
            $balances[$total->employee_id][$total->leave_type] = number_format((float) $total->total, 3, '.', '');
        }

        return $balances;
    }

    /**
     * The VL days each employee took in the year, toward the five: the VL
     * drawn by VL and forced-leave applications that start in the year and
     * are not cancelled, plus the opening FL row (the days taken before the
     * system started), plus the VL, FL and EL HR typed on posted leave cards,
     * less what those cards give back.
     *
     * @return array<int, string> employee id → days
     */
    private function vlTakenIn(int $year): array
    {
        $carded = LeaveCardLine::query()
            ->join('leave_cards', 'leave_cards.id', '=', 'leave_card_lines.leave_card_id')
            ->whereNotNull('leave_cards.posted_at')
            ->whereIn('leave_card_lines.kind', [CardLineKind::Leave, CardLineKind::Returned])
            ->whereIn('leave_card_lines.leave_type', [LeaveType::Vacation, LeaveType::Forced, LeaveType::Emergency])
            ->whereYear('leave_card_lines.posted_on', $year)
            ->selectRaw('leave_cards.employee_id, sum(leave_card_lines.vl_with_pay - leave_card_lines.vl_earned) as total')
            ->groupBy('leave_cards.employee_id')
            ->toBase()
            ->pluck('total', 'employee_id');

        $openings = LeaveLedgerEntry::query()
            ->where('kind', LedgerKind::Opening)
            ->where('leave_type', LeaveType::Forced)
            ->whereYear('posted_on', $year)
            ->selectRaw('employee_id, sum(days) as total')
            ->groupBy('employee_id')
            ->toBase()
            ->pluck('total', 'employee_id');

        $drawn = LeaveLedgerEntry::query()
            ->join('leave_applications', 'leave_applications.id', '=', 'leave_ledger_entries.leave_application_id')
            ->where('leave_ledger_entries.kind', LedgerKind::Application)
            ->where('leave_ledger_entries.leave_type', LeaveType::Vacation)
            ->whereIn('leave_applications.leave_type', [LeaveType::Vacation, LeaveType::Forced, LeaveType::Emergency])
            ->whereIn('leave_applications.status', LeaveApplicationStatus::standing())
            ->whereYear('leave_applications.date_from', $year)
            ->selectRaw('leave_ledger_entries.employee_id, sum(leave_ledger_entries.days) as total')
            ->groupBy('leave_ledger_entries.employee_id')
            ->toBase()
            ->pluck('total', 'employee_id');

        $taken = [];

        foreach ($openings as $employeeId => $total) {
            $taken[$employeeId] = number_format((float) $total, 3, '.', '');
        }

        // Application rows are negative: the days drawn.
        foreach ($drawn as $employeeId => $total) {
            $taken[$employeeId] = bcsub($taken[$employeeId] ?? '0', number_format((float) $total, 3, '.', ''), 3);
        }

        foreach ($carded as $employeeId => $total) {
            $taken[$employeeId] = bcadd($taken[$employeeId] ?? '0', number_format((float) $total, 3, '.', ''), 3);
        }

        return $taken;
    }

    /**
     * Each employee's days without pay dated in the month, from applications
     * that stand (not cancelled or disapproved), read from their breakdowns,
     * and from the WOP columns of posted leave card lines dated in it.
     *
     * @return array<int, string> employee id → days
     */
    public function daysWithoutPayIn(CarbonImmutable $month, ?int $employeeId = null): array
    {
        $prefix = $month->format('Y-m');
        $totals = [];

        $applications = LeaveApplication::query()
            ->whereIn('status', LeaveApplicationStatus::standing())
            ->where('days_without_pay', '>', 0)
            ->whereDate('date_from', '<=', $month->endOfMonth())
            ->whereDate('date_to', '>=', $month->startOfMonth())
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->get(['employee_id', 'breakdown']);

        foreach ($applications as $application) {
            foreach ($application->breakdown as $date => $day) {
                if (str_starts_with($date, $prefix)) {
                    $totals[$application->employee_id] = bcadd($totals[$application->employee_id] ?? '0', $day['without_pay'], 3);
                }
            }
        }

        $carded = LeaveCardLine::query()
            ->join('leave_cards', 'leave_cards.id', '=', 'leave_card_lines.leave_card_id')
            ->whereNotNull('leave_cards.posted_at')
            ->whereDate('leave_card_lines.posted_on', '>=', $month->startOfMonth())
            ->whereDate('leave_card_lines.posted_on', '<=', $month->endOfMonth())
            ->when($employeeId !== null, fn ($query) => $query->where('leave_cards.employee_id', $employeeId))
            ->selectRaw('leave_cards.employee_id, sum(leave_card_lines.vl_without_pay + leave_card_lines.sl_without_pay) as total')
            ->groupBy('leave_cards.employee_id')
            ->toBase()
            ->pluck('total', 'employee_id');

        foreach ($carded as $id => $total) {
            if ((float) $total > 0) {
                $totals[$id] = bcadd($totals[$id] ?? '0', number_format((float) $total, 3, '.', ''), 3);
            }
        }

        return $totals;
    }

    /**
     * Posts what an application's days without pay change in months already
     * credited, as a correction row for VL and SL dated today: the month's
     * credit with them, less the credit without them, on the same days of
     * service. Only that change is posted, so a hire or separation date
     * entered since does not re-judge the month, and a cancellation reverses
     * its filing's correction. Months not credited yet take the days without
     * pay when they are posted; a month the employee was not credited stays
     * that way, since who earns is judged when a period is posted.
     *
     * Call it after the application is saved (filed or changed) or marked
     * cancelled or disapproved; for a change, pass the breakdown it had
     * before, so only the difference is posted.
     *
     * @param  array<string, array{without_pay: string}>  $before
     * @return int the number of rows inserted
     */
    public function correctCredits(LeaveApplication $application, array $before = []): int
    {
        $employee = $application->employee;
        $givenBack = ! $application->status->stands();
        $changes = [];

        foreach ($application->breakdown as $date => $day) {
            if (bccomp($day['without_pay'], '0', 3) > 0) {
                $period = substr($date, 0, 7);
                $changes[$period] = bcadd($changes[$period] ?? '0', $givenBack ? bcsub('0', $day['without_pay'], 3) : $day['without_pay'], 3);
            }
        }

        foreach ($before as $date => $day) {
            if (bccomp($day['without_pay'], '0', 3) > 0) {
                $period = substr($date, 0, 7);
                $changes[$period] = bcsub($changes[$period] ?? '0', $day['without_pay'], 3);
            }
        }

        $rows = [];

        foreach ($changes as $period => $change) {
            $month = CarbonImmutable::createFromFormat('!Y-m', $period);
            $rows = [...$rows, ...$this->correction($employee, $month, $change, "Correction for {$month->format('F Y')}, leave #{$application->id}")];
        }

        return $this->insert($rows);
    }

    /**
     * Posts what a DTR's days without pay change in its month's credit, as
     * correctCredits() does for leave (HR, 2026-12-01): $change is what its
     * Final took below zero, or the opposite when it is reopened. Call it
     * once the DTR is marked final, or reopened.
     *
     * @return int the number of rows inserted
     */
    public function correctCreditsForDtr(DtrUpload $upload, string $change, string $remarks): int
    {
        return $this->correctCreditsForMonth($upload->employee, $upload->period_start->toImmutable()->startOfMonth(), $change, $remarks);
    }

    /**
     * Posts what a change of $change days without pay in $month makes in
     * its credit, once the change is saved: a DTR's Final, or a leave card's
     * line (final review, 2026-12-21).
     *
     * @return int the number of rows inserted
     */
    public function correctCreditsForMonth(Employee $employee, CarbonImmutable $month, string $change, string $remarks): int
    {
        return $this->insert($this->correction($employee, $month, $change, $remarks));
    }

    /**
     * The VL and SL rows that set a credited month right after its days
     * without pay changed by $change: the credit with them, less the credit
     * without the change, on the same days of service. None when the month
     * is not credited yet (its posting takes the days in) or nothing changes.
     *
     * @return list<array<string, mixed>>
     */
    private function correction(Employee $employee, CarbonImmutable $month, string $change, string $remarks): array
    {
        $period = $month->format('Y-m');
        $credited = LeaveLedgerEntry::query()
            ->whereBelongsTo($employee)
            ->where('leave_type', LeaveType::Vacation)
            ->where('period', $period)
            ->where('kind', LedgerKind::MonthlyCredit)
            ->exists();

        if (! $credited || bccomp($change, '0', 3) === 0) {
            return [];
        }

        $serviceDays = $this->serviceDays($employee, $month);
        $withoutPay = $this->creditDaysWithoutPay($month, $employee->id)[$employee->id] ?? '0';
        $difference = bcsub(self::creditFor($serviceDays, $withoutPay), self::creditFor($serviceDays, bcsub($withoutPay, $change, 3)), 3);

        if (bccomp($difference, '0', 3) === 0) {
            return [];
        }

        return array_map(
            fn (LeaveType $type): array => $this->row($employee, $type, CarbonImmutable::today(), $difference, LedgerKind::CreditCorrection, $period, null, $remarks),
            [LeaveType::Vacation, LeaveType::Sick],
        );
    }

    /**
     * The days without pay that lower a month's credit: leave filed without
     * pay, and what the month's final DTRs took below zero (HR, 2026-12-01).
     *
     * @return array<int, string> employee id → days
     */
    private function creditDaysWithoutPay(CarbonImmutable $month, ?int $employeeId = null): array
    {
        $totals = $this->daysWithoutPayIn($month, $employeeId);

        $finals = DtrUpload::query()
            ->whereNotNull('finalized_at')
            ->whereDate('period_start', '>=', $month->startOfMonth())
            ->whereDate('period_start', '<=', $month->endOfMonth())
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->get();

        $withoutPay = app(DtrDeduction::class)->withoutPayMany($finals);

        foreach ($finals as $upload) {
            $days = $withoutPay[$upload->id];

            if (bccomp($days, '0', 3) > 0) {
                $totals[$upload->employee_id] = bcadd($totals[$upload->employee_id] ?? '0', $days, 3);
            }
        }

        return $totals;
    }

    private function earnsOn(Employee $employee, CarbonImmutable $date): bool
    {
        return ($employee->date_hired === null || $employee->date_hired->lessThanOrEqualTo($date))
            && ($employee->date_separated === null || $employee->date_separated->greaterThanOrEqualTo($date));
    }

    /** @param  Collection<int, Employee>  $employees */
    private function postMonthlyCredits(Collection $employees, CarbonImmutable $month): int
    {
        $period = $month->format('Y-m');
        $withoutPay = $this->creditDaysWithoutPay($month);
        $rows = [];

        foreach ($employees as $employee) {
            $serviceDays = $this->serviceDays($employee, $month);

            if ($serviceDays === 0) {
                continue;
            }

            $credit = self::creditFor($serviceDays, $withoutPay[$employee->id] ?? '0');

            foreach ([LeaveType::Vacation, LeaveType::Sick] as $type) {
                $rows[] = $this->row(
                    $employee, $type, $month->endOfMonth()->startOfDay(), $credit,
                    LedgerKind::MonthlyCredit, $period, "credit:{$employee->id}:{$type->value}:{$period}",
                );
            }
        }

        return $this->insert($rows);
    }

    /**
     * 30 for a whole month, otherwise the calendar days employed in it, at
     * most 30; 0 when the employee was not employed in it at all.
     */
    private function serviceDays(Employee $employee, CarbonImmutable $month): int
    {
        $first = $month->startOfMonth();
        $last = $month->endOfMonth()->startOfDay();
        $from = $employee->date_hired?->greaterThan($first) ? $employee->date_hired : $first;
        $to = $employee->date_separated?->lessThan($last) ? $employee->date_separated : $last;

        if ($from->greaterThan($to)) {
            return 0;
        }

        if ($from->equalTo($first) && $to->equalTo($last)) {
            return 30;
        }

        return min(30, (int) $from->diffInDays($to) + 1);
    }

    /**
     * Everyone who could earn: the date checks happen per month, against
     * each hire and separation date.
     *
     * @return Collection<int, Employee>
     */
    private function employees(): Collection
    {
        $earning = array_filter(EmploymentStatus::cases(), fn (EmploymentStatus $status): bool => $status->earnsLeaveCredits());

        return Employee::query()
            ->whereIn('employment_status', $earning)
            ->where('is_active', true)
            ->get(['id', 'date_hired', 'date_separated']);
    }

    /** @return array<string, mixed> */
    private function row(Employee $employee, LeaveType $type, CarbonImmutable $postedOn, string $days, LedgerKind $kind, string $period, ?string $key, ?string $remarks = null): array
    {
        $now = now();

        return [
            'employee_id' => $employee->id,
            'leave_type' => $type->value,
            'posted_on' => $postedOn->toDateString(),
            'days' => $days,
            'kind' => $kind->value,
            'period' => $period,
            'posting_key' => $key,
            'remarks' => $remarks,
            'created_by_user_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Without the model, so the activity log stays HR's, and ignoring rows
     * whose posting key is already taken.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function insert(array $rows): int
    {
        return collect($rows)
            ->chunk(200)
            ->sum(fn ($chunk): int => LeaveLedgerEntry::query()->insertOrIgnore($chunk->values()->all()));
    }
}
