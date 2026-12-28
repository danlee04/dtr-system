<?php

namespace App\Models;

use App\Enums\DtrSlot;
use App\Enums\ManualTapReason;
use Database\Factories\ManualTapFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * A time HR copied into a slot from the paper the employee wrote on and the
 * supervisor signed: into a blank, or over a time the device got wrong. It
 * belongs to the employee and the date, not to an upload, so it outlives a
 * reprint of the month. It wins over the time the DTR prints in the slot;
 * with no time, it erases a time the device printed that nobody tapped
 * (HR, 2026-12-28).
 */
#[Fillable(['employee_id', 'date', 'slot', 'time', 'reason', 'remarks', 'filled_by_user_id'])]
class ManualTap extends Model
{
    /** @use HasFactory<ManualTapFactory> */
    use HasFactory, LogsActivity;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function filledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filled_by_user_id');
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
            'date' => 'date',
            'slot' => DtrSlot::class,
            'reason' => ManualTapReason::class,
        ];
    }
}
