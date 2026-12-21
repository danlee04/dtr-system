<?php

namespace Tests\Feature\Leave;

use App\Enums\CardLineKind;
use App\Enums\EmploymentStatus;
use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Models\Employee;
use App\Models\LeaveCardLine;
use App\Models\LeaveLedgerEntry;
use App\Models\User;
use App\Services\Leave\LeaveCards;
use App\Services\Leave\LeaveLedger;
use App\Services\Leave\LeavePosting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LeaveCardsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leave.start_date' => '2026-10-01']);
        $this->travelTo('2026-12-18 08:00');
        $this->actingAs(User::factory()->create());

        $this->employee = Employee::factory()->create(['date_hired' => '2020-01-06']);
    }

    public function test_the_first_card_is_a_draft_and_writes_no_rows(): void
    {
        $line = $this->opening('10.000', '20.000');

        $this->assertTrue($line->card->isDraft());
        $this->assertSame('2025-12-31', $line->posted_on->toDateString());
        $this->assertSame('Balance as of 12/31/2025', $line->particulars);
        $this->assertSame(0, LeaveLedgerEntry::query()->count());
    }

    public function test_posting_replaces_the_system_opening(): void
    {
        $this->row(LedgerKind::Opening, '12.000', '2026-09-30', "opening:{$this->employee->id}:VL");
        $this->row(LedgerKind::Adjustment, '0.500', '2026-11-20', "opening-fix:{$this->employee->id}:VL:01");
        $this->row(LedgerKind::MonthlyCredit, '1.250', '2026-10-31', "credit:{$this->employee->id}:VL:2026-10");
        $line = $this->opening('10.000', '20.000');
        $this->cards()->addLine($this->employee, 2026, ['kind' => 'tardiness', 'dhm' => '0-4-0', 'month' => '2026-09', 'posted_on' => '2026-09-30', 'vl_with_pay' => '0.500']);

        $this->cards()->post($line->card);

        $this->assertFalse($line->card->fresh()->isDraft());
        $this->assertSame('10.750', $this->balances()['VL']);
        $this->assertSame('20.000', $this->balances()['SL']);
        $this->assertSame(0, LeaveLedgerEntry::query()->where('posting_key', 'like', 'opening-fix:%')->count());
        $this->assertSame(["opening:{$this->employee->id}:SL", "opening:{$this->employee->id}:VL"], LeaveLedgerEntry::query()->where('kind', LedgerKind::Opening)->orderBy('posting_key')->pluck('posting_key')->all());
        $this->assertSame(0, LeaveLedgerEntry::query()->where('kind', LedgerKind::Opening)->whereNull('leave_card_line_id')->count());
    }

    public function test_posting_gives_the_years_grant(): void
    {
        $line = $this->opening('10.000', '20.000');
        $this->cards()->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'SPL', 'dhm' => '1-0-0', 'posted_on' => '2026-03-10', 'remarks' => '03/10/2026']);

        $this->cards()->post($line->card);

        $this->assertSame('2.000', $this->balances()['SPL']);
        $this->assertSame('5.000', $this->balances()['WL']);
        $this->assertTrue(LeaveLedgerEntry::query()->where('posting_key', "grant:{$this->employee->id}:SPL:2026")->exists());
    }

    public function test_posting_needs_one_opening(): void
    {
        $line = $this->cards()->addLine($this->employee, 2026, ['kind' => 'other', 'particulars' => 'Correction', 'posted_on' => '2026-02-01', 'vl_earned' => '1.000']);

        $this->assertRefused(fn () => $this->cards()->post($line->card), 'opening', 'Type the opening balance first.');
        $this->assertTrue($line->card->fresh()->isDraft());
    }

    public function test_a_later_card_is_posted_from_the_start(): void
    {
        $this->cards()->post($this->opening('10.000', '20.000')->card);
        $this->travelTo('2027-01-10 08:00');

        $line = $this->cards()->addLine($this->employee, 2027, ['kind' => 'monetization', 'dhm' => '1-0-0', 'posted_on' => '2027-02-01', 'vl_with_pay' => '1.000']);

        $this->assertFalse($line->card->isDraft());
        $this->assertSame('-1.000', $line->ledgerEntries()->sole()->days);
    }

    public function test_a_line_on_another_year_waits_for_the_draft(): void
    {
        $this->opening('10.000', '20.000');
        $this->travelTo('2027-01-10 08:00');

        $this->assertRefused(
            fn () => $this->cards()->addLine($this->employee, 2027, ['kind' => 'monetization', 'dhm' => '1-0-0', 'posted_on' => '2027-02-01', 'vl_with_pay' => '1.000']),
            'posted_on',
            'Post the 2026 card first.',
        );
    }

    public function test_next_years_card_waits_for_that_year(): void
    {
        // A first card posted for 2027 in December 2026 would mark 2027 granted and stop everyone's 2026 year end.
        $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2027, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']), 'posted_on', 'The 2027 card opens in 2027.');
        $this->assertSame(0, LeaveCardLine::query()->count());
    }

    public function test_a_year_before_the_first_card_is_refused(): void
    {
        // The 2026 card's opening is the balance on 31 December 2025: a 2025 line would count twice.
        $this->cards()->post($this->opening('10.000', '20.000')->card);

        $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2025, ['kind' => 'other', 'particulars' => 'Correction', 'posted_on' => '2025-06-01', 'vl_earned' => '1.000']), 'posted_on', "The 2026 card's opening holds 2025 already.");
        $this->assertSame(1, LeaveCardLine::query()->count());
    }

    public function test_an_employee_who_earns_no_credits_gets_no_card(): void
    {
        $jobOrder = Employee::factory()->create(['employment_status' => EmploymentStatus::JobOrder]);
        $inactive = Employee::factory()->create(['is_active' => false]);

        foreach ([$jobOrder, $inactive] as $employee) {
            $this->assertRefused(fn () => $this->cards()->addLine($employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']), 'employee_id', "{$employee->full_name} earns no leave credits.");
        }

        $this->assertSame(0, LeaveCardLine::query()->count());
    }

    public function test_days_without_pay_on_a_card_line_correct_the_months_credit(): void
    {
        // November is credited (1.250); 2 days without pay make it 1.25 × 28 ÷ 30 = 1.167, so 0.083 less.
        $this->cards()->post($this->opening('10.000', '20.000')->card);
        app(LeavePosting::class)->catchUp();

        $line = $this->cards()->addLine($this->employee, 2026, ['kind' => 'other', 'particulars' => 'Absent without leave', 'posted_on' => '2026-11-16', 'vl_without_pay' => '2.000']);

        $this->assertSame(['VL -0.083 2026-11', 'SL -0.083 2026-11'], $this->corrections());

        $this->cards()->deleteLine($line);

        $this->assertSame(['VL -0.083 2026-11', 'SL -0.083 2026-11', 'VL 0.083 2026-11', 'SL 0.083 2026-11'], $this->corrections());
    }

    public function test_earned_tardiness_and_leave_from_the_start_are_refused(): void
    {
        $this->opening('10.000', '20.000');

        $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2026, ['kind' => 'earned', 'posted_on' => '2026-10-31', 'vl_earned' => '1.250', 'sl_earned' => '1.250']), 'posted_on', 'The system writes EARNED LEAVE from October 2026.');
        $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2026, ['kind' => 'tardiness', 'dhm' => '0-1-0', 'month' => '2026-10', 'posted_on' => '2026-11-10', 'vl_with_pay' => '0.125']), 'month', 'The system writes T/U from October 2026, from the DTR.');
        $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'VL', 'dhm' => '1-0-0', 'posted_on' => '2026-10-05', 'vl_with_pay' => '1.000']), 'posted_on', 'File leave from October 2026 on as a leave application, so the DTR sees its dates.');
    }

    public function test_september_tardiness_dated_in_december_is_allowed(): void
    {
        $this->opening('10.000', '20.000');

        $line = $this->cards()->addLine($this->employee, 2026, ['kind' => 'tardiness', 'dhm' => '0-5-40', 'month' => '2026-09', 'posted_on' => '2026-12-10', 'vl_with_pay' => '0.708']);

        $this->assertSame('0-5-40 T/U', $line->particulars);
        $this->assertSame('2026-09', $line->month);
    }

    public function test_other_text_cannot_be_earned_or_tardiness(): void
    {
        $this->opening('10.000', '20.000');

        foreach (['Earned leave for Oct', 'Total T/U'] as $text) {
            $this->assertRefused(fn () => $this->cards()->addLine($this->employee, 2026, ['kind' => 'other', 'particulars' => $text, 'posted_on' => '2026-11-30', 'vl_earned' => '1.000']), 'particulars', 'Use the type for EARNED LEAVE or T/U.');
        }
    }

    public function test_hr_cannot_take_vl_below_zero_after_posting(): void
    {
        $this->cards()->post($this->opening('0.500', '0.000')->card);

        $this->assertRefused(
            fn () => $this->cards()->addLine($this->employee, 2026, ['kind' => 'monetization', 'dhm' => '1-0-0', 'posted_on' => '2026-12-01', 'vl_with_pay' => '1.000']),
            'vl_with_pay',
            'VL would go below zero. Put the days over the balance under WOP.',
        );
        $this->assertSame(1, LeaveCardLine::query()->count());
        $this->assertSame('0.500', $this->balances()['VL']);
    }

    public function test_a_card_that_posts_below_zero_is_not_refused(): void
    {
        $line = $this->opening('0.500', '0.000');
        $this->cards()->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'VL', 'dhm' => '1-0-0', 'posted_on' => '2026-05-04', 'vl_with_pay' => '1.000']);

        $this->cards()->post($line->card);

        $this->assertSame('-0.500', $this->balances()['VL']);
    }

    public function test_the_opening_stays_on_a_posted_card(): void
    {
        $line = $this->opening('10.000', '20.000');
        $this->cards()->post($line->card);

        $this->assertRefused(fn () => $this->cards()->deleteLine($line->fresh()), 'kind', 'The opening stays; edit it instead.');

        $this->cards()->updateLine($line->fresh(), ['kind' => 'opening', 'vl_earned' => '11.000', 'sl_earned' => '20.000']);
        $this->assertSame('11.000', $this->balances()['VL']);
    }

    public function test_a_line_read_before_the_card_was_posted_is_changed_as_posted(): void
    {
        // A second HR user posts while the first still has the line open, its card read as a draft.
        $opening = $this->opening('10.000', '20.000');
        $stale = $opening->fresh()->load('card');
        $this->cards()->post($opening->card);

        $this->cards()->updateLine($stale, ['kind' => 'opening', 'vl_earned' => '11.000', 'sl_earned' => '20.000']);
        $this->assertSame('11.000', $this->balances()['VL']);

        $this->assertRefused(fn () => $this->cards()->deleteLine($stale), 'kind', 'The opening stays; edit it instead.');
        $this->assertSame(1, LeaveCardLine::query()->count());
    }

    public function test_a_change_after_the_year_end_reposts_it(): void
    {
        $this->cards()->post($this->opening('15.000', '0.000')->card);
        $this->travelTo('2027-01-05 08:00');
        app(LeavePosting::class)->post(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2027-01-05'));
        $this->assertSame(['-5.000'], $this->forced());

        $this->cards()->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'VL', 'dhm' => '2-0-0', 'posted_on' => '2026-05-04', 'vl_with_pay' => '2.000']);

        $this->assertSame(['-3.000'], $this->forced());
    }

    /** @param  array<string, string>  $fill */
    #[DataProvider('picker')]
    public function test_particulars_and_fill_follow_the_picker(CardLineKind $kind, ?LeaveType $type, string $days, ?string $text, string $particulars, array $fill): void
    {
        $this->assertSame($particulars, LeaveCards::particulars($kind, $type, $days, $text, 2026));
        $this->assertSame($fill, LeaveCards::fill($kind, $type, $days));
    }

    /** @return array<string, array{CardLineKind, ?LeaveType, string, ?string, string, array<string, string>}> */
    public static function picker(): array
    {
        return [
            'opening' => [CardLineKind::Opening, null, '0.000', null, 'Balance as of 12/31/2025', []],
            'earned' => [CardLineKind::Earned, null, '0.000', null, 'EARNED LEAVE', []],
            'tardiness' => [CardLineKind::Tardiness, null, '0.708', null, '0-5-40 T/U', ['vl_with_pay' => '0.708']],
            'monetization' => [CardLineKind::Monetization, null, '30.000', null, '30-0-0 MONETIZATION', ['vl_with_pay' => '30.000']],
            'forced leave' => [CardLineKind::Leave, LeaveType::Forced, '2.000', null, '2-0-0 FL', ['vl_with_pay' => '2.000']],
            'emergency leave' => [CardLineKind::Leave, LeaveType::Emergency, '1.000', null, '1-0-0 EL', ['vl_with_pay' => '1.000']],
            'sick leave' => [CardLineKind::Leave, LeaveType::Sick, '1.500', null, '1-4-0 SL', ['sl_with_pay' => '1.500']],
            'special privilege' => [CardLineKind::Leave, LeaveType::SpecialPrivilege, '1.000', null, '1-0-0 SPL', []],
            'returned vacation' => [CardLineKind::Returned, LeaveType::Vacation, '1.000', null, 'RETURNED 1-0-0 VL', ['vl_earned' => '1.000']],
            'returned sick' => [CardLineKind::Returned, LeaveType::Sick, '1.000', null, 'RETURNED 1-0-0 SL', ['sl_earned' => '1.000']],
            'other' => [CardLineKind::Other, null, '0.000', 'TRANSFERRED TO DEPED', 'TRANSFERRED TO DEPED', []],
        ];
    }

    public function test_days_and_dhm_turn_into_each_other(): void
    {
        $this->assertSame('0.708', LeaveCards::days('0-5-40'));
        $this->assertSame('2.000', LeaveCards::days('2-0-0'));
        $this->assertSame('2-4-0', LeaveCards::dhm('2.500'));
        $this->assertSame('0-1-12', LeaveCards::dhm('0.150'));
    }

    private function cards(): LeaveCards
    {
        return app(LeaveCards::class);
    }

    private function opening(string $vl, string $sl): LeaveCardLine
    {
        return $this->cards()->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => $vl, 'sl_earned' => $sl]);
    }

    private function row(LedgerKind $kind, string $days, string $postedOn, string $key): void
    {
        LeaveLedgerEntry::factory()->for($this->employee)->create(['leave_type' => LeaveType::Vacation, 'days' => $days, 'kind' => $kind, 'posted_on' => $postedOn, 'posting_key' => $key]);
    }

    /** @return array<string, string> */
    private function balances(): array
    {
        return app(LeaveLedger::class)->balances($this->employee);
    }

    /** @return list<string> */
    private function forced(): array
    {
        return $this->employee->leaveLedgerEntries()->where('kind', LedgerKind::ForcedLeave)->pluck('days')->all();
    }

    /** @return list<string> "{type} {days} {period}" of the credit corrections, in the order posted */
    private function corrections(): array
    {
        return LeaveLedgerEntry::query()->where('kind', LedgerKind::CreditCorrection)->orderBy('id')->get()
            ->map(fn (LeaveLedgerEntry $row): string => "{$row->leave_type->value} {$row->days} {$row->period}")->all();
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
