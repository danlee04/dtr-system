<?php

namespace App\Models;

use App\Services\Attendance\ComputedDay;
use App\Services\Attendance\ComputedDtr;
use App\Services\Attendance\DtrCalculator;
use App\Services\Attendance\HabitualTardiness;
use App\Services\DashboardFigures;
use Carbon\CarbonImmutable;
use Database\Factories\DtrUploadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One employee's DTR for a period, read from a PDF the IT Unit printed. It
 * keeps the name as printed, because that is how HR tells which employee a
 * DTR belongs to when the name matched nobody.
 */
#[Fillable(['employee_id', 'employee_name', 'period_start', 'period_end', 'file_name', 'uploaded_by_user_id', 'finalized_at', 'finalized_by_user_id'])]
class DtrUpload extends Model
{
    /** @use HasFactory<DtrUploadFactory> */
    use HasFactory, LogsActivity;

    private ?ComputedDtr $computed = null;

    /** @var Collection<string, ManualTap>|null */
    private ?Collection $filledTimes = null;

    /** @var Collection<int, DayException>|null */
    private ?Collection $dayExceptions = null;

    /** A change shows on Habitual Tardiness and the dashboard at once, not after their ten minutes (HR, 2026-12-22). */
    protected static function booted(): void
    {
        $forget = function (DtrUpload $upload): void {
            HabitualTardiness::forget($upload->period_start, $upload->period_end);
            DashboardFigures::forget($upload->period_start, $upload->period_end);
        };
        static::saved($forget);
        static::deleted($forget);
    }

    /** The DTR judged against the app's schedules, worked out once per request; see DtrCalculator. */
    public function computed(): ComputedDtr
    {
        return $this->computed ??= app(DtrCalculator::class)->compute($this);
    }

    /** Keeps a result DtrCalculator::computeMany() worked out with others, so computed() does not work it out again. */
    public function useComputed(ComputedDtr $computed): void
    {
        $this->computed = $computed;
    }

    /**
     * The times HR copied in for this DTR's employee and dates, keyed "2026-10-02 pm_departure".
     *
     * @return Collection<string, ManualTap>
     */
    public function filledTimes(): Collection
    {
        return $this->filledTimes ??= ManualTap::query()
            ->where('employee_id', $this->employee_id)
            ->whereDate('date', '>=', $this->period_start)
            ->whereDate('date', '<=', $this->period_end)
            ->with('filledBy')
            ->get()
            ->keyBy(fn (ManualTap $tap): string => "{$tap->date->toDateString()} {$tap->slot->value}");
    }

    /**
     * The OBs, travel orders, leave and gate passes HR recorded for this DTR's
     * employee that touch its dates, keyed by id.
     *
     * @return Collection<int, DayException>
     */
    public function dayExceptions(): Collection
    {
        if ($this->employee_id === null) {
            return new Collection;
        }

        return $this->dayExceptions ??= DayException::query()
            ->where('employee_id', $this->employee_id)
            ->whereDate('date_from', '<=', $this->period_end)
            ->whereDate('date_to', '>=', $this->period_start)
            ->orderBy('date_from')
            ->get()
            ->keyBy('id');
    }

    /**
     * A date the browser sent, if it is a real date on this computed DTR: the
     * date and what it came to. Anything else is null.
     *
     * @return array{0: CarbonImmutable, 1: ComputedDay}|null
     */
    public function computedDayFor(mixed $date): ?array
    {
        if (! is_string($date) || ! $this->isComputed() || ! CarbonImmutable::canBeCreatedFromFormat($date, 'Y-m-d')) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        $day = $this->computed()->days[$date] ?? null;

        // A date like Feb 31 rolls over to March, and must not stand for it.
        return $day === null || $parsed->toDateString() !== $date ? null : [$parsed, $day];
    }

    /** Drops what this request worked out, after HR changes a time on the DTR. */
    public function forgetComputed(): void
    {
        $this->computed = null;
        $this->filledTimes = null;
        $this->dayExceptions = null;
    }

    /**
     * Whether the DTR is judged at all: it needs an employee, and one who
     * earns leave credits, because late and undertime come off VL. Job order
     * and contract of service DTRs are shown as printed.
     */
    public function isComputed(): bool
    {
        return $this->employee?->employment_status->earnsLeaveCredits() ?? false;
    }

    /** Whether HR marked it final after checking it: its VL is deducted and it is locked until reopened. */
    public function isFinal(): bool
    {
        return $this->finalized_at !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function finalizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by_user_id');
    }

    /** @return HasMany<LeaveLedgerEntry, $this> the VL its Final deducted and its Reopen gave back */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LeaveLedgerEntry::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        // A DTR stays readable after its employee is removed from the list.
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /** @return HasMany<DtrDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(DtrDay::class);
    }

    /** "Oct 1–31, 2026", the way the form's month line reads. */
    public function period(): string
    {
        return $this->period_start->equalTo($this->period_end)
            ? $this->period_start->format('M j, Y')
            : "{$this->period_start->format('M j')}–{$this->period_end->format('j, Y')}";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'finalized_at' => 'datetime',
        ];
    }
}
