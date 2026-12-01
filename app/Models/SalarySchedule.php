<?php

namespace App\Models;

use Database\Factories\SalaryScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * One cell of the DBM's salary schedule for a year: the monthly salary of a
 * salary grade (1 to 33) at a step (1 to 8). HR keeps a schedule per year on
 * the Salary Schedule screen, since the DBM changes it every year (HR,
 * 2026-12-01).
 */
#[Fillable(['year', 'grade', 'step', 'monthly_salary'])]
class SalarySchedule extends Model
{
    /** @use HasFactory<SalaryScheduleFactory> */
    use HasFactory, LogsActivity;

    public const int GRADES = 33;

    public const int STEPS = 8;

    /**
     * The monthly salary of a grade and step in $year's schedule, or in the
     * latest earlier one while $year's is not in yet; null when there is none.
     */
    public static function monthlySalary(int $grade, int $step, int $year): ?string
    {
        return self::query()
            ->where('grade', $grade)
            ->where('step', $step)
            ->where('year', '<=', $year)
            ->orderByDesc('year')
            ->value('monthly_salary');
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
            'grade' => 'integer',
            'step' => 'integer',
            'monthly_salary' => 'decimal:2',
        ];
    }
}
