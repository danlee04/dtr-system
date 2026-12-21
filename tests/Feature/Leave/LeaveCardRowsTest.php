<?php

namespace Tests\Feature\Leave;

use App\Enums\LeaveType;
use App\Enums\LedgerKind;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveCard;
use App\Models\LeaveLedgerEntry;
use App\Models\User;
use App\Services\Leave\CardLineView;
use App\Services\Leave\LeaveCardRows;
use App\Services\Leave\LeaveCards;
use App\Services\Leave\LeaveLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveCardRowsTest extends TestCase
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

    public function test_the_last_balance_equals_the_ledger_balance(): void
    {
        $this->postCard('10.000', '20.000');
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-10-31');
        $this->row(LeaveType::Sick, '1.250', LedgerKind::MonthlyCredit, '2026-10-31');
        $upload = DtrUpload::factory()->for($this->employee)->create(['finalized_at' => '2026-11-05 08:00']);
        $this->row(LeaveType::Vacation, '-0.250', LedgerKind::DtrDeduction, '2026-11-05', ['dtr_upload_id' => $upload->id]);
        $application = LeaveApplication::factory()->for($this->employee)->create(['leave_type' => LeaveType::Sick, 'days' => '1.000']);
        $this->row(LeaveType::Sick, '-1.000', LedgerKind::Application, '2026-11-06', ['leave_application_id' => $application->id]);

        $lines = $this->lines();
        $ledger = app(LeaveLedger::class);

        $this->assertSame($ledger->balance($this->employee, LeaveType::Vacation), end($lines)->vlBalance);
        $this->assertSame($ledger->balance($this->employee, LeaveType::Sick), end($lines)->slBalance);
        $this->assertSame(['Balance as of 12/31/2025', '3-0-0 SPL Yearly grant, 5-0-0 WL Yearly grant', 'EARNED LEAVE', '1-0-0 SL', 'T/U Oct 2026'], array_map(fn (CardLineView $line): string => $line->particulars, $lines));
        $this->assertSame(['0.000', '0.000', '1.250', '0.000', '0.000'], array_map(fn (CardLineView $line): string => $line->vlEarned, $lines));
        // The SL leave of 3 November sits on its own date, before the T/U posted on the 5th.
        $this->assertSame('1.000', $lines[3]->slWithPay);
        $this->assertSame('Nov 3, 2026', $lines[3]->remarks);
    }

    public function test_a_draft_shows_the_balance_it_will_post(): void
    {
        $this->row(LeaveType::Vacation, '12.000', LedgerKind::Opening, '2026-09-30', ['posting_key' => "opening:{$this->employee->id}:VL"]);
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-10-31');
        $cards = app(LeaveCards::class);
        $cards->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']);
        $cards->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'VL', 'dhm' => '2-0-0', 'posted_on' => '2026-05-04', 'vl_with_pay' => '2.000']);

        $lines = $this->lines();

        $this->assertCount(3, $lines);
        $this->assertSame('9.250', end($lines)->vlBalance);
        $this->assertTrue($lines[0]->isOpening);
        $this->assertSame('10.000', $lines[0]->vlBalance);
    }

    public function test_system_lines_fall_in_date_order_among_card_lines(): void
    {
        $cards = app(LeaveCards::class);
        $opening = $cards->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']);
        $cards->addLine($this->employee, 2026, ['kind' => 'tardiness', 'dhm' => '0-4-0', 'month' => '2026-09', 'posted_on' => '2026-11-15', 'vl_with_pay' => '0.500']);
        $cards->addLine($this->employee, 2026, ['kind' => 'leave', 'leave_type' => 'VL', 'dhm' => '1-0-0', 'posted_on' => '2026-03-02', 'vl_with_pay' => '1.000']);
        $cards->post($opening->card);
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-10-31');
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-11-30');

        $this->assertSame(
            ['2025-12-31', '2026-01-01', '2026-03-02', '2026-10-31', '2026-11-15', '2026-11-30'],
            array_map(fn (CardLineView $line): string => $line->period->toDateString(), $this->lines()),
        );
    }

    public function test_a_new_year_starts_from_the_brought_forward_balance(): void
    {
        $this->postCard('10.000', '20.000');
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-12-31');
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2027-01-31');

        $rows = app(LeaveCardRows::class)->for($this->employee, 2027);

        $this->assertNull($rows['card']);
        $this->assertSame('12.500', $rows['lines'][0]->vlBalance);
        $this->assertSame([2027, 2026], $rows['years']);
    }

    public function test_a_negative_balance_names_what_drew_on_the_old_one(): void
    {
        $this->row(LeaveType::Vacation, '3.000', LedgerKind::Opening, '2026-09-30', ['posting_key' => "opening:{$this->employee->id}:VL"]);
        $upload = DtrUpload::factory()->for($this->employee)->create(['finalized_at' => '2026-11-05 08:00']);
        $this->row(LeaveType::Vacation, '-2.000', LedgerKind::DtrDeduction, '2026-11-05', ['dtr_upload_id' => $upload->id]);
        $rows = app(LeaveCardRows::class);

        $card = $this->postCard('0.500', '0.000');

        $this->assertSame('-1.500', app(LeaveLedger::class)->balance($this->employee, LeaveType::Vacation));
        $this->assertSame([$upload->id], $rows->oldBalanceSources($card)['dtrs']->modelKeys());
        $this->assertSame([], $rows->oldBalanceSources($card)['applications']->modelKeys());

        // HR reopens it and marks it final again, as the callout asks: now it draws on the card's balance.
        $this->travel(1)->minute();
        $this->row(LeaveType::Vacation, '2.000', LedgerKind::DtrReopened, '2026-12-18', ['dtr_upload_id' => $upload->id]);
        $this->row(LeaveType::Vacation, '-2.000', LedgerKind::DtrDeduction, '2026-12-18', ['dtr_upload_id' => $upload->id]);
        $upload->forceFill(['finalized_at' => now()])->save();

        $this->assertSame([], $rows->oldBalanceSources($card)['dtrs']->modelKeys());
    }

    public function test_a_leave_application_sits_on_the_leaves_own_date(): void
    {
        // Filed in December for 20 October: HR's card writes it among October's lines (HR, 2026-12-21).
        $this->postCard('10.000', '20.000');
        $this->row(LeaveType::Vacation, '1.250', LedgerKind::MonthlyCredit, '2026-10-31');
        $application = LeaveApplication::factory()->for($this->employee)->create(['leave_type' => LeaveType::Sick, 'date_from' => '2026-10-20', 'date_to' => '2026-10-20']);
        $this->row(LeaveType::Sick, '-1.000', LedgerKind::Application, '2026-12-18', ['leave_application_id' => $application->id]);
        $unpaid = LeaveApplication::factory()->for($this->employee)->create(['leave_type' => LeaveType::Vacation, 'date_from' => '2026-10-05', 'date_to' => '2026-10-05', 'days_with_pay' => '0.000', 'days_without_pay' => '1.000', 'created_at' => '2026-12-18 08:00']);

        $lines = collect($this->lines());

        $this->assertSame(
            ['2026-10-05 1-0-0 VL', '2026-10-20 1-0-0 SL', '2026-10-31 EARNED LEAVE'],
            $lines->filter(fn (CardLineView $line): bool => $line->period->toDateString() >= '2026-10-01')->map(fn (CardLineView $line): string => $line->period->toDateString().' '.$line->particulars)->values()->all(),
        );
        $this->assertSame(app(LeaveLedger::class)->balance($this->employee, LeaveType::Sick), $lines->last()->slBalance);
        $this->assertSame('1.000', $lines->first(fn (CardLineView $line): bool => $line->period->toDateString() === $unpaid->date_from->toDateString())->vlWithoutPay);
    }

    public function test_a_reopened_dtr_shows_only_its_latest_final(): void
    {
        // HR does not want the reopen on the card (HR, 2026-12-18): it and the Final it undid cancel out, so both go.
        // VL 0.500 against the DTR's 0.600: 0.100 without pay.
        $this->postCard('0.500', '0.000');
        $upload = DtrUpload::factory()->for($this->employee)->create(['finalized_at' => '2026-11-12 08:00']);
        $this->row(LeaveType::Vacation, '-0.600', LedgerKind::DtrDeduction, '2026-11-05', ['dtr_upload_id' => $upload->id]);
        $this->row(LeaveType::Vacation, '0.600', LedgerKind::DtrReopened, '2026-11-10', ['dtr_upload_id' => $upload->id]);
        $this->row(LeaveType::Vacation, '-0.600', LedgerKind::DtrDeduction, '2026-11-12', ['dtr_upload_id' => $upload->id]);

        $lines = $this->lines();
        $dtr = collect($lines)->filter(fn (CardLineView $line): bool => in_array($line->period->toDateString(), ['2026-11-05', '2026-11-10', '2026-11-12'], true))->values();

        $this->assertSame(['2026-11-12'], $dtr->map(fn (CardLineView $line): string => $line->period->toDateString())->all());
        $this->assertSame(['0.600', '0.100'], [$dtr[0]->vlWithPay, $dtr[0]->vlWithoutPay]);
        $this->assertSame(app(LeaveLedger::class)->balance($this->employee, LeaveType::Vacation), end($lines)->vlBalance);
    }

    public function test_a_dtr_reopened_and_not_final_again_shows_nothing(): void
    {
        $this->postCard('0.500', '0.000');
        $upload = DtrUpload::factory()->for($this->employee)->create();
        $this->row(LeaveType::Vacation, '-0.600', LedgerKind::DtrDeduction, '2026-11-05', ['dtr_upload_id' => $upload->id]);
        $this->row(LeaveType::Vacation, '0.600', LedgerKind::DtrReopened, '2026-11-10', ['dtr_upload_id' => $upload->id]);

        $lines = $this->lines();

        $this->assertSame(['Balance as of 12/31/2025'], array_values(array_filter(array_map(fn (CardLineView $line): string => $line->particulars, $lines), fn (string $text): bool => ! str_contains($text, 'Yearly grant'))));
        $this->assertSame('0.500', end($lines)->vlBalance);
    }

    public function test_an_employee_with_no_ledger_rows_shows_the_draft(): void
    {
        app(LeaveCards::class)->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']);

        $rows = app(LeaveCardRows::class)->for($this->employee, 2026);

        $this->assertSame([2026], $rows['years']);
        $this->assertSame('10.000', $rows['lines'][0]->vlBalance);
    }

    public function test_an_unposted_card_names_nothing(): void
    {
        $card = app(LeaveCards::class)->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '0.000', 'sl_earned' => '0.000'])->card;
        $this->row(LeaveType::Vacation, '-2.000', LedgerKind::DtrDeduction, '2026-11-05', ['dtr_upload_id' => DtrUpload::factory()->for($this->employee)->create(['finalized_at' => now()])->id]);

        $this->assertTrue(app(LeaveCardRows::class)->oldBalanceSources($card)['dtrs']->isEmpty());
    }

    private function postCard(string $vl, string $sl): LeaveCard
    {
        $cards = app(LeaveCards::class);
        $card = $cards->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => $vl, 'sl_earned' => $sl])->card;
        $cards->post($card);

        return $card->fresh();
    }

    /** @param  array<string, mixed>  $extra */
    private function row(LeaveType $type, string $days, LedgerKind $kind, string $postedOn, array $extra = []): void
    {
        LeaveLedgerEntry::factory()->for($this->employee)->create(['leave_type' => $type, 'days' => $days, 'kind' => $kind, 'posted_on' => $postedOn, ...$extra]);
    }

    /** @return list<CardLineView> */
    private function lines(): array
    {
        return app(LeaveCardRows::class)->for($this->employee, 2026)['lines'];
    }
}
