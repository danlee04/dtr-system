<?php

namespace App\Models;

use Database\Factories\LeaveCardFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * An employee's leave card for one year (HRM-41), typed by HR (HR,
 * 2026-12-18). The first card is a draft while HR types it: its lines
 * count for nothing until HR posts it, so the balance is never half-typed.
 */
#[Fillable([
    'employee_id',
    'year',
    'posted_at',
    'posted_by_user_id',
])]
class LeaveCard extends Model
{
    /** @use HasFactory<LeaveCardFactory> */
    use HasFactory, LogsActivity;

    /** The employee's card that HR is still typing, if any. */
    public static function draftFor(Employee $employee): ?self
    {
        return self::query()->whereBelongsTo($employee)->whereNull('posted_at')->first();
    }

    public function isDraft(): bool
    {
        return $this->posted_at === null;
    }

    /**
     * With deleted employees too: an employee is only ever soft-deleted.
     *
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return HasMany<LeaveCardLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LeaveCardLine::class);
    }

    /** @return BelongsTo<User, $this> */
    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by_user_id');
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
            'year' => 'integer',
            'posted_at' => 'datetime',
        ];
    }
}
