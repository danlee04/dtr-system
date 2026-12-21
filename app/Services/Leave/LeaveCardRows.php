<?php

namespace App\Services\Leave;

use App\Enums\CardLineKind;
use App\Enums\LeaveApplicationStatus;
use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * The leave card of one employee and year, as HRM-41 lays it out: HR's typed
 * lines and the system's own ledger rows (credits, leave applications, DTR
 * deductions, grants) in date order, with running VL and SL balances. The
 * last balances are the ledger's; a draft shows what posting it will make.
 */
final class LeaveCardRows
{
    public function __construct(private LeaveLedger $ledger, private DtrDeduction $deduction) {}

    /** @return array{card: ?LeaveCard, lines: list<CardLineView>, years: list<int>} */
    public function for(Employee $employee, int $year): array
    {
        $card = $employee->leaveCards()->where('year', $year)->with('lines')->first();
        $cardLines = $card === null ? new Collection : $card->lines;
        $cardLineIds = $cardLines->modelKeys();
        $replacesOpening = LeaveCardLine::query()
            ->where('kind', CardLineKind::Opening)
            ->whereHas('card', fn (Builder $query): Builder => $query->whereBelongsTo($employee))
            ->exists();

        // A card's opening replaces the system's (and its corrections) once posted; a draft is about to.
        $rows = $employee->leaveLedgerEntries()->with(['application', 'dtrUpload'])->get()
            ->reject(fn (LeaveLedgerEntry $row): bool => $replacesOpening
                && $row->leave_card_line_id === null
                && ($row->kind === LedgerKind::Opening || str_starts_with((string) $row->posting_key, 'opening-fix:')));

        // No reopen on the card (HR, 2026-12-18): a reopen gives back what the Finals before it took, so it and they go together.
        $lastReopen = $rows->where('kind', LedgerKind::DtrReopened)->groupBy('dtr_upload_id')->map(fn ($reopens): int => $reopens->max('id'));
        $rows = $rows->reject(fn (LeaveLedgerEntry $row): bool => $row->dtr_upload_id !== null
            && in_array($row->kind, [LedgerKind::DtrReopened, LedgerKind::DtrDeduction], true)
            && $row->id <= ($lastReopen[$row->dtr_upload_id] ?? 0));

        $newYear = CarbonImmutable::create($year, 1, 1);
        $before = $rows->filter(fn (LeaveLedgerEntry $row): bool => $row->posted_on->lessThan($newYear) && ! in_array($row->leave_card_line_id, $cardLineIds, true));
        $balance = ['VL' => self::sum($before, LeaveType::Vacation), 'SL' => self::sum($before, LeaveType::Sick)];

        $entries = [
            ...$cardLines->map(fn (LeaveCardLine $line): array => self::cardEntry($line))->all(),
            ...$this->systemEntries($employee, $rows->filter(fn (LeaveLedgerEntry $row): bool => $row->leave_card_line_id === null && $row->posted_on->year === $year), $year),
        ];

        usort($entries, fn (array $a, array $b): int => [! $a['isOpening'], $a['period']->toDateString(), $a['created']] <=> [! $b['isOpening'], $b['period']->toDateString(), $b['created']]);

        $lines = [];

        foreach ($entries as $entry) {
            foreach (['VL' => 'vl', 'SL' => 'sl'] as $code => $prefix) {
                $balance[$code] = bcadd($balance[$code], bcsub($entry["{$prefix}Earned"], $entry["{$prefix}WithPay"], 3), 3);
            }

            if ($entry['isOpening']) {
                $entry = [...$entry, 'vlEarned' => '0.000', 'slEarned' => '0.000'];
            }

            $lines[] = new CardLineView(
                $entry['line'], $entry['period'], $entry['particulars'],
                $entry['vlEarned'], $entry['vlWithPay'], $balance['VL'], $entry['vlWithoutPay'],
                $entry['slEarned'], $entry['slWithPay'], $balance['SL'], $entry['slWithoutPay'],
                $entry['remarks'], $entry['isOpening'],
            );
        }

        // As a plain collection: an empty Eloquent one would try to merge the years as models.
        $years = $rows->toBase()
            ->reject(fn (LeaveLedgerEntry $row): bool => $row->kind === LedgerKind::Opening && $row->leave_card_line_id !== null)
            ->map(fn (LeaveLedgerEntry $row): int => $row->posted_on->year)
            ->merge($employee->leaveCards()->pluck('year'))
            ->push(today()->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        return ['card' => $card, 'lines' => $lines, 'years' => $years];
    }

    /**
     * What drew on the balance a posted card replaced, when the employee is
     * below zero since: the Final DTRs and standing applications charged
     * before it was posted. HR fixes them (reopen and mark final again, or
     * cancel and file again) so they are charged against the card's balance.
     *
     * @return array{dtrs: Collection<int, DtrUpload>, applications: Collection<int, LeaveApplication>}
     */
    public function oldBalanceSources(LeaveCard $card): array
    {
        $none = ['dtrs' => new Collection, 'applications' => new Collection];

        if ($card->isDraft()) {
            return $none;
        }

        $balances = $this->ledger->balances($card->employee);

        if (bccomp($balances['VL'], '0', 3) >= 0 && bccomp($balances['SL'], '0', 3) >= 0) {
            return $none;
        }

        $drawnBefore = fn (LedgerKind $kind): Closure => fn (Builder $query): Builder => $query
            ->where('kind', $kind)
            ->where('created_at', '<=', $card->posted_at);

        return [
            // Marked final again after the card, a DTR draws on the card's balance: HR has done what the callout asks.
            'dtrs' => DtrUpload::query()
                ->where('employee_id', $card->employee_id)
                ->where('finalized_at', '<=', $card->posted_at)
                ->whereHas('ledgerEntries', $drawnBefore(LedgerKind::DtrDeduction))
                ->orderBy('period_start')
                ->get(),
            'applications' => LeaveApplication::query()
                ->where('employee_id', $card->employee_id)
                ->whereIn('status', LeaveApplicationStatus::standing())
                ->whereHas('ledgerEntries', $drawnBefore(LedgerKind::Application))
                ->orderBy('date_from')
                ->get(),
        ];
    }

    /**
     * A leave application on the leave's own date, as HR's card writes it,
     * though its rows are dated the day it was filed (HR, 2026-12-21). Filed
     * ahead for next year's dates, it stays on the filing day, in the year
     * its rows count.
     */
    private static function period(LeaveLedgerEntry $first, ?LeaveApplication $application): CarbonImmutable
    {
        $postedOn = CarbonImmutable::parse($first->posted_on);

        if ($first->kind !== LedgerKind::Application || $application === null || $application->date_from->year !== $postedOn->year) {
            return $postedOn;
        }

        return CarbonImmutable::parse($application->date_from);
    }

    /** @return array<string, mixed> */
    private static function cardEntry(LeaveCardLine $line): array
    {
        return [
            'line' => $line,
            'period' => $line->posted_on,
            'created' => (string) $line->created_at,
            'particulars' => $line->particulars,
            'vlEarned' => $line->vl_earned,
            'vlWithPay' => $line->vl_with_pay,
            'vlWithoutPay' => $line->vl_without_pay,
            'slEarned' => $line->sl_earned,
            'slWithPay' => $line->sl_with_pay,
            'slWithoutPay' => $line->sl_without_pay,
            'remarks' => (string) $line->remarks,
            'isOpening' => $line->kind === CardLineKind::Opening,
        ];
    }

    /**
     * The system's rows as card lines: one per posting (a credit, an
     * application, a DTR), plus each standing application that drew nothing
     * because all of it is without pay.
     *
     * @param  SupportCollection<int, LeaveLedgerEntry>  $rows
     * @return list<array<string, mixed>>
     */
    private function systemEntries(Employee $employee, SupportCollection $rows, int $year): array
    {
        $groups = $rows->groupBy(fn (LeaveLedgerEntry $row): string => implode('|', [
            $row->kind->value, $row->leave_application_id, $row->dtr_upload_id, $row->posted_on->toDateString(), $row->period,
        ]));
        $uploads = new Collection($groups->map(fn ($group) => $group->first()->dtrUpload)->filter()->unique('id')->values()->all());
        $dtrWithoutPay = $uploads->isEmpty() ? [] : $this->deduction->withoutPayMany($uploads);
        $entries = [];

        foreach ($groups as $group) {
            $first = $group->first();
            $application = $first->application;
            $withoutPay = match (true) {
                $first->kind === LedgerKind::Application && $application?->status->stands() => [self::withoutPayColumn($application->leave_type) => $application->days_without_pay],
                $first->kind === LedgerKind::DtrDeduction && $first->dtr_upload_id !== null => ['vl' => $dtrWithoutPay[$first->dtr_upload_id] ?? '0.000'],
                default => [],
            };

            $entries[] = [
                'line' => null,
                'period' => self::period($first, $application),
                'created' => (string) $group->min('created_at'),
                'particulars' => self::particulars($group),
                'vlEarned' => self::sum($group, LeaveType::Vacation, positive: true),
                'vlWithPay' => bcsub('0', self::sum($group, LeaveType::Vacation, positive: false), 3),
                'vlWithoutPay' => bcadd($withoutPay['vl'] ?? '0', '0', 3),
                'slEarned' => self::sum($group, LeaveType::Sick, positive: true),
                'slWithPay' => bcsub('0', self::sum($group, LeaveType::Sick, positive: false), 3),
                'slWithoutPay' => bcadd($withoutPay['sl'] ?? '0', '0', 3),
                'remarks' => $application?->dates() ?? (string) $first->remarks,
                'isOpening' => $first->kind === LedgerKind::Opening,
            ];
        }

        $unpaid = $employee->leaveApplications()
            ->whereIn('status', LeaveApplicationStatus::standing())
            ->where('days_without_pay', '>', 0)
            ->whereDoesntHave('ledgerEntries', fn (Builder $query): Builder => $query->where('kind', LedgerKind::Application))
            ->get();

        foreach ($unpaid as $application) {
            // On the leave's own date, as a paid one is.
            $period = CarbonImmutable::parse($application->date_from);
            $column = self::withoutPayColumn($application->leave_type);

            if ($period->year !== $year || $column === null) {
                continue;
            }

            $entries[] = [
                'line' => null, 'period' => $period, 'created' => (string) $application->created_at,
                'particulars' => LeaveCards::dhm($application->days).' '.$application->leave_type->value,
                'vlEarned' => '0.000', 'vlWithPay' => '0.000', 'vlWithoutPay' => $column === 'vl' ? $application->days_without_pay : '0.000',
                'slEarned' => '0.000', 'slWithPay' => '0.000', 'slWithoutPay' => $column === 'sl' ? $application->days_without_pay : '0.000',
                'remarks' => $application->dates(), 'isOpening' => false,
            ];
        }

        return $entries;
    }

    /** @param  SupportCollection<int, LeaveLedgerEntry>  $group */
    private static function particulars(SupportCollection $group): string
    {
        $first = $group->first();
        $application = $first->application;
        $perType = fn (string $suffix): string => $group
            ->groupBy(fn (LeaveLedgerEntry $row): string => $row->leave_type->value)
            ->map(fn ($rows, string $code): string => LeaveCards::dhm(ltrim(self::sum($rows, LeaveType::from($code)), '-'))." {$code}{$suffix}")
            ->implode(', ');

        return match ($first->kind) {
            LedgerKind::MonthlyCredit => 'EARNED LEAVE',
            LedgerKind::Application => LeaveCards::dhm($application->days ?? '0').' '.$application?->leave_type->value,
            LedgerKind::Cancellation => 'CANCELLED '.LeaveCards::dhm($application->days ?? '0').' '.$application?->leave_type->value,
            LedgerKind::DtrDeduction => 'T/U '.($first->dtrUpload?->period_start->format('M Y') ?? $first->period),
            LedgerKind::YearlyGrant, LedgerKind::Lapse => $perType(' '.$first->kind->getLabel()),
            default => $first->kind->getLabel(),
        };
    }

    /** VL W/O P for leave charged to VL, SL W/O P for sick leave; none for SPL, Wellness and the rest. */
    private static function withoutPayColumn(LeaveType $type): ?string
    {
        return match ($type) {
            LeaveType::Vacation, LeaveType::Forced, LeaveType::Emergency => 'vl',
            LeaveType::Sick => 'sl',
            default => null,
        };
    }

    /** @param  SupportCollection<int, LeaveLedgerEntry>  $rows */
    private static function sum(SupportCollection $rows, LeaveType $type, ?bool $positive = null): string
    {
        return $rows
            ->filter(fn (LeaveLedgerEntry $row): bool => $row->leave_type === $type && ($positive === null || (bccomp($row->days, '0', 3) > 0) === $positive))
            ->reduce(fn (string $total, LeaveLedgerEntry $row): string => bcadd($total, $row->days, 3), '0.000');
    }
}
