# Two-day duty (4 PM to 8 AM) — short design

Date: 2026-12-02. Status: waiting for the user's approval.

## Intent

HR wants a 4:00 PM to 8:00 AM duty (16 hours) that counts as two days. Typed in
the Duty Roster on Nov 2, it also takes Nov 3. The user's ruling: the doctor has
no other duty on Nov 3, so Nov 3 is locked.

## What already works

- Schedules accept one overnight block, 16:00 → 08:00 (ScheduleTimes reads a
  time earlier than the one before it as the next day).
- DtrCalculator computes it as an overnight duty: late after 4:00 PM, out from
  the next date's A.M. departure, and a missed duty is 16 / 8 = 2 days absent.
- What is missing: Nov 3 is still its own day. A blank cell falls back to the
  fixed schedule (REG), so Nov 3 shows absent without taps.

## Approaches

- **A. A field on the schedule, the next day locked (picked by the user, as a
  field instead of a checkbox).** The schedule says how many days it covers.
- B. Save writes OFF on Nov 3. It was rejected: Nov 3 reads as a rest day, can be
  overwritten, and stays OFF when Nov 2 is cleared.
- C. Any 16-hour schedule takes the next day. It was rejected: a hidden rule that
  HR never stated.

## Design

1. **Schedule form:** a new field, **Days covered**, with the choices 1 or 2 and
   a default of 1.
   - The hint reads: "2 for the 4 PM to 8 AM duty: typed on a day in the duty
     roster, it takes the next day too, which is locked. 1 for every other
     schedule, the 24-hour duty included."
   - 2 is refused unless the hours end on the next day.
   - The new column is `schedules.days_covered` (tinyint, default 1).
   - "Days charged to VL/SL" stays its own field, which HR sets.
2. **Which day is covered (ScheduleResolver):** a date whose previous date
   resolved to a work day on a 2-day schedule is the new `DayKind::DutyContinued`.
   - This applies whatever the date's own entry, assignment or holiday says.
   - "Not employed" still wins over it.
   - The resolver reads one day before the range, so the first date of a month
     or DTR knows about a duty on the day before.
3. **DTR:** the new `AttendanceStatus::DutyContinued`, labelled "Duty from the
   day before" in gray.
   - It is not absent, and needs no tap.
   - Its row's taps are not judged; the 8 AM out still counts for the day before.
4. **Leave:** a covered day charges 0. The duty's own date charges the schedule's
   "Days charged to VL/SL".
5. **Duty Roster:**
   - The cell after a 2-day code is disabled and shows a "↳" mark, with the
     tooltip "Part of the 4:00 PM – 8:00 AM duty on Nov 2".
   - It locks the moment the code is typed (a small script in the page) and
     unlocks when the code is erased.
   - Save treats a covered cell as blank and removes any entry there. HR sees
     the lock before saving.
   - A 2-day duty on the month's last day locks day 1 of the next month.
   - The legend card of a 2-day code says "2 days".
6. **Fixed assignments:** a 2-day schedule is not offered. It is for the roster
   only.

## Non-goals

- The 24-hour duty is unchanged. It covers 1 day, and its next day is 8-4 or OFF
  (HR, 2026-11-24).
- No schedules of 3 days or more.

## Constraints

- The migration runs on the live DB only with the user's OK, after a backup.
- The 16H schedule itself is created by HR, or by Claude with the user's OK.
- Screens must fit 1536–768 px. Update docs/design.md for the locked cell.
- TDD covers: the resolver (next day, month boundary, not employed), the
  calculator status, the leave counter, the roster's read, lock and save, and
  the form rule.

## Left to the builder

- The exact names of the enum cases and the tooltip text.
- How the page script finds the next cell.
