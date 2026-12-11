<?php

namespace App\Support;

use App\Exceptions\CannotStampPdf;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Element;
use Smalot\PdfParser\Element\ElementArray;
use Smalot\PdfParser\Element\ElementBoolean;
use Smalot\PdfParser\Element\ElementMissing;
use Smalot\PdfParser\Element\ElementName;
use Smalot\PdfParser\Element\ElementNull;
use Smalot\PdfParser\Element\ElementNumeric;
use Smalot\PdfParser\Element\ElementXRef;
use Smalot\PdfParser\Header;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser;
use Smalot\PdfParser\PDFObject;
use Throwable;

/**
 * Writes text and pictures onto the first page of a PDF someone else made, and says where the
 * page's own text and ruled lines are, so that a value can be put beside its label.
 *
 * The original file is not rewritten: what is added goes after its end as an update, the way a
 * PDF is meant to be amended, so everything the file had (its fonts, its barcodes, its layout)
 * stays byte for byte. The page gets two more content streams, a font and the pictures.
 */
class PdfStamper
{
    /** Widths of Helvetica's characters from space to tilde, in thousandths of the font size. */
    private const array HELVETICA = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];

    private const array IDENTITY = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** How wide a text is in Helvetica at a size, in points. */
    public static function width(string $text, float $size): float
    {
        $thousandths = 0;
        foreach (str_split(self::winAnsi($text)) as $character) {
            $thousandths += self::HELVETICA[ord($character) - 32] ?? 556;
        }

        return $thousandths * $size / 1000;
    }

    /**
     * Where things are on the first page, in the page's own coordinates (points from the bottom left).
     *
     * @return array{runs: list<array{text: string, x: float, y: float, size: float}>, rules: list<array{x1: float, x2: float, y: float}>, width: float, height: float}
     *
     * @throws CannotStampPdf
     */
    public function layout(string $pdf): array
    {
        [, $page] = $this->open($pdf);
        $scan = $this->scan($this->content($page));
        $pieces = $this->quietly(fn (): array => $page->getDataTm());

        $runs = [];
        // The reader gives each piece of text its place before the page's own scaling; the scan gives the scaling in force at each piece.
        $matched = count($pieces) === count($scan['shows']);
        if ($matched || ! $scan['transformed']) {
            foreach ($pieces as $index => $piece) {
                $show = $matched ? $scan['shows'][$index] : ['ctm' => self::IDENTITY, 'size' => 10.0];
                [$x, $y] = self::at($show['ctm'], (float) $piece[0][4], (float) $piece[0][5]);
                $size = $show['size'] > 3 && $show['size'] < 40 ? $show['size'] : 10.0;
                $last = count($runs) - 1;
                // Some programs write one word in two pieces ("T", "ime:"): a piece that starts where the one before it ends belongs to it.
                $gap = $last < 0 ? null : $x - ($runs[$last]['x'] + self::width($runs[$last]['text'], $runs[$last]['size']));
                if ($gap !== null && abs($y - $runs[$last]['y']) < 0.5 && $gap > -$size * 0.6 && $gap < $size * 0.45) {
                    $runs[$last]['text'] .= ($gap > $size * 0.15 ? ' ' : '').$piece[1];
                } else {
                    $runs[] = ['text' => (string) $piece[1], 'x' => $x, 'y' => $y, 'size' => $size];
                }
            }
            foreach ($runs as $index => $run) {
                $runs[$index]['text'] = trim((string) preg_replace('/\s+/u', ' ', $run['text']));
            }
            $runs = array_values(array_filter($runs, fn (array $run): bool => $run['text'] !== ''));
        }
        $box = $page->getDetails()['MediaBox'] ?? [0, 0, 612, 792];

        return ['runs' => $runs, 'rules' => $scan['rules'], 'width' => (float) ($box[2] ?? 612) - (float) ($box[0] ?? 0), 'height' => (float) ($box[3] ?? 792) - (float) ($box[1] ?? 0)];
    }

    /**
     * The PDF with the texts and pictures added to its first page.
     *
     * @param  list<array{text: string, x: float, y: float, size: float}>  $texts  each written in black from its left end on its baseline
     * @param  list<array{path: string, x: float, y: float, width: float, height: float}>  $pictures  each fitted into its box from the bottom left; white is left clear
     *
     * @throws CannotStampPdf
     */
    public function stamp(string $pdf, array $texts, array $pictures = []): string
    {
        [$document, $page] = $this->open($pdf);
        $ids = [];
        $highest = 0;
        foreach ($document->getObjects() as $id => $object) {
            $ids[spl_object_id($object)] = $id;
            $highest = max($highest, (int) explode('_', (string) $id)[0]);
        }
        $pageId = $ids[spl_object_id($page)] ?? throw new CannotStampPdf('the page has no number in the file');
        $trailer = $document->getTrailer()->getElements();
        $root = isset($trailer['Root']) ? $this->written($trailer['Root'], $ids) : throw new CannotStampPdf('the file names no catalog');
        if (! preg_match_all('/startxref\s+(\d+)/', $pdf, $found)) {
            throw new CannotStampPdf('the file does not say where its index is');
        }
        $previous = (int) end($found[1]);
        $indexAsTable = str_starts_with(ltrim(substr($pdf, $previous, 40)), 'xref');
        if (! $indexAsTable && ! preg_match('/^\s*\d+\s+\d+\s+obj\b/', substr($pdf, $previous, 40))) {
            throw new CannotStampPdf('the index of the file is not where the file says it is');
        }

        // The numbers the new parts get.
        $next = max($highest + 1, (int) (isset($trailer['Size']) ? $trailer['Size']->getContent() : 0));
        [$before, $after, $font] = [$next, $next + 1, $next + 2];
        $next += 3;
        // What the page draws with already, so that the names given here are not ones it uses.
        $resources = $this->resourcesOf($page, $ids);
        $fontName = self::unused('QMF', $resources['Font']);
        $drawing = "Q\nq\n0 0 0 rg\n";
        foreach ($texts as $text) {
            if (trim($text['text']) !== '') {
                $drawing .= sprintf("BT /%s %s Tf 1 0 0 1 %s %s Tm (%s) Tj ET\n", $fontName, self::number($text['size']), self::number($text['x']), self::number($text['y']),
                    str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], self::winAnsi($text['text'])));
            }
        }
        $objects = [];
        $pictureNames = [];
        foreach ($pictures as $picture) {
            $image = $this->image($picture['path']);
            if ($image === null) {
                continue;
            }
            $scale = min($picture['width'] / $image['width'], $picture['height'] / $image['height']);
            $name = self::unused('QMI'.count($pictureNames), $resources['XObject'] + $pictureNames);
            $pictureNames[$name] = $next;
            $drawing .= sprintf("q %s 0 0 %s %s %s cm /%s Do Q\n", self::number($image['width'] * $scale), self::number($image['height'] * $scale), self::number($picture['x']), self::number($picture['y']), $name);
            $objects[$next++] = "<< /Type /XObject /Subtype /Image /Width {$image['width']} /Height {$image['height']} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode"
                .' /Mask [ 244 255 244 255 244 255 ] /Length '.strlen($image['data'])." >>\nstream\n".$image['data']."\nendstream";
        }
        $drawing .= "Q\n";
        // The page's own drawing is closed in q … Q, so nothing it leaves set (a scale, a colour) reaches what is added.
        $objects[$before] = "<< /Length 2 >>\nstream\nq\n\nendstream";
        $objects[$after] = '<< /Length '.strlen($drawing)." >>\nstream\n".$drawing."\nendstream";
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        [$pageNumber, $pageGeneration] = array_map('intval', explode('_', (string) $pageId));
        $resources['Font'][$fontName] = $font.' 0 R';
        foreach ($pictureNames as $name => $number) {
            $resources['XObject'][$name] = $number.' 0 R';
        }
        $rewritten = [$pageNumber => $this->pageWith($page, $ids, $before, $after, $resources)];
        ksort($objects);

        $out = rtrim($pdf, "\r\n")."\n";
        $offsets = [];
        foreach ($rewritten + $objects as $number => $body) {
            $offsets[$number] = strlen($out);
            $out .= $number.' '.($number === $pageNumber ? $pageGeneration : 0)." obj\n".$body."\nendobj\n";
        }
        $first = array_key_first($objects);
        $closing = '/Root '.$root.(isset($trailer['Info']) && $trailer['Info'] instanceof PDFObject ? ' /Info '.$this->written($trailer['Info'], $ids) : '')
            .(preg_match_all('/\/ID\s*\[\s*(<[0-9A-Fa-f\s]*>|\((?:[^()\\\\]|\\\\.)*\))\s*(<[0-9A-Fa-f\s]*>|\((?:[^()\\\\]|\\\\.)*\))\s*\]/', $pdf, $idFound) ? ' /ID [ '.end($idFound[1]).' '.end($idFound[2]).' ]' : '')
            .' /Prev '.$previous;
        $start = strlen($out);
        if ($indexAsTable) {
            $out .= "xref\n".$pageNumber." 1\n".sprintf("%010d %05d n \n", $offsets[$pageNumber], $pageGeneration).$first.' '.count($objects)."\n";
            foreach ($objects as $number => $body) {
                $out .= sprintf("%010d 00000 n \n", $offsets[$number]);
            }
            $out .= "trailer\n<< /Size ".($first + count($objects)).' '.$closing." >>\n";
        } else {
            // A file whose index is itself an object keeps that form: the new index is one more object.
            $index = $first + count($objects);
            $rows = pack('CNn', 1, $offsets[$pageNumber], $pageGeneration);
            foreach ($objects as $number => $body) {
                $rows .= pack('CNn', 1, $offsets[$number], 0);
            }
            $rows .= pack('CNn', 1, $start, 0);
            $out .= $index." 0 obj\n<< /Type /XRef /Size ".($index + 1).' /W [ 1 4 2 ] /Index [ '.$pageNumber.' 1 '.$first.' '.(count($objects) + 1).' ] '.$closing.' /Length '.strlen($rows)." >>\nstream\n".$rows."\nendstream\nendobj\n";
        }

        return $out."startxref\n".$start."\n%%EOF\n";
    }

    /**
     * @return array{0: Document, 1: Page}
     */
    private function open(string $pdf): array
    {
        try {
            $document = $this->quietly(fn (): Document => (new Parser)->parseContent($pdf));
            $pages = $this->quietly(fn (): array => $document->getPages());
        } catch (Throwable $problem) {
            throw new CannotStampPdf('the file could not be read: '.$problem->getMessage());
        }
        if ($pages === []) {
            throw new CannotStampPdf('the file has no page');
        }

        return [$document, $pages[0]];
    }

    /** The PDF reader's own warnings are not this application's: they are set aside while it works. */
    private function quietly(callable $work): mixed
    {
        set_error_handler(fn (): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
        try {
            return $work();
        } finally {
            restore_error_handler();
        }
    }

    /** The page's drawing commands, unpacked. */
    private function content(Page $page): string
    {
        return $this->quietly(function () use ($page): string {
            $contents = $page->get('Contents');
            $parts = $contents instanceof PDFObject || $contents instanceof ElementArray ? $contents->getContent() : '';
            if (! is_array($parts)) {
                return (string) $parts;
            }

            return implode("\n", array_map(fn ($part): string => $part instanceof PDFObject ? (string) $part->getContent() : '', $parts));
        });
    }

    /**
     * The page's dictionary again, with the added streams and what they draw with.
     *
     * @param  array<int, string>  $ids
     * @param  array{Font: array<string, string>, XObject: array<string, string>, rest: string}  $resources
     */
    private function pageWith(Page $page, array $ids, int $before, int $after, array $resources): string
    {
        $elements = $page->getHeader()->getElements();
        $entries = '';
        foreach ($elements as $key => $value) {
            if (! in_array($key, ['Contents', 'Resources'], true) && ($text = $this->written($value, $ids)) !== null) {
                $entries .= '/'.self::name((string) $key).' '.$text.' ';
            }
        }

        $contents = [];
        $own = $elements['Contents'] ?? null;
        if ($own instanceof ElementArray) {
            foreach ($own->getRawContent() as $item) {
                $contents[] = $this->written($item, $ids);
            }
        } elseif ($own instanceof PDFObject) {
            // A reference to one stream, or to a list of them kept as an object of its own.
            $parts = $this->quietly(fn () => $own->getContent());
            foreach (is_array($parts) ? $parts : [$own] as $part) {
                $contents[] = $this->written($part, $ids);
            }
        }
        $contents = array_filter($contents, fn (?string $reference): bool => $reference !== null && str_ends_with($reference, ' R'));

        $with = $resources['rest'];
        foreach (['Font', 'XObject'] as $kind) {
            if ($resources[$kind] !== []) {
                $with .= '/'.$kind.' << '.implode(' ', array_map(fn (string $name, string $reference): string => '/'.self::name($name).' '.$reference, array_keys($resources[$kind]), $resources[$kind])).' >> ';
            }
        }

        return '<< '.$entries.'/Contents [ '.$before.' 0 R '.implode(' ', $contents).' '.$after.' 0 R ] /Resources << '.$with.'>> >>';
    }

    /**
     * What the page draws with: its own resources, or its parent's when the page has none of its own.
     *
     * @param  array<int, string>  $ids
     * @return array{Font: array<string, string>, XObject: array<string, string>, rest: string} the fonts and pictures by name, and the other entries as written
     */
    private function resourcesOf(Page $page, array $ids): array
    {
        $elements = $page->getHeader()->getElements();
        $resources = $elements['Resources'] ?? null;
        for ($parent = $elements['Parent'] ?? null, $depth = 0; $resources === null && $parent instanceof PDFObject && $depth < 8; $depth++) {
            $inherited = $parent->getHeader()->getElements();
            $resources = $inherited['Resources'] ?? null;
            $parent = $inherited['Parent'] ?? null;
        }
        $resources = $resources instanceof PDFObject ? $resources->getHeader() : $resources;
        $found = ['Font' => [], 'XObject' => [], 'rest' => ''];
        foreach ($resources instanceof Header ? $resources->getElements() : [] as $key => $value) {
            if ($key === 'Font' || $key === 'XObject') {
                $value = $value instanceof PDFObject ? $value->getHeader() : $value;
                foreach ($value instanceof Header ? $value->getElements() : [] as $name => $entry) {
                    if (($text = $this->written($entry, $ids)) !== null) {
                        $found[$key][(string) $name] = $text;
                    }
                }
            } elseif (($text = $this->written($value, $ids)) !== null) {
                $found['rest'] .= '/'.self::name((string) $key).' '.$text.' ';
            }
        }

        return $found;
    }

    /**
     * A name the page does not use yet.
     *
     * @param  array<string, mixed>  $taken
     */
    private static function unused(string $name, array $taken): string
    {
        for ($candidate = $name, $number = 2; isset($taken[$candidate]); $number++) {
            $candidate = $name.'x'.$number;
        }

        return $candidate;
    }

    /**
     * A value of the file as it is written in a PDF. An object of the file is written as a reference to it.
     *
     * @param  array<int, string>  $ids  the file's objects by their PHP identity
     * @return string|null null for a value that is left out
     */
    private function written(mixed $value, array $ids): ?string
    {
        if ($value instanceof ElementXRef) {
            return str_replace('_', ' ', $value->getId()).' R';
        }
        if ($value instanceof PDFObject) {
            return isset($ids[spl_object_id($value)]) ? str_replace('_', ' ', (string) $ids[spl_object_id($value)]).' R' : null;
        }
        if ($value instanceof Header) {
            $inside = '';
            foreach ($value->getElements() as $key => $entry) {
                if (($text = $this->written($entry, $ids)) !== null) {
                    $inside .= '/'.self::name((string) $key).' '.$text.' ';
                }
            }

            return '<< '.$inside.'>>';
        }
        if ($value instanceof ElementArray) {
            return '[ '.implode(' ', array_filter(array_map(fn ($item): ?string => $this->written($item, $ids), $value->getRawContent()), fn (?string $text): bool => $text !== null)).' ]';
        }

        return match (true) {
            $value instanceof ElementName => '/'.self::name((string) $value->getContent()),
            $value instanceof ElementNumeric => self::number((float) $value->getContent()),
            $value instanceof ElementBoolean => $value->getContent() ? 'true' : 'false',
            $value instanceof ElementNull => 'null',
            $value instanceof ElementMissing => null,
            $value instanceof Element && is_string($value->getContent()) => '('.str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '\\r', '\\n'], $value->getContent()).')',
            default => null,
        };
    }

    /** A name as a PDF writes it: anything but plain characters as #hh. */
    private static function name(string $name): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9_.\-+:*@]/', fn (array $found): string => sprintf('#%02X', ord($found[0])), $name);
    }

    private static function number(float $number): string
    {
        return rtrim(rtrim(number_format($number, 3, '.', ''), '0'), '.') ?: '0';
    }

    /** Text in the character set of the standard fonts; what that set lacks becomes its nearest plain letter, or "?". */
    private static function winAnsi(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return (string) preg_replace('/[^\x20-\x7E\x80-\xFF]/', ' ', $converted === false ? (string) preg_replace('/[^\x20-\x7E]/', '?', $text) : $converted);
    }

    /**
     * A picture as a PDF holds one: rows of red, green and blue, packed. It is put on white first and made no wider than 800 points of ink.
     *
     * @return array{width: int, height: int, data: string}|null null when the file is not a picture
     */
    private function image(string $path): ?array
    {
        $bytes = is_file($path) ? @file_get_contents($path) : false;
        $source = $bytes === false || $bytes === '' ? false : @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }
        [$width, $height] = [imagesx($source), imagesy($source)];
        $scale = min(1, 800 / max($width, 1), 400 / max($height, 1));
        [$toWidth, $toHeight] = [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
        $flat = imagecreatetruecolor($toWidth, $toHeight);
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $source, 0, 0, 0, 0, $toWidth, $toHeight, $width, $height);
        $rows = '';
        for ($y = 0; $y < $toHeight; $y++) {
            for ($x = 0; $x < $toWidth; $x++) {
                $colour = imagecolorat($flat, $x, $y);
                $rows .= chr(($colour >> 16) & 0xFF).chr(($colour >> 8) & 0xFF).chr($colour & 0xFF);
            }
        }

        return ['width' => $toWidth, 'height' => $toHeight, 'data' => (string) gzcompress($rows, 6)];
    }

    /**
     * Goes through the page's drawing commands for two things the text reader does not give: the
     * scaling in force at each piece of text, and the horizontal lines that are drawn.
     *
     * @return array{shows: list<array{ctm: list<float>, size: float}>, rules: list<array{x1: float, x2: float, y: float}>, transformed: bool}
     */
    private function scan(string $content): array
    {
        $shows = [];
        $rules = [];
        $transformed = false;
        $ctm = self::IDENTITY;
        $stack = [];
        $operands = [];
        $fontSize = 10.0;
        $textScale = 1.0;
        $point = null;
        $path = [];
        $length = strlen($content);
        for ($i = 0; $i < $length;) {
            $character = $content[$i];
            if (ctype_space($character) || $character === "\0") {
                $i++;
            } elseif ($character === '%') {
                $i += strcspn($content, "\r\n", $i);
            } elseif ($character === '(') {
                // A text in brackets, which may hold brackets of its own and escaped ones.
                for ($depth = 0; $i < $length; $i++) {
                    if ($content[$i] === '\\') {
                        $i++;
                    } elseif ($content[$i] === '(') {
                        $depth++;
                    } elseif ($content[$i] === ')' && --$depth === 0) {
                        $i++;
                        break;
                    }
                }
                $operands[] = 's';
            } elseif ($character === '<' && ($content[$i + 1] ?? '') === '<') {
                $end = strpos($content, '>>', $i);
                $i = $end === false ? $length : $end + 2;
                $operands[] = 'd';
            } elseif ($character === '<') {
                $end = strpos($content, '>', $i);
                $i = $end === false ? $length : $end + 1;
                $operands[] = 's';
            } elseif ($character === '[') {
                // A list of texts and spacings, for one piece of text.
                for ($i++; $i < $length && $content[$i] !== ']'; $i++) {
                    if ($content[$i] === '(') {
                        for ($depth = 0; $i < $length; $i++) {
                            if ($content[$i] === '\\') {
                                $i++;
                            } elseif ($content[$i] === '(') {
                                $depth++;
                            } elseif ($content[$i] === ')' && --$depth === 0) {
                                break;
                            }
                        }
                    }
                }
                $i++;
                $operands[] = 'a';
            } elseif ($character === ']' || $character === '>' || $character === ')' || $character === '{' || $character === '}') {
                $i++;
            } elseif ($character === '/') {
                $span = strcspn($content, " \t\r\n\f\0()<>[]{}/%", $i + 1);
                $operands[] = 'n';
                $i += $span + 1;
            } else {
                $span = max(1, strcspn($content, " \t\r\n\f\0()<>[]{}/%", $i));
                $word = substr($content, $i, $span);
                $i += $span;
                if (is_numeric($word)) {
                    $operands[] = (float) $word;

                    continue;
                }
                $numbers = array_values(array_filter($operands, 'is_float'));
                switch ($word) {
                    case 'q':
                        $stack[] = $ctm;
                        break;
                    case 'Q':
                        $ctm = array_pop($stack) ?? self::IDENTITY;
                        break;
                    case 'cm':
                        if (count($numbers) === 6) {
                            $ctm = self::times($numbers, $ctm);
                            $transformed = $transformed || $numbers !== self::IDENTITY;
                        }
                        break;
                    case 'BT':
                        $textScale = 1.0;
                        break;
                    case 'Tf':
                        $fontSize = (float) (end($numbers) ?: $fontSize);
                        break;
                    case 'Tm':
                        $textScale = count($numbers) === 6 ? (hypot($numbers[2], $numbers[3]) ?: 1.0) : $textScale;
                        break;
                    case 'Tj': case 'TJ': case "'": case '"':
                        $shows[] = ['ctm' => $ctm, 'size' => abs($fontSize) * $textScale * hypot($ctm[2], $ctm[3])];
                        break;
                    case 'm':
                        $point = count($numbers) === 2 ? self::at($ctm, $numbers[0], $numbers[1]) : $point;
                        break;
                    case 'l':
                        if (count($numbers) === 2) {
                            $to = self::at($ctm, $numbers[0], $numbers[1]);
                            if ($point !== null) {
                                $path[] = [$point, $to];
                            }
                            $point = $to;
                        }
                        break;
                    case 're':
                        if (count($numbers) === 4) {
                            // A box no taller than a line is a line.
                            [$x, $y, $w, $h] = $numbers;
                            $path[] = [self::at($ctm, $x, $y + $h / 2), self::at($ctm, $x + $w, $y + $h / 2), abs($h) * hypot($ctm[2], $ctm[3])];
                        }
                        break;
                    case 'S': case 's': case 'B': case 'B*': case 'b': case 'b*': case 'f': case 'F': case 'f*':
                        foreach ($path as $segment) {
                            [$from, $to] = $segment;
                            if (abs($from[1] - $to[1]) < 0.6 && abs($from[0] - $to[0]) > 20 && ($segment[2] ?? 0) < 2) {
                                $rules[] = ['x1' => min($from[0], $to[0]), 'x2' => max($from[0], $to[0]), 'y' => ($from[1] + $to[1]) / 2];
                            }
                        }
                        $path = [];
                        break;
                    case 'n':
                        $path = [];
                        break;
                    case 'BI':
                        // A picture written into the commands: its bytes are skipped.
                        $end = preg_match('/\sEI(?=\s|$)/', $content, $found, PREG_OFFSET_CAPTURE, $i) ? $found[0][1] + 3 : $length;
                        $i = $end;
                        break;
                }
                $operands = [];
            }
        }

        return ['shows' => $shows, 'rules' => $rules, 'transformed' => $transformed];
    }

    /**
     * One scaling after another.
     *
     * @param  list<float>  $first
     * @param  list<float>  $then
     * @return list<float>
     */
    private static function times(array $first, array $then): array
    {
        return [
            $first[0] * $then[0] + $first[1] * $then[2], $first[0] * $then[1] + $first[1] * $then[3],
            $first[2] * $then[0] + $first[3] * $then[2], $first[2] * $then[1] + $first[3] * $then[3],
            $first[4] * $then[0] + $first[5] * $then[2] + $then[4], $first[4] * $then[1] + $first[5] * $then[3] + $then[5],
        ];
    }

    /**
     * @param  list<float>  $matrix
     * @return array{0: float, 1: float}
     */
    private static function at(array $matrix, float $x, float $y): array
    {
        return [$x * $matrix[0] + $y * $matrix[2] + $matrix[4], $x * $matrix[1] + $y * $matrix[3] + $matrix[5]];
    }
}
