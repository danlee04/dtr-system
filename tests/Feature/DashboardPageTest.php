<?php

namespace Tests\Feature;

use App\Enums\LedgerKind;
use App\Filament\Pages\Dashboard;
use App\Models\DtrUpload;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveLedgerEntry;
use App\Models\Office;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use App\Models\User;
use App\Services\Leave\DtrDeduction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DashboardPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-03 09:00');
    }

    public function test_staff_see_the_office_at_a_glance(): void
    {
        $juan = Employee::factory()->create(['last_name' => 'Dela Cruz', 'first_name' => 'Juan', 'middle_name' => null]);
        LeaveApplication::factory()->for($juan)->create();

        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertOk()
            ->assertSee(['Late and undertime', 'Leave to approve', 'Quick Actions', 'Out today', 'Recent leave', 'Dela Cruz, Juan']);
    }

    public function test_the_quick_actions_are_the_four_tiles_of_hrs_reference(): void
    {
        // Upload DTRs, File Leave, Add Employee and Duty Roster; the summary is in the sidebar (HR, 2026-11-23).
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertSeeInOrder(['Quick Actions', 'Upload DTRs', 'File Leave', 'Add Employee', 'Duty Roster', 'DTRs for'])
            ->assertDontSeeHtml('class="dtr-dash-action-label">Summary');
    }

    public function test_the_browser_tab_shows_the_seal_and_the_apps_name_alone(): void
    {
        // "DTR System" alone on every tab, with DTRC's seal as its icon (HR, 2026-12-01).
        $this->actingAs(User::factory()->create())
            ->get('/leave-applications')
            ->assertSeeHtml('<link rel="icon" href="'.asset('images/trc-caraga-logo.png').'" />')
            ->assertSeeHtml("document.title = 'DTR System';");
    }

    public function test_the_sidebar_has_the_overview_group_and_the_user_with_sign_out_and_no_dark_mode(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Ana Santos']));

        // Light only (HR, 2026-11-23): no switch, and no dark mode to switch to.
        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder(['Overview', 'Dashboard'])
            ->assertSee(['Ana Santos', 'Sign out', route('filament.admin.auth.profile'), route('filament.admin.auth.logout')])
            ->assertDontSee('Switch to dark mode');
        $this->assertFalse(filament()->getPanel('admin')->hasDarkMode());

        // The button beside the name signs out, with no menu to open first.
        $this->post(route('filament.admin.auth.logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_employees_see_their_own_dashboard_not_the_offices(): void
    {
        $this->actingAs(User::factory()->employee()->create())
            ->get('/')
            ->assertOk()
            ->assertSee('Leave balance')
            ->assertDontSee(['Leave to approve', 'Out today', 'Recent leave']);
    }

    public function test_an_employees_dashboard_follows_the_staff_dashboards_look(): void
    {
        // Its own heading, balances on the employee page's cards, and four quick action tiles (HR, 2026-11-24).
        $this->actingAs(User::factory()->employee()->create())
            ->get('/')
            ->assertSeeInOrder(['Dashboard', 'Leave balance', 'Vacation', 'Quick Actions', 'File Leave', 'My DTR', 'History', 'Leave Types'])
            ->assertSeeHtml('class="dtr-emp-cards"')
            ->assertSeeHtml('dtr-dash-actions is-tiles');
    }

    public function test_an_employee_sees_the_credits_of_the_last_month_credited(): void
    {
        // The month's credit, what days without pay found later took from it, and the two together (HR, 2026-12-01).
        $account = User::factory()->employee()->create();

        foreach (['VL', 'SL'] as $type) {
            LeaveLedgerEntry::factory()->for($account->employee)->create(['leave_type' => $type, 'days' => '1.250', 'kind' => LedgerKind::MonthlyCredit, 'period' => '2026-10', 'posted_on' => '2026-10-31']);
            LeaveLedgerEntry::factory()->for($account->employee)->create(['leave_type' => $type, 'days' => '-0.042', 'kind' => LedgerKind::CreditCorrection, 'period' => '2026-10', 'posted_on' => '2026-11-05']);
        }

        $this->actingAs($account)
            ->get('/')
            ->assertSeeInOrder(['Leave credits', 'October 2026', 'Vacation', '1.250', "\u{2212}0.042", '1.208', 'Sick', '1.250', "\u{2212}0.042", '1.208']);
    }

    public function test_an_employee_sees_what_their_leave_is_worth_in_pesos(): void
    {
        // S × D × 0.0481927, regular and special (HR, 2026-12-01); SG 11 Step 2 is 31,820 in 2026.
        $this->travelTo('2026-12-01');
        $account = User::factory()->employee(Employee::factory()->create(['salary_grade' => 11, 'salary_step' => 2]))->create();
        LeaveLedgerEntry::factory()->for($account->employee)->create(['leave_type' => 'VL', 'days' => '20.000', 'kind' => LedgerKind::Opening, 'posted_on' => '2026-09-30']);
        LeaveLedgerEntry::factory()->for($account->employee)->create(['leave_type' => 'SL', 'days' => '40.000', 'kind' => LedgerKind::Opening, 'posted_on' => '2026-09-30']);

        $this->actingAs($account)
            ->get('/')
            ->assertSeeInOrder(['Leave monetization', 'Regular', '15.000', '23,002.38', 'Special', '30.000', '46,004.75', 'Terminal leave', '60.000', '92,009.50', '31,820.00']);
    }

    public function test_the_dashboard_shows_how_many_dtrs_are_final_and_the_offices_not_done(): void
    {
        $nursing = Office::factory()->create(['name' => 'Nursing Service']);

        foreach (['Abad', 'Bautista'] as $lastName) {
            $employee = Employee::factory()->for($nursing)->create(['last_name' => $lastName]);
            ScheduleAssignment::factory()->for($employee)->for(Schedule::factory())->create(['effective_from' => '2026-09-01']);
            DtrUpload::factory()->for($employee)->create(['period_start' => '2026-10-01', 'period_end' => '2026-10-01'])
                ->days()->create(['date' => '2026-10-01', 'am_arrival' => '08:00', 'am_departure' => '12:00', 'pm_arrival' => '13:00', 'pm_departure' => '17:00']);
        }

        $hr = User::factory()->create();
        app(DtrDeduction::class)->finalize(DtrUpload::query()->whereRelation('employee', 'last_name', 'Abad')->sole(), $hr);

        $this->actingAs($hr)
            ->get('/')
            ->assertOk()
            ->assertSeeInOrder(['Uploaded', '2 of', 'Final', '1 of 2'])
            ->assertSee(['Offices not done', 'Nursing Service', 'final 1']);
    }

    public function test_staff_choose_the_month_the_dashboard_shows(): void
    {
        $this->actingAs(User::factory()->create());
        DtrUpload::factory()->create(['period_start' => '2025-12-01', 'period_end' => '2025-12-31']);

        // Last month by default: October, as IT prints a month once it is over. The select lists every month
        // of this year, newest first (HR, 2026-11-24), then any earlier month with a DTR.
        Livewire::test(Dashboard::class)
            ->assertSet('month', '2026-10')
            ->assertSeeHtmlInOrder([
                '<option value="2026-12">December 2026</option>',
                '<option value="2026-11">November 2026</option>',
                '<option value="2026-10">October 2026</option>',
                '<option value="2026-01">January 2026</option>',
                '<option value="2025-12">December 2025</option>',
            ])
            ->assertSee('DTRs for October')
            ->set('month', '2026-09')
            ->assertSee('DTRs for September')
            // Anything but a "Y-m" month falls back to last month.
            ->set('month', 'not-a-month')
            ->assertSee('DTRs for October');
    }
}
