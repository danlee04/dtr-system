<?php

namespace App\Services\Attendance;

use Smalot\PdfParser\Element\ElementNumeric;
use Smalot\PdfParser\Font;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\PDFObject;

/**
 * A Type 3 font whose glyphs are drawings with no ToUnicode map, read by
 * those drawings (see DrawnLetters). A code goes to its glyph's name through
 * the font's Differences, the name to the glyph's drawing, and the drawing's
 * md5 to the character.
 *
 * These printouts also write each line of a copy as one TJ: a row's day
 * number and times, say, the cells apart by a move right. The text keeps
 * where each later cell starts, behind a CELL mark, as the reader needs a
 * time's position to tell its column.
 */
class DrawnLetterFont extends Font
{
    /** What a drawing the app does not know reads as. */
    public const UNKNOWN = "\u{FFFD}";

    /** Marks where a cell starts: how far right of the text's start, in the page's units. */
    public const CELL = "\u{E000}%.2F\u{E001}";

    /** Finds a CELL mark, capturing its distance. */
    public const CELL_PATTERN = '/\x{E000}(-?[\d.]+)\x{E001}/u';

    /** A move right wider than this, in thousandths of the font size, starts a new cell; the glyphs' own spacing is a move left. */
    private const CELL_GAP = -100;

    /** @var array<int, string> each code's character */
    private array $characters = [];

    /** @var array<int, float> each code's width, in font sizes */
    private array $widths = [];

    /** @param  array<string, string>  $drawings  the md5 of a glyph's drawing, to its character */
    public static function of(Font $font, array $drawings): self
    {
        $drawn = new self($font->getDocument(), $font->getHeader(), $font->getContent(), $font->getConfig());

        $byName = [];

        foreach (self::header($font->get('CharProcs'))?->getElements() ?? [] as $name => $drawing) {
            $byName[$name] = $drawing instanceof PDFObject ? $drawings[md5($drawing->getContent())] ?? self::UNKNOWN : self::UNKNOWN;
        }

        $code = 0;

        foreach (self::arrayItems(self::header($font->get('Encoding'))?->get('Differences')) as $difference) {
            if ($difference instanceof ElementNumeric) {
                $code = (int) $difference->getContent();

                continue;
            }

            $name = $difference->getContent();

            // .notdef, the space in these printouts, shows nothing, though Ghostscript gives it a drawing.
            $drawn->characters[$code++] = $name === '.notdef' ? ' ' : $byName[$name] ?? self::UNKNOWN;
        }

        $scale = (float) (self::arrayItems($font->get('FontMatrix'))[0] ?? null)?->getContent();
        $firstChar = (int) $font->get('FirstChar')->getContent();

        foreach (self::arrayItems($font->get('Widths')) as $index => $width) {
            $drawn->widths[$firstChar + $index] = (float) $width->getContent() * $scale;
        }

        return $drawn;
    }

    /**
     * One TJ or Tj, as text: each glyph's character, and a CELL mark where a
     * move right starts a new cell. $fontFactor is the font size times the
     * text's horizontal scale, as smalot passes it.
     *
     * @param  array<int, array<string, mixed>>  $commands
     */
    public function decodeText(array $commands, float $fontFactor = 4): string
    {
        $text = '';
        $advance = 0.0;
        $gap = false;

        foreach ($commands as $command) {
            if ($command[PDFObject::TYPE] === 'n') {
                $move = (float) $command[PDFObject::COMMAND];
                $advance -= $move / 1000;
                $gap = $gap || $move < self::CELL_GAP;

                continue;
            }

            foreach (str_split($this->bytes($command)) as $byte) {
                if ($gap && $text !== '') {
                    $text .= sprintf(self::CELL, $advance * abs($fontFactor));
                }

                $gap = false;
                $text .= $this->characters[ord($byte)] ?? self::UNKNOWN;
                $advance += $this->widths[ord($byte)] ?? 0.0;
            }
        }

        return $text;
    }

    /**
     * A string's codes, its escapes undone as smalot's own decodeText()
     * undoes them. Each glyph is its own string in these printouts, so an
     * escape never runs into the next glyph.
     *
     * @param  array<string, mixed>  $command
     */
    private function bytes(array $command): string
    {
        $text = $command[PDFObject::TYPE] === '<'
            ? self::decodeHexadecimal('<'.$command[PDFObject::COMMAND].'>')
            : self::decodeOctal((string) $command[PDFObject::COMMAND]);

        return str_replace(
            ['\\\\', '\(', '\)', '\n', '\r', '\t', '\f', '\ ', '\b'],
            ['\\', '(', ')', "\n", "\r", "\t", "\f", ' ', "\x08"],
            $text,
        );
    }

    private static function header(mixed $element): ?Header
    {
        return match (true) {
            $element instanceof Header => $element,
            $element instanceof PDFObject => $element->getHeader(),
            default => null,
        };
    }

    /** @return list<mixed> an array element's items, or none */
    private static function arrayItems(mixed $element): array
    {
        $content = is_object($element) && method_exists($element, 'getContent') ? $element->getContent() : null;

        return is_array($content) ? array_values($content) : [];
    }
}
