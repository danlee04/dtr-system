<?php

namespace App\Models;

use App\Enums\DtrSlot;
use App\Enums\ManualTapReason;
use App\Services\Attendance\HabitualTardiness;
use App\Services\DashboardFigures;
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
 * reprint of the month. It wins over the time the DTR prints in the slot.
 */
#[Fillable(['employee_id', 'date', 'slot', 'time', 'reason', 'remarks', 'filled_by_user_id'])]
class ManualTap extends Model
{
    /** @use HasFactory<ManualTapFactory> */
    use HasFactory, LogsActivity;

    /** A change shows on Habitual Tardiness and the dashboard at once, not after their ten minutes (HR, 2026-12-22). */
    protected static function booted(): void
    {
        $forget = function (ManualTap $tap): void {
            HabitualTardiness::forget($tap->date);
            DashboardFigures::forget($tap->date);
        };
        static::saved($forget);
        static::deleted($forget);
    }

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
