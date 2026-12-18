<?php

namespace Tests\Feature\Leave;

use App\Models\Employee;
use App\Models\User;
use App\Services\Leave\LeaveCards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrintLeaveCardTest extends TestCase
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
        app(LeaveCards::class)->addLine($this->employee, 2026, ['kind' => 'opening', 'vl_earned' => '10.000', 'sl_earned' => '20.000']);
    }

    public function test_staff_print_a_card(): void
    {
        $this->get(route('leave-cards.print', [$this->employee, 2026]))
            ->assertOk()
            // HR's Excel template, 2026-12-18: both seals, the heading in this order, the ISO mark in the foot.
            ->assertSeeInOrder(['doh-seal.jpg', 'Republic of the Philippines', 'Department of Health', 'TREATMENT AND REHABILITATION CENTER-CARAGA', 'Brgy. Anomar, Surigao City', "EMPLOYEE'S LEAVE CARD", 'DRAFT', 'trc-caraga-logo.png'], false)
            ->assertSeeInOrder(['Name:', 'Dela Cruz, Juan', 'Office:', 'Position:', 'ETD:', '01/06/2020', 'Status:'], false)
            ->assertSeeInOrder(['PERIOD', 'PARTICULARS', 'VACATION LEAVE', 'SICK LEAVE', 'REMARKS', 'EARNED', 'ABS UND. W/P', 'BALANCE', 'ABS UNP. WOP'], false)
            ->assertSee('Balance as of 12/31/2025')
            ->assertSee('iso-9001-2015.png')
            ->assertSee('Doc. Code:  HRM-41')
            ->assertSee('decimal-leading-zero');
    }

    public function test_an_employee_cannot_print_a_card(): void
    {
        $this->actingAs(User::factory()->employee($this->employee)->create());

        $this->get(route('leave-cards.print', [$this->employee, 2026]))->assertForbidden();
    }

    public function test_a_deactivated_account_prints_nothing(): void
    {
        $this->actingAs(User::factory()->inactive()->create());

        $this->get(route('leave-cards.print', [$this->employee, 2026]))->assertForbidden();
    }
}
