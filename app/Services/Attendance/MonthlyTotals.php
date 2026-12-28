<?php

namespace App\Services\Attendance;

use App\Enums\EmploymentStatus;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\Office;
use App\Services\Leave\DtrDeduction;
use App\Services\Leave\LeavePosting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A month of late, undertime and absences, a row per employee, from the DTRs
 * uploaded for that month, for every office or one: what the Monthly Summary
 * page shows and the Excel sheet HR downloads from it.
 */
final class MonthlyTotals
{
    /** Lates in a month worth a look: ten a month, two months running, is habitual tardiness under CSC rules. */
    public const int FREQUENT_LATES = 10;

    public function __construct(private DtrCalculator $calculator) {}

    /**
     * The staff who earn leave credits and are active, or were separated in
     * or after the month, of one office or of all, surname first, each with
     * the month's figures (null when no DTR covers the month), whether every
     * DTR of the month is final (null with none; HR, 2026-12-28) and what HR
     * should look at. Only their DTRs are computed. Someone who resigned on
     * the 31st and was set inactive since keeps the row payroll needs for the
     * final pay (2026-11-20).
     *
     * shortcut: computes every DTR of the month on each call, all at once (about 0.3 s for 92 DTRs, 2026-11-24); keep the results if a month of several hundred gets slow.
     *
     * @return list<array{employee: Employee, dtr: ComputedDtr|null, final: bool|null, notes: list<string>, withoutPay: array{dtr: string, leave: string, total: string}}>
     */
    public function rows(?Office $office, CarbonImmutable $month): array
    {
        $earning = array_filter(EmploymentStatus::cases(), fn (EmploymentStatus $status): bool => $status->earnsLeaveCredits());

        $employees = Employee::query()
            ->when($office, fn (Builder $query, Office $office): Builder => $query->whereBelongsTo($office))
            ->whereIn('employment_status', $earning)
            ->where(fn (Builder $query): Builder => $query
                ->where('is_active', true)
                ->orWhereDate('date_separated', '>=', $month->startOfMonth()->toDateString()))
            ->with('office')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        $uploads = $this->uploads($employees->modelKeys(), $month);
        $leaveWithoutPay = app(LeavePosting::class)->daysWithoutPayIn($month);
        $dtrWithoutPay = app(DtrDeduction::class)->withoutPayMany($uploads->flatten(1));

        return $employees->map(function (Employee $employee) use ($uploads, $month, $leaveWithoutPay, $dtrWithoutPay): array {
            // For payroll: what each DTR's Final took below zero, and the leave filed without pay (HR, 2026-11-20).
            $fromDtr = ($uploads->get($employee->id) ?? collect())
                ->reduce(fn (string $sum, DtrUpload $upload): string => bcadd($sum, $dtrWithoutPay[$upload->id], 3), '0.000');
            $fromLeave = bcadd($leaveWithoutPay[$employee->id] ?? '0', '0', 3);
            $withoutPay = ['dtr' => $fromDtr, 'leave' => $fromLeave, 'total' => bcadd($fromDtr, $fromLeave, 3)];

            if (! $uploads->has($employee->id)) {
                return ['employee' => $employee, 'dtr' => null, 'final' => null, 'notes' => ['No DTR uploaded'], 'withoutPay' => $withoutPay];
            }

            $dtr = $this->combine($uploads->get($employee->id), $month);
            $final = $uploads->get($employee->id)->every(fn (DtrUpload $upload): bool => $upload->isFinal());

            return ['employee' => $employee, 'dtr' => $dtr, 'final' => $final, 'notes' => $this->notes($dtr), 'withoutPay' => $withoutPay];
        })->all();
    }

    /** One employee's month, counted as their row is; null when no DTR covers it. */
    public function dtr(Employee $employee, CarbonImmutable $month): ?ComputedDtr
    {
        $uploads = $this->uploads([$employee->id], $month);

        return $uploads->has($employee->id) ? $this->combine($uploads->get($employee->id), $month) : null;
    }

    /** The rows as an Excel sheet, written to $path; 'php://output' sends it. */
    public function writeXlsx(?Office $office, CarbonImmutable $month, string $path): void
    {
        $options = new Options;
        $options->setColumnWidth(32, 1);
        $options->setColumnWidth(14, 2);
        $options->setColumnWidth(28, 3);
        $options->setColumnWidthForRange(12, 4, 12);
        $options->setColumnWidth(40, 13);

        $bold = (new Style)->setFontBold();
        $writer = new Writer($options);
        $writer->openToFile($path);
        $writer->addRow(new Row([new StringCell('Monthly summary: '.($office->name ?? 'All offices').", {$month->format('F Y')}", null)], $bold));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues(['Employee', 'Plantilla item', 'Office', 'Times late', 'Late (hours)', 'Times undertime', 'Undertime (hours)', 'Absent (days)', 'Equivalent (days)', 'Without pay: DTR', 'Without pay: leave', 'Without pay: total', 'Notes'], $bold));
        // Hours as Excel durations, "2:30": they still add up, unlike "2 hrs 30 min" as text (HR, 2026-11-20).
        $hours = (new Style)->setFormat('[h]:mm');
        $duration = fn (?int $minutes): Cell => Cell::fromValue($minutes === null ? null : $minutes / 1440, $minutes === null ? null : $hours);

        foreach ($this->rows($office, $month) as ['employee' => $employee, 'dtr' => $dtr, 'final' => $final, 'notes' => $notes, 'withoutPay' => $withoutPay]) {
            // Text goes in as text: OpenSpout reads anything starting with "=" as a formula, even a name.
            $writer->addRow(new Row([
                new StringCell($employee->full_name, null),
                new StringCell($employee->plantilla_item ?? '', null),
                new StringCell($employee->office->name, null),
                Cell::fromValue($dtr?->lateCount),
                $duration($dtr?->late),
                Cell::fromValue($dtr?->undertimeCount),
                $duration($dtr?->undertime),
                ...array_map(Cell::fromValue(...), [
                    $dtr?->absent,
                    $dtr !== null ? (float) $dtr->dayEquivalent : null,
                    (float) $withoutPay['dtr'],
                    (float) $withoutPay['leave'],
                    (float) $withoutPay['total'],
                ]),
                new StringCell(implode('; ', [...($final === false ? ['Not final'] : []), ...$notes]), null),
            ]));
        }

        $writer->close();
    }

    /**
     * The DTRs that cover the month, by employee id.
     *
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<int, DtrUpload>>
     */
    private function uploads(array $employeeIds, CarbonImmutable $month): Collection
    {
        $uploads = DtrUpload::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereDate('period_start', '<=', $month->endOfMonth()->toDateString())
            ->whereDate('period_end', '>=', $month->startOfMonth()->toDateString())
            ->with(['employee', 'days'])
            ->get();

        // All at once: one read of each input for the month, not one per DTR.
        $this->calculator->computeMany($uploads);

        return $uploads->groupBy('employee_id');
    }

    /**
     * One employee's DTRs as one month: two half-month uploads add up, and
     * only the month's own dates count.
     *
     * @param  Collection<int, DtrUpload>  $uploads
     */
    private function combine(Collection $uploads, CarbonImmutable $month): ComputedDtr
    {
        $from = $month->startOfMonth()->toDateString();
        $to = $month->endOfMonth()->toDateString();
        // A newer upload replaces any it overlaps, so the DTRs' dates never collide.
        $days = [];

        foreach ($uploads as $upload) {
            $days += $upload->computed()->days;
        }

        return new ComputedDtr(array_filter($days, fn (string $date): bool => $date >= $from && $date <= $to, ARRAY_FILTER_USE_KEY));
    }

    /** @return list<string> */
    private function notes(ComputedDtr $dtr): array
    {
        return array_values(array_filter([
            $dtr->lateCount >= self::FREQUENT_LATES ? self::FREQUENT_LATES.'+ lates' : null,
            $dtr->daysWithoutSchedule > 0 ? "{$dtr->daysWithoutSchedule} ".str('day')->plural($dtr->daysWithoutSchedule).' without a schedule' : null,
        ]));
    }
}
