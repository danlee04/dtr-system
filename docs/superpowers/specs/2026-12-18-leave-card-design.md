# Leave Card: HR's card in the system — design

2026-12-18. For HR of TRC Caraga.

## Intent

HR keeps each employee's leave on an Excel leave card (HRM-41, "Employee's
Leave Card"): one sheet per employee per year, every credit, leave, tardiness
and monetization on its own line, the VL and SL balances running down the
right. HR wants the card in the system, typed by hand, and wants to stop
using the Excel.

HR's card is the truth (the user, 2026-12-18). What HR types on the card is
what the system's balance is built from: one balance on every screen, not a
card beside the system (the user chose this over a separate record).

## Goals

1. A **Leave Card** link in the sidebar opens a page where HR picks an
   employee and sees their card for a year, laid out as HRM-41: Period,
   Particulars, VL (Earned, Abs. Und. W/P, Balance, Abs. Und. WOP), SL (the
   same four), Remarks. The balance runs line by line and is computed, never
   typed.
2. HR **adds, edits and deletes card lines by hand** ("mano-mano"), the way
   the Excel card is filled in.
3. The system **shows its own lines on the same card**: the monthly EARNED
   LEAVE from October, the T/U of each DTR marked final, leave applications,
   forced leave and the lapse on 31 December, the yearly SPL/WL grants.
4. The card's lines are the balance: the Balances page, leave filing, DTR
   deductions and the employee's own screens all read the same figures.
5. HR **prints** a card as HRM-41.

## Non-goals

- Uploading or importing the Excel file (the user: manual only). HR types
  each card.
- Cards for years before 2026. The 2026 card's first line, "Balance as of
  12/31/2025", is where the history starts.
- Changing how the system computes the monthly credit, a DTR's T/U, or
  forced leave. They only start reading the card's lines.
- An Excel export of the card; employees seeing their own card (my call:
  staff only, as HR asked for an HR page).

## Anti-goals

- **A line counted twice**: the same month's EARNED LEAVE or T/U, once typed
  by HR and once posted by the system; a leave typed on the card and also
  filed as an application.
- An employee's balance going wrong while HR is halfway through typing their
  card.
- The system quietly changing an amount HR typed.

## What the data shows (the user's Excel and the live DB, 2026-12-18)

The template (`2026_Leave Card.xlsx`, kept in `storage/app/samples`, never in
the repo): header lines Republic of the Philippines / Department of Health /
Treatment and Rehabilitation Center-Caraga / Brgy. Anomar, Surigao City /
EMPLOYEE'S LEAVE CARD; Name, Office, Position, ETD, Status; columns PERIOD,
PARTICULARS, VACATION LEAVE (EARNED, ABS UND. W/P, BALANCE, ABS UND. WOP),
SICK LEAVE (the same), REMARKS. Footer: Doc. Code: HRM-41, Effectivity Date:
September 30, 2022, Revision No.: 0, Page No.

Particulars are `days-hours-minutes TYPE` (`1-0-0 SPL`, `0-5-40 T/U`,
`30-0-0 MONETIZATION`) or a word (`EARNED LEAVE`). Types seen on the 110
cards: EARNED LEAVE, T/U, WL, SL, SPL, VL, FL, EL, MONETIZATION, solo parent,
RETURN/RETURNED (leave given back), and a few others (maternity, calamity,
study, rehabilitation, SLBFW). SPL, WL and solo parent lines carry no VL or
SL amount. **EL is emergency leave** (the user); the cards charge it to VL
(94 of 97 rows). The cards' T/U lines cover January to September; the system
computes T/U from October on, from the uploaded DTRs.

The live DB:
- **Openings are wrong for most employees.** The Opening Balances page asked
  for balances as of Sep 30, 2026. Of 103 cards that match one employee, 63
  openings equal the card's balance on Oct 31, so the October credit is
  counted twice (1.25 VL and 1.25 SL too many).
- **The cards have October–December leave the system lacks** (FL 88, SL 76,
  WL 93, SPL 55, VL 43 rows); the system holds one leave application. For 6
  employees the October DTR marked final already took SL or VL for days the
  card shows as leave.

## Approaches

- **One balance (chosen by the user).** Card lines HR types are ledger
  entries; the system's own entries show on the card as lines. Costs rules
  that stop a line being counted twice (below).
- **A separate record.** A digital copy of the Excel with its own balance,
  touching nothing else. Simplest, but two balances that already disagree
  (the openings above) for HR to keep right. Not chosen.
- Dropped earlier: an Excel import (the user wants manual entry).

## Design

### A card line

A card line is one row on the card: a Period date, Particulars, Remarks, and
up to six amounts. The ledger (`leave_ledger_entries`) keeps one row per
leave type, so a card line groups the ledger rows it makes (my call: a
`leave_card_lines` table, ledger rows pointing to their line):

- VL Earned / SL Earned: a positive row on VL / SL.
- VL / SL Abs. Und. W/P: a negative row on VL / SL.
- VL / SL Abs. Und. WOP: no balance change; kept on the line, and counted as
  days without pay where the system counts them (the monthly credit table).
- SPL and WL lines (no VL/SL column): a row on that type's balance from the
  Particulars days, minus for leave, plus for a return. Solo parent and the
  other special leaves stay untracked, as today: the line is kept and moves
  no balance (my call).

### Adding a line

"Add line" asks for: Period (date), a Type picker (EARNED LEAVE, T/U, VL,
SL, FL, EL, SPL, WL, the other leave types, MONETIZATION, RETURNED, Other),
days-hours-minutes, the six amounts, Remarks; Other takes free text for
Particulars. The picker writes Particulars as on paper (`0-5-40 T/U`) and
fills the amount HR would write, which HR may change: T/U through the CSC
table (`CscConversion`), VL/FL/EL leave and monetization into VL W/P, SL
into SL W/P, SPL/WL into that type's days.

HR edits and deletes card lines; the system's lines cannot be edited and are
corrected by a new line (as the existing adjustment works). Every change is
in the activity log.

### Who writes which line (the rules against counting twice)

The system started on 1 October 2026 (`LEAVE_START_DATE`). From that date it
writes the credits and the T/U, and leave needs dates for the DTR:

| Line | Before Oct 1, 2026 | From Oct 1, 2026 |
|---|---|---|
| Opening ("Balance as of 12/31/2025") | HR | — |
| EARNED LEAVE | HR | system only; "Add line" refuses it |
| T/U | HR | system only (DTR Final); "Add line" refuses it |
| Leave (VL, SL, FL, EL, SPL, WL, …) | HR | a leave application ("File leave", which exists); "Add line" refuses it |
| Monetization, returns, corrections | HR | HR |
| Forced leave, lapse (31 Dec), grants (1 Jan) | system | system |

The refusals name what to do instead ("The system writes EARNED LEAVE from
October", "File leave from October as a leave application, so the DTR sees
its dates").

HR's October–December leave from the Excel is filed with "File leave". A DTR
already marked final keeps the days it took as absent until HR reopens it
and marks it final again. My call: after filing a leave whose dates fall in
a DTR marked final, the system says so and names the DTR to reopen (no such
notice exists today).

### A card is a draft until HR posts it (my call)

Typing a card takes a while. If each line counted as it was typed, the
employee's balance would be wrong halfway (the system's opening gone, half
the year typed), and leave filed then would be charged against it. So:

- A new card is a **draft**: HR types every line; the card shows its running
  balance; nothing changes the employee's balance yet.
- **Post card** makes it count, in one step: the card's lines become ledger
  entries, and the system's opening for that employee (typed on the Opening
  Balances page, with its corrections) is removed, since the card's opening
  and lines replace it. The employee is then locked on the Opening Balances
  page.
- After posting, each line HR adds, edits or deletes counts at once.
- **No leave is filed for an employee whose card is a draft** (the user,
  2026-12-18), by HR or by the employee: their balance is still the old one
  (VL and SL 1.25 too high for 63 employees, SPL and WL 0), and posting does
  not charge an application again. Filing says "HR is updating your leave
  card." Every other employee files as usual.
- **Post is never refused for a balance below zero** (my call: the card is
  the truth). When the posted card leaves VL or SL below zero, the card shows
  it and names the DTRs marked final and the applications that drew on the
  old balance, for HR to set right.
- After posting, a change HR makes that would take the employee's VL or SL
  total below zero is refused; the excess goes under WOP (as the existing
  adjustment checks the total).
- A RETURNED line gives back leave typed on the card (my call). Leave filed
  as an application is given back by cancelling it, as today.

### The yearly grants

The system never granted SPL and WL for 2026 (it started in October), so
SPL/WL lines typed for January–September would take those balances below
zero. Posting a 2026 card gives the employee the 2026 grant (SPL 3, WL 5) the
system would have given on 1 January (my call), so the December lapse is
right.

### Year end, 31 December 2026

Forced leave and the lapse post by themselves on 31 December, reading the VL
taken in the year. They must also read the card's VL, FL and EL lines and
EL applications. HR will likely still be typing cards and filing the
October–December leave after that date:

- When something dated in a year whose end is already posted changes for an
  employee (a card posted, a card line added, edited or deleted, an
  application filed, changed, cancelled or disapproved), the system
  recomputes that employee's forced leave and lapse for that year (my call),
  so a 2026 FL filed in January is not charged twice.
- **HR may file SPL and WL dated in the previous year** (the user,
  2026-12-18); an employee files them for the current year only, as today.
  Without this, the 148 SPL/WL lines of October–December 2026 on the cards
  could not be filed after 1 January.

### Order and dates

Lines are dated with their Period. The card lists every line, HR's and the
system's, by date; lines on the same date keep the order they were entered
(my call: with manual entry, a line typed late lands in its date's place,
and the running balance follows that order). The card for a year starts from
the balance carried from the year before.

### The page

- **Leave Card** in the sidebar's Leave group. A list of employees with the
  search at the top left (page rules); a card per employee with a year
  dropdown, "Add line", "Post card" (on a draft), and "Print". The employee
  page's Leave tab links to the card.
- Fits 1536–768 px with no sideways scroll; the card's eleven columns need a
  compact layout at tablet width (builder: design it, and update
  `docs/design.md`).

### Print

HRM-41 from the browser, as the leave form is printed today: the header and
fields above, the table, and the footer (Doc. Code: HRM-41, Effectivity
Date: September 30, 2022, Revision No.: 0, Page No.). One employee and year
per print, running onto more pages when the lines do.

## Constraints

- The live DB is the only DB: nothing changes live data during building;
  the new tables reach it by migration, after a backup.
- CLAUDE.md security rules: a Policy on the new model (staff only),
  `authorize()` in every action, `#[Locked]` on server-owned Livewire state,
  no raw HTML for names, Particulars or Remarks.
- Screens 1536–768 px, no sideways scroll; page consistency rules; English in
  the UI. TDD; Pint. No new dependency.

## Builder notes from the code (not questions)

- `LeavePosting::firstUnpostedMonth` and `firstOpenYear` read the highest
  month or year posted across all employees. Card rows must not use the
  monthly-credit or yearly-grant kinds for HR's lines.
- `DtrDeduction::withoutPayMany` finds the VL balance before a DTR by row id,
  not by date. Rows from a card posted later get newer ids than October's
  deductions; an October DTR's days without pay must not change because of
  that.
- `DashboardFigures`, `EmployeeOverview` and `WaitingForHr` look for an
  opening row; an employee whose card is posted has one (the card's).
- `LeaveLedger::lastCredit` reads the system's credits; unaffected, since HR
  types no EARNED from October.
- `LeaveDayCounter::count` refuses SPL and WL dated outside the current year;
  HR's previous-year filing needs that rule changed for staff only.
- The live ledger (read 2026-12-18): VL and SL openings only (no SPL, WL or
  FL), October and November credits, 66 October DTR deduction rows, one
  cancelled application, no adjustments.

## Left to the builder

The table and model shapes, how a draft is stored, the compact tablet
layout, the print page breaks, and the Particulars text the picker writes for
each type.
