# Drawn-Letter DTRs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Read the IT Unit's DTR PDFs whose letters are Type 3 drawings, by the md5 of each drawing.

**Architecture:** `DrawnLetterFont` replaces smalot's decoding for Type 3 fonts that have no ToUnicode map. It turns each glyph's drawing into its character through `DrawnLetters::DRAWINGS`. `DtrPdfReader` swaps the fonts in before `getDataTm()`, then reads the page as it does today. It rejects the file whenever an unknown drawing lands in a field it uses.

**Tech Stack:** Laravel 13, PHP 8.4, smalot/pdfparser, PHPUnit.

**Spec:** docs/superpowers/specs/2026-12-07-drawn-letter-dtrs-design.md

## Global Constraints

- No writes to the live database. Samples stay in `storage/app/samples` (git-ignored).
- Messages are in English and quote the text they could not read.
- TDD, with each step going from RED to GREEN. Run `vendor/bin/pint --dirty --format agent`. The full suite must be green at the end.
- No new dependencies.

## Review Focus

1. A day number with an unknown digit must reject the file, never drop the row.
2. A page with two Type 3 fonts must use each font's own table.
3. A code of 128 or more must decode to the right character (smalot hands over ISO-8859-1 converted to UTF-8).
4. If the page fonts are already cached, the swap does not happen, and the reader must fail safe with the "cannot be read" message.
5. A readable TrueType DTR (the October sample) must read exactly as before.

---

### Task 1: Decode drawn letters

**Files:** Create `app/Services/Attendance/DrawnLetterFont.php`, `app/Services/Attendance/DrawnLetters.php` (empty table for now). Modify `app/Services/Attendance/DtrPdfReader.php` and `tests/Fixtures/DtrPdf.php`. Test in `tests/Unit/Attendance/DtrPdfReaderTest.php`.

**Interfaces:**
- `DtrPdfReader::__construct(array $drawings = DrawnLetters::DRAWINGS)`: the md5 of the drawing, mapped to its character.
- `DrawnLetterFont::of(Font $font, array $drawings): self`
- `DtrPdf::drawn(): string` writes this DTR with one Type 3 font, codes in the order of first use, spaces as `.notdef`.
- `DtrPdf::drawing(string $char): string` gives the fake CharProc stream for a character.
- `DtrPdf::drawings(string $except = ''): array` gives the md5-to-character table for A–Z, a–z, 0–9, Ñ and ` (),.:-`, leaving out the characters in `$except`.

- [ ] Test `test_reads_a_dtr_whose_letters_are_drawings`: the name `PEÑA, ANA`, October 1–31, with day 1 `07:51 am`/`12:25 pm` and day 21 `ot_arrival 05:30 pm`. Read with `DtrPdf::drawings()`, it gives the name and both days, as in the first test.
- [ ] Test `test_says_when_the_letters_are_drawings_it_does_not_know`: the same `drawn()` file, read with `[]`, gives the "cannot be read" message. This replaces the `drawnLetters()` fixture and its test.
- [ ] Watch both fail, then implement. `.notdef` or a code missing from Differences gives a space, and an unknown drawing gives U+FFFD. The reader swaps fonts using `(clone $page)->getFonts()` and `$page->setFonts()`. The `fontsCarryText()` check is replaced: when "(Employee Name)" is missing, the "cannot be read" message shows if the items are empty or any item has U+FFFD.
- [ ] Run `php artisan test --compact tests/Unit/Attendance/DtrPdfReaderTest.php`. Expected: PASS.

### Task 2: Never guess

- [ ] Test `test_says_which_name_has_a_character_it_cannot_read`: `drawings(except: 'Ñ')` gives `The name above "(Employee Name)" has a character the app cannot read yet: "PE�A, ANA".`
- [ ] Test `test_says_which_month_has_a_character_it_cannot_read`: the month `MAY 1 - 31, 2026` read with `except: 'Y'`. The fixture has one font, so the test leaves out a letter that is in the month but not in the name, the Day column or the rows. It gives `Its month has a character the app cannot read yet: "MA� 1 - 31, 2026".`
- [ ] Test `test_says_which_day_has_a_character_it_cannot_read`: a remark `OB-Z` on day 4, read with `except: 'Z'`, gives `Day 4 has a character the app cannot read yet: "OB-�".`
- [ ] Test `test_rejects_a_period_day_with_no_row`: a DTR whose Day column lacks day 7 (fixture option to skip a day number) gives `Its Day column has no row for day 7.`
- [ ] Watch them fail, implement the checks in `page()` and `entries()`, then run the file's tests. Expected: PASS.

### Task 3: The real table

- [ ] Fill `DrawnLetters::DRAWINGS` from the 133 labels (scratch `glyph-labels.json`), sorted by character, with a doc block on where they came from.
- [ ] Run `test_reads_the_it_units_own_samples` with its `catch` for the "cannot be read" message removed, so every sample must read. Expected: PASS on all 6 PDFs.
- [ ] Dump the rows of COH p1 and OAD p12, and compare them with their rendered images.
- [ ] Run the full suite and Pint. Expected: all green.
