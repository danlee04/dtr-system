# Two-day duty Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A schedule can cover 2 days. Typed in the Duty Roster on a date, it locks
the next date, which the DTR and leave then treat as part of that duty.

**Architecture:**
- A `days_covered` column on `schedules`, set to 1 or 2.
- ScheduleResolver turns the date after a 2-day duty into the new
  `DayKind::DutyContinued`. The DTR (`AttendanceStatus::DutyContinued`) and the
  leave counter follow from that.
- Roster blanks, locks and drops the covered cell. The Duty Roster page renders
  the lock, and a small script locks a cell the moment a 2-day code is typed.

**Tech Stack:** Laravel 13, Filament 5.9, Livewire, PHPUnit, plain JS in Blade.

**Spec:** `docs/superpowers/specs/2026-12-02-two-day-duty-design.md`

## Global Constraints

- **Git:** Claude never runs `git commit`. At the end, Claude gives one commit
  line of about 60 characters, and the user commits.
- **The 24-hour duty is unchanged.** It covers 1 day, and its next day stays 8-4
  or OFF (HR, 2026-11-24).
- **Values:** `days_covered` is only 1 or 2, with a default of 1. A value of 2
  needs hours that end on the next day.
- **Live DB:**
  - Run `php artisan dtr:backup` before `php artisan migrate`.
  - The user has approved this migration (2026-12-02).
  - Do not create the 16H schedule in the live DB.
- **Screens:** they must fit 1536–768 px with no sideways scroll. The Duty Roster
  is the exception.
- **Docs:** update `docs/design.md` with the look of the locked cell.
- **Security:** escape all output with `{{ }}`, and keep IDs `#[Locked]`.
- **Formatting:** run `vendor/bin/pint --dirty --format agent` on every PHP
  change.
- **Copy:** use English UI copy, in the same style as the existing hints.

## Review Focus

1. **A code already in the next cell when HR types a 2-day code.** The cell is
   locked and cleared, and Save removes the stored entry. HR is never stuck on
   an error in a cell they cannot edit. *Test:* Task 3,
   `test_a_saved_code_after_a_two_day_duty_is_removed`.
2. **Erasing the 2-day code unlocks the next cell.** It stays blank and can be
   typed in again. *Test:* Task 4,
   `test_erasing_a_two_day_code_unlocks_the_next_day`.
3. **A 2-day duty on the month's last day.** Day 1 of the next month is locked
   on the roster and is DutyContinued in the DTR. *Tests:* Task 2,
   `test_the_first_of_the_month_after_a_two_day_duty_on_the_last_day`; Task 3,
   `test_the_first_of_the_month_is_locked_by_the_last_day_before`.
4. **Two 2-day codes back to back (Nov 2 and Nov 3).** Nov 3 is dropped, and
   Nov 4 is free. *Test:* Task 3,
   `test_a_two_day_code_on_the_covered_day_is_dropped`.
5. **A hire date that falls on the covered day.** NotEmployed still wins.
   *Test:* Task 2, `test_not_employed_wins_over_a_continued_duty`.

---

### Task 1: Days covered on the schedule

**Files:**
- Create: a migration via `php artisan make:migration add_days_covered_to_schedules_table --table=schedules --no-interaction`
- Modify: `app/Models/Schedule.php`
  - Add `'days_covered'` to `#[Fillable]`.
  - Default `'days_covered' => 1` in `$attributes`.
  - Cast it as `'integer'`.
  - In `assignableOptions()`, also filter out `days_covered === 2` unless it is `$current`.
- Modify: `app/Filament/Resources/Schedules/Schemas/ScheduleForm.php`
- Test: `tests/Feature/Schedules/ScheduleResourceTest.php`

**Interfaces:**
- Produces: `Schedule::$days_covered` (int, 1 or 2) and `schedules.days_covered`
  (unsignedTinyInteger, default 1).

- [ ] **Step 1: Write the failing tests** in `ScheduleResourceTest`:

```php
public function test_a_4_pm_to_8_am_duty_covers_two_days(): void
{
    Livewire::test(ListSchedules::class)->mountAction('create')
        ->fillForm($this->regular(['code' => '16H', 'name' => '4 PM to 8 AM', 'work_days' => [],
            'block1_in' => '16:00', 'block1_out' => '08:00', 'block2_in' => null, 'block2_out' => null, 'days_covered' => 2]))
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
}

public function test_a_schedule_covers_one_day_unless_set(): void
{
    Livewire::test(ListSchedules::class)->mountAction('create')
        ->fillForm($this->regular())->callMountedAction()->assertHasNoFormErrors();

    $this->assertSame(1, Schedule::sole()->days_covered);
}

public function test_a_two_day_schedule_is_not_offered_for_a_fixed_assignment(): void
{
    $twoDay = Schedule::factory()->create(['code' => '16H', 'block1_in' => '16:00', 'block1_out' => '08:00',
        'block2_in' => null, 'block2_out' => null, 'days_covered' => 2]);

    $this->assertArrayNotHasKey($twoDay->id, Schedule::assignableOptions());
    $this->assertArrayHasKey($twoDay->id, Schedule::assignableOptions($twoDay->id));
}
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --compact tests/Feature/Schedules/ScheduleResourceTest.php`

Expected: the 4 new tests FAIL, because the column `days_covered` does not exist.

- [ ] **Step 3: Implement the change**
  - **Migration:** `$table->unsignedTinyInteger('days_covered')->default(1)->after('leave_days');` with a matching `down()`.
  - **Form:** add `Select::make('days_covered')` right after `leave_days`.
    - Label: "Days covered". Options: `[1 => '1 day', 2 => '2 days']`. Use `->required()->default(1)->selectablePlaceholder(false)`.
    - Hint tooltip, verbatim: "2 for the 4 PM to 8 AM duty: typed on a day in the duty roster, it takes the next day too, which is locked. 1 for every other schedule, the 24-hour duty included."
    - Add a rule closure: when the value is 2 and the last offset plus the first in's minute is under `ScheduleTimes::DAY`, fail with "2 days is for hours that end on the next day, such as 4:00 PM to 8:00 AM."
    - Compute this the same way as the `block1_in` rule.
  - **Layout:** the form is `columns(3)`. Keep it fitting without sideways scroll: put `days_covered` on the work-days row, or let it wrap. Check the modal at 768 px.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --compact tests/Feature/Schedules`

Expected: all PASS.

- [ ] **Step 5: Run pint**

Run: `vendor/bin/pint --dirty --format agent`

---

### Task 2: The day after a 2-day duty

**Files:**
- Modify: `app/Enums/DayKind.php`: add `case DutyContinued = 'duty_continued';`.
- Modify: `app/Enums/AttendanceStatus.php`: add `case DutyContinued = 'duty_continued';` with the label "Duty from the day before". Its colour falls to the gray default.
- Modify: `app/Services/Attendance/ScheduleResolver.php`
  - In `daysFrom()`, resolve from `$from->subDay()`, and leave that day out of the result.
  - Make a date DutyContinued when the date before it resolved to a WorkDay whose `schedule->days_covered === 2`.
  - NotEmployed is checked first and still wins.
  - In `days()`, start the roster query at `$from->subDay()`.
- Modify: `app/Services/Attendance/DtrCalculator.php` `inputs()`: the roster query starts at `$before->subDay()`.
- Modify: `app/Filament/Resources/DtrUploads/Schemas/DtrUploadInfolist.php`: add `AttendanceStatus::DutyContinued` to `OFF`, so the row is greyed.
- Tests:
  - `tests/Feature/Attendance/ScheduleResolverTest.php`
  - `tests/Feature/Attendance/DtrCalculatorTest.php`
  - `tests/Feature/Leave/LeaveDayCounterTest.php`

**Interfaces:**
- Consumes: `Schedule::$days_covered` (Task 1).
- Produces: `DayKind::DutyContinued` and `AttendanceStatus::DutyContinued`. Both have the value `'duty_continued'`, because DtrCalculator maps them across by value.

- [ ] **Step 1: Write the failing tests**

In `ScheduleResolverTest`, use a `16H` roster-only schedule, 16:00 → 08:00, with `days_covered => 2`:

```php
public function test_the_day_after_a_two_day_duty_is_part_of_it(): void
{
    RosterEntry::factory()->for($this->employee)->create(['date' => '2026-11-02', 'schedule_id' => $this->sixteen()->id]);
    RosterEntry::factory()->for($this->employee)->create(['date' => '2026-11-03', 'schedule_id' => $this->night->id]); // stale

    $this->assertSame(DayKind::WorkDay, $this->day('2026-11-02')->kind);
    $this->assertSame(DayKind::DutyContinued, $this->day('2026-11-03')->kind);
    $this->assertSame(DayKind::WorkDay, $this->day('2026-11-04')->kind); // REG again
}

public function test_the_first_of_the_month_after_a_two_day_duty_on_the_last_day(): void
{
    RosterEntry::factory()->for($this->employee)->create(['date' => '2026-11-30', 'schedule_id' => $this->sixteen()->id]);

    $this->assertSame(DayKind::DutyContinued, $this->day('2026-12-01')->kind);
}

public function test_not_employed_wins_over_a_continued_duty(): void
{
    RosterEntry::factory()->for($this->employee)->create(['date' => '2026-11-02', 'schedule_id' => $this->sixteen()->id]);
    $this->employee->update(['date_separated' => '2026-11-02']);

    $this->assertSame(DayKind::NotEmployed, $this->day('2026-11-03')->kind);
}
```

In `DtrCalculatorTest`, add a `16H` to the `doctor()` schedules with `days_covered => 2`. Then:

```php
public function test_a_4_pm_to_8_am_duty_takes_the_next_day(): void
{
    // Nov 2's duty: in 3:55 PM, out 8:05 AM on Nov 3's row; Nov 3 needs nothing else.
    $days = $this->compute($this->doctor(['2026-10-05' => '16H']), [
        '2026-10-05' => ['pm_arrival' => '15:55'],
        '2026-10-06' => ['am_departure' => '08:05'],
    ])->days;

    $this->assertSame([AttendanceStatus::Present, 0, 0, 0, 0], $this->figures($days['2026-10-05']));
    $this->assertSame(AttendanceStatus::DutyContinued, $days['2026-10-06']->status);
}

public function test_a_missed_4_pm_to_8_am_duty_is_two_days_absent(): void
{
    $days = $this->compute($this->doctor(['2026-10-12' => '16H']))->days;

    $this->assertSame([AttendanceStatus::Absent, 16 * 60, 2.0], [$days['2026-10-12']->status, $days['2026-10-12']->undertime, $days['2026-10-12']->absent]);
    $this->assertSame(AttendanceStatus::DutyContinued, $days['2026-10-13']->status);
}
```

`doctor()` gives no fixed schedule, so Oct 13 would be NoSchedule without this change.

In `LeaveDayCounterTest`:

```php
public function test_the_day_after_a_two_day_duty_counts_zero(): void
{
    $this->assign($this->regular);
    $sixteen = Schedule::factory()->rosterOnly()->create(['code' => '16H', 'block1_in' => '16:00', 'block1_out' => '08:00',
        'block2_in' => null, 'block2_out' => null, 'days_covered' => 2, 'leave_days' => '2.000']);
    RosterEntry::factory()->for($this->employee)->create(['date' => '2026-11-03', 'schedule_id' => $sixteen->id]);

    $this->assertSame(['2026-11-03' => '2.000', '2026-11-04' => '0.000'], $this->countDays('SL', '2026-11-03', '2026-11-04'));
}
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --compact tests/Feature/Attendance/ScheduleResolverTest.php tests/Feature/Attendance/DtrCalculatorTest.php tests/Feature/Leave/LeaveDayCounterTest.php`

Expected: the new tests FAIL, with an undefined constant `DutyContinued` or a WorkDay/NoSchedule mismatch.

- [ ] **Step 3: Implement the enum cases and the resolver rule** from the Files list. Keep the resolver's one-pass loop: carry the previous `ResolvedDay` in a local variable.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --compact tests/Feature/Attendance tests/Feature/Leave tests/Feature/DtrUploads`

Expected: all PASS, and no query-count test has regressed.

- [ ] **Step 5: Run pint**

Run: `vendor/bin/pint --dirty --format agent`

---

### Task 3: Roster locks and saves the covered day

**Files:**
- Modify: `app/Services/Attendance/Roster.php`
- Test: `tests/Feature/Roster/RosterTest.php`

**Interfaces:**
- Consumes: `Schedule::$days_covered` (Task 1).
- Produces:
  - **`Roster::twoDayCodes(): array<string, string>`** maps a code to its hours. An example is `'16H' => '4:00 PM – 8:00 AM'`. It covers every schedule with `days_covered = 2`, whether active or not.
  - **`Roster::carriedIn(?Office $office, CarbonImmutable $month): array<int, string>`** maps an employee id to the 2-day code on the previous month's last day. It only includes employees on the grid.
  - **`read()`** returns `''` for a covered day, including day 1 when it is carried in.
  - **`save()`** treats a covered cell as blank, so it removes the stored entry.
    - A day is covered when the day before holds a 2-day code.
    - For the day before, it takes the sent cell, else the stored entry, else `carriedIn` for day 1.
    - Covering does not chain: a day that is itself covered locks nothing.

- [ ] **Step 1: Write the failing tests.** Add a `16H` shift in `setUp`: `$this->shift('16H', '16:00:00', '08:00:00')`, then update it with `days_covered => 2`.

```php
public function test_a_two_day_code_blanks_the_next_day_on_save(): void
{
    $this->roster->save($this->nursing, $this->november, [$this->juan->id => [2 => '16h', 3 => 'AM']]);

    $this->assertSame(['16H', ''], array_values(array_intersect_key($this->roster->read($this->nursing, $this->november)[$this->juan->id], [2 => 0, 3 => 0])));
    $this->assertSame(1, RosterEntry::count());
}

public function test_a_saved_code_after_a_two_day_duty_is_removed(): void
{
    RosterEntry::factory()->for($this->juan)->create(['date' => '2026-11-03', 'schedule_id' => $this->am->id]);

    $this->roster->save($this->nursing, $this->november, [$this->juan->id => [2 => '16H']]);

    $this->assertNull(RosterEntry::query()->whereDate('date', '2026-11-03')->first());
}

public function test_a_two_day_code_on_the_covered_day_is_dropped(): void
{
    $this->roster->save($this->nursing, $this->november, [$this->juan->id => [2 => '16H', 3 => '16H', 4 => 'AM']]);

    $grid = $this->roster->read($this->nursing, $this->november)[$this->juan->id];
    $this->assertSame(['16H', '', 'AM'], [$grid[2], $grid[3], $grid[4]]);
}

public function test_the_first_of_the_month_is_locked_by_the_last_day_before(): void
{
    RosterEntry::factory()->for($this->juan)->create(['date' => '2026-10-31', 'schedule_id' => $this->sixteen->id]);

    $this->assertSame([$this->juan->id => '16H'], $this->roster->carriedIn($this->nursing, $this->november));

    $this->roster->save($this->nursing, $this->november, [$this->juan->id => [1 => 'AM']]);
    $this->assertSame('', $this->roster->read($this->nursing, $this->november)[$this->juan->id][1]);
}

public function test_two_day_codes_list_their_hours(): void
{
    $this->assertSame(['16H' => '4:00 PM – 8:00 AM'], $this->roster->twoDayCodes());
}
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --compact tests/Feature/Roster/RosterTest.php`

Expected: the 5 new tests FAIL.

- [ ] **Step 3: Implement the three methods and the changes to `read()` and `save()`** as described under Interfaces.
  - `save()` still checks unknown codes first. A covered cell that holds an unknown code is dropped, not refused.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --compact tests/Feature/Roster`

Expected: all PASS.

- [ ] **Step 5: Run pint**

Run: `vendor/bin/pint --dirty --format agent`

---

### Task 4: The Duty Roster page shows the lock

**Files:**
- Modify: `app/Filament/Pages/DutyRoster.php`: `getViewData()` passes `'twoDayCodes' => $roster->twoDayCodes()` and `'carriedIn' => $roster->carriedIn(null, $month)`.
- Modify: `resources/views/filament/pages/duty-roster.blade.php`
- Modify: `public/css/dtr.css`: add a `.dtr-grid-input.is-covered` style next to `.dtr-grid-input.is-code`.
- Modify: `docs/design.md`: add a Duty Roster bullet for the locked cell.
- Test: `tests/Feature/Roster/DutyRosterPageTest.php`

**Interfaces:**
- Consumes: `Roster::twoDayCodes()` and `Roster::carriedIn()` (Task 3).

- [ ] **Step 1: Write the failing tests.** Use a `16H` 16:00 → 08:00 roster-only schedule with `days_covered => 2`.

```php
public function test_the_day_after_a_two_day_code_is_locked(): void
{
    Livewire::test(DutyRoster::class)
        ->set('month', '2026-11')
        ->set("cells.{$this->juan->id}.2", '16H')
        ->assertSeeHtml('data-dtr-covered')
        ->assertSee('Part of the 4:00 PM – 8:00 AM duty on Nov 2');
}

public function test_erasing_a_two_day_code_unlocks_the_next_day(): void
{
    Livewire::test(DutyRoster::class)
        ->set('month', '2026-11')
        ->set("cells.{$this->juan->id}.2", '16H')
        ->set("cells.{$this->juan->id}.2", '')
        ->assertDontSeeHtml('data-dtr-covered');
}

public function test_the_legend_marks_a_two_day_code(): void
{
    Livewire::test(DutyRoster::class)->set('month', '2026-11')->assertSee('2 days');
}
```

- [ ] **Step 2: Run the tests and confirm they fail**

Run: `php artisan test --compact tests/Feature/Roster/DutyRosterPageTest.php`

Expected: the 3 new tests FAIL.

- [ ] **Step 3: Implement the view**
  - **When a cell is covered:** the previous day's `$cells` code, trimmed and uppercased, is in `$twoDayCodes`. For day 1, check `$carriedIn[$employee->id]`.
  - **A covered cell renders:**
    - the input with `disabled` and `data-dtr-covered`
    - the class `is-covered`
    - `placeholder="↳"`
    - `title` and `aria-label`: `Part of the {hours} duty on {M j}`, where M j is the previous date
  - **Data attributes:** each code input gets `data-dtr-roster-cell`. The table gets `data-dtr-two-day='@json($twoDayCodes)'`.
  - **Legend:** a 2-day code's card adds a third line, `<span>2 days</span>`.
  - **Script:** one `<script>` at the end of the view, using event delegation on `input` events in the table.
    - When a cell's value is a 2-day code, the next cell in the row gets `disabled`, `is-covered`, `data-dtr-covered`, the placeholder and the title.
    - If that next cell has a value, set it to `''` and dispatch `input`, so `wire:model` gets the blank.
    - When a cell's value stops being a 2-day code, undo all of that on the next cell.
    - Livewire's morph keeps the server render as the truth after each request.
  - **Style:** the `.is-covered` cell gets a muted background, `cursor: not-allowed`, and a gray "↳". It must be visible without colour alone, which the "↳" placeholder covers.

- [ ] **Step 4: Run the tests and confirm they pass**

Run: `php artisan test --compact tests/Feature/Roster`

Expected: all PASS.

- [ ] **Step 5: Check the page in a browser**
  - Use headless Chrome on `/dtr` with a fresh profile, at 1536 px and 768 px.
  - Type `16H` on day 2. Day 3 must lock at once, with no request, and show "↳" with its tooltip.
  - Erase day 2. Day 3 must unlock.
  - Save, then reload. Day 3 must still be locked.

- [ ] **Step 6: Update `docs/design.md`** with the look and behaviour of the locked roster cell.

- [ ] **Step 7: Run pint**

Run: `vendor/bin/pint --dirty --format agent`

---

### Task 5: Full run and live migration

- [ ] **Step 1: Run the full suite**

Run: `php artisan test --compact`

Expected: all PASS. The last count was 586, so expect 586 plus the new tests.

- [ ] **Step 2: Back up the live DB**

Run: `php artisan dtr:backup`

Expected: a new dated archive in `storage/backups`.

- [ ] **Step 3: Migrate**

Run: `php artisan migrate --no-interaction`

Expected: only `add_days_covered_to_schedules_table` runs.

- [ ] **Step 4: Verify the column**

Use the Boost `database-query` tool: `select code, days_covered from schedules`. Every row must be 1.

- [ ] **Step 5: Hand over**
  - Tell the user how HR creates the 16H schedule: 4:00 PM to 8:00 AM, Days covered 2, and Days charged to VL/SL set by HR.
  - Give the commit line: `feat: 2-day duty locks the next day in the duty roster`
