<?php

namespace Tests\Feature;

use App\Filament\Pages\SalarySchedules;
use App\Models\SalarySchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class SalarySchedulesPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-01');
    }

    private function salary(int $year, int $grade, int $step): ?string
    {
        return SalarySchedule::query()->where(['year' => $year, 'grade' => $grade, 'step' => $step])->value('monthly_salary');
    }

    public function test_staff_see_this_years_schedule_and_employees_do_not(): void
    {
        // The 2026 schedule comes with the migration (EO No. 64, third tranche).
        $this->actingAs(User::factory()->create())
            ->get(SalarySchedules::getUrl())
            ->assertOk()
            ->assertSeeInOrder(['Salary schedule for 2026', 'SG 1', 'SG 33']);

        Livewire::test(SalarySchedules::class)
            ->assertSet('cells.1.1', '14634')
            ->assertSet('cells.33.2', '462329')
            ->assertSet('cells.33.3', '');

        $this->actingAs(User::factory()->employee()->create())
            ->get(SalarySchedules::getUrl())
            ->assertForbidden();
    }

    public function test_hr_corrects_a_salary_and_clears_a_step(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(SalarySchedules::class)
            ->set('cells.2.6', '16,103.50')
            ->set('cells.1.8', '')
            ->callAction('save')
            ->assertNotified('Salary schedule saved: 2 changes');

        $this->assertSame(['16103.50', null], [$this->salary(2026, 2, 6), $this->salary(2026, 1, 8)]);
    }

    public function test_a_salary_that_is_not_an_amount_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(SalarySchedules::class)
            ->set('cells.3.1', 'abc')
            ->callAction('save')
            ->assertHasErrors(['cells.3.1']);

        $this->assertSame('16486.00', $this->salary(2026, 3, 1));
    }

    public function test_a_new_year_starts_as_a_copy_of_the_latest(): void
    {
        // HR copies 2026, then types the DBM's new values over it (HR, 2026-12-01).
        $this->actingAs(User::factory()->create());

        Livewire::test(SalarySchedules::class)
            ->callAction('newYear')
            ->assertSet('year', 2027);

        $this->assertSame(['14634.00', 258], [$this->salary(2027, 1, 1), SalarySchedule::query()->where('year', 2027)->count()]);
    }
}
