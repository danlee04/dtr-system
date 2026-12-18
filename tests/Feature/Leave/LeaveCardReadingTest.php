<?php

namespace Tests\Feature\Leave;

use App\Enums\CardLineKind;
use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Models\Employee;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use App\Models\User;
use App\Services\Leave\LeavePosting;
use App\Services\Leave\OpeningBalances;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeaveCardReadingTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leave.start_date' => '2026-11-01']);
        $this->travelTo('2026-11-02 08:00');
        $this->actingAs(User::factory()->create());

        $this->employee = Employee::factory()->create();
        ScheduleAssignment::factory()->for($this->employee)->for(Schedule::factory()->create(['code' => 'REG']))->create(['effective_from' => '2026-11-01']);
    }

    public function test_card_vacation_leave_counts_toward_the_five_forced_days(): void
    {
        $this->opening('VL', '15.000');
        $this->line(posted: true, attributes: ['kind' => CardLineKind::Leave, 'leave_type' => LeaveType::Forced, 'posted_on' => '2026-03-10', 'days' => '3.000', 'vl_with_pay' => '3.000']);

        $this->runPosting('2027-01-01');

        $this->assertSame(['-2.000'], $this->forced());
    }

    public function test_draft_card_lines_count_for_nothing(): void
    {
        $this->opening('VL', '15.000');
        $this->line(posted: false, attributes: ['kind' => CardLineKind::Leave, 'leave_type' => LeaveType::Forced, 'posted_on' => '2026-03-10', 'days' => '3.000', 'vl_with_pay' => '3.000']);

        $this->runPosting('2027-01-01');

        $this->assertSame(['-5.000'], $this->forced());
    }

    public function test_card_days_without_pay_lower_the_months_credit(): void
    {
        $this->line(posted: true, attributes: ['kind' => CardLineKind::Other, 'posted_on' => '2026-11-10', 'vl_without_pay' => '1.000']);

        $this->travelTo('2026-12-01 08:00');
        app(LeavePosting::class)->catchUp();

        $this->assertSame('1.208', $this->employee->leaveLedgerEntries()->where('kind', LedgerKind::MonthlyCredit)->where('leave_type', LeaveType::Vacation)->sole()->days);
    }

    public function test_an_employee_with_a_posted_card_is_locked_on_opening_balances(): void
    {
        $drafting = Employee::factory()->create();
        LeaveCard::factory()->for($drafting)->create();
        LeaveCard::factory()->for($this->employee)->posted()->create();
        $this->opening('VL', '10.000');

        $this->assertSame([$this->employee->id], app(OpeningBalances::class)->carded([$this->employee->id, $drafting->id]));

        try {
            app(OpeningBalances::class)->save(null, CarbonImmutable::parse('2026-11-01'), [$this->employee->id => ['VL' => '12.000']]);
            $this->fail('A posted card\'s opening changed on the Opening Balances page.');
        } catch (ValidationException $e) {
            $this->assertSame(["{$this->employee->full_name}'s opening is on the leave card. Change it there."], $e->errors()["rows.{$this->employee->id}.VL"]);
        }

        $this->assertSame('10.000', $this->employee->leaveLedgerEntries()->sole()->days);
    }

    public function test_reposting_the_year_end_reads_the_card(): void
    {
        $this->opening('VL', '15.000');
        $this->runPosting('2027-01-01');
        $this->assertSame(['-5.000'], $this->forced());

        $this->line(posted: true, attributes: ['kind' => CardLineKind::Leave, 'leave_type' => LeaveType::Vacation, 'posted_on' => '2026-05-04', 'days' => '2.000', 'vl_with_pay' => '2.000']);
        app(LeavePosting::class)->repostYearEnd(collect([$this->employee]), 2026);

        $this->assertSame(['-3.000'], $this->forced());
        $this->assertTrue($this->employee->leaveLedgerEntries()->where('posting_key', "grant:{$this->employee->id}:SPL:2027")->exists());
    }

    public function test_reposting_an_open_year_does_nothing(): void
    {
        $this->opening('VL', '15.000');

        $this->assertSame(0, app(LeavePosting::class)->repostYearEnd(collect([$this->employee]), 2026));
        $this->assertSame([], $this->forced());
    }

    private function opening(string $type, string $days): void
    {
        LeaveLedgerEntry::factory()->for($this->employee)->create([
            'leave_type' => $type,
            'days' => $days,
            'kind' => LedgerKind::Opening,
            'posted_on' => '2026-10-31',
            'posting_key' => "opening:{$this->employee->id}:{$type}",
        ]);
    }

    /**
     * A line on the employee's 2026 card; on a posted card, with the VL row
     * its amounts make.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function line(bool $posted, array $attributes): LeaveCardLine
    {
        $card = LeaveCard::query()->firstOrCreate(['employee_id' => $this->employee->id, 'year' => 2026], ['posted_at' => $posted ? now() : null]);
        $line = LeaveCardLine::factory()->for($card, 'card')->create($attributes);
        $net = bcsub($line->vl_earned, $line->vl_with_pay, 3);

        if ($posted && bccomp($net, '0', 3) !== 0) {
            LeaveLedgerEntry::factory()->for($this->employee)->create([
                'leave_type' => LeaveType::Vacation,
                'days' => $net,
                'kind' => LedgerKind::LeaveCard,
                'posted_on' => $line->posted_on,
                'leave_card_line_id' => $line->id,
            ]);
        }

        return $line;
    }

    private function runPosting(string $today): void
    {
        app(LeavePosting::class)->post(CarbonImmutable::parse('2026-11-01'), CarbonImmutable::parse($today));
    }

    /** @return list<string> */
    private function forced(): array
    {
        return $this->employee->leaveLedgerEntries()->where('kind', LedgerKind::ForcedLeave)->pluck('days')->all();
    }
}
