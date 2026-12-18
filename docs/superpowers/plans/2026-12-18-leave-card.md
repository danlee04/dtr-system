# Leave Card Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A Leave Card page where HR types each employee's HRM-41 card by hand, on the same ledger the system posts to, so there is one balance on every screen. HR can print the card as HRM-41.

**Architecture:**
- A card (`leave_cards`, one per employee per year) holds lines (`leave_card_lines`).
- An employee's first card is a draft until HR posts it. Posting writes the lines' ledger rows (`leave_ledger_entries.leave_card_line_id`) and replaces the old system opening.
- After that, every line change writes its rows at once.
- The system's own rows (credits, DTR deductions, applications, year end) show on the card as lines read from the ledger.
- Filing guards protect the balance while HR types: no filing during a draft, previous-year SPL/WL for HR only, and the year end recomputed after late changes.

**Tech Stack:** Laravel 13, Filament 5.9, Livewire, PHPUnit, bcmath.

**Spec:** `docs/superpowers/specs/2026-12-18-leave-card-design.md`

## Global Constraints

- **Live DB.** The live DB is the only DB.
  - Tests run on sqlite `:memory:`. Nothing in this plan touches live data.
  - The new tables reach live only by `php artisan migrate`, after `php artisan dtr:backup`, and only when the user says so.
- **Commits.** Claude never runs `git commit`. A "Commit" step means:
  - Run `git status` and `git log -3`.
  - Give the user a one-line message of about 60 characters, covering only the changes since the last commit.
- **Process.**
  - TDD.
  - After PHP changes, run `vendor/bin/pint --dirty --format agent`.
  - New files come from `php artisan make:* --no-interaction`.
  - No new dependency.
- **Security** (CLAUDE.md):
  - A Policy on the new models, staff only (`User::isStaff()`).
  - `Gate::authorize()` inside every action.
  - `#[Locked]` on server-owned Livewire properties.
  - Never `{!! !!}` for names, Particulars or Remarks.
- **Screens.**
  - Screens fit 1536–768 px with no sideways scroll.
  - No breadcrumbs. Search at the top left. English UI.
  - Update `docs/design.md` with every look change.
- **Start date.** "Start" is `LeavePosting::configuredStart()` (2026-10-01 live). Tests set `config(['leave.start_date' => '2026-10-01'])` the way the existing Leave tests do.
- **Spec values.**
  - Grants SPL 3 and WL 5 (`LeavePosting::YEARLY_GRANT`).
  - Print header lines and footer: `Doc. Code: HRM-41`, `Effectivity Date: September 30, 2022`, `Revision No.: 0`.
  - Filing refusal text for the employee: `HR is updating your leave card.`
- **Samples.** Real samples stay in `storage/app/samples`. Tests use made-up names.

## Review Focus

1. **HR files a 2026 SPL in January 2027 for an employee who already used all three 2026 days.** It is charged without pay, and the employee's 2027 SPL stays 3.000. Test: Task 5, `test_a_previous_year_spl_is_charged_against_that_years_balance`.
2. **An October DTR marked final before the card is posted.** Its without-pay days do not change because the card's rows get newer ids. Test: Task 3, `test_card_rows_count_by_date_for_an_earlier_final`.
3. **HR edits a line on a posted 2026 card after the 31 December year end.** That employee's 2026 forced leave and lapse are recomputed. Test: Task 4, `test_a_change_after_the_year_end_reposts_it`.
4. **Leave filed or changed for an employee whose card is a draft.** It is refused, while another employee files as usual. Test: Task 5, `test_filing_is_refused_while_the_card_is_a_draft`.
5. **A posted card whose opening is lower than the old system opening, so VL ends below zero.** Post succeeds, and the card names the October DTR that drew on the old balance. Test: Task 6, `test_a_negative_balance_names_what_drew_on_the_old_one`.

---

### Task 1: Emergency leave (EL) and the new kinds

**Files:**
- Create: `app/Enums/CardLineKind.php`
- Modify: `app/Enums/LeaveType.php`, to add a case and its `getLabel` and `description` entries.
- Modify: `app/Enums/LedgerKind.php`, to add case `LeaveCard = 'leave_card'` with label `'Leave card'`.
- Modify: `app/Services/Leave/LeaveCharger.php`, adding SOURCES `'EL' => ['VL']`.
- Modify: `app/Services/Leave/LeaveDayCounter.php:60`, so EL is counted by schedule as FL is.
- Modify: `app/Services/Leave/LeavePosting.php:250`, so the `vlTakenIn` application `whereIn` adds EL.
- Modify: `app/Services/DashboardFigures.php:29`, so the Vacation group adds EL.
- Test: `tests/Feature/Leave/LeaveApplicationsTest.php`, `tests/Feature/Leave/YearEndPostingTest.php`

**Interfaces:**
- Produces:
  - `LeaveType::Emergency`, value `'EL'`, label `'Emergency Leave'`. Description: `'For an urgent personal or family matter that could not be filed ahead. Taken from your VL credits.'`
  - `LedgerKind::LeaveCard`.
  - `enum CardLineKind: string implements HasLabel`. Cases and labels:

    | Case | Value | Label |
    |---|---|---|
    | `Opening` | `'opening'` | Opening balance |
    | `Earned` | `'earned'` | Earned leave |
    | `Tardiness` | `'tardiness'` | Late & undertime |
    | `Leave` | `'leave'` | Leave |
    | `Returned` | `'returned'` | Returned leave |
    | `Monetization` | `'monetization'` | Monetization |
    | `Other` | `'other'` | Other |

- [ ] **Step 1: Write the failing tests**

```php
// LeaveApplicationsTest
public function test_emergency_leave_draws_vacation_leave(): void
// VL 5.000, Mon–Fri schedule; file EL 2026-10-05..10-06 → ledger rows exactly ['VL' => '-2.000']

// YearEndPostingTest
public function test_emergency_leave_counts_toward_the_five_forced_days(): void
// VL 15.000 opening; EL approved for 2 work days in November; post through 2027-01-01 → forced row days '-3.000'
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact --filter=emergency`
Expected: FAIL, `"EL" is not a valid backing value`.

- [ ] **Step 3: Add the cases and wire EL into the four places listed under Files**

- [ ] **Step 4: Run them and see them pass, then run the Leave suite**

Run: `php artisan test --compact tests/Feature/Leave`
Expected: PASS. If an existing test lists every type, add EL to that list and to nothing else.

- [ ] **Step 5: Commit.** Example: `feat: emergency leave type charged to VL`

---

### Task 2: Cards, lines, and the policy

**Files:**
- Create (`make:migration`):
  - `create_leave_cards_table`: id, `employee_id` FK cascadeOnDelete, `year` unsigned smallint, `posted_at` nullable timestamp, `posted_by_user_id` nullable FK users, timestamps, unique `(employee_id, year)`.
  - `create_leave_card_lines_table`:
    - id, `leave_card_id` FK cascadeOnDelete.
    - `posted_on` date, `kind` string(16), `leave_type` string(8) nullable.
    - `days` decimal(7,3) default 0: the days-hours-minutes as days.
    - `month` string(7) nullable: the `Y-m` a T/U line is for.
    - `particulars` string(120).
    - `vl_earned`, `vl_with_pay`, `vl_without_pay`, `sl_earned`, `sl_with_pay`, `sl_without_pay`: each decimal(7,3) default 0.
    - `remarks` string(255) nullable, `created_by_user_id` nullable FK users, timestamps.
    - Index `(leave_card_id, posted_on)`.
  - `add_leave_card_line_id_to_leave_ledger_entries_table`: nullable FK cascadeOnDelete, after `dtr_upload_id`.
- Create (`make:model -f`): `app/Models/LeaveCard.php`, `app/Models/LeaveCardLine.php`, and their factories.
- Create (`make:policy --model=LeaveCard`): `app/Policies/LeaveCardPolicy.php`
- Modify:
  - `app/Models/Employee.php`: add `leaveCards(): HasMany`.
  - `app/Models/LeaveLedgerEntry.php`: fillable `leave_card_line_id`, plus `leaveCardLine(): BelongsTo`.
- Test: `tests/Feature/Leave/LeaveCardModelTest.php`

**Interfaces:**
- Produces:
  - `LeaveCard`:
    - Fillable: `employee_id`, `year`, `posted_at`, `posted_by_user_id`. Casts: `posted_at` datetime.
    - Relations: `employee()` (withTrashed), `lines(): HasMany`, `postedBy()`.
    - `isDraft(): bool`, true when `posted_at` is null.
    - `static draftFor(Employee $employee): ?LeaveCard`, the employee's card with `posted_at` null.
    - `LogsActivity`, as `LeaveApplication` uses it.
  - `LeaveCardLine`:
    - Fillable: every column above except id and timestamps.
    - Casts: `posted_on` immutable date, `kind` CardLineKind, `leave_type` ?LeaveType, `days` and the six amounts `decimal:3`.
    - Relations: `card()`, `ledgerEntries(): HasMany`.
    - `LogsActivity`.
  - `LeaveCardPolicy`: `viewAny`, `view`, `create`, `update` and `delete` all return `$user->isStaff()`. `post(User, LeaveCard)` returns staff and draft.

- [ ] **Step 1: Write the failing tests**

```php
public function test_a_card_without_a_post_date_is_a_draft(): void
// LeaveCard::factory()->create(['posted_at' => null]) → isDraft() true; draftFor(its employee) returns it; posted → draftFor null

public function test_deleting_a_line_deletes_its_ledger_rows(): void

public function test_only_staff_may_work_on_cards(): void
// Admin and HR: viewAny/create/update/delete true; post true on a draft, false on a posted card; Employee role: all false
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveCardModelTest.php`
Expected: FAIL, class `LeaveCard` not found.

- [ ] **Step 3: Add the migrations, models, factories and policy.** Register nothing by hand; the policy is found by name, as with the other policies.

- [ ] **Step 4: Run them and see them pass**

Run: same. Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: leave card and line tables with a staff policy`

---

### Task 3: The system reads posted cards

**Files:**
- Modify `app/Services/Leave/LeavePosting.php`:
  - `vlTakenIn` (line 235).
  - `daysWithoutPayIn` (line 278).
  - Three new public methods.
- Modify: `app/Services/Leave/DtrDeduction.php:195` (`withoutPayMany`)
- Modify: `app/Services/Leave/OpeningBalances.php:226` (`locked`)
- Test: `tests/Feature/Leave/LeaveCardReadingTest.php`

**Interfaces:**
- Consumes: `LeaveCard`, `LeaveCardLine` (Task 2).
- Produces:
  - `LeavePosting::grantYear(Collection $employees, int $year): int`. It runs the existing private `postYearlyGrant`, which makes `YearlyGrant` rows keyed `grant:{emp}:{code}:{year}` with insertOrIgnore.
  - `LeavePosting::clearYearEnd(Collection $employees, int $year): void`. It deletes those employees' `ForcedLeave` and `Lapse` rows with `period = (string) $year`.
  - `LeavePosting::repostYearEnd(Collection $employees, int $year): int`. It runs `clearYearEnd`, then `postYearEnd`, and only when `isYearClosed($year)`; otherwise it does nothing and returns 0.

**Changes.** "Card lines" here means lines of posted cards only:
- `vlTakenIn($year)`: add, per employee, `sum(vl_with_pay − vl_earned)` over card lines of kind Leave or Returned, `leave_type` VL, FL or EL, and `posted_on` in the year.
- `daysWithoutPayIn($month)`: add `vl_without_pay + sl_without_pay` of card lines dated in the month.
- `withoutPayMany`: a VL row also counts as "before" a DTR's deduction when it has a `leave_card_line_id` and its `posted_on` is on or before the earliest `posted_on` among that DTR's own deduction rows. The `id < $first` rule stays. Read `posted_on` and `leave_card_line_id` in the queries.
- `locked()`: also return every employee who has a posted card.

- [ ] **Step 1: Write the failing tests**

```php
public function test_card_vacation_leave_counts_toward_the_five_forced_days(): void
// posted card: Leave FL line 2026-03-10 vl_with_pay 3.000 (+ its VL row); VL ≥ 10 on Dec 31; post through 2027-01-01 → forced '-2.000'

public function test_draft_card_lines_count_for_nothing(): void
// same line on a draft card → forced '-5.000'

public function test_card_days_without_pay_lower_the_months_credit(): void
// posted card line 2026-12-10 vl_without_pay 2.000; post December → VL credit = LeavePosting::creditFor(service days, '2.000')

public function test_card_rows_count_by_date_for_an_earlier_final(): void
// system Opening VL 0.500; an October DTR final on 2026-11-20 deducting VL 1.000 → withoutPay '0.500';
// delete that Opening row, add a posted card Opening line with a VL row 0.500 dated 2025-12-31 (newer id) → still '0.500'

public function test_an_employee_with_a_posted_card_is_locked_on_opening_balances(): void

public function test_reposting_the_year_end_reads_the_card(): void
// post through 2027-01-01 (forced −5.000); add a posted-card Leave VL line 2026-05-04 vl_with_pay 2.000 + row;
// repostYearEnd → forced '-3.000'; grant:{emp}:SPL:2027 still there
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveCardReadingTest.php`
Expected: 6 FAIL. The withoutPay test gets `'1.000'`.

- [ ] **Step 3: Make the changes listed above**

- [ ] **Step 4: Run them and see them pass, then run the Leave suite**

Run: `php artisan test --compact tests/Feature/Leave`
Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: forced leave, credits and WOP read posted leave cards`

---

### Task 4: Typing and posting a card

**Files:**
- Create: `app/Services/Leave/LeaveCards.php`
- Test: `tests/Feature/Leave/LeaveCardsTest.php`

**Interfaces:**
- Consumes:
  - Task 2 models.
  - Task 3: `LeavePosting::grantYear`, `repostYearEnd`.
  - `LeaveLedger::balances()`, `CscConversion::days()`.
- Produces:
  - `LeaveCards::addLine(Employee $employee, int $year, array $data): LeaveCardLine`.
  - `LeaveCards::updateLine(LeaveCardLine $line, array $data): void`.
  - `LeaveCards::deleteLine(LeaveCardLine $line): void`.
  - `LeaveCards::post(LeaveCard $card): void`.
  - `LeaveCards::particulars(CardLineKind $kind, ?LeaveType $type, string $days, ?string $text): string`.
  - `LeaveCards::fill(CardLineKind $kind, ?LeaveType $type, string $days): array<string, string>`.
  - `LeaveCards::days(string $dhm): string`.
  - `LeaveCards::dhm(string $days): string`. It turns days back into `D-H-M` in 8-hour days, with minutes = round(days × 480); for example `'2.500'` gives `'2-4-0'`.
  - Data keys: `kind`, `leave_type`, `dhm` (`D-H-M`), `month`, `posted_on`, `particulars` (Other only), the six amounts, `remarks`.
  - Every method throws `ValidationException` keyed by field.

**Helpers:**
- `days()`: `'0-5-40'` becomes `CscConversion::days(D×480 + H×60 + M)`.
- `particulars()` writes the Particulars:

| Kind | Particulars |
|---|---|
| Opening | `Balance as of 12/31/{year−1}` |
| Earned | `EARNED LEAVE` |
| Tardiness | `{dhm} T/U` |
| Leave | `{dhm} {code}` |
| Returned | `RETURNED {dhm} {code}` |
| Monetization | `{dhm} MONETIZATION` |
| Other | the text |

  - `{dhm}` is `D-H-M` from `days`, in 8-hour days.
- `fill()` gives the amount HR would write; the form uses it:

| Line | Amount |
|---|---|
| Tardiness, Monetization, Leave VL/FL/EL | `vl_with_pay = days` |
| Leave SL | `sl_with_pay = days` |
| Returned VL/FL/EL | `vl_earned = days` |
| Returned SL | `sl_earned = days` |
| anything else | nothing |

**Line rules:**
- **The card.** `addLine` finds or creates the employee's card for `$year`.
  - A new card is a draft when the employee has no posted card. Otherwise it is created posted.
  - A line on another year's card while a draft exists is refused: `Post the {draft year} card first.`
- **Dates.**
  - An Opening line is dated `{year−1}-12-31`.
  - Every other line must be dated in the card's year.
- **Opening.**
  - An Opening line is allowed only on a draft, and only once per card.
  - Its `vl_earned` and `sl_earned` are the VL and SL balances.
  - It cannot be deleted from a posted card: `The opening stays; edit it instead.`
- **Before the start only.**
  - Earned lines dated on or after the start are refused: `The system writes EARNED LEAVE from {start F Y}.`
  - Tardiness needs `month`. A month on or after the start month is refused: `The system writes T/U from {start F Y}, from the DTR.`
  - Leave dated on or after the start is refused: `File leave from {start F Y} on as a leave application, so the DTR sees its dates.`
- **Other.**
  - Other needs `particulars`, at most 120 characters.
  - Text matching `/earned|t\/u/i` is refused: `Use the type for EARNED LEAVE or T/U.`
- **Amounts.** Each amount is optional and matches `^\d{1,3}(\.\d{1,3})?$`. `dhm` matches `^\d{1,3}-\d{1,2}-\d{1,2}$`.

**Ledger rows.** On a posted card only; a draft writes none:

| Line kind | VL | SL | Type row (SPL, WL) | Kind / key |
|---|---|---|---|---|
| Opening | `vl_earned`, written even when 0 | `sl_earned`, even 0 | — | `Opening`, `opening:{emp}:VL` / `opening:{emp}:SL` |
| Leave | `vl_earned − vl_with_pay` | same for SL | `−days` | `LeaveCard`, no key |
| Returned | same | same | `+days` | `LeaveCard` |
| Earned, Tardiness, Monetization, Other | same | same | — | `LeaveCard` |

- A zero net makes no row, except for the Opening.
- Rows are dated `posted_on`. Remarks = Particulars. `created_by_user_id` = `auth()->id()`.
- A change rewrites the line's rows. Delete them by `leave_card_line_id`, then insert.

**After a change on a posted card**, inside the same transaction:
- When the change lowers VL and the employee's VL total ends below zero, roll back with `VL would go below zero. Put the days over the balance under WOP.` SL works the same way.
- Then `repostYearEnd(collect([$employee]), $card->year)`.

**`post()`:**
- Lock the card row with `lockForUpdate`.
- Refuse a card that is not a draft.
- Refuse a card without exactly one Opening line: `Type the opening balance first.`
- Then:
  1. Delete the employee's ledger rows of kind Opening without `leave_card_line_id`, and every row with `posting_key LIKE "opening-fix:{emp}:%"`.
  2. Write every line's rows.
  3. Set `posted_at` and `posted_by_user_id`.
  4. Run `grantYear` for the card's year, then `repostYearEnd` for it.
  5. Log one activity entry: `Posted the {year} leave card`.
- No below-zero refusal at Post (spec).

- [ ] **Step 1: Write the failing tests**

```php
test_the_first_card_is_a_draft_and_writes_no_rows()
test_posting_replaces_the_system_opening()             // system Opening VL 12 + opening-fix row; card opening 10 → only card rows; balance VL 10 + card lines + system Oct/Nov credits
test_posting_gives_the_years_grant()                   // SPL 3.000, WL 5.000 keyed grant:{emp}:SPL:2026; a Leave SPL 1-0-0 line → SPL 2.000
test_posting_needs_one_opening()
test_a_later_card_is_posted_from_the_start()           // after 2026 posted, a 2027 Monetization line writes a row at once
test_a_line_on_another_year_waits_for_the_draft()
test_earned_tardiness_and_leave_from_the_start_are_refused()   // three cases, exact messages
test_september_tardiness_dated_in_december_is_allowed()        // month 2026-09, posted_on 2026-12-10
test_other_text_cannot_be_earned_or_tardiness()
test_hr_cannot_take_vl_below_zero_after_posting()
test_a_card_that_posts_below_zero_is_not_refused()
test_a_change_after_the_year_end_reposts_it()          // post through 2027-01-01, then add Leave VL line on the posted 2026 card → forced recomputed
test_particulars_and_fill_follow_the_picker()           // dataProvider over the two tables above
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveCardsTest.php`
Expected: FAIL, class `LeaveCards` not found.

- [ ] **Step 3: Write `LeaveCards` by the rules above.** Each public method runs in one `DB::transaction`.

- [ ] **Step 4: Run them and see them pass, then run the Leave suite**

Run: `php artisan test --compact tests/Feature/Leave`
Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: type and post leave cards into the ledger`

---

### Task 5: Filing leave while HR types cards

**Files:**
- Modify: `app/Services/Leave/LeaveDayCounter.php:32` (`count`)
- Modify: `app/Services/Leave/LeaveApplications.php`: `file`, `update`, `cancel`, `disapprove`, `charge`, `draw`, and a new `finalDtrsCovering`.
- Modify: `app/Filament/Resources/LeaveApplications/Actions/FileLeaveAction.php:56`, `ApproveLeaveApplicationAction.php:36`
- Test: `tests/Feature/Leave/LeaveFilingDuringCardsTest.php`

**Interfaces:**
- Consumes: `LeaveCard::draftFor` (Task 2); `LeavePosting::clearYearEnd`, `repostYearEnd`, `isYearClosed` (Task 3).
- Produces:
  - `LeaveDayCounter::count(..., CarbonImmutable $start, bool $previousYearAllowed = false)`. SPL and WL dates may then be in the current year or the previous year, but both dates must be in the same year.
  - `LeaveApplications::finalDtrsCovering(LeaveApplication $application): Collection<int, DtrUpload>`: the employee's uploads with `finalized_at` set whose period overlaps the application's dates.

**Changes:**
- **Drafts.** `file()` and `update()` refuse when `LeaveCard::draftFor($employee)` is not null.
  - The employee sees `HR is updating your leave card.`
  - Staff see `HR is updating this employee's leave card. Post it first.`
  - The error is keyed `employee_id`.
- **Previous-year SPL and WL.** `charge()` and `preview()` pass `previousYearAllowed: auth()->user()?->isStaff() ?? false`.
- **An application dated in an earlier year** (its `date_to` year is before today's year):
  - It is charged against `LeaveLedger::balances($employee, Dec 31 of that year)`.
  - Its Application rows are dated its `date_to`.
  - When that year is closed, `file()` and `update()` call `clearYearEnd` for the employee and that year before charging, and `repostYearEnd` after drawing.
- **Cancel and disapprove** call `repostYearEnd` for the year of `date_from` after giving back. Keep `giveBack()`'s existing rule that SPL and WL from a closed year are not given back.
- **Final DTR notice.** After a successful file in `FileLeaveAction`, and after an approval, staff get a warning notification when `finalDtrsCovering()` is not empty: `The DTR for {F Y} is final. Reopen it and mark it final again so these days count as leave.` The notification lists one month per DTR.

- [ ] **Step 1: Write the failing tests**

```php
test_filing_is_refused_while_the_card_is_a_draft()      // employee A draft → refused (both messages, by role); employee B files fine
test_changing_a_pending_application_is_refused_while_the_card_is_a_draft()
test_hr_files_last_years_spl_and_an_employee_cannot()   // today 2027-01-10: staff file SPL 2026-11-16 → OK; employee role → refused
test_a_previous_year_spl_is_charged_against_that_years_balance()
// 2026 SPL used 3 (posted card), year end posted; staff file SPL 2026-12-01 → days_without_pay 1.000; SPL balance today '3.000'
test_late_vacation_leave_reposts_the_forced_leave()     // year end posted (forced −5); staff file VL for 2 days in Nov 2026 → forced −3; rows dated date_to
test_a_cancelled_late_leave_reposts_the_forced_leave()
test_staff_are_told_which_final_dtr_to_reopen()         // Livewire FileLeaveAction on an October date with a Final October DTR → notification text
```

Fix today's date with `$this->travelTo()`, as the existing year-end tests do.

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveFilingDuringCardsTest.php`
Expected: FAIL.

- [ ] **Step 3: Make the changes listed above**

- [ ] **Step 4: Run them and see them pass, then run the Leave suite**

Run: `php artisan test --compact tests/Feature/Leave`
Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: leave filing waits for a draft card; late 2026 leave`

---

### Task 6: The card's rows

**Files:**
- Create: `app/Services/Leave/LeaveCardRows.php`, `app/Services/Leave/CardLineView.php` (final readonly)
- Test: `tests/Feature/Leave/LeaveCardRowsTest.php`

**Interfaces:**
- Consumes:
  - Task 2 models.
  - `LeaveCards::dhm` (Task 4).
  - `DtrDeduction::withoutPayMany`.
  - `LeaveLedger::balance`.
- Produces:
  - `LeaveCardRows::for(Employee $employee, int $year): array{card: ?LeaveCard, lines: list<CardLineView>, years: list<int>}`.
  - `LeaveCardRows::oldBalanceSources(LeaveCard $card): array{dtrs: Collection<int, DtrUpload>, applications: Collection<int, LeaveApplication>}`.
  - `CardLineView(?LeaveCardLine $line, CarbonImmutable $period, string $particulars, string $vlEarned, string $vlWithPay, string $vlBalance, string $vlWithoutPay, string $slEarned, string $slWithPay, string $slBalance, string $slWithoutPay, string $remarks, bool $isOpening)`. `$line` is null for a system line.

**Rows:**
- **Card lines** of the year's card, draft or posted, come from their columns.
- **System lines** are the employee's ledger rows without `leave_card_line_id`, dated in the year.
  - Leave out the system Opening rows and `opening-fix:` rows when the employee has a card with an Opening line. A draft is about to replace them.
  - Group rows by `(kind, leave_application_id, dtr_upload_id, posted_on, period)`.
  - VL: the positive sum goes to Earned; the negative sum goes to W/P as a positive figure. SL is the same.
  - Rows on other types show only in the Particulars.
- **Particulars of a system line:**

| Kind | Particulars |
|---|---|
| MonthlyCredit | `EARNED LEAVE` |
| Application | `{dhm} {TYPE}` |
| Cancellation | `CANCELLED {dhm} {TYPE}` |
| DtrDeduction | `T/U {M Y of period}` |
| YearlyGrant, Lapse | `{dhm} {TYPE} {kind label}` |
| Opening | `Opening balance` |
| others | `LedgerKind::getLabel()` |

- **Remarks of a system line:** the application's `dates()`, otherwise the row's remarks.
- **WOP of a system line:**
  - An application's `days_without_pay` goes to SL WOP for SL. For a type SOURCES charges to VL, it goes to VL WOP.
  - A DTR's `withoutPayMany` amount goes to VL WOP.
- **Brought forward:** the VL and SL ledger rows dated before 1 January of the year, less the rows of this year's card lines and the left-out system openings.
- **Order:** by `posted_on`, then `created_at`. An Opening is always first.
- **Balance:** starts at the brought-forward figure. Each line adds `earned − withPay`. An Opening adds its amounts and shows only in Balance.
- **Years:** the years with a card or ledger rows, plus the current year, newest first.

**`oldBalanceSources`:** applies only when the card is posted and the employee's VL or SL total is below zero. It returns:
- the Final DTRs with DtrDeduction rows created before `posted_at`, and
- the standing applications with Application rows created before `posted_at`.

Otherwise both collections are empty.

- [ ] **Step 1: Write the failing tests**

```php
test_the_last_balance_equals_the_ledger_balance()       // posted card + MonthlyCredit + DtrDeduction + Application → last vlBalance === LeaveLedger::balance(VL), same SL
test_a_draft_shows_the_balance_it_will_post()            // draft opening 10 + lines, system Opening 12 left out → last VL = 10 + lines + system credits
test_system_lines_fall_in_date_order_among_card_lines()
test_a_new_year_starts_from_the_brought_forward_balance()
test_a_negative_balance_names_what_drew_on_the_old_one()
// system Opening VL 3; October DTR final deducting 2; post card with opening 0.5 → VL −1.5; oldBalanceSources dtrs = [that upload]
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveCardRowsTest.php`
Expected: FAIL, class not found.

- [ ] **Step 3: Write `LeaveCardRows` and `CardLineView`**

- [ ] **Step 4: Run them and see them pass**

Run: same. Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: leave card rows with running VL and SL balances`

---

### Task 7: The pages

**Files:**
- Create: `app/Filament/Pages/LeaveCards.php` and `resources/views/filament/pages/leave-cards.blade.php`. This is the list: nav group Leave, `$navigationSort = 3`, title `Leave Card`, implements HasTable.
- Create: `app/Filament/Pages/LeaveCardSheet.php` and `resources/views/filament/pages/leave-card-sheet.blade.php`. This is one card, not in the nav, slug `leave-card`.
- Modify: `app/Filament/Resources/Employees/RelationManagers/LeaveLedgerEntriesRelationManager.php:80`. Add a header action **Leave card** with a URL to the card.
- Modify: `public/css/dtr.css` (the grids part), `docs/design.md`. Add a "Leave card" section.
- Test: `tests/Feature/Leave/LeaveCardPagesTest.php`

**Interfaces:**
- Consumes:
  - `LeaveCardPolicy`.
  - `LeaveCards::addLine`, `updateLine`, `deleteLine`, `post`, `particulars`, `fill`, `days`.
  - `LeaveCardRows::for`, `oldBalanceSources`.
  - `LeaveLedger::balances`.
- Produces: `LeaveCardSheet::getUrl(['employee' => $id, 'year' => $year])` (query parameters).

**List (`LeaveCards`):**
- A table of active employees: name (searchable, last then first), office, position, and the current year's card status (`No card` / `Draft` / `Posted`).
- Rows link to the card.
- `canAccess()` checks `viewAny`.

**Card (`LeaveCardSheet`):**
- **State.**
  - `#[Locked] public int $employeeId` is set in `mount()` from the `employee` query parameter, then `findOrFail` and `Gate::authorize('viewAny', LeaveCard::class)`.
  - `#[Url] public int $year` defaults to the current year.
- **Top of the page.**
  - Heading: the employee's name. Below it: office, position, and the current VL, SL, SPL and WL balances.
  - At the top left: the year select and **Print** (`route('leave-cards.print', …)`, opens in a new tab).
  - On a draft, a callout: `Draft: these lines do not count yet. Post the card when it matches the Excel card.`
  - When `oldBalanceSources()` is not empty, a danger callout lists those DTRs and applications, each linked.
- **Table**, 1024 px and wider:
  - Columns: Period, Particulars, VL Earned, W/P, Balance, WOP, SL Earned, W/P, Balance, WOP, Remarks, actions.
  - Amounts have 3 decimals, are right-aligned with `tabular-nums`, and are blank when zero.
- **Below 1024 px**, each line is a block: Period · Particulars · Remarks, then a VL row and an SL row of four figures each.
- **Actions.** Each authorizes inside its own action.
  - **Add line** (`create`): Type select (Opening balance (on a draft without one), Earned leave, T/U, each `LeaveType`, Returned, Monetization, Other), D-H-M, Month (T/U), Period, Particulars text (Other), the six amounts, Remarks.
    - When the Type or D-H-M changes, the amounts refill from `LeaveCards::fill()`. HR may change them.
    - For an Opening, the form labels `vl_earned` and `sl_earned` as "VL balance" and "SL balance" and hides Period.
  - **Edit** (`update`) and **Delete** (`delete`, with confirmation): on card lines only.
  - **Post card** (`post`, with confirmation). Confirmation copy: `The card's lines will count, and this employee's opening on the Opening Balances page is replaced by the card's.`
  - Validation errors from `LeaveCards` show on their fields.

- [ ] **Step 1: Write the failing tests**

```php
test_staff_see_the_leave_card_list(); test_employees_cannot_open_it()          // 403
test_staff_open_an_employees_card()                                            // sees name, a line's particulars, balances
test_hr_adds_a_tardiness_line_with_csc_days()   // dhm 0-1-12, month 2026-09 → vl_with_pay '0.150'
test_hr_posts_a_draft()
test_an_october_earned_line_shows_its_refusal() // assertHasFormErrors with the Task 4 message
test_the_employee_leave_tab_links_to_the_card()
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/LeaveCardPagesTest.php`
Expected: FAIL, class not found.

- [ ] **Step 3: Build both pages, the CSS and the design.md section.** Check them in the browser at 1536, 1024 and 768 px: no sideways scroll.

- [ ] **Step 4: Run them and see them pass**

Run: same. Expected: PASS.

- [ ] **Step 5: Commit.** Example: `feat: leave card pages for HR's manual entry`

---

### Task 8: HRM-41 print

**Files:**
- Create: `app/Http/Controllers/PrintLeaveCardController.php`, `resources/views/leave/card-print.blade.php`
- Modify: `routes/web.php`. Inside the existing `auth`, `auth.session` group, add `Route::get('/leave-cards/{employee}/{year}/print', PrintLeaveCardController::class)->whereNumber('year')->name('leave-cards.print')`.
- Modify: `config/leave.php`. Add `'card' => ['doc_code' => 'HRM-41', 'effectivity' => 'September 30, 2022', 'revision' => '0']`.
- Test: `tests/Feature/Leave/PrintLeaveCardTest.php`

**Interfaces:**
- Consumes: `LeaveCardRows::for()` (Task 6).

**The controller** works like `PrintLeaveApplicationController`:
- `abort_unless(...canAccessPanel(...), 403)`.
- `Gate::authorize('viewAny', LeaveCard::class)`.
- Loads the employee with the office.

**The view** is self-contained, like `leave/print.blade.php`, on Letter landscape:
- Header lines: `Republic of the Philippines`, `Department of Health`, `Treatment and Rehabilitation Center-Caraga`, `Brgy. Anomar, Surigao City`, `EMPLOYEE'S LEAVE CARD`.
- Fields: Name, Office, Position, ETD (`date_hired` as `m/d/Y`), Status (employment status label).
- The 11-column table with HRM-41's headings. The `thead` repeats on every page, and a row never splits across pages.
- The footer sits in `@page` margin boxes: `Doc. Code: HRM-41`, `Effectivity Date: September 30, 2022`, `Revision No.: 0`, `Page No.: ` with `counter(page)`.
- A draft prints with `DRAFT` beside the title.

- [ ] **Step 1: Write the failing tests**

```php
test_staff_print_a_card()                    // 200; header lines, the name, "Doc. Code: HRM-41", a line's particulars
test_an_employee_cannot_print_a_card()       // 403
test_a_deactivated_account_prints_nothing()  // 403
```

- [ ] **Step 2: Run them and see them fail**

Run: `php artisan test --compact tests/Feature/Leave/PrintLeaveCardTest.php`
Expected: FAIL, route not defined.

- [ ] **Step 3: Write the route, controller, view and config.** Print a long card to PDF from Chrome once and check the page breaks.

- [ ] **Step 4: Run them and see them pass, then run the full suite**

Run: `php artisan test --compact`
Expected: all PASS (618 before this plan, plus the new ones).

- [ ] **Step 5: Commit.** Example: `feat: print the leave card as HRM-41`

---

## After the plan (for the user, not tasks)

- The 3 new tables and 1 new column reach the live DB with `php artisan dtr:backup`, then `php artisan migrate`, when the user says so.
- HR types and posts the cards of employees who are about to file SPL or WL first. Until a card is posted, SPL and WL are 0 in the system.
