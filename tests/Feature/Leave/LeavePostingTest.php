<?php

namespace Tests\Feature\Leave;

use App\Enums\EmploymentStatus;
use App\Enums\LedgerKind;
use App\Filament\Employee\Pages\History;
use App\Filament\Employee\Pages\LeaveTypes;
use App\Filament\Pages\LeaveBalances;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Models\Employee;
use App\Models\LeaveLedgerEntry;
use App\Models\User;
use App\Services\Leave\LeavePosting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class LeavePostingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_credit_follows_the_csc_table(): void
    {
        $this->assertSame('1.250', LeavePosting::creditFor(30));
        $this->assertSame('1.208', LeavePosting::creditFor(30, '1.000'));
        $this->assertSame('1.188', LeavePosting::creditFor(30, '1.500'));
        $this->assertSame('1.224', LeavePosting::creditFor(30, '0.625'));
        $this->assertSame('1.000', LeavePosting::creditFor(30, '6.000'));
        $this->assertSame('0.667', LeavePosting::creditFor(16));
        $this->assertSame('0.417', LeavePosting::creditFor(10));
        $this->assertSame('0.000', LeavePosting::creditFor(30, '30.000'));
    }

    public function test_the_last_day_of_the_month_credits_that_month(): void
    {
        // On the month's last day, not the next month's 1st (HR, 2026-12-01).
        $employee = Employee::factory()->create();

        $this->assertSame(2, $this->runPosting('2026-11-30'));
        $this->assertSame(['2026-11-30 SL 1.250', '2026-11-30 VL 1.250'], $this->credits($employee));
        $this->assertSame('2026-11', $employee->leaveLedgerEntries()->first()->period);
    }

    public function test_opening_a_screen_with_balances_posts_what_is_due(): void
    {
        // A PC left off over the month's last day credits the month as soon as a screen with balances opens (2026-12-01).
        config(['leave.start_date' => '2026-11-01']);
        $this->travelTo('2026-12-01 08:00');
        $account = User::factory()->employee()->create();
        $hr = User::factory()->create();
        $screens = [
            [$hr, '/'],
            [$hr, LeaveBalances::getUrl()],
            [$hr, EmployeeResource::getUrl('view', ['record' => $account->employee])],
            [$account, '/'],
            [$account, History::getUrl()],
            [$account, LeaveTypes::getUrl()],
        ];

        foreach ($screens as [$user, $url]) {
            DB::table('leave_ledger_entries')->delete();

            $this->actingAs($user)->get($url)->assertOk();

            $this->assertTrue(LeaveLedgerEntry::query()->where('kind', LedgerKind::MonthlyCredit)->where('period', '2026-11')->exists(), $url);
        }
    }

    public function test_nothing_is_due_before_the_months_last_day(): void
    {
        Employee::factory()->create();

        $this->assertSame(0, $this->runPosting('2026-11-29'));
    }

    public function test_a_second_run_posts_nothing(): void
    {
        Employee::factory()->create();
        $this->runPosting('2026-11-30');

        $this->assertSame(0, $this->runPosting('2026-11-30'));
    }

    public function test_missed_months_are_caught_up_with_their_own_dates(): void
    {
        $employee = Employee::factory()->create();

        $this->runPosting('2027-03-05');

        $this->assertSame(
            ['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28'],
            $employee->leaveLedgerEntries()
                ->where('leave_type', 'VL')
                ->orderBy('posted_on')
                ->get()
                ->map(fn (LeaveLedgerEntry $row): string => $row->posted_on->toDateString())
                ->all(),
        );
    }

    public function test_a_month_of_hiring_or_separation_is_prorated(): void
    {
        $hired = Employee::factory()->create(['date_hired' => '2026-11-15']);
        $separated = Employee::factory()->create(['date_separated' => '2026-11-10']);

        $this->runPosting('2026-11-30');

        $this->assertSame(['2026-11-30 SL 0.667', '2026-11-30 VL 0.667'], $this->credits($hired));
        $this->assertSame(['2026-11-30 SL 0.417', '2026-11-30 VL 0.417'], $this->credits($separated));
    }

    public function test_no_row_for_a_month_the_employee_did_not_serve(): void
    {
        $later = Employee::factory()->create(['date_hired' => '2026-12-02']);
        $gone = Employee::factory()->create(['date_separated' => '2026-10-31']);

        $this->runPosting('2026-11-30');

        $this->assertSame([], $this->credits($later));
        $this->assertSame([], $this->credits($gone));
    }

    public function test_only_employees_who_earn_credits_are_credited(): void
    {
        Employee::factory()->create(['employment_status' => EmploymentStatus::JobOrder]);
        Employee::factory()->create(['employment_status' => EmploymentStatus::ContractOfService]);
        Employee::factory()->create(['is_active' => false]);
        tap(Employee::factory()->create())->delete();
        $coterminous = Employee::factory()->create(['employment_status' => EmploymentStatus::Coterminous]);

        $this->runPosting('2026-11-30');

        $this->assertSame(2, LeaveLedgerEntry::count());
        $this->assertCount(2, $this->credits($coterminous));
    }

    public function test_a_posted_month_is_not_posted_again_after_a_later_change(): void
    {
        Employee::factory()->create();
        $converted = Employee::factory()->create(['employment_status' => EmploymentStatus::JobOrder]);
        $reactivated = Employee::factory()->create(['is_active' => false]);
        $this->runPosting('2026-11-30');

        $converted->update(['employment_status' => EmploymentStatus::Permanent]);
        $reactivated->update(['is_active' => true]);
        $added = Employee::factory()->create(['date_hired' => null]);
        $this->runPosting('2026-12-31');

        foreach ([$converted, $reactivated, $added] as $employee) {
            $this->assertSame(
                ['2026-12-31 SL 1.250', '2026-12-31 VL 1.250'],
                $this->credits($employee, LedgerKind::MonthlyCredit),
                "{$employee->full_name} was credited for November.",
            );
        }
    }

    public function test_an_employee_added_after_a_month_was_posted_gets_that_month(): void
    {
        // The posting judged the employees on the books then; one added later was never judged (HR, 2026-12-18).
        config(['leave.start_date' => '2026-11-01']);
        $this->travelTo('2026-12-05 08:00');
        Employee::factory()->create();
        app(LeavePosting::class)->catchUp();

        $added = Employee::factory()->create(['date_hired' => '2011-01-24']);
        $noHireDate = Employee::factory()->create(['date_hired' => null]);
        $jobOrder = Employee::factory()->create(['employment_status' => EmploymentStatus::JobOrder, 'date_hired' => '2011-01-24']);
        $hiredLater = Employee::factory()->create(['date_hired' => '2026-12-01']);

        $this->assertSame(['2026-11-30 SL 1.250', '2026-11-30 VL 1.250'], $this->credits($added, LedgerKind::MonthlyCredit));

        foreach ([$noHireDate, $jobOrder, $hiredLater] as $employee) {
            $this->assertSame([], $this->credits($employee));
        }
    }

    public function test_an_employee_added_after_the_years_grant_gets_it(): void
    {
        // The 1 January grant judged the employees on the books then; one hired before it but added later gets it too.
        config(['leave.start_date' => '2026-11-01']);
        $this->travelTo('2027-01-05 08:00');
        Employee::factory()->create();
        app(LeavePosting::class)->catchUp();

        $added = Employee::factory()->create(['date_hired' => '2011-01-24']);
        $hiredThisYear = Employee::factory()->create(['date_hired' => '2027-01-04']);

        $this->assertSame(['2027-01-01 SPL 3.000', '2027-01-01 WL 5.000'], $this->credits($added, LedgerKind::YearlyGrant));
        $this->assertSame([], $this->credits($hiredThisYear, LedgerKind::YearlyGrant));
    }

    public function test_posted_rows_stay_out_of_the_activity_log(): void
    {
        Employee::factory()->create();
        $before = Activity::count();

        $this->runPosting('2026-11-30');

        $this->assertSame($before, Activity::count());
    }

    public function test_credits_posted_on_the_1st_move_to_the_last_day_of_their_month(): void
    {
        // The October credits went live dated Nov 1, before HR's change (2026-12-01).
        $employee = Employee::factory()->create();
        LeaveLedgerEntry::factory()->for($employee)->create(['leave_type' => 'VL', 'days' => '1.250', 'kind' => LedgerKind::MonthlyCredit, 'period' => '2026-10', 'posted_on' => '2026-11-01']);
        LeaveLedgerEntry::factory()->for($employee)->create(['leave_type' => 'VL', 'days' => '5.000', 'kind' => LedgerKind::Opening, 'posted_on' => '2026-09-30']);

        (require database_path('migrations/2026_12_01_083709_move_monthly_credits_to_the_months_last_day.php'))->up();

        $this->assertSame(['2026-09-30 VL 5.000', '2026-10-31 VL 1.250'], $this->credits($employee));
    }

    private function runPosting(string $today): int
    {
        return app(LeavePosting::class)->post(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse($today));
    }

    /** @return list<string> "{posted_on} {type} {days}" */
    private function credits(Employee $employee, ?LedgerKind $kind = null): array
    {
        return $employee->leaveLedgerEntries()
            ->when($kind !== null, fn ($query) => $query->where('kind', $kind))
            ->orderBy('posted_on')
            ->orderBy('leave_type')
            ->get()
            ->map(fn (LeaveLedgerEntry $row): string => "{$row->posted_on->toDateString()} {$row->leave_type->value} {$row->days}")
            ->all();
    }
}
