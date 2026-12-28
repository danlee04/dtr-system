<?php

namespace Tests\Feature\Schedules;

use App\Filament\Resources\Schedules\Pages\ListSchedules;
use App\Models\RosterEntry;
use App\Models\Schedule;
use App\Models\ScheduleAssignment;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Field;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ScheduleResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function regular(array $overrides = []): array
    {
        return array_merge([
            'code' => 'REG',
            'name' => 'Regular',
            'work_days' => [1, 2, 3, 4, 5],
            'block1_in' => '08:00',
            'block1_out' => '12:00',
            'block2_in' => '13:00',
            'block2_out' => '17:00',
        ], $overrides);
    }

    public function test_hr_adds_a_two_block_schedule(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['code' => 'reg']))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $schedule = Schedule::sole();

        // Codes are typed into the duty roster, so they are kept in capitals.
        $this->assertSame('REG', $schedule->code);
        $this->assertSame([1, 2, 3, 4, 5], $schedule->work_days);
        $this->assertSame(['08:00', '12:00', '13:00', '17:00'], $schedule->times());
    }

    public function test_hr_sets_the_days_charged_for_a_day_of_leave(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['code' => 'CWW', 'work_days' => [1, 2, 3, 4], 'block2_out' => '19:00', 'leave_days' => '1.25']))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('1.250', Schedule::sole()->leave_days);
    }

    public function test_days_charged_must_be_a_positive_number(): void
    {
        foreach (['0', 'abc', '1.2505'] as $typed) {
            Livewire::test(ListSchedules::class)->mountAction('create')
                ->fillForm($this->regular(['leave_days' => $typed]))
                ->callMountedAction()
                ->assertHasFormErrors(['leave_days']);
        }

        $this->assertSame(0, Schedule::count());
    }

    public function test_a_night_shift_runs_past_midnight(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular([
                'code' => 'N',
                'name' => 'Night',
                'work_days' => [],
                'block1_in' => '22:00',
                'block1_out' => '02:00',
                'block2_in' => '03:00',
                'block2_out' => '07:00',
            ]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('10:00 PM – 2:00 AM, 3:00 AM – 7:00 AM', Schedule::sole()->hours);
    }

    public function test_a_24_hour_duty_is_one_block_from_8_to_8(): void
    {
        // The doctors' 24-hour duty: 8:00 AM to 8:00 AM the next day, no break (HR, 2026-11-24).
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular([
                'code' => '24H',
                'name' => '24-Hour Duty',
                'work_days' => [],
                'block1_in' => '08:00',
                'block1_out' => '08:00',
                'block2_in' => null,
                'block2_out' => null,
            ]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('24H', Schedule::sole()->code);
    }

    public function test_a_4_pm_to_8_am_duty_covers_two_days(): void
    {
        // Typed on Nov 2 in the duty roster, it takes Nov 3 too (HR, 2026-12-02).
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular([
                'code' => '16H',
                'name' => '4 PM to 8 AM',
                'work_days' => [],
                'block1_in' => '16:00',
                'block1_out' => '08:00',
                'block2_in' => null,
                'block2_out' => null,
                'days_covered' => 2,
            ]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(2, Schedule::sole()->days_covered);
    }

    public function test_two_days_needs_hours_that_end_on_the_next_day(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['days_covered' => 2]))
            ->callMountedAction()
            ->assertHasFormErrors(['days_covered']);

        $this->assertSame(0, Schedule::count());
    }

    public function test_a_schedule_covers_one_day_unless_set(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular())
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(1, Schedule::sole()->days_covered);
    }

    public function test_an_assigned_schedule_cannot_become_two_days(): void
    {
        // Every assigned day would make the next one part of a duty, past DTRs included.
        $night = Schedule::factory()->create(['block1_in' => '16:00', 'block1_out' => '08:00', 'block2_in' => null, 'block2_out' => null]);
        ScheduleAssignment::factory()->for($night)->create();

        Livewire::test(ListSchedules::class)->mountAction(TestAction::make('edit')->table($night))
            ->fillForm(['days_covered' => 2])
            ->callMountedAction()
            ->assertHasFormErrors(['days_covered']);

        $this->assertSame(1, $night->fresh()->days_covered);
    }

    public function test_a_two_day_schedule_is_not_offered_for_a_fixed_assignment(): void
    {
        $twoDay = Schedule::factory()->create([
            'code' => '16H',
            'block1_in' => '16:00',
            'block1_out' => '08:00',
            'block2_in' => null,
            'block2_out' => null,
            'days_covered' => 2,
        ]);

        $this->assertArrayNotHasKey($twoDay->id, Schedule::assignableOptions());
        // Still listed for an assignment that already has it, so that one can be edited.
        $this->assertArrayHasKey($twoDay->id, Schedule::assignableOptions($twoDay->id));
    }

    public function test_a_first_in_and_a_second_out_alone_make_one_block(): void
    {
        // Typed as first in and last out, with no break between (HR, 2026-11-24): saved as one block.
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular([
                'code' => '24H',
                'work_days' => [],
                'block1_in' => '08:00',
                'block1_out' => null,
                'block2_in' => null,
                'block2_out' => '08:00',
            ]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $schedule = Schedule::sole();
        $this->assertSame([['08:00', '08:00'], null, null], [$schedule->times(), $schedule->block2_in, $schedule->block2_out]);
    }

    public function test_a_break_still_needs_both_of_its_ends(): void
    {
        // The message says how to make hours with no break, since HR met a bare "required" (HR, 2026-12-28).
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['block2_in' => null]))
            ->callMountedAction()
            ->assertHasFormErrors(['block2_in' => 'A schedule with a lunch break needs its Second in. For hours with no break, put the end time in First out and clear Second out.']);
    }

    public function test_a_breaks_second_in_and_out_can_be_cleared(): void
    {
        // Rendered as required, the two fields kept the browser from saving 11-7 once HR cleared them (HR, 2026-12-28).
        $schedule = Schedule::factory()->create();

        Livewire::test(ListSchedules::class)->mountAction(TestAction::make('edit')->table($schedule))
            ->assertFormFieldExists('block2_in', fn (Field $field): bool => ! $field->isRequired())
            ->assertFormFieldExists('block2_out', fn (Field $field): bool => ! $field->isRequired())
            ->fillForm(['block1_out' => '17:00', 'block2_in' => null, 'block2_out' => null])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(['08:00', '17:00'], $schedule->refresh()->times());
    }

    public function test_times_that_run_past_24_hours_are_refused(): void
    {
        // 07:00 typed for 13:00: read as the next morning, the day would end at
        // 17:00 the day after it began.
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['block2_in' => '07:00']))
            ->callMountedAction()
            ->assertHasFormErrors(['block1_in']);
    }

    public function test_a_one_block_schedule_needs_no_second_block(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular([
                'code' => 'AM',
                'block1_in' => '06:00',
                'block1_out' => '14:00',
                'block2_in' => null,
                'block2_out' => null,
            ]))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame(['06:00', '14:00'], Schedule::sole()->times());
    }

    public function test_a_second_block_needs_both_times(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['block2_out' => null]))
            ->callMountedAction()
            ->assertHasFormErrors(['block2_out' => 'required_with']);
    }

    public function test_off_is_kept_for_the_roster(): void
    {
        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['code' => 'off']))
            ->callMountedAction()
            ->assertHasFormErrors(['code' => 'not_in']);
    }

    public function test_two_schedules_cannot_share_a_code(): void
    {
        Schedule::factory()->create(['code' => 'REG']);

        Livewire::test(ListSchedules::class)->mountAction('create')
            ->fillForm($this->regular(['code' => 'reg']))
            ->callMountedAction()
            ->assertHasFormErrors(['code' => 'unique']);
    }

    public function test_an_unused_schedule_can_be_deleted(): void
    {
        $schedule = Schedule::factory()->create();

        Livewire::test(ListSchedules::class)->callAction(TestAction::make('delete')->table($schedule));

        $this->assertModelMissing($schedule);
    }

    public function test_a_schedule_in_use_cannot_be_deleted(): void
    {
        $schedule = Schedule::factory()->create();
        ScheduleAssignment::factory()->for($schedule)->create();

        // Shown but disabled, with the reason, rather than hidden (HR, 2026-12-28).
        Livewire::test(ListSchedules::class)
            ->assertActionVisible(TestAction::make('delete')->table($schedule))
            ->assertActionDisabled(TestAction::make('delete')->table($schedule))
            ->assertSee('Employees have this as their schedule, and their DTRs, past months included, are worked out from it. Turn off Active instead.');
    }

    public function test_a_schedule_on_the_roster_cannot_be_deleted(): void
    {
        $schedule = Schedule::factory()->rosterOnly()->create();
        RosterEntry::factory()->for($schedule)->create();

        Livewire::test(ListSchedules::class)
            ->assertActionVisible(TestAction::make('delete')->table($schedule))
            ->assertActionDisabled(TestAction::make('delete')->table($schedule))
            ->assertSee('The duty roster uses this schedule, past months included, and DTRs are worked out from it. Turn off Active instead.');
    }

    public function test_changing_a_schedules_hours_is_recorded(): void
    {
        $schedule = Schedule::factory()->create();

        Livewire::test(ListSchedules::class)->mountAction(TestAction::make('edit')->table($schedule))
            ->fillForm(['block1_in' => '07:00'])
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $activity = Activity::query()
            ->where('subject_type', $schedule->getMorphClass())
            ->where('event', 'updated')
            ->sole();

        // Only the changed time: the others came back exactly as they were saved.
        $this->assertSame(['block1_in' => '07:00:00'], $activity->attribute_changes['attributes']);
    }
}
