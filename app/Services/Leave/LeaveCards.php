<?php

namespace App\Services\Leave;

use App\Enums\CardLineKind;
use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Filament\Resources\DtrUploads\Schemas\DtrUploadInfolist;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use App\Services\Attendance\CscConversion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * HR's leave card typed by hand (HR, 2026-12-18): adding, changing and
 * removing lines, and posting a first card. A draft's lines move no
 * balance; posting turns them into ledger rows and replaces the opening
 * typed on the Opening Balances page. From then on, a line counts the
 * moment it is saved.
 *
 * From the start date the system writes EARNED LEAVE and T/U itself and
 * leave needs its dates for the DTR, so a card takes those lines only for
 * the months before it: nothing is counted twice.
 */
final class LeaveCards
{
    /** The six amount columns, as HRM-41 orders them. */
    public const array AMOUNTS = ['vl_earned', 'vl_with_pay', 'vl_without_pay', 'sl_earned', 'sl_with_pay', 'sl_without_pay'];

    /** Up to three digits and three decimals, never negative. */
    private const string DAYS = '/^\d{1,3}(\.\d{1,3})?\z/';

    /** Days-hours-minutes as the card writes them: "0-5-40". */
    public const string DHM = '/^(\d{1,3})-(\d{1,2})-(\d{1,2})\z/';

    public function __construct(private LeaveLedger $ledger, private LeavePosting $posting, private DtrDeduction $deduction) {}

    /**
     * Adds a line to the employee's card for the year, making the card when
     * it is the first line: a draft when the employee has no posted card.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException keyed by the field at fault
     */
    public function addLine(Employee $employee, int $year, array $data): LeaveCardLine
    {
        return DB::transaction(function () use ($employee, $year, $data): LeaveCardLine {
            Employee::query()->whereKey($employee->getKey())->lockForUpdate()->first();

            $card = $this->cardFor($employee, $year);
            $fields = $this->fields($card, $data, null);
            $dtrs = $card->isDraft() ? [] : $this->finalDtrsWithoutPay($card->employee_id);
            $line = $card->lines()->create([...$fields, 'created_by_user_id' => auth()->id()]);

            if (! $card->isDraft()) {
                $this->write($line);
                $this->afterChange($card, ['VL' => '0', 'SL' => '0'], self::nets($line), $dtrs, self::withoutPayByMonth([$line]));
            }

            return $line;
        });
    }

    /**
     * @param  array<string, mixed>  $data  as for addLine()
     *
     * @throws ValidationException keyed by the field at fault
     */
    public function updateLine(LeaveCardLine $line, array $data): void
    {
        DB::transaction(function () use ($line, $data): void {
            [$line, $card] = $this->lockedLine($line);
            $before = self::nets($line);
            $withoutPayBefore = self::withoutPayByMonth([$line]);
            $dtrs = $card->isDraft() ? [] : $this->finalDtrsWithoutPay($card->employee_id);
            $line->update($this->fields($card, $data, $line));

            if (! $card->isDraft()) {
                $this->write($line);
                $this->afterChange($card, $before, self::nets($line), $dtrs, self::withoutPayByMonth([$line], $withoutPayBefore));
            }
        });
    }

    /** @throws ValidationException when the line is a posted card's opening, or VL or SL would go below zero */
    public function deleteLine(LeaveCardLine $line): void
    {
        DB::transaction(function () use ($line): void {
            [$line, $card] = $this->lockedLine($line);

            if ($line->kind === CardLineKind::Opening && ! $card->isDraft()) {
                throw ValidationException::withMessages(['kind' => 'The opening stays; edit it instead.']);
            }

            $before = self::nets($line);
            $dtrs = $card->isDraft() ? [] : $this->finalDtrsWithoutPay($card->employee_id);
            $line->delete();

            if (! $card->isDraft()) {
                $this->afterChange($card, $before, ['VL' => '0', 'SL' => '0'], $dtrs, self::withoutPayByMonth([], self::withoutPayByMonth([$line])));
            }
        });
    }

    /**
     * Makes a draft count: its lines become ledger rows, the employee's
     * opening from the Opening Balances page (and its corrections) goes,
     * and the year's SPL and Wellness grant is given. A balance below zero
     * does not stop it: the card is the truth (HR, 2026-12-18).
     *
     * @throws ValidationException when the card is posted already or has no single opening
     */
    public function post(LeaveCard $card): void
    {
        DB::transaction(function () use ($card): void {
            // The employee first, as every line change locks it: a line saved while the card is posted is never left out.
            Employee::query()->whereKey($card->employee_id)->lockForUpdate()->first();
            $card->refresh();

            if (! $card->isDraft()) {
                throw ValidationException::withMessages(['card' => 'This card is posted already.']);
            }

            $dtrs = $this->finalDtrsWithoutPay($card->employee_id);

            $lines = $card->lines()->get();

            if ($lines->where('kind', CardLineKind::Opening)->count() !== 1) {
                throw ValidationException::withMessages(['opening' => 'Type the opening balance first.']);
            }

            LeaveLedgerEntry::query()
                ->where('employee_id', $card->employee_id)
                ->where(fn ($query) => $query
                    ->where(fn ($opening) => $opening->where('kind', LedgerKind::Opening)->whereNull('leave_card_line_id'))
                    ->orWhere('posting_key', 'like', "opening-fix:{$card->employee_id}:%"))
                ->delete();

            foreach ($lines as $line) {
                $this->write($line);
            }

            // Not through the model: one entry in the log says it, below.
            LeaveCard::query()->whereKey($card->getKey())->update(['posted_at' => now(), 'posted_by_user_id' => auth()->id()]);
            $card->refresh();

            $employees = collect([$card->employee]);
            $this->posting->grantYear($employees, $card->year);
            $this->posting->repostYearEnd($employees, $card->year);
            $this->correctDtrCredits($card->employee_id, $dtrs);
            $this->correctMonthCredits($card, self::withoutPayByMonth($lines->all()));

            activity()->performedOn($card)->event('posted')->log("Posted the {$card->year} leave card");
        });
    }

    /** "0-5-40" as days, by the CSC table: each hour 0.125 and the minutes from the table. */
    public static function days(string $dhm): string
    {
        preg_match(self::DHM, trim($dhm), $parts);

        return CscConversion::days((int) $parts[1] * 480 + (int) $parts[2] * 60 + (int) $parts[3]);
    }

    /** Days back as days-hours-minutes of eight-hour days: "2.500" is "2-4-0". */
    public static function dhm(string $days): string
    {
        $minutes = (int) round((float) $days * 480);

        return intdiv($minutes, 480).'-'.intdiv($minutes % 480, 60).'-'.($minutes % 60);
    }

    /** The Particulars as HR writes them on paper, for a line of the year's card. */
    public static function particulars(CardLineKind $kind, ?LeaveType $type, string $days, ?string $text, int $year): string
    {
        $dhm = self::dhm($days);

        return match ($kind) {
            CardLineKind::Opening => 'Balance as of 12/31/'.($year - 1),
            CardLineKind::Earned => 'EARNED LEAVE',
            CardLineKind::Tardiness => "{$dhm} T/U",
            CardLineKind::Leave => "{$dhm} {$type?->value}",
            CardLineKind::Returned => "RETURNED {$dhm} {$type?->value}",
            CardLineKind::Monetization => "{$dhm} MONETIZATION",
            CardLineKind::Other => trim((string) $text),
        };
    }

    /**
     * The amount HR would write for a line, which HR may change: T/U,
     * monetization and VL, FL or EL leave under VL W/P, SL leave under SL
     * W/P, and a return under Earned.
     *
     * @return array<string, string> column → days
     */
    public static function fill(CardLineKind $kind, ?LeaveType $type, string $days): array
    {
        $balance = match ($type) {
            LeaveType::Vacation, LeaveType::Forced, LeaveType::Emergency => 'vl',
            LeaveType::Sick => 'sl',
            default => null,
        };

        return match (true) {
            in_array($kind, [CardLineKind::Tardiness, CardLineKind::Monetization], true) => ['vl_with_pay' => $days],
            $kind === CardLineKind::Leave && $balance !== null => ["{$balance}_with_pay" => $days],
            $kind === CardLineKind::Returned && $balance !== null => ["{$balance}_earned" => $days],
            default => [],
        };
    }

    /**
     * The employee's card for the year, made when missing. Only one card is
     * a draft at a time: the first, which HR posts before any other year.
     */
    private function cardFor(Employee $employee, int $year): LeaveCard
    {
        if (! $employee->is_active || ! $employee->employment_status?->earnsLeaveCredits()) {
            throw ValidationException::withMessages(['employee_id' => "{$employee->full_name} earns no leave credits."]);
        }

        // The first card's opening is the balance on the last day of the year before it: an earlier year is in it already.
        $firstYear = $employee->leaveCards()->min('year');

        if ($firstYear !== null && $year < $firstYear) {
            throw ValidationException::withMessages(['posted_on' => "The {$firstYear} card's opening holds {$year} already."]);
        }

        // Posting grants the year, and the year end reads the latest grant: next year's card would stop this year's end for everyone.
        if ($year > today()->year) {
            throw ValidationException::withMessages(['posted_on' => "The {$year} card opens in {$year}."]);
        }

        $draft = LeaveCard::draftFor($employee);

        if ($draft !== null && $draft->year !== $year) {
            throw ValidationException::withMessages(['posted_on' => "Post the {$draft->year} card first."]);
        }

        if ($draft !== null) {
            return $draft;
        }

        $posted = $employee->leaveCards()->whereNotNull('posted_at')->exists();

        return $employee->leaveCards()->firstOrCreate(['year' => $year], ['posted_at' => $posted ? now() : null]);
    }

    /**
     * The line's columns from what HR typed, checked.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(LeaveCard $card, array $data, ?LeaveCardLine $line): array
    {
        $kind = $data['kind'] instanceof CardLineKind ? $data['kind'] : CardLineKind::tryFrom((string) ($data['kind'] ?? ''));

        if ($kind === null) {
            throw ValidationException::withMessages(['kind' => 'Choose the kind of line.']);
        }

        if ($line?->kind === CardLineKind::Opening) {
            $kind = CardLineKind::Opening;
        } elseif ($kind === CardLineKind::Opening) {
            $this->refuseOpening($card);
        }

        $type = null;

        if (in_array($kind, [CardLineKind::Leave, CardLineKind::Returned], true)) {
            $type = ($data['leave_type'] ?? null) instanceof LeaveType ? $data['leave_type'] : LeaveType::tryFrom((string) ($data['leave_type'] ?? ''));

            if ($type === null) {
                throw ValidationException::withMessages(['leave_type' => 'Choose the leave type.']);
            }
        }

        $days = '0.000';

        if (! in_array($kind, [CardLineKind::Opening, CardLineKind::Earned, CardLineKind::Other], true)) {
            if (preg_match(self::DHM, trim((string) ($data['dhm'] ?? ''))) !== 1) {
                throw ValidationException::withMessages(['dhm' => 'Type the days, hours and minutes as 0-5-40.']);
            }

            $days = self::days((string) $data['dhm']);
        }

        $postedOn = $kind === CardLineKind::Opening
            ? CarbonImmutable::create($card->year - 1, 12, 31)
            : $this->postedOn($card, $data['posted_on'] ?? null);

        $month = $kind === CardLineKind::Tardiness ? $this->month($data['month'] ?? null) : null;
        $this->refuseWhatTheSystemWrites($kind, $postedOn, $month);

        $text = trim((string) ($data['particulars'] ?? ''));

        if ($kind === CardLineKind::Other) {
            if ($text === '' || mb_strlen($text) > 120) {
                throw ValidationException::withMessages(['particulars' => 'Type the Particulars, up to 120 characters.']);
            }

            if (preg_match('/earned|t\/u/i', $text) === 1) {
                throw ValidationException::withMessages(['particulars' => 'Use the type for EARNED LEAVE or T/U.']);
            }
        }

        $remarks = trim((string) ($data['remarks'] ?? ''));

        if (mb_strlen($remarks) > 255) {
            throw ValidationException::withMessages(['remarks' => 'Keep the remarks under 255 characters.']);
        }

        $fields = [
            'kind' => $kind,
            'leave_type' => $type,
            'days' => $days,
            'month' => $month,
            'posted_on' => $postedOn,
            'particulars' => self::particulars($kind, $type, $days, $text, $card->year),
            'remarks' => $remarks === '' ? null : $remarks,
        ];

        foreach (self::AMOUNTS as $column) {
            $typed = trim((string) ($data[$column] ?? ''));

            if ($typed !== '' && preg_match(self::DAYS, $typed) !== 1) {
                throw ValidationException::withMessages([$column => 'Type days with up to three decimals, like 1.250.']);
            }

            $fields[$column] = $typed === '' ? '0.000' : bcadd($typed, '0', 3);
        }

        return $fields;
    }

    private function refuseOpening(LeaveCard $card): void
    {
        if (! $card->isDraft()) {
            throw ValidationException::withMessages(['kind' => 'An opening balance goes on a draft card only.']);
        }

        if ($card->lines()->where('kind', CardLineKind::Opening)->exists()) {
            throw ValidationException::withMessages(['kind' => 'This card has its opening balance already.']);
        }
    }

    private function postedOn(LeaveCard $card, mixed $value): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::parse($value)->startOfDay();
        } catch (Throwable) {
            $date = null;
        }

        if ($value === null || $value === '' || $date === null || $date->year !== $card->year) {
            throw ValidationException::withMessages(['posted_on' => "Pick a date in {$card->year}."]);
        }

        return $date;
    }

    private function month(mixed $value): string
    {
        $month = trim((string) $value);

        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $month) !== 1) {
            throw ValidationException::withMessages(['month' => 'Pick the month the T/U is for.']);
        }

        return $month;
    }

    /** EARNED LEAVE, T/U and leave from the start are the system's (HR, 2026-12-18). */
    private function refuseWhatTheSystemWrites(CardLineKind $kind, CarbonImmutable $postedOn, ?string $month): void
    {
        $start = LeavePosting::configuredStart();

        if ($start === null) {
            return;
        }

        $from = $start->format('F Y');

        if ($kind === CardLineKind::Earned && $postedOn->greaterThanOrEqualTo($start)) {
            throw ValidationException::withMessages(['posted_on' => "The system writes EARNED LEAVE from {$from}."]);
        }

        if ($kind === CardLineKind::Tardiness && $month >= $start->format('Y-m')) {
            throw ValidationException::withMessages(['month' => "The system writes T/U from {$from}, from the DTR."]);
        }

        if ($kind === CardLineKind::Leave && $postedOn->greaterThanOrEqualTo($start)) {
            throw ValidationException::withMessages(['posted_on' => "File leave from {$from} on as a leave application, so the DTR sees its dates."]);
        }
    }

    /** Replaces the line's ledger rows with the rows its columns make now. */
    private function write(LeaveCardLine $line): void
    {
        $line->ledgerEntries()->delete();
        $employeeId = $line->card->employee_id;
        $now = now();
        $row = fn (LeaveType $type, string $days, LedgerKind $kind, ?string $key = null): array => [
            'employee_id' => $employeeId,
            'leave_type' => $type->value,
            'posted_on' => $line->posted_on->toDateString(),
            'days' => $days,
            'kind' => $kind->value,
            'period' => null,
            'posting_key' => $key,
            'leave_card_line_id' => $line->id,
            'remarks' => $line->particulars,
            'created_by_user_id' => auth()->id(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $rows = [];

        if ($line->kind === CardLineKind::Opening) {
            $rows[] = $row(LeaveType::Vacation, $line->vl_earned, LedgerKind::Opening, "opening:{$employeeId}:VL");
            $rows[] = $row(LeaveType::Sick, $line->sl_earned, LedgerKind::Opening, "opening:{$employeeId}:SL");
        } else {
            foreach (self::nets($line) as $code => $net) {
                if (bccomp($net, '0', 3) !== 0) {
                    $rows[] = $row(LeaveType::from($code), $net, LedgerKind::LeaveCard);
                }
            }

            // SPL and Wellness have no column on the card: the Particulars days move them.
            if (in_array($line->leave_type, [LeaveType::SpecialPrivilege, LeaveType::Wellness], true) && bccomp($line->days, '0', 3) !== 0) {
                $days = $line->kind === CardLineKind::Returned ? $line->days : bcsub('0', $line->days, 3);
                $rows[] = $row($line->leave_type, $days, LedgerKind::LeaveCard);
            }
        }

        LeaveLedgerEntry::query()->insert($rows);
    }

    /**
     * What a line adds to VL and SL: Earned less W/P (the opening's balances
     * are typed under Earned).
     *
     * @return array{VL: string, SL: string}
     */
    private static function nets(LeaveCardLine $line): array
    {
        return [
            'VL' => bcsub($line->vl_earned, $line->vl_with_pay, 3),
            'SL' => bcsub($line->sl_earned, $line->sl_with_pay, 3),
        ];
    }

    /**
     * Refuses a change that lowers VL or SL below zero, as an adjustment
     * would be, then posts the year end again when the year is closed.
     *
     * @param  array{VL: string, SL: string}  $before
     * @param  array{VL: string, SL: string}  $after
     * @param  array<int, string>  $dtrs  each final DTR's days without pay before the change
     * @param  array<string, string>  $withoutPay  month → change in the line's days without pay
     */
    private function afterChange(LeaveCard $card, array $before, array $after, array $dtrs, array $withoutPay): void
    {
        $balances = $this->ledger->balances($card->employee);

        foreach (['VL' => 'vl_with_pay', 'SL' => 'sl_with_pay'] as $code => $field) {
            if (bccomp($after[$code], $before[$code], 3) < 0 && bccomp($balances[$code], '0', 3) < 0) {
                throw ValidationException::withMessages([$field => "{$code} would go below zero. Put the days over the balance under WOP."]);
            }
        }

        $this->posting->repostYearEnd(collect([$card->employee]), $card->year);
        $this->correctDtrCredits($card->employee_id, $dtrs);
        $this->correctMonthCredits($card, $withoutPay);
    }

    /**
     * Each month's days without pay on these lines (W/O P under VL and SL),
     * less $less: a change, for correcting the months' credits.
     *
     * @param  list<LeaveCardLine>  $lines
     * @param  array<string, string>  $less  month → days
     * @return array<string, string> month (Y-m) → days
     */
    private static function withoutPayByMonth(array $lines, array $less = []): array
    {
        $months = [];

        foreach ($lines as $line) {
            $month = $line->posted_on->format('Y-m');
            $months[$month] = bcadd($months[$month] ?? '0', bcadd($line->vl_without_pay, $line->sl_without_pay, 3), 3);
        }

        foreach ($less as $month => $days) {
            $months[$month] = bcsub($months[$month] ?? '0', $days, 3);
        }

        return $months;
    }

    /**
     * Sets right the credit of each credited month whose days without pay
     * a line changed, as a leave application's do (final review, 2026-12-21).
     *
     * @param  array<string, string>  $withoutPay  month (Y-m) → change in days
     */
    private function correctMonthCredits(LeaveCard $card, array $withoutPay): void
    {
        foreach ($withoutPay as $period => $change) {
            if (bccomp($change, '0', 3) !== 0) {
                $month = CarbonImmutable::createFromFormat('!Y-m', $period);
                $this->posting->correctCreditsForMonth($card->employee, $month, $change, "Correction for {$month->format('F Y')}, leave card");
            }
        }
    }

    /**
     * The line and its card read again under the employee's lock, so a card
     * posted meanwhile is seen as posted.
     *
     * @return array{LeaveCardLine, LeaveCard}
     */
    private function lockedLine(LeaveCardLine $line): array
    {
        $employeeId = LeaveCard::query()->whereKey($line->leave_card_id)->value('employee_id');
        Employee::query()->whereKey($employeeId)->lockForUpdate()->first();
        $line = LeaveCardLine::query()->with('card.employee')->findOrFail($line->getKey());

        return [$line, $line->card];
    }

    /**
     * Each final DTR's days without pay. Card rows count by date, so a line
     * dated before a Final changes what that Final took below zero.
     *
     * @return array<int, string> DTR id → days
     */
    private function finalDtrsWithoutPay(int $employeeId): array
    {
        return $this->deduction->withoutPayMany(DtrUpload::query()->where('employee_id', $employeeId)->whereNotNull('finalized_at')->get());
    }

    /**
     * Sets right the credit of each month whose final DTR's days without pay
     * the change moved, as marking it final does (final review, 2026-12-18).
     *
     * @param  array<int, string>  $before  from finalDtrsWithoutPay() before the change
     */
    private function correctDtrCredits(int $employeeId, array $before): void
    {
        foreach ($this->finalDtrsWithoutPay($employeeId) as $uploadId => $days) {
            $change = bcsub($days, $before[$uploadId] ?? '0.000', 3);

            if (bccomp($change, '0', 3) !== 0) {
                $upload = DtrUpload::query()->findOrFail($uploadId);
                $this->posting->correctCreditsForDtr($upload, $change, DtrUploadInfolist::month($upload).' DTR: days without pay after the leave card changed');
            }
        }
    }
}
