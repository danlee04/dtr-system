# Reading DTRs whose letters are drawings

Date: 2026-12-07. Status: approved ("oo, gawin mo na ang A").

## Intent

The IT Unit's November DTRs (printed 2026-12-01 from the iHOMIS+ print page
through PDFCreator) carry no text: every letter is a Type 3 glyph, a drawing
with no ToUnicode map. The app rejects them. HR has no line to IT to ask for a
different printout, so the app must read these files as they are.

## What the samples show

- Five files (REGULAR ADMIN, COH, FINANCE, OAD, RITD), 106 pages, all CS Form
  48 with the usual layout. Each page has its own Type 3 font.
- The same letter is always the same drawing, byte for byte: the 106 pages hold
  145 distinct drawings.
- 133 drawings are labelled with their characters, with no conflicts. The
  labels come from the form's fixed text on one page that was checked by eye,
  and from names fitted to the employee list.
- The 12 unlabelled drawings appear only in the signatories' lines, which the
  reader does not use.
- The name font has every letter from A to Z, plus Ñ and the characters `,` `.`
  and `-`. The regular font has every digit.
- The bold digits of the month line have only 0, 1, 2, 3 and 6 so far.
- On 7 pages the printed name is spelled differently from the employee list,
  for example SHEILA against SHIELA, or a missing JR. Those uploads already
  wait for HR to choose the employee.

## Approaches

- **A: a table of drawings (chosen).** The md5 of each glyph's drawing tells
  its character. The app needs no new program, and an exact match leaves
  nothing to guess.
- **B: OCR (Tesseract).** Rejected: it needs a new program on the server, and
  it can misread a digit, such as an 8 read as a 3, which gives a wrong late
  or undertime.
- **C: HR converts the file.** Rejected: the file holds no text to convert.
  Only OCR adds text, and the free OCR tools are online, which would send the
  staff's DTRs outside.

## Design

1. `DrawnLetters::DRAWINGS` is the table: the md5 of a glyph's CharProc stream,
   mapped to its character.
2. `DrawnLetterFont` extends smalot's `Font`. To decode a code, it goes from
   the code to the glyph name (through Differences), then to the CharProc
   stream, then to the md5, and returns the character. A `.notdef` code is a
   space, even though Ghostscript gives it a drawing. A drawing that is not in
   the table, a glyph name with no drawing, and a code that Differences leave
   out all become U+FFFD (changed after the final review: a space there would
   blank a time without a word).
3. Before reading a page, `DtrPdfReader` replaces each Type 3 font that has no
   ToUnicode map with a `DrawnLetterFont`. It reads from a fresh copy of the
   page, because `setFonts()` fills only an empty table, and the parser has
   already filled the page's own table when the page tree holds the fonts.
   Every other part of the reading stays as it is.
4. The reader never guesses:
   - U+FFFD in the name, the month or a row's cell rejects the file with a
     message that quotes that text.
   - A day of the period that has no row in the Day column rejects the file,
     so a day number that cannot be read is never dropped in silence.
   - When "(Employee Name)" is missing and the page has no text or has U+FFFD,
     the reader shows the existing "cannot be read" message.
5. The reader's constructor takes the table, with `DrawnLetters::DRAWINGS` as
   the default, so tests can use fake drawings.

## Non-goals

- Fixing the printed names that are spelled differently: HR already chooses
  the employee for those uploads.
- Labelling the signatories' glyphs.
- OCR.

## Known limits

- The bold digits 4, 5, 7, 8 and 9 have not been seen yet. Until a file that
  shows them has been labelled, the app rejects a month such as "… 2027" or
  "1 - 15", and the message says why.
- If IT changes the font or the way it prints, the drawings change, and the
  app shows the "cannot be read" message.
- Shortcut: every Type 3 font without a ToUnicode map is decoded by its
  drawings, so a Type 3 font with named glyphs (/A) would read as unknown.

## Verification

- The samples test reads all 106 pages.
- The times on 2 pages are compared with the rendered images.
- Nothing is written to the live database.
