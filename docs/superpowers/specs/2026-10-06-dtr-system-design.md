# DTR System — Design

Status: draft for review · 2026-10-06
Repository: `C:\laragon\www\dtr-system` → `http://dtr-system.test`

## Context

HR at DTRC computes every employee's tardiness and undertime by hand. Someone
reads the biometric logs, compares each one with the person's schedule, adds up
the minutes, and types CS Form 48. It takes days every month, and the
arithmetic is easy to get wrong.

This system replaces that work. It is a standalone Laravel application,
separate from the HRIS by HR's own choice: the HRIS had planned a "Phase 2b:
DTR", and HR decided to build it as its own system instead. If the two are
ever linked, `employee_number` is the shared key.

It runs on a local server inside the hospital network, and only HR uses it.
The design was agreed section by section in chat on 5–6 October 2026. This
document collects it, together with the decisions made while writing it down,
which are listed under **Decisions to review**.

## Goal

For any month, HR opens the system and finds correct late, undertime and
absence figures for every employee, without computing anything by hand, and
prints CS Form 48 from them.

"Correct" is not taken on trust. Before the system replaces the manual
process, one past month that HR already computed by hand is run through it,
and every difference is explained (see **Testing**).

## Scope

**In v1**

- Employees and offices, by CSV import or one at a time.
- Schedules: fixed templates assigned to employees, and a monthly duty roster
  for staff who rotate.
- Holidays and work suspensions.
- Exceptions: leave, official business (OB) and travel order (TO), for a whole
  day or half a day.
- Pulling logs from the biometric device(s) on the LAN, every 15 minutes and
  on demand.
- Computing late, undertime and absences for every employee and day.
- Corrections that never edit a raw log: an added manual punch, or an ignored
  punch, each with a reason.
- Reports: CS Form 48 (PDF), a monthly summary (screen and Excel), CSC
  day-equivalents, habitual tardiness.
- Closing each employee's month: finalize and reopen.
- Two roles: `admin` and `hr`.

**Not in v1**

- Leave applications and leave credits. They are the next phase; until then
  the CSC conversion is a report and deducts nothing.
- Logins for employees or department heads.
- Importing USB `.dat` files. The device interface leaves room for it.
- Habitual undertime, overtime, night differential.
- The device pushing logs to the server (ADMS).

## What HR told us

| Question | Answer |
|---|---|
| Biometric device | On the LAN with an IP address; the system pulls the logs |
| Schedules | Mixed. Fixed templates such as Regular (Mon–Fri, 8–12 and 1–5), 4-Day Week (Mon–Thu, 8–12 and 1–7) and Driver (Mon–Fri, 7–12 and 1–4), plus a rotating duty roster (AM, PM, Night) for nurses |
| Punches per day | Four: AM in, lunch out, lunch in, PM out |
| Tardiness rule | No grace period and no flexi-time. 8:01 against an 8:00 schedule is one minute late |
| Outputs | CS Form 48, monthly summary, CSC conversion of minutes to days, habitual tardiness flag |
| Exceptions | Holidays and suspensions, OB/TO, leave, forgotten punches |
| Users | HR only |
| Employee data | CSV import plus manual entry |

Assumptions stated during the design and not corrected:

- `employee_number` is the stable key for an employee.
- Time is counted in whole minutes. Seconds are dropped: 8:00:59 is 8:00.
- A shift that crosses midnight belongs to the date it starts on.
- The CSC conversion is a report only.
- Job Order and Contract of Service personnel have no leave credits, so their
  figures stay in minutes. **Changed 2026-11-03:** HR computes tardiness and
  undertime for permanent and co-terminous staff only; job order and contract
  of service DTRs are read and shown, not computed (see **DTR upload**).

## Approach

**Raw punches are immutable, computed days can be rebuilt, and a finalized
month is frozen.**

Every log read from a device is stored exactly as read and is never edited or
deleted. A computed table, `attendance_days`, holds one row per employee per
date. It is rebuilt from the raw punches whenever something that affects it
changes: a sync, a schedule, a roster entry, an exception, a holiday, a
correction. When HR finalizes an employee's month, that month stops changing.

Two alternatives were rejected:

- **Computing live on every report.** The schema is simpler, but a schedule
  change next month would quietly rewrite a DTR that has already been signed,
  and 130+ employees × 31 days would be recomputed for every report.
- **An editable DTR grid**, the way much commercial software works. It is fast
  for HR, but the original log is lost and nothing records why a time changed.
  That is not acceptable for a government DTR.

Logs are **pulled** from the device rather than pushed to the server (ADMS), so
no unauthenticated endpoint has to be opened for the device to call.

## Architecture

Laravel 13, PHP 8.4, Livewire 4, Filament 5, Tailwind v4, MySQL 8, PHPUnit.
The application timezone is `Asia/Manila`. The device records local time with
no zone, so an application running in UTC would put every late eight hours
off.

One Filament panel serves the whole application at `/`, with Filament's own
login. Roles are a `role` column on `users`; two roles do not justify
`spatie/laravel-permission`.

All attendance logic lives in `app/Services/Attendance/`, and Filament pages
and actions only call it. The services are where the tests concentrate, and
the leave module will later reuse `ScheduleResolver` to count working days
without going through a screen.

| Service | Responsibility |
|---|---|
| `DeviceSync` | Reads one device through a `PunchSource`, stores new punches, records the run |
| `ScheduleResolver` | Answers "what is this employee's schedule on this date?" as concrete datetimes |
| `PunchMatcher` | Picks the punches that belong to one employee-day and assigns them to slots |
| `DayCalculator` | Turns expected blocks and matched punches into late, undertime, absence, status and issues |
| `AttendanceRecomputer` | Recomputes the employee-days an input change affects; never writes a finalized month |
| `MonthClosing` | The finalize and reopen rules |
| `CscConversion` | Minutes to day-equivalents, using the CSC table |
| `HabitualTardiness` | Applies the CSC habitual tardiness rule to finalized months |
| `MonthlySummary` | The month's figures per employee, for the screen and the Excel file |
| `Form48Exporter` | Builds the CS Form 48 PDF |

Outside the attendance namespace: `app/Services/EmployeeImporter.php` for the
CSV import, and `app/Services/Backup/DatabaseDump.php` for `dtr:backup`,
modelled on the HRIS.

Device access sits behind an interface in
`app/Services/Attendance/PunchSources/`:

```php
interface PunchSource
{
    /** @return iterable<RawPunch> biometric ID, punched_at, raw state */
    public function fetchPunches(Device $device): iterable;

    public function deviceTime(Device $device): CarbonImmutable;

    public function setDeviceTime(Device $device, CarbonImmutable $time): void;

    /** @return iterable<DeviceUser> biometric ID and the name stored on the device */
    public function deviceUsers(Device $device): iterable;
}
```

`ZktecoPunchSource` is the first implementation. Tests use a `FakePunchSource`
that serves punches held in memory.

**New packages** (approving this spec approves them): `filament/filament` 5,
`barryvdh/laravel-dompdf`, `spatie/laravel-activitylog` (the HRIS uses it too),
and one ZKTeco library chosen by the probe (see **Device sync**). Excel files
are written with OpenSpout, which Filament already requires.

### Screens

| Screen | Contents | Roles |
|---|---|---|
| Dashboard | Built 2026-11-03 for the DTR upload design (the sync figures first planned here went with Plan 2b), laid out after HR's reference: last month's late and undertime as days of leave with a bar per weekday; leave to approve, staff out today and last month's absences; quick actions and who is out today; last month's DTRs uploaded; the next step (opening balances before the system takes over, then the missing DTRs); this year's leave by type; the share of days at work begun on time; the offices furthest behind on DTRs; the newest leave applications. The DTR figures are kept 10 minutes. Employees keep their own widgets | admin, hr |
| Employees | List, add/edit, CSV import, biometric ID, office, status, hire and separation dates; schedule assignments as a tab; a bulk action that assigns a schedule to the selected employees. Since 2026-11-04 an employee's page follows a reference HR chose. Its Overview tab holds cards for last month's lates, the four balances and the schedule, then the job details, the name and a **Needs a look** card. That card shows the first of these: no schedule, no opening balances (only for someone hired before the system took over), leave waiting for approval, or ten or more lates last month. The Leave tab shows the balances above its rows. An employee's photo takes the place of the initials. HR uploads it in the employee form, and the employee on their Profile page. It must be a JPG, PNG or WebP of up to 10 MB, and is cropped square. It is kept on the private disk and shown through signed links that last 30 minutes. A replaced or removed photo's file is deleted | admin, hr |
| Offices | Name, and the head who signs Form 48 as "In Charge" | admin, hr |
| Schedules | Templates: code, name, work days, one or two blocks | admin, hr |
| Duty roster | Monthly grid of every active employee × dates, 25 rows a page, with an office filter; each cell holds a schedule code, OFF, or nothing. The whole month stays loaded, so the filter and the pages lose nothing typed; Save writes every row, unsaved cells are counted on the server, and the month cannot change while any are unsaved | admin, hr |
| Holidays & suspensions | Dated list | admin, hr |
| Exceptions | Leave, OB and TO per employee and date range | admin, hr |
| Attendance | One employee-month: each day's schedule, punches, late, undertime, status and issues; add a manual punch, ignore a punch | admin, hr |
| Unmatched logs | Logs whose biometric ID belongs to no employee, grouped by ID | admin, hr |
| Month closing | One office and month: each employee's state, finalize, finalize all with no issues, reopen | admin, hr |
| Reports | Form 48, monthly summary, habitual tardiness | admin, hr |
| Devices | IP, port, comm key, sync history, **Sync now**, **Set device time** | admin |
| Users | Accounts, roles, active flag | admin |

## Data model

```
users                 Laravel's default columns, plus role (admin|hr) and is_active

offices               id, name (unique), head_name (nullable), is_active, timestamps

employees             id, employee_number (unique), last_name, first_name,
                      middle_name (nullable), suffix (nullable), office_id,
                      employment_status, biometric_id (unique, nullable),
                      date_hired (nullable), date_separated (nullable), is_active,
                      timestamps, deleted_at

devices               id, name, ip, port (default 4370), comm_key (encrypted, nullable),
                      is_active, last_synced_at, last_sync_status, last_sync_message,
                      clock_drift_seconds, timestamps
device_sync_logs      id, device_id, trigger (schedule|user), user_id (nullable),
                      started_at, finished_at, status (ok|failed), punches_read,
                      punches_new, message (nullable)
device_users          id, device_id, biometric_id, name, refreshed_at
                      unique (device_id, biometric_id)

schedules             id, code (unique), name, work_days (json), block1_in, block1_out,
                      block2_in (nullable), block2_out (nullable), is_active, timestamps
schedule_assignments  id, employee_id, schedule_id, effective_from,
                      effective_to (nullable), timestamps
roster_entries        id, employee_id, date, schedule_id (nullable = day off), timestamps
                      unique (employee_id, date)
holidays              id, date (unique), name, type (regular|special|suspension),
                      suspension_starts_at (time, nullable), timestamps

punches               id, device_id (nullable), biometric_id (nullable),
                      employee_id (nullable), punched_at, source (device|manual),
                      raw_state (nullable), is_ignored, note (nullable),
                      created_by_user_id (nullable), timestamps
                      unique (device_id, biometric_id, punched_at)
                      index (employee_id, punched_at)
day_exceptions        id, employee_id, date_from, date_to,
                      type (official_business|travel_order),
                      coverage (whole_day|first_half|second_half),
                      reference_no (nullable), remarks (nullable),
                      created_by_user_id, timestamps
                      (built 2026-11-03; leave comes from leave_applications, so
                      the leave type and leave_type column were left out)

attendance_days       id, employee_id, date, status, schedule_id (nullable),
                      schedule_source (fixed|roster, nullable), holiday_id (nullable),
                      exception_type (nullable), exception_coverage (nullable),
                      block1_in, block1_out, block2_in, block2_out (datetime, nullable),
                      late_minutes, undertime_minutes, late_count, undertime_count,
                      absent_days (0 | 0.5 | 1), issues (json), computed_at
                      unique (employee_id, date)
attendance_months     id, employee_id, period (YYYY-MM), finalized_at (nullable),
                      finalized_by_user_id (nullable), reopen_reason (nullable),
                      changes_after_finalize (json, nullable), timestamps
                      unique (employee_id, period)
```

Plus the `activity_log` table from `spatie/laravel-activitylog`.

- `employment_status` uses the HRIS's four values: `permanent`, `coterminous`,
  `job_order`, `contract_of_service`. Permanent and co-terminous employees earn
  leave credits; job order and contract of service do not.
- `work_days` holds ISO weekday numbers: `[1,2,3,4]` is Monday to Thursday. It
  only matters when a schedule is used through an assignment; roster entries
  name their own dates.
- A schedule has one or two blocks, because that is what CS Form 48 holds.
  Each time in a schedule is later than the one before it. A time that is not
  later falls on the next day, so `22:00 → 02:00` ends the next morning and HR
  never ticks a "next day" box. A schedule spans less than 24 hours. The two
  blocks are four time columns on `schedules`, not a table of their own: there
  are never more than two, and one row puts a change to a schedule's hours in
  one activity-log entry.
- The roster uses the same templates as assignments: AM, PM and Night are
  templates with codes. There is no separate notion of a shift. `OFF` marks a
  rostered day off, so no schedule may use it as its code.
- An employee's assignments may not overlap. A new assignment ends the
  open-ended one that began before it, on the day before, so moving X to the
  4-Day Week from 1 November is one step. Any other overlap is refused.
- Device punches are never edited. A correction is an added `manual` punch
  with a `note`. A wrong log is marked `is_ignored`, with a `note`, and stays
  where it is.
- A device log whose biometric ID belongs to no employee is still stored, with
  `employee_id` null, and appears under **Unmatched logs**. No log is lost.
  Manual punches carry `employee_id` directly and have no biometric ID.
- Half-day exceptions cover one date only. An employee's exceptions may not
  overlap, except a first half and a second half on the same date.
- `leave_type` comes from a list in `config/dtr.php` (VL, SL, SPL, FL and the
  rest). It is a label until the leave phase.
- Months are finalized per employee, not per office: one employee with an
  incomplete day does not hold up everyone else.
- Every change to employees, offices, schedules, assignments, roster entries,
  holidays, exceptions, manual and ignored punches, devices and users, and
  every finalize and reopen, is written to the activity log with who and when.

### Day statuses

| Status | Meaning | Counts toward |
|---|---|---|
| `present` | Every required block has both punches | late and undertime |
| `absent_half` | One of two blocks has no punches | ½ day absent, plus the other block's late and undertime |
| `absent` | No punches in any required block | 1 day absent |
| `incomplete` | A block has one punch where it needs two | an issue; blocks finalizing |
| `no_schedule` | No roster entry and no assignment | an issue; blocks finalizing |
| `rest_day` | Not a work day, or a roster day off | nothing |
| `holiday` | Regular or special non-working holiday (fixed schedules only) | nothing |
| `suspended` | Whole-day work suspension (fixed schedules only) | nothing |
| `leave`, `official_business`, `travel_order` | Whole-day exception | nothing |
| `not_employed` | Before `date_hired` or after `date_separated` | nothing |
| `pending` | Not computed yet (see **Computing a day**) | nothing yet; blocks finalizing |

### Employee import

The CSV columns are employee number, surname, first name, middle name, suffix,
office, employment status, biometric ID and date hired. The importer checks
every row before it saves any, and imports nothing while a row has an error;
the errors name the row and the column.

- An employee number that already exists updates that employee instead of
  creating a second one.
- Offices are matched by name, ignoring case. An unknown office is an error,
  so a typo cannot create a second office.
- Employment status is matched the way the HRIS matches it: "Co-terminous",
  "coterminous" and "CO TERMINOUS" are all accepted.
- It runs in the request. Filament's built-in importer runs through the
  queue, and the server runs no queue worker.

## Schedule resolution

`ScheduleResolver` answers "what is X's schedule on date D?" in a fixed order.
The first rule that applies wins:

| # | When | Result |
|---|---|---|
| 1 | D is before X's `date_hired` or after `date_separated` | `not_employed` |
| 2 | X has a roster entry on D | That schedule. A day-off entry means `rest_day`. |
| 3 | An assignment is in effect on D | If D's weekday is not in the schedule's `work_days`, `rest_day`. Otherwise that schedule, after the holiday rules below. |
| 4 | Neither | `no_schedule`, an issue for HR to fix. The system does not guess. |

Holidays and suspensions apply to fixed schedules (rule 3) only:

- **Regular or special holiday:** `holiday`. No late, undertime or absence.
  Only non-working days are entered; a special working day is an ordinary day.
- **Suspension with a time** (e.g. 3:00 PM): the schedule is cut at that time.
  A 1:00–5:00 block becomes 1:00–3:00, so leaving at 3:00 is not undertime. A
  block that starts at or after 3:00 is dropped.
- **Whole-day suspension** (no time): `suspended`, like a holiday.
- **Holidays and suspensions do not apply to rostered staff.** A nurse
  rostered on a holiday is expected at work, which is how a hospital runs. To
  give that nurse the day off, HR changes the roster. One rule, no exceptions
  to remember.

The resolver returns concrete datetimes, not just times. Nurse A's Night shift
on 5 October:

```
Block 1:  2026-10-05 22:00  →  2026-10-06 02:00
Block 2:  2026-10-06 03:00  →  2026-10-06 07:00
```

The shift belongs to 5 October and appears on that row of Form 48.

Because assignments carry `effective_from` and `effective_to`, moving X to the
4-Day Week from 1 November leaves October as it was. A change that reaches
into the past recomputes only months that are not finalized.

| Employee | Schedule | Friday, 9 October |
|---|---|---|
| Clerk | Regular (Mon–Fri, 8–12 / 1–5) | Work day |
| Engineer | 4-Day Week (Mon–Thu, 8–12 / 1–7) | Rest day |
| Driver | Driver (Mon–Fri, 7–12 / 1–4) | Work day; late after 7:00 |
| Nurse | Roster: Night | The Night schedule from the roster |

## Computing a day

### 1. Collect the day's punches

The window for day D runs from 4 hours before the first expected time in to 6
hours after the last expected time out. When the day before or the day after
also has working blocks and the two windows would overlap, the boundary moves
to the midpoint between the earlier day's last expected out and the later
day's first expected in. Every punch therefore belongs to at most one day, and
a 6:58 AM punch after a night shift lands on the night shift's date.

Ignored punches are left out. A punch less than 2 minutes after the last punch
kept is a double tap and is dropped, so 8:00:10 and 8:01:30 count as one punch
at 8:00.

A day stays `pending` until its window has closed **and** every active device
has been synced since. A morning in progress is never shown as absent, and a
day is never judged on logs still sitting in the device. The scheduled run
every 15 minutes, and every successful sync, computes the pending days that
now qualify. With no active device, a day is computed once its window closes.

### 2. Assign punches to slots

Each block has two slots, in and out.

- **The count matches** (four punches for four slots, two for two): the
  punches are assigned in order. This is the usual day and the most reliable
  case.
- **Too few or too many:** the window is split at the midpoints between
  consecutive expected times (on a regular day, 10:00, 12:30 and 15:00). Each
  in-slot takes the earliest punch in its part, and each out-slot takes the
  latest.
- **A slot still empty:** if the other slot of its block has a punch, the day
  is `incomplete`, with an issue such as "Missing lunch in". If both slots of a
  block are empty, that block is absent. The system never invents a punch.

### 3. Compute

Seconds are dropped first. For each block:

- **Late** = actual in − expected in, when positive. Coming back late from
  lunch is late.
- **Undertime** = expected out − actual out, when positive. Leaving early for
  lunch is undertime.
- **No offset.** Arriving at 7:30 does not make up for leaving at 4:30. There
  is no flexi-time.

`late_count` and `undertime_count` count the blocks with any late or any
undertime, so a day can be late twice.

| Punches | Late | Undertime | Status |
|---|---|---|---|
| 7:52, 12:03, 12:58, 5:05 | 0 | 0 | `present` |
| 8:14, 12:01, 1:09, 5:00 | 14 + 9 = **23** (twice) | 0 | `present` |
| 7:58, 11:45, 1:00, 4:50 | 0 | 15 + 10 = **25** (twice) | `present` |
| 7:55, 12:00, 5:01 | 0 | — | `incomplete` (missing lunch in) |
| none | — | — | `absent`, 1 day |
| none in the morning; 12:58, 5:00 | — | — | `absent_half`, ½ day |

### 4. Exceptions

- **Whole day** (leave, OB, TO) on a work day: the day takes the exception's
  status, with no late, undertime or absence. On a rest day or a holiday it
  changes nothing.
- **First half** skips block 1, and **second half** skips block 2. The other
  block is computed as usual. On a one-block day, the block is split at its
  midpoint and the covered half is skipped.

## Device sync

> **Superseded 2026-10-27.** Plan 2b is dropped: punches come from a file the
> IT Unit sends, not from the devices. This section, and every rule that waits
> on a sync (the dashboard indicator, pending days, month closing), is
> revisited when the file import is designed. The upload itself is in
> **DTR upload** below.

**The interface comes before the library.** The first development task is a
probe, `php artisan device:probe {ip} {--port=4370} {--key=0}`, which connects
to the real device and prints its clock, its user count and its last ten logs.
The ZKTeco library (`rats/zkteco`, or another the probe proves) is chosen only
after it works against this device, not on the strength of its README. It must
read logs, users and the clock, set the clock, and never clear the device's
logs. Most such libraries need PHP's `sockets` extension, which is not yet
enabled in Laragon.

If no library can read the device, stop and revisit this section before
building on it.

A sync of one device:

1. Take a lock (`device-sync:{id}`) so the scheduled run and the button never
   overlap. If it is held, the scheduled run skips and the button reports that
   a sync is already running.
2. Read the device clock and store its drift from the server. Past **2
   minutes**, the dashboard and the Devices page show a warning, and **Set
   device time** (admin) corrects it. A wrong device clock makes everyone late,
   or no one.
3. Read the logs. Logs are never deleted from the device, so reading them
   again is safe.
4. Insert with `insertOrIgnore` on `(device_id, biometric_id, punched_at)`, in
   chunks. However many times a sync runs, nothing is stored twice. Each new
   punch takes `employee_id` from its biometric ID, or null when no employee
   has it.
5. Refresh `device_users`, the names stored on the device.
6. Recompute the affected employee-days and the pending days that now qualify
   (see **Recomputation**).
7. Write `device_sync_logs` (read, new, status, error message) and update the
   device. `last_synced_at` is the time a successful sync **started**: every
   punch made before it has been read.

A failed run is logged with its message, and `last_synced_at` keeps its old
value.

**When it runs**

- Every **15 minutes**, for every active device, followed by the pending days
  that now qualify. Windows has no cron, so **Windows Task Scheduler** runs
  `php artisan schedule:run` every minute (setup under **Deployment**).
- **Sync now**, on the dashboard for both roles and on the Devices page. It
  runs in the request, without a queue: it takes seconds, and there is then no
  queue worker on the server to keep alive.

**When the scheduler stops silently**, which is the real risk: the dashboard
shows each device's last successful sync and turns it red after **2 hours**.
Days stay `pending` while a device is behind, and any report for a month that
still has pending days says so.

**Unmatched logs** groups the logs no employee owns by biometric ID: how many,
the first and last date, and the name stored on the device. That makes the
first mapping of 130+ employees practical. Setting an employee's biometric ID,
from this page or from the employee form, attaches that ID's logs and
recomputes the affected days.

On a device punch, `employee_id` is a copy of the biometric ID → employee
mapping. When an employee's biometric ID changes, logs with the old ID are
detached (back to Unmatched, unless another employee holds that ID), logs with
the new ID are attached, and the affected days are recomputed. Manual punches
are not touched. A separated employee's biometric ID has to be cleared before
another employee can use it.

## DTR upload

Added 2026-11-03, from the IT Unit's sample (one employee, October 2026).

- **The file.** The IT Unit's software prints CS Form 48 (HRM-43) to PDF
  through a PDF printer: A4 landscape, three copies of the same DTR side by
  side, one employee per page. The text is real, not a scan. Each day's row
  shows the times already placed under A.M. and P.M. Arrival and Departure,
  plus O.T. and Remarks, as `hh:mm am`. The form prints no employee number,
  no biometric ID and no schedule ("Official hours" is blank). A remark that
  is a bare number, as `-479`, or a number of minutes, as `11m` in the
  December printouts, is kept but not shown: IT has not said what it means,
  and it confused HR (2026-11-18).
- **Reading.** `DtrPdfReader` (smalot/pdfparser) reads the leftmost copy by
  position: the name is the line above "(Employee Name)", the period is the
  "For the month of" line ("OCTOBER 1 - 31, 2026"), and a time belongs to the
  column it lines up with, so a blank lunch in is told apart from a blank time
  out. A file that cannot be read is named in the result with the reason; the
  other files are still read. An invisible "-" the software prints in some
  rows is dropped.
- **Whose DTR.** The name is matched to the employee list ignoring case,
  accents, punctuation and word order (`Peña, Juan S. Jr.` = `PENA JR., JUAN
  S.`). Exactly one match links it; none or several leave it for HR to choose
  on the list. Removed employees are not matched.
- **Storage.** `dtr_uploads` (whose, the name as printed, the period, the file
  name, who uploaded) and `dtr_days` (each date with anything printed, in the
  form's own columns). The PDF is deleted once read. A DTR for someone who already has one for any
  of its dates is skipped and named in the result, never doubled nor put in
  place of the one there (HR, 2026-11-18); the same printed name counts, unless
  two employees share it. To load IT's reprint, HR deletes the old upload first.
  Choosing the employee for an upload still replaces an older one of theirs.
  Files of up to 25 MB.
- **Screen.** DTR uploads, first under Time & Attendance, staff only: upload up
  to 30 PDFs at a time (about 1.5 seconds each), filter the ones that need an
  employee, view a DTR as a row per date, choose the employee, delete. Since
  2026-11-18 an upload names its month (this month and the eleven before it;
  last month by default), and a DTR printed for another month is refused and
  named, so a stray file cannot replace a good upload. The list opens on the
  latest month uploaded; a Month picker and a Needs an employee box sit in its
  toolbar right of the search, applied as they change, with no filter dropdown;
  the bell's link to the DTRs needing an employee lists every month. The rows
  run by last name, A to Z; a DTR with no employee yet goes by its printed
  name, which leads with the surname.
- **Computation** (added the same day). `DtrCalculator` judges each date of
  an upload against `ScheduleResolver`, every time the DTR is shown; nothing
  is stored, so fixing a schedule, a holiday or leave fixes the month without
  a new upload. The A.M. columns are the first half of the day and the P.M.
  columns the second; late and undertime are counted per half as in
  **Computing a day**, with no grace and no offset. HR's rule for now: a day
  with any tap is a day at work, a missing tap costs nothing and is listed,
  and a work day with no tap and no leave is absent. Since 2026-11-20 a
  missing time in is the exception: the first half's hours are undertime (4 on
  8–5), not late, since a missing tap is no proof of a late arrival, until HR
  fills the time from the signed DTR; a missing lunch out, lunch in or time out
  still costs nothing. Since 2026-11-18 a half
  of the day with no tap at all, while the other half has one, is undertime
  for all its scheduled hours: 4 hours for either half of the regular
  schedule; 4 for the morning and 6 for the afternoon of the four-day week.
  A blank HR fills, or an OB or travel order for that half, takes it back.
  An absent day, a work day with no tap and no leave filed, is undertime for
  all its hours not covered as well: 8 on the regular schedule, 10 on the
  four-day week, so the month's Late + undertime and its CSC day charge it
  (HR, 2026-11-18). When HR marks the DTR final, the CSC days of the absent
  minutes come off SL first, then VL, which may go negative, HR's mark of
  without pay; the rest comes off VL (HR, 2026-11-19). A day whose one half is on leave and
  whose other half has no tap is half a day absent. Leave that is not
  cancelled (pending or approved) covers its dates or its half day; a timed
  suspension ends the day at its time; dates after today are not judged.
  The month's late and undertime convert to days with the CSC table. Only
  staff who earn leave credits (permanent and co-terminous) are computed,
  since the total comes off VL; a job order or contract of service DTR is
  shown as printed. The view shows the month and every date; the list shows
  the total and the days absent. A time HR copied into a blank counts as a
  tap; see **Times HR fills in**.
- **OB and travel orders** (added the same day). HR enters them on the **OB
  & travel orders** screen from the signed slips: the employee, the type, the
  dates, the whole day or one half (one date only), a reference number and
  remarks. Entries for one employee may not overlap, except a morning and an
  afternoon on the same date. The computation treats them like leave: a
  covered day takes their status, a covered half is skipped and noted. A
  roster OFF still wins, because the roster is read first. **From the DTR**
  (added 2026-11-10): on a day with a part that has no tap at all (an absent
  day, or a half whose arrival and departure are both blank), HR's view shows
  **+ OB/TO** beside the status. It opens the same form, without the employee
  (the DTR's), starting on that date and covering that part; To may run later
  for a travel order of several days. Saving makes the same entry this screen
  lists, with the same overlap rule; it is changed or removed here.
  **Leave and gate pass** (added 2026-11-19): two more types on the same form
  and screen (now "OB, Leave & Gate Pass"; the DTR button reads + OB/Leave).
  A gate pass counts like an OB: its day or half is excused, with no late,
  undertime or absence. Leave is HR's mark while the leave module is not yet in
  use: the day shows Leave and is excused, but it takes no credits and needs no
  application; HR adjusts the balance on the employee's Leave tab, or the
  employee files later.
  **Times on an OB or travel order** (added 2026-11-19): the DTR shows the
  schedule's times in the blanks of a covered day or half (8:00 AM, 12:00 PM,
  1:00 PM, 5:00 PM on the regular schedule), tagged OB or TO. They are worked
  out from the schedule each time, not stored, and change nothing in the
  computation, which already excuses that part.
- **Not yet.** Deducting the total from VL; how a missing tap counts for good
  (HR assumed complete for now); shifts past midnight and 16-hour duty, set
  aside until a nurse's DTR is in hand. The CSC table in code is the one above
  and still has to be checked against HR's printed copy.

## Times HR fills in

Added 2026-11-10.

**Why.** An employee who forgets to tap, most often at time out, writes the
time on the IT Unit's printout, and their supervisor signs it. HR copies that
time. The same happens when the employee was out on official business when a
tap was due. Until now the app showed such a slot as a missing tap, or the
whole date as absent, so its figures differed from the signed DTR.

**What HR can do.** On a DTR's view, HR fills a blank A.M. or P.M. arrival or
departure with the time written on the paper, with a reason, **Forgot to tap**
or **Out on official business**, and an optional note. HR can change or remove
a time it filled. A filled time counts exactly like a printed one: late and
undertime are read from it, it is no longer a missing tap, and a work date
that had no tap stops being absent.

**Not in this.**
- Changing a printed time. What IT printed is never edited; a wrong printout
  is uploaded again.
- O.T., which is not computed.
- Job order and contract of service DTRs, which are not computed, so filling
  them would change nothing; and a DTR whose employee is not chosen yet, since
  the times belong to the employee.
- The missing-tap rule: a blank no one filled still costs nothing and is
  listed, unless its whole half has no tap (undertime, above).
- Approval in the app. The supervisor signs on paper; HR copies.
- A page of its own for the DTR. HR chose to keep the view in its modal.

**Must never happen.** An HR time hiding a printed one without saying so (its
tooltip names the printed time); HR's times lost when IT uploads the month
again; an HR time that looks like one IT printed.

**Storage.** `manual_taps`: `employee_id` (restrict on delete), `date`, `slot`
(`am_arrival`, `am_departure`, `pm_arrival`, `pm_departure`), `time`, `reason`
(`forgot_to_tap`, `official_business`, `device_error`, `gate_pass`), `remarks` (255, nullable),
`filled_by_user_id` (null on delete; whoever saved the time last) and
timestamps; one row per employee, date and slot. Logged to the activity log like the other records. A filled
time belongs to the employee and the date, not to an upload, so it applies to
whichever upload covers the date and survives a newer upload of the month.
An HR time wins over the time printed in its slot, in a newer printout too, so
HR removes it if a reprint gets the time right.

**Correcting a printed time** (HR, 2026-11-18). The device sometimes prints a
wrong time, as 12:15 PM for a time in the signed paper says was 8:00 AM. Every
printed time opens the same modal: HR types the time from the signed paper,
with the reason Biometric error, the default when the modal opens on a
printed time. A printed slot cannot be left blank; typing the printed time
back removes HR's.

**Which blanks can be filled.** The slots the computation lists as missing on
a work date it judges, and every slot of the halves not covered on a date it
marks absent. On a one-block schedule, time in goes in A.M. arrival and time
out in P.M. departure, the columns the computation reads first. Nothing is
offered on rest days, holidays, suspended halves, halves covered by leave, an
OB or a travel order, dates after today, dates without a schedule, or night
shifts not yet computed.

**Checks on save.** All on the server; the date and slots the browser sends
are not trusted.
- Staff only, through the upload's `update` policy.
- The date lies in the upload's period and has a blank to fill or an HR time;
  otherwise the action is hidden, and Filament neither opens nor runs a hidden
  action. Only the slots that are fillable or already HR's have inputs, and only
  those are saved. A modal left open while HR deletes the upload to load IT's reprint
  saves nothing, since the DTR it was opened on is gone.
- A reason, and at least one time ("Enter at least one time").
- Each time falls between the times before and after it on that row, printed
  or filled, so 5:00 AM typed for 5:00 PM is caught: "5:00 AM is before the
  P.M. arrival, 12:58 PM. Check AM or PM."

**Computation.** `DtrCalculator` reads each slot as the printed time, or else
HR's. Nothing else changes, and every screen built on it follows: the list,
the view, the Monthly Summary and its Excel, Habitual Tardiness, the
dashboard and an employee's page. The dashboard and Habitual Tardiness keep
their figures for 10 minutes, as they do after any change.

**The DTR modal.** Redesigned; still a 7xl modal over the list.
- Heading: the employee's name and the month ("Dela Cruz, Juan S. · October
  2026"), or the printed name while no employee is chosen.
- At the top: the photo or initials, the name, the employee number, the
  office and the schedule (what late and undertime were measured against),
  then the printed name and who uploaded the file, and when.
- Five cards: Late (minutes, times), Undertime (minutes, times), Late +
  undertime (minutes and the CSC day equivalent), Absent (days), and Blanks to
  fill (the missing taps on dates with any tap, and on how many dates; amber
  when there are any; an absent date counts under Absent).
  Days without a schedule stays as a warning when there are any. A DTR that
  is not computed shows the existing sentence instead of the cards.
- The days: every date of the period, with A.M. and P.M. as group headings
  over Arrival and Departure, as on the form; then O.T., Late (min),
  Undertime (min), Status and Notes. A date that is not a work date is grey;
  an absent date is tinted red, with its badge.
- A blank that can be filled shows a dashed amber **+ Add** button. A time HR
  filled shows with a blue **HR** tag, is a button too, and has a tooltip
  saying who filled it, when and why. Its Notes add "HR: forgot to tap" and
  the note.
- A legend under the table explains + Add, HR and the grey rows.

**The fill-in modal.** Opens over the DTR modal from + Add or from an HR time.
- Heading "Fill in Fri, Oct 2". Description: "Copy the time written on the
  DTR and signed by the supervisor", or, on a date with HR times, who filled
  them, when and why.
- The four slots in a row: printed times as read-only text marked "Printed";
  the fillable blanks and HR's times as time inputs, the clicked one focused;
  any other slot as "—".
- Reason: two choices, required, prefilled from the date's HR times. Note:
  optional.
- **Save** and **Cancel**, and **Remove HR times** when the date has any.
  Clearing one input and saving removes that time.
- After saving: a notification with the count ("2 times saved", "HR times
  removed"), and the new figures in the DTR modal's cards and rows and in the
  list's Late + undertime and Absent columns.

**Tests.** The calculator with HR times: late or undertime read from a filled
time, an absent date becoming present, a printed time winning, a newer upload
keeping them. Each check on save, every refusal included. Saving, changing and
removing, with the reason, note and author kept. Staff only.

**Left to the builder.** How the modal's rows get their buttons (a custom
entry or an embedded Livewire component) and how the list refreshes; the time
input; what the schedule line says when the month has several schedules; the
names of classes and methods. docs/design.md gains the + Add button, the HR
tag and the fill-in modal, in the same commit as the screen.

**Claude's calls**, not put to HR: the AM/PM order check on save; Remove HR
times without a second confirmation, since the fill-in modal is already a
deliberate step, the time can be entered again and the log keeps it; the
reason prefilled from the date's first HR time; a change records whoever
saved it last.

## An employee's own DTR

Added 2026-11-10.

**Why.** Employees check their own DTR, late, undertime and absences, against
their copy, so a mistake reaches HR before the month is acted on.

**My DTR**, for accounts linked to a current employee, in the employee's
sidebar after the Dashboard:
- A Month picker listing the months with an upload of theirs, latest first; the
  latest is open on arrival.
- The DTR as HR's view shows it, read-only: the month as its heading, the
  schedule and the printed name, the cards (Late, Undertime, Late + undertime
  with the CSC day equivalent, Absent, Missing taps), and the days, with A.M.
  and P.M. over Arrival and Departure. A time HR filled shows its HR tag and
  the reason.
- Above the cards: "Something wrong? Bring your signed DTR to HR. Only HR can
  add a time or fix your schedule."
- No + Add, for anyone: an HR account linked to an employee fills its own
  blanks from DTR uploads, like everyone else's.
- A job order or contract of service DTR is shown as printed, with the same
  sentence as in HR's view. With no upload yet: "No DTR uploaded for you yet."

**Their dashboard** shows the latest upload's late, undertime, absent and
missing taps, with a link here; see the leave spec's **Screens**.

**Only their own.** Uploads are looked up by the account's linked employee.
The month the browser sends is found among those uploads only, so changing it
cannot open anyone else's DTR. HR's DTR uploads screen stays staff-only.

**Not in this.** Reporting a mistake in the app: the employee brings the signed
DTR to HR, who fixes the schedule, an OB or a filled time.

**Tests.** Their own DTR is shown, and another employee's cannot be opened by
changing the month sent; no fill-in for anyone; a job order DTR shown as
printed; the empty state; the page refused to an account with no current
employee.

**Left to the builder.** How the view is shared with HR's modal; the Month
picker's control; the dashboard's wording when the latest DTR is not computed.

## Recomputation

`AttendanceRecomputer` takes a set of employee-dates and recomputes them,
always including one day on each side, because a neighbouring day's schedule
moves the window boundary.

| Change | Employee-days recomputed |
|---|---|
| New punches from a sync | Each punch's employee, on the punch's date and the day before |
| The 15-minute scheduled run, and each successful sync | Every pending day that now qualifies (see **Computing a day**) |
| Manual punch added; punch ignored or restored | That employee and date |
| Biometric ID set or changed | Every date with a re-attached or detached log |
| Hire or separation date changed | That employee, between the old and the new date |
| Assignment created, changed or deleted | That employee, over the assignment's dates |
| Roster entry changed | That employee and date |
| Schedule template edited | Everyone using it, by assignment or roster |
| Holiday or suspension added, changed or deleted | Everyone on a fixed schedule that day |
| Exception created, changed or deleted | That employee, over its dates |

Computation starts at `DTR_START_DATE`, the first day the system is used (set
earlier for the parallel run), and stops at today. A finalized month is never
written; see **Month closing**.

## Month closing

An employee's month can be finalized when:

1. **The month has ended.**
2. **No day in it is `pending`, `incomplete` or `no_schedule`.** HR fixes
   those first: a manual punch with a note, an ignored punch, an exception, an
   assignment, a roster entry. Because a day stays pending until every active
   device has synced after its window closed, a night shift on the 31st holds
   the month until a sync after 13:00 on the 1st. An inactive device is left
   out, so one broken device does not hold everyone up.

**Finalize all with no issues** works on one office and month. It finalizes
every employee who qualifies and lists the rest with the reason.

**After finalizing**, nothing in the month changes. When an input change would
alter a finalized day (a log arriving late from a sync, a holiday added
afterwards), the recomputer works the day out in memory. If the result differs
from what is stored, it adds an entry to `changes_after_finalize`: the date,
each field that would change with its old and new value, and the cause. The
month is then marked **Changed after finalizing** and lists the entries. HR
decides whether to reopen. No figure changes silently, and no correction is
silently left behind.

**Reopen** (hr or admin) requires a reason. It clears the finalization, keeps
the reason, recomputes the month (which applies the recorded changes) and
empties `changes_after_finalize`. The month then has to be finalized and
printed again. Form 48 prints the date of finalization in its footer, so an
outdated printout is easy to spot.

## Reports

Every report reads `attendance_days` and nothing else. No report computes
anything again, so the screen, Form 48 and the summary always agree.

### CS Form 48

- One employee, or every employee of an office for a month in one PDF, one
  employee per page, ordered by surname. Built with `barryvdh/laravel-dompdf`,
  which is pure PHP: it works offline and needs no Chrome or Node on the
  server.
- **The layout follows the form HR prints today.** A photo or scan is an open
  item. Until it arrives: two copies side by side on one landscape 8.5 × 13 in
  page, with the standard text: "Civil Service Form No. 48", "DAILY TIME
  RECORD", the name, "For the month of", "Official hours for arrival and
  departure" with Regular days and Saturdays, the table (Day; A.M. Arrival and
  Departure; P.M. Arrival and Departure; Undertime Hours and Minutes), the
  total, the certification, the employee's signature, "VERIFIED as to the
  prescribed office hours", and "In Charge".
- Block 1 fills the A.M. columns and block 2 the P.M. columns, even when a
  night shift's times fall in the evening. A one-block schedule prints its in
  under A.M. Arrival and its out under P.M. Departure. Times print as `7:58`;
  on a shift that crosses midnight they carry AM or PM.
- **The Undertime columns hold late and undertime together**, in hours and
  minutes, because the form has one column for time not rendered. The summary
  keeps the two apart.
- A day without times carries a label across its columns: SATURDAY or SUNDAY
  for a weekend rest day, OFF for any other rest day, HOLIDAY, SUSPENDED,
  LEAVE, OB, TO. A half-day exception labels its own half only. An absent day
  is left blank, as it would be by hand.
- "Official hours" comes from the schedule (e.g. "8:00–12:00, 1:00–5:00"). If
  the schedule changed during the month, each one is listed with its dates. An
  employee with roster entries in the month reads "As per duty roster".
- "In Charge" prints the office's `head_name`, or a blank line.
- **Only a finalized month prints an official copy.** Before that, every page
  carries a DRAFT watermark, and a draft can be given to the employee to check.
  The order is finalize, print, sign, so the signed copy always matches locked
  data.
- The footer shows when the month was finalized, and when and by whom the PDF
  was generated.

### Monthly summary

Built 2026-11-03 for the DTR upload design, as the **Monthly Summary** page
under Time & Attendance, staff only. `MonthlyTotals` does the counting.

- **One month, every office**, last month by default, with an office filter.
  One row per active employee who earns leave credits, surname first: the
  office, late (times / min), undertime (times / min), absent (days), the
  day-equivalent of late and undertime together, and notes. The table runs
  the width of the page, 25 rows a page (10, 25, 50 or 100); the counts and
  the Excel file cover every row the filter shows, every employee or one
  office's, not only the page.
- **Every DTR uploaded for the month counts**, so two half-month uploads add
  up, and only the month's own dates count. The month's total minutes are
  converted once.
- **Notes:** "No DTR uploaded" when none covers the month; "10+ lates" at ten
  or more lates; "N days without a schedule" when dates were skipped for want
  of one.
- **Excel:** the same rows as an .xlsx, written with OpenSpout (a direct
  dependency since 2026-11-03) and downloaded directly. Filament's built-in
  export is not used, because it runs through the queue. Text cells are
  written as text, so a name beginning with `=` is never read as a formula.
- **Not in it, against the first design:** a status column and filter (only
  permanent and co-terminous staff are computed); a month state, because the
  upload design has no month closing; and anyone separated during the month,
  because only today's active staff are listed.

### CSC conversion

- The month's total late and undertime minutes are converted with the CSC
  table for an eight-hour day: each whole hour is 0.125 day, and the remaining
  minutes come from the minutes table. 72 minutes = 1 hour (0.125) + 12
  minutes (0.025) = **0.150**. The monthly total is converted, not each day.
- The table is stored in code as a lookup, not computed as minutes ÷ 480,
  because the official table rounds some values differently: 6 minutes is
  0.012, not 0.013. The tests check every value.
- It deducts nothing from leave credits. Job order and contract of service
  rows show minutes only, with no day-equivalent (since 2026-11-03 they are
  not computed at all). Absences are reported separately, in days.

| Min | Day | Min | Day | Min | Day | Min | Day | Min | Day | Min | Day |
|---|---|---|---|---|---|---|---|---|---|---|---|
| 1 | .002 | 11 | .023 | 21 | .044 | 31 | .065 | 41 | .085 | 51 | .106 |
| 2 | .004 | 12 | .025 | 22 | .046 | 32 | .067 | 42 | .087 | 52 | .108 |
| 3 | .006 | 13 | .027 | 23 | .048 | 33 | .069 | 43 | .090 | 53 | .110 |
| 4 | .008 | 14 | .029 | 24 | .050 | 34 | .071 | 44 | .092 | 54 | .112 |
| 5 | .010 | 15 | .031 | 25 | .052 | 35 | .073 | 45 | .094 | 55 | .115 |
| 6 | .012 | 16 | .033 | 26 | .054 | 36 | .075 | 46 | .096 | 56 | .117 |
| 7 | .015 | 17 | .035 | 27 | .056 | 37 | .077 | 47 | .098 | 57 | .119 |
| 8 | .017 | 18 | .037 | 28 | .058 | 38 | .079 | 48 | .100 | 58 | .121 |
| 9 | .019 | 19 | .040 | 29 | .060 | 39 | .081 | 49 | .102 | 59 | .123 |
| 10 | .021 | 20 | .042 | 30 | .062 | 40 | .083 | 50 | .104 | 60 | .125 |

Hours: 1 = .125, 2 = .250, 3 = .375, 4 = .500, 5 = .625, 6 = .750, 7 = .875,
8 = 1.000. Beyond eight hours the hours keep adding 0.125 each.

This table has to be checked against HR's printed copy before it goes into
code (see **Open items**).

### Habitual tardiness

Built 2026-11-04 for the DTR upload design, as the **Habitual Tardiness** page
under Time & Attendance, staff only. `HabitualTardiness` applies the rule to
the monthly summary's late counts.

- **The CSC rule:** late ten or more times in a month, in at least two months
  of the same semester (January–June or July–December), or in two consecutive
  months of the same year.
- **Every late counts once.** Late in the morning and late back from lunch on
  the same day is two.
- **Every DTR uploaded counts**, as on the monthly summary. Against the first
  design, unfinalized months are not left out: the upload design has no month
  closing, so a newer upload can still change a month's count.
- The summary marks each month with ten or more lates. The **Habitual
  Tardiness** page takes a year and a semester, last month's by default, as the
  summary opens on last month. It lists every employee with at least one such
  month, surname first with the employee number and office; their lates for
  each of the six months ("—" where no DTR covers the month); and a **Habitual**
  mark with the months that make it. It is the basis for HR's memo; the system
  does not write the memo.
- **Excel:** the same rows as an .xlsx, written as the summary's is.
- Only active permanent and co-terminous staff are listed, as on the summary.
  The counts are kept 10 minutes, since a half year computes up to seven
  months of DTRs.
- Consecutive months are read within one calendar year, so December and the
  following January do not pair. June and July do pair, so an employee with
  ten or more lates in both is marked **Habitual** in either semester's view.

## Security

The **Security Guidelines** in the project's `CLAUDE.md` apply to all code.
For this system in particular:

- Attendance records are personal information under the Data Privacy Act
  (RA 10173). Only HR has accounts.
- No public registration. Admin creates accounts, and the first admin is
  created with `php artisan dtr:user`. A deactivated user cannot log in
  (`canAccessPanel()` checks `is_active`). Filament's login is rate-limited.
- Every resource has a Policy; hiding a menu is not authorization. Only admin
  reaches Users and Devices, including **Set device time**.
- HTTPS even on the LAN, with a self-signed certificate, switched by
  `APP_FORCE_HTTPS` as in the HRIS. It stays off in development, where Laragon
  serves `http`.
- `APP_ENV=production`, `APP_DEBUG=false` and `php artisan config:cache` on the
  server. With debug on, an error page would show the database password and the
  device's comm key.
- Security headers as in the HRIS, without a `script-src` policy (see
  `CLAUDE.md`).
- `composer audit` before each release.

## Backup

`php artisan dtr:backup` follows `hris:backup`: `mysqldump` into one dated zip,
`dtr-YYYY-MM-DD-HHmm.zip`. Archives older than the retention period (30 days)
are removed only after a successful run, so a backup that has been failing for
weeks cannot delete the last good one.

- It runs **daily at 12:00**, because an office PC may be off at night.
- `BACKUP_PATH` should point off the machine, to a network share or another
  PC; a dump on the same disk is not a backup. `BACKUP_MYSQLDUMP` holds the
  path to `mysqldump`, which Laragon keeps off the PATH.
- `storage/backups`, the default location, is gitignored.
- This matters more than usual: once the device's memory fills or is cleared,
  the database is the only copy of the logs.

## Deployment

- A Windows PC on the hospital LAN running Laragon, reachable from HR's PCs,
  and able to reach the device's IP.
- Laragon set to start with Windows and to start all services, so a restart
  does not silently stop the web server, MySQL or the sync.
- PHP `sockets` enabled (Laragon menu → PHP → Extensions).
- `.env` on the server: `APP_ENV=production`, `APP_DEBUG=false`,
  `APP_FORCE_HTTPS=true`, `APP_URL`, the database credentials, `BACKUP_PATH`,
  `BACKUP_MYSQLDUMP` (today
  `C:\laragon\bin\mysql\mysql-8.4.3-winx64\bin\mysqldump.exe`), and
  `DTR_START_DATE`.
- Deploy: `git pull` → `composer install --no-dev -o` →
  `php artisan migrate --force` → `npm run build` → `php artisan optimize`.

**Task Scheduler**, one task:

1. **Create Task.** Name it "DTR System scheduler" and choose "Run whether user
   is logged on or not".
2. **Trigger:** Daily, starting today at 12:00 AM. Tick "Repeat task every",
   type `1 minute` (the list starts at 5 minutes), for a duration of
   "Indefinitely".
3. **Action:** Program
   `C:\laragon\bin\php\php-8.4.24-Win32-vs17-x64\php.exe`, arguments
   `artisan schedule:run`, start in `C:\laragon\www\dtr-system`. When Laragon's
   PHP is upgraded, the program path changes with it.
4. **Settings:** "If the task is already running: Do not start a new
   instance".

The dashboard's sync indicator is the check that the task is running.

## Testing

PHPUnit, as in the HRIS, on SQLite in memory (the project default). The
computation runs in PHP rather than in SQL date functions, so SQLite tests
prove it.

- **The services carry most of the tests**, built from the cases in this spec:
  regular, 4-day week, driver, a night shift across midnight, a missing lunch
  punch, a double tap, too many punches, a half-day exception on a two-block
  and on a one-block day, a timed suspension, a rostered nurse on a holiday,
  a hire and a separation mid-month, a night shift followed by a day shift, a
  schedule change mid-month, and pending days while a device is behind.
- `CscConversion`: all 60 minute values and the hour values against the table,
  and totals over eight hours.
- `HabitualTardiness`: two months in a semester, two consecutive months across
  June and July, December and January not pairing, unfinalized months ignored.
- `DeviceSync` against a `FakePunchSource`: a second run stores nothing,
  unmatched logs are kept, drift is recorded, a failure is logged without
  moving `last_synced_at`, the lock is respected. The real device is exercised
  by `device:probe`.
- `MonthClosing`: finalizing is refused while a day is pending, incomplete or
  without a schedule; a finalized month never changes; a later change is
  recorded in `changes_after_finalize`; reopening needs a reason and applies
  the changes.
- Access: `hr` cannot open Users or Devices; an inactive user cannot log in.
- The importer: a file with one bad row imports nothing and names the row; a
  re-imported employee number updates instead of duplicating.
- Form 48 and the summary: tests assert on the data each is built from (rows,
  labels, totals, DRAFT), not on PDF bytes.

**The parallel run** is the acceptance test. HR picks a past month it has
already computed by hand and whose logs are still on the device. The system
computes the same month, with `DTR_START_DATE` set to its first day, and the
results are compared employee by employee. Each difference is either a bug in
the system or a slip in the manual computation, and every one is explained
before the system replaces the manual process.

## Definition of done

1. Logs arrive from the device every 15 minutes and on demand, and a second
   sync stores nothing new.
2. Every log is either attached to an employee or listed under Unmatched logs.
3. For every schedule kind (Regular, 4-Day Week, Driver, and roster AM, PM and
   Night), late, undertime and absence match the hand-worked cases in the
   tests.
4. HR corrects a day with a manual punch or an ignored punch, the reason is
   kept, and the original log is untouched.
5. A month with issues cannot be finalized; a finalized month does not change;
   later changes are flagged; reopening requires a reason.
6. Form 48 prints for one employee and for a whole office, marked DRAFT before
   finalizing.
7. The monthly summary shows on screen and downloads as Excel, with CSC
   day-equivalents.
8. The habitual tardiness page lists the employees who meet the rule.
9. The parallel run is complete and every difference is explained.
10. `dtr:backup` runs daily and its archive reaches a location off the machine.
11. `php artisan test` passes in full and `npm run build` succeeds.

## Implementation shape

This spec is larger than one plan. It breaks into five, each of which leaves
working software:

| Plan | Delivers |
|---|---|
| **1. Probe and foundation** | `device:probe` against the real device, and the library chosen. Filament, users and roles, offices, employees with CSV import, the activity log, the security baseline. HR can load the employee list. |
| **2a. Schedules** | Schedules, assignments with the bulk assign, the roster grid, holidays and suspensions. Nothing in it reads the device. |
| ~~**2b. Sync**~~ | **Dropped 2026-10-27.** The app has no access to the devices; the IT Unit sends the punches as a file. A file import takes its place, planned once IT's sample file arrives. |
| **3. Computation** | Resolver, matcher, calculator, recomputer, exceptions, corrections, the Attendance screen. HR sees late and undertime for every day. |
| **4. Closing and reports** | Finalize and reopen, Form 48, the monthly summary and its Excel file, CSC conversion, habitual tardiness. Form 48's layout waits on the sample. |
| **5. Backup, deployment, parallel run** | `dtr:backup`, HTTPS and Task Scheduler on the server, then the parallel run. |

The order follows the risk. If the device cannot be read, the sync changes,
so the probe comes before Plan 2b. Schedules do not touch the device, so Plan
2a goes ahead while the device details are awaited. Mapping 130+ biometric IDs
takes HR the longest, so sync and Unmatched logs come before the computation.

## Decisions to review

These were settled while writing this spec and were not discussed in chat:

1. **Hire and separation dates** (`date_hired`, `date_separated`) and the
   `not_employed` status. Without them, someone hired on the 15th has fourteen
   `no_schedule` days that block finalizing.
2. **`pending` days.** A day is not computed until its window has closed and
   every active device has synced since, so a morning in progress never shows
   as absent. This also replaces a separate "month end synced" check when
   finalizing. Computation starts at `DTR_START_DATE` rather than at the
   beginning of time.
3. **Adjacent windows meet at the midpoint** between one day's last out and the
   next day's first in, so a punch never belongs to two days.
4. **Schedule codes** (REG, CWW, DRV, AM, PM, N and so on), so a roster grid of
   31 columns stays readable.
5. **`device_users`**, which stores the names from the device for the Unmatched
   logs page.
6. **Sync now on the dashboard** for HR as well, while the Devices page stays
   admin-only. HR needs fresh logs before finalizing.
7. **Form 48 details:** absent days left blank; SATURDAY, SUNDAY and OFF
   labels; a one-block schedule fills A.M. Arrival and P.M. Departure. All of
   them to be checked against the sample.
8. **Consecutive months** for habitual tardiness are read within one calendar
   year.
9. **Backups at noon**, with `BACKUP_PATH` pointed off the machine.
10. **Employment statuses** are the HRIS's four; permanent and co-terminous
    earn leave credits.
11. **`punches.source`** is `device` or `manual` in v1; `usb` arrives with the
    USB importer.

## Open items

Inputs from HR, each needed before the plan that uses it:

- **A photo or scan of the Form 48 HR prints today:** paper size, copies per
  page, labels, name format, where a one-block schedule goes (Plan 4).
- **The device's IP, port and comm key**, and `sockets` enabled in Laragon
  (Plan 1).
- **HR's printed CSC conversion table**, to check against the table above
  (Plan 4).
- **A past month computed by hand**, whose logs are still on the device
  (Plan 5).
- **The employee list** as CSV: employee number, surname, first name, middle
  name, suffix, office, employment status, biometric ID if known, date hired
  (Plan 1).
- **The schedule templates in use, and who is on the roster.** Plan 2a builds
  the grid. If the nursing roster turns out to be kept in Excel, an import can
  be added beside it.
- **This year's holidays**, entered by HR once Plan 2a is in.
