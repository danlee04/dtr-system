<?php

namespace Tests\Feature\Roster;

use App\Filament\Pages\DutyRoster;
use App\Models\Employee;
use App\Models\Office;
use App\Models\RosterEntry;
use App\Models\Schedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DutyRosterPageTest extends TestCase
{
    use RefreshDatabase;

    private Office $nursing;

    private Employee $juan;

    private Schedule $am;

    private Schedule $night;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        $this->nursing = Office::factory()->create(['name' => 'Nursing Service']);
        $this->juan = Employee::factory()->for($this->nursing)->create(['last_name' => 'Dela Cruz', 'first_name' => 'Juan', 'middle_name' => 'Santos']);
        $this->am = Schedule::factory()->rosterOnly()->create(['code' => 'AM']);
        $this->night = Schedule::factory()->rosterOnly()->create(['code' => 'N']);
    }

    private function mariaInPharmacy(): Employee
    {
        return Employee::factory()->for(Office::factory()->create(['name' => 'Pharmacy']))
            ->create(['last_name' => 'Santos', 'first_name' => 'Maria', 'middle_name' => null]);
    }

    public function test_hr_opens_the_duty_roster(): void
    {
        $this->get(DutyRoster::getUrl())->assertOk();
    }

    public function test_every_active_employee_is_listed_with_the_month_loaded(): void
    {
        RosterEntry::factory()->for($this->juan)->create(['date' => '2026-11-01', 'schedule_id' => $this->am->id]);
        $this->mariaInPharmacy();

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->assertSet("cells.{$this->juan->id}.1", 'AM')
            ->assertSee(['Dela Cruz, Juan S.', 'Santos, Maria']);
    }

    public function test_the_office_filter_hides_rows_but_keeps_what_was_typed_in_them(): void
    {
        $maria = $this->mariaInPharmacy();

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$maria->id}.2", 'AM')
            ->set('officeId', $this->nursing->id)
            ->assertSee('Dela Cruz, Juan S.')
            ->assertDontSee('Santos, Maria')
            ->assertSee('1 unsaved change')
            ->call('save')
            ->assertNotified('Roster saved: 1 change');

        $this->assertSame($maria->id, RosterEntry::sole()->employee_id);
    }

    public function test_the_search_finds_an_employee_by_name_and_keeps_what_was_typed_for_others(): void
    {
        // A search bar beside the office filter (HR, 2026-12-01); like the filter, it only hides rows.
        $maria = $this->mariaInPharmacy();

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$this->juan->id}.3", 'N')
            ->set('search', 'santos, mar')
            ->assertSee('Santos, Maria')
            ->assertDontSee('Dela Cruz, Juan S.')
            ->assertSee('1 unsaved change')
            ->set('search', 'nobody')
            ->assertSee('No one matches');

        $this->assertNotNull($maria);
    }

    public function test_saving_the_grid_writes_the_roster(): void
    {
        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$this->juan->id}.2", 'n')
            ->call('save')
            ->assertHasNoErrors()
            ->assertNotified('Roster saved: 1 change');

        $entry = RosterEntry::sole();

        $this->assertSame('2026-11-02', $entry->date->toDateString());
        $this->assertSame($this->night->id, $entry->schedule_id);
    }

    public function test_an_unknown_code_marks_its_cell(): void
    {
        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$this->juan->id}.2", 'NN')
            ->call('save')
            ->assertHasErrors(["cells.{$this->juan->id}.2"]);

        $this->assertSame(0, RosterEntry::count());
    }

    public function test_the_month_stays_put_while_cells_are_unsaved(): void
    {
        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$this->juan->id}.2", 'N')
            ->set('month', '2026-12')
            ->assertSet('month', '2026-11')
            ->assertSet("cells.{$this->juan->id}.2", 'N')
            ->assertNotified('Save the roster first');
    }

    public function test_the_grid_comes_a_page_at_a_time(): void
    {
        // With Dela Cruz, eleven rows: Ason to Ison fill the first page of ten.
        foreach (range('A', 'J') as $letter) {
            Employee::factory()->for($this->nursing)->create(['last_name' => "{$letter}son", 'first_name' => 'Pat', 'middle_name' => null]);
        }

        Livewire::test(DutyRoster::class)
            ->set('perPage', 10)
            ->assertSee('Ison, Pat')
            ->assertDontSee('Json, Pat')
            ->call('nextPage')
            ->assertSee('Json, Pat');
    }

    public function test_the_day_after_a_two_day_code_is_marked_but_takes_a_code(): void
    {
        $this->sixteen();

        $page = Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->assertDontSeeHtml('placeholder="↳"')
            ->set("cells.{$this->juan->id}.2", '16h')
            ->assertSeeHtml('placeholder="↳"')
            ->assertSee('Part of the 4:00 PM – 8:00 AM duty on Nov 2. A code typed here is another duty, from this day.')
            ->assertSeeHtml('aria-label="Dela Cruz, Juan S., Nov 3, part of the 4:00 PM – 8:00 AM duty on Nov 2"');

        // Open, for a duty that starts that day too (HR, 2026-12-28).
        $this->assertDoesNotMatchRegularExpression('/aria-label="Dela Cruz, Juan S., Nov 3[^"]*"[^>]*disabled/', $page->html());

        $page->set("cells.{$this->juan->id}.3", '16H')->call('save');

        $this->assertSame(2, RosterEntry::count());
    }

    public function test_erasing_a_two_day_code_clears_the_next_days_mark(): void
    {
        $this->sixteen();

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->set("cells.{$this->juan->id}.2", '16H')
            ->set("cells.{$this->juan->id}.2", '')
            ->assertDontSeeHtml('placeholder="↳"');
    }

    public function test_the_first_of_the_month_is_marked_by_a_duty_on_the_last_day_before(): void
    {
        RosterEntry::factory()->for($this->juan)->create(['date' => '2026-10-31', 'schedule_id' => $this->sixteen()->id]);

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->assertSee('Part of the 4:00 PM – 8:00 AM duty on Oct 31');
    }

    public function test_the_legend_marks_a_two_day_code(): void
    {
        $this->sixteen();

        Livewire::test(DutyRoster::class)
            ->set('month', '2026-11')
            ->assertSeeHtml('<span>2 days</span>');
    }

    /** 4 PM to 8 AM, which takes the next day too (HR, 2026-12-02). */
    private function sixteen(): Schedule
    {
        return Schedule::factory()->rosterOnly()->create([
            'code' => '16H',
            'block1_in' => '16:00',
            'block1_out' => '08:00',
            'block2_in' => null,
            'block2_out' => null,
            'days_covered' => 2,
        ]);
    }
}
