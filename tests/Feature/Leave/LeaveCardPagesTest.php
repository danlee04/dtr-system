<?php

namespace Tests\Feature\Leave;

use App\Filament\Pages\LeaveCards;
use App\Filament\Pages\LeaveCardSheet;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\LeaveLedgerEntriesRelationManager;
use App\Models\Employee;
use App\Models\LeaveCard;
use App\Models\LeaveCardLine;
use App\Models\User;
use App\Services\Leave\LeaveCards as CardEntries;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class LeaveCardPagesTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leave.start_date' => '2026-10-01']);
        $this->travelTo('2026-12-18 08:00');
        $this->actingAs(User::factory()->create());

        $this->employee = Employee::factory()->create(['last_name' => 'Dela Cruz', 'first_name' => 'Juan', 'date_hired' => '2020-01-06']);
    }

    public function test_staff_see_the_leave_card_list(): void
    {
        LeaveCard::factory()->for($this->employee)->create();

        $this->get(LeaveCards::getUrl())->assertOk();
        Livewire::test(LeaveCards::class)
            ->assertCanSeeTableRecords([$this->employee])
            ->assertTableColumnStateSet('card', 'Draft', $this->employee);
    }

    public function test_employees_cannot_open_it(): void
    {
        $this->actingAs(User::factory()->employee($this->employee)->create());

        $this->get(LeaveCards::getUrl())->assertForbidden();
        $this->get(LeaveCardSheet::getUrl(['employee' => $this->employee->id]))->assertForbidden();
    }

    public function test_staff_open_an_employees_card(): void
    {
        $this->opening();

        $this->get(LeaveCardSheet::getUrl(['employee' => $this->employee->id]))
            ->assertOk()
            ->assertSee('Dela Cruz, Juan')
            ->assertSee('Balance as of 12/31/2025')
            ->assertSee('Draft: these lines do not count yet.')
            ->assertSee(route('leave-cards.print', [$this->employee, 2026]));

        $this->get(LeaveCardSheet::getUrl(['employee' => $this->employee->id, 'year' => 2027]))
            ->assertOk()
            ->assertSee(route('leave-cards.print', [$this->employee, 2026]));
    }

    public function test_hr_adds_a_tardiness_line_with_csc_days(): void
    {
        $this->opening();

        $this->sheet()
            ->callAction('addLine', ['type' => 'tardiness', 'dhm' => '0-1-12', 'month' => '2026-09', 'posted_on' => '2026-09-30', 'vl_with_pay' => '0.150'])
            ->assertHasNoFormErrors()
            ->assertNotified('Line added');

        $line = LeaveCardLine::query()->where('kind', 'tardiness')->sole();
        $this->assertSame(['0.150', '0-1-12 T/U', '2026-09'], [$line->vl_with_pay, $line->particulars, $line->month]);
    }

    public function test_choosing_a_type_fills_its_amount(): void
    {
        $this->opening();

        $this->sheet()
            ->mountAction('addLine')
            ->fillForm(['type' => 'leave:SL', 'dhm' => '1-4-0'])
            ->assertSchemaStateSet(['sl_with_pay' => '1.500', 'vl_with_pay' => null], 'mountedActionSchema0');
    }

    public function test_hr_posts_a_draft(): void
    {
        $card = $this->opening()->card;

        $this->sheet()
            ->callAction('postCard')
            ->assertNotified('2026 card posted');

        $this->assertFalse($card->fresh()->isDraft());
    }

    public function test_an_october_earned_line_shows_its_refusal(): void
    {
        $this->opening();

        $this->sheet()
            ->callAction('addLine', ['type' => 'earned', 'posted_on' => '2026-10-31', 'vl_earned' => '1.250', 'sl_earned' => '1.250'])
            ->assertHasFormErrors(['posted_on' => 'The system writes EARNED LEAVE from October 2026.']);
    }

    public function test_hr_cannot_edit_another_employees_line(): void
    {
        $this->opening();
        $theirs = app(CardEntries::class)->addLine(Employee::factory()->create(), 2026, ['kind' => 'opening', 'vl_earned' => '1.000', 'sl_earned' => '1.000']);

        try {
            $this->sheet()->callAction(TestAction::make('editLine')->arguments(['line' => $theirs->id]), ['vl_earned' => '9.000']);
        } catch (\Throwable) {
            // Refused outright is as good as ignored; only the outcome matters.
        }

        $this->assertSame('1.000', $theirs->fresh()->vl_earned);
    }

    public function test_the_employee_leave_tab_links_to_the_card(): void
    {
        Livewire::test(LeaveLedgerEntriesRelationManager::class, ['ownerRecord' => $this->employee, 'pageClass' => ViewEmployee::class])
            ->assertActionHasUrl(TestAction::make('leaveCard')->table(), LeaveCardSheet::getUrl(['employee' => $this->employee->id]));
    }

    private function opening(): LeaveCardLine
    {
        return app(CardEntries::class)->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']);
    }

    private function sheet(): Testable
    {
        return Livewire::withQueryParams(['employee' => $this->employee->id])->test(LeaveCardSheet::class);
    }
}
