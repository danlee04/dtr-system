<?php

namespace Tests\Feature\Leave;

use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Filament\Employee\Resources\MyLeaveApplications\Pages\ListMyLeaveApplications;
use App\Filament\Resources\LeaveApplications\Pages\ListLeaveApplications;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCard;
use App\Models\LeaveLedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use App\Models\User;
use App\Services\Leave\LeaveApplications;
use App\Services\Leave\LeaveCards;
use App\Services\Leave\LeaveLedger;
use App\Services\Leave\LeavePosting;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class LeaveFilingDuringCardsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leave.start_date' => '2026-10-01']);
        $this->travelTo('2026-12-18 08:00');
        $this->hr = User::factory()->create();
        $this->actingAs($this->hr);

        $this->employee = $this->scheduled(Employee::factory()->create(['date_hired' => '2020-01-06']));
    }

    public function test_filing_is_refused_while_the_card_is_a_draft(): void
    {
        LeaveCard::factory()->for($this->employee)->create();
        $other = $this->scheduled(Employee::factory()->create());

        $this->assertRefused(fn () => $this->file($this->employee), 'employee_id', "HR is updating this employee's leave card. Post it first.");

        $this->actingAs(User::factory()->employee($this->employee)->create());
        $this->assertRefused(fn () => $this->file($this->employee), 'employee_id', 'HR is updating your leave card.');

        $this->actingAs($this->hr);
        $this->assertSame('2.000', $this->file($other)->days);
    }

    public function test_an_employee_sees_why_filing_waits(): void
    {
        LeaveCard::factory()->for($this->employee)->create();
        $this->actingAs(User::factory()->employee($this->employee)->create());

        Livewire::test(ListMyLeaveApplications::class)
            ->callAction('fileLeave', ['leave_type' => 'VL', 'date_from' => '2026-12-21', 'date_to' => '2026-12-22', 'division_head' => 'Dr. Ana Reyes'])
            ->assertNotified('HR is updating your leave card.');

        $this->assertSame(0, LeaveApplication::query()->count());
    }

    public function test_changing_a_pending_application_is_refused_while_the_card_is_a_draft(): void
    {
        $application = $this->file($this->employee);
        LeaveCard::factory()->for($this->employee)->create();

        $this->assertRefused(
            fn () => app(LeaveApplications::class)->update($application, ['leave_type' => 'VL', 'date_from' => '2026-12-21', 'date_to' => '2026-12-21', 'coverage' => 'whole_day']),
            'employee_id',
            "HR is updating this employee's leave card. Post it first.",
        );
        $this->assertSame('2.000', $application->fresh()->days);
    }

    public function test_hr_files_last_years_spl_and_an_employee_cannot(): void
    {
        $this->travelTo('2027-01-10 08:00');

        $this->assertSame('1.000', $this->file($this->employee, ['leave_type' => 'SPL', 'date_from' => '2026-11-16', 'date_to' => '2026-11-16'])->days);

        $this->actingAs(User::factory()->employee($this->employee)->create());
        $this->assertRefused(
            fn () => $this->file($this->employee, ['leave_type' => 'SPL', 'date_from' => '2026-11-17', 'date_to' => '2026-11-17']),
            'date_from',
            'Special Privilege Leave is filed for dates in 2027 only.',
        );
    }

    public function test_a_previous_year_spl_is_charged_against_that_years_balance(): void
    {
        $cards = app(LeaveCards::class);
        $opening = $cards->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '15.000', 'sl_earned' => '15.000']);
        $cards->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'SPL', 'dhm' => '3-0-0', 'posted_on' => '2026-06-01']);
        $cards->post($opening->card);
        $this->travelTo('2027-01-10 08:00');

        $application = $this->file($this->employee, ['leave_type' => 'SPL', 'date_from' => '2026-12-01', 'date_to' => '2026-12-01']);

        $this->assertSame('1.000', $application->days_without_pay);
        $this->assertSame('3.000', app(LeaveLedger::class)->balance($this->employee, LeaveType::SpecialPrivilege));
    }

    public function test_late_vacation_leave_is_paid_only_from_what_is_left_today(): void
    {
        // VL 4.500 on 31 December with the October to December credits; 0.500 left after January's 4 days.
        $this->opening('0.750');
        $this->travelTo('2027-01-10 08:00');
        $this->file($this->employee, ['date_from' => '2027-01-11', 'date_to' => '2027-01-14']);

        $late = $this->file($this->employee, ['date_from' => '2026-11-16', 'date_to' => '2026-11-18']);

        $this->assertSame('0.500', $late->days_with_pay);
        $this->assertSame('2.500', $late->days_without_pay);
    }

    public function test_late_vacation_leave_reposts_the_forced_leave(): void
    {
        $this->opening('15.000');
        $this->travelTo('2027-01-10 08:00');
        app(LeavePosting::class)->catchUp();
        $this->assertSame(['-5.000'], $this->forced());

        $application = $this->file($this->employee, ['date_from' => '2026-11-16', 'date_to' => '2026-11-17']);

        $this->assertSame(['-3.000'], $this->forced());
        $this->assertSame(['2026-11-17'], $application->ledgerEntries()->get()->map(fn (LeaveLedgerEntry $row): string => $row->posted_on->toDateString())->all());
    }

    public function test_a_cancelled_late_leave_reposts_the_forced_leave(): void
    {
        $this->opening('15.000');
        $this->travelTo('2027-01-10 08:00');
        app(LeavePosting::class)->catchUp();
        $application = $this->file($this->employee, ['date_from' => '2026-11-16', 'date_to' => '2026-11-17']);

        $this->assertSame(['-3.000'], $this->forced());

        app(LeaveApplications::class)->cancel($application, 'Filed twice');

        $this->assertSame(['-5.000'], $this->forced());
    }

    public function test_staff_are_told_which_final_dtr_to_reopen(): void
    {
        DtrUpload::factory()->for($this->employee)->create(['finalized_at' => now(), 'finalized_by_user_id' => $this->hr->id]);
        $this->opening('5.000');

        Livewire::test(ListLeaveApplications::class)
            ->callAction('fileLeave', ['employee_id' => $this->employee->id, 'leave_type' => 'VL', 'date_from' => '2026-10-05', 'date_to' => '2026-10-05'])
            ->assertHasNoFormErrors()
            ->assertNotified(Notification::make()->warning()->persistent()->title('Reopen the final DTR')->body('The DTR for October 2026 is final. Reopen it and mark it final again so these days count as leave.'));
    }

    private function scheduled(Employee $employee): Employee
    {
        ScheduleAssignment::factory()->for($employee)->for(Schedule::factory()->create())->create(['effective_from' => '2026-10-01']);

        return $employee;
    }

    private function opening(string $vl): void
    {
        LeaveLedgerEntry::factory()->for($this->employee)->create(['leave_type' => 'VL', 'days' => $vl, 'kind' => LedgerKind::Opening, 'posted_on' => '2026-09-30', 'posting_key' => "opening:{$this->employee->id}:VL"]);
    }

    /** @param  array<string, string>  $data */
    private function file(Employee $employee, array $data = []): LeaveApplication
    {
        return app(LeaveApplications::class)->file($employee, [
            'leave_type' => 'VL', 'date_from' => '2026-12-21', 'date_to' => '2026-12-22', 'coverage' => 'whole_day', ...$data,
        ]);
    }

    /** @return list<string> */
    private function forced(): array
    {
        return $this->employee->leaveLedgerEntries()->where('kind', LedgerKind::ForcedLeave)->pluck('days')->all();
    }

    private function assertRefused(callable $change, string $field, string $message): void
    {
        try {
            $change();
            $this->fail("Expected the change to be refused: {$message}");
        } catch (ValidationException $e) {
            $this->assertSame([$message], $e->errors()[$field] ?? $e->errors());
        }
    }
}
