<?php

namespace App\Models;

use App\Enums\CardLineKind;
use App\Enums\LeaveType;
use Database\Factories\LeaveCardLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One line of a leave card as HR typed it. Its amounts are what HR wrote;
 * once the card is posted, the ledger rows that carry them point here.
 */
#[Fillable([
    'leave_card_id',
    'posted_on',
    'kind',
    'leave_type',
    'days',
    'month',
    'particulars',
    'vl_earned',
    'vl_with_pay',
    'vl_without_pay',
    'sl_earned',
    'sl_with_pay',
    'sl_without_pay',
    'remarks',
    'created_by_user_id',
])]
class LeaveCardLine extends Model
{
    /** @use HasFactory<LeaveCardLineFactory> */
    use HasFactory, LogsActivity;

    /** @return BelongsTo<LeaveCard, $this> */
    public function card(): BelongsTo
    {
        return $this->belongsTo(LeaveCard::class, 'leave_card_id');
    }

    /** @return HasMany<LeaveLedgerEntry, $this> */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LeaveLedgerEntry::class);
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
            'posted_on' => 'immutable_date',
            'kind' => CardLineKind::class,
            'leave_type' => LeaveType::class,
            'days' => 'decimal:3',
            'vl_earned' => 'decimal:3',
            'vl_with_pay' => 'decimal:3',
            'vl_without_pay' => 'decimal:3',
            'sl_earned' => 'decimal:3',
            'sl_with_pay' => 'decimal:3',
            'sl_without_pay' => 'decimal:3',
        ];
    }
}
