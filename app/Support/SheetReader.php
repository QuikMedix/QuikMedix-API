<?php

namespace App\Support;

use App\Exceptions\UnreadableSheet;
use XMLReader;
use ZipArchive;

/**
 * Reads the rows of an uploaded spreadsheet: an Excel workbook (.xlsx) or a CSV file.
 *
 * An .xlsx file is a zip of XML parts, read here with PHP's own zip and XML readers, so the
 * import needs no package the server does not already have. Only the first sheet is read. Every
 * cell comes back as text: a number as Excel stores it, a date cell as Y-m-d.
 */
class SheetReader
{
    /** The most a part of a workbook may unpack to. A real order sheet is a few hundred kilobytes. */
    private const int MOST_BYTES = 30 * 1024 * 1024;

    /** Excel's built-in number formats that show a date. */
    private const array DATE_FORMATS = [14, 15, 16, 17, 22, 27, 28, 29, 30, 31, 32, 33, 34, 35, 36, 50, 51, 52, 53, 54, 55, 56, 57, 58];

    /**
     * @param  int  $mostRows  rows after which the file is refused, the heading row included
     * @return array<int, list<string>> the rows that have something in them, by their row number in the sheet (1 is the first), each a list of cells from column A on
     *
     * @throws UnreadableSheet
     */
    public function rows(string $path, string $extension, int $mostRows): array
    {
        $rows = match (strtolower($extension)) {
            'xlsx', 'xlsm' => $this->workbook($path, $mostRows),
            'csv', 'txt', 'tsv' => $this->csv($path, $mostRows),
            'xls' => throw new UnreadableSheet('This is an older Excel file (.xls). Open it in Excel, choose Save As, pick "Excel Workbook (.xlsx)" and upload that file.'),
            default => throw new UnreadableSheet('Upload an Excel workbook (.xlsx) or a CSV file.'),
        };

        $filled = [];
        foreach ($rows as $index => $row) {
            if (implode('', $row) !== '') {
                $filled[$index + 1] = $row;
            }
        }

        return $filled;
    }

    /**
     * @return list<list<string>>
     */
    private function csv(string $path, int $mostRows): array
    {
        $text = (string) file_get_contents($path);
        if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            // "Unicode Text" from Excel is UTF-16.
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-16');
        }
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        if (str_contains($text, "\0")) {
            throw new UnreadableSheet('This file is not a spreadsheet that can be read. Upload an Excel workbook (.xlsx) or a CSV file.');
        }
        $firstLine = strtok($text, "\r\n") ?: '';
        $delimiter = ',';
        foreach ([';', "\t", '|'] as $other) {
            if (substr_count($firstLine, $other) > substr_count($firstLine, $delimiter)) {
                $delimiter = $other;
            }
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $rows[] = array_map(fn ($cell): string => trim((string) $cell), $cells);
            $this->limit($rows, $mostRows);
        }
        fclose($stream);

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private function workbook(string $path, int $mostRows): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new UnreadableSheet('This server cannot open Excel workbooks. In Excel choose Save As, pick "CSV (Comma delimited)" and upload that file.');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new UnreadableSheet('This file could not be opened as an Excel workbook. If it has a password, remove it; otherwise save it again as .xlsx and upload that file.');
        }
        try {
            $sheet = $this->firstSheetPart($zip);
            $strings = $this->sharedStrings($zip);
            [$dateStyles, $since1904] = $this->dateStyles($zip);

            return $this->sheetRows($this->part($zip, $sheet, true), $strings, $dateStyles, $since1904, $mostRows);
        } finally {
            $zip->close();
        }
    }

    /** The text of one part of the workbook, or null when it has no such part. */
    private function part(ZipArchive $zip, string $name, bool $needed = false): ?string
    {
        $about = $zip->statName($name);
        if ($about === false) {
            if ($needed) {
                throw new UnreadableSheet('This file is not an Excel workbook that can be read. Save it again as .xlsx and upload that file.');
            }

            return null;
        }
        if ($about['size'] > self::MOST_BYTES) {
            throw new UnreadableSheet('This workbook is too large to import. Keep only the order rows in it and upload it again.');
        }
        $text = $zip->getFromName($name);

        return $text === false ? null : $text;
    }

    /** Where the workbook keeps its first sheet. */
    private function firstSheetPart(ZipArchive $zip): string
    {
        $workbook = $this->part($zip, 'xl/workbook.xml', true);
        $links = $this->part($zip, 'xl/_rels/workbook.xml.rels') ?? '';
        $first = null;
        $xml = $this->xml($workbook);
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'sheet') {
                $first = $xml->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships') ?? $xml->getAttribute('r:id');
                break;
            }
        }
        $xml->close();
        if ($first !== null && $links !== '') {
            $xml = $this->xml($links);
            while ($xml->read()) {
                if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'Relationship' && $xml->getAttribute('Id') === $first) {
                    $target = (string) $xml->getAttribute('Target');
                    $xml->close();

                    return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
            $xml->close();
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * The workbook's table of texts: a text cell holds a number that points into it.
     *
     * @return list<string>
     */
    private function sharedStrings(ZipArchive $zip): array
    {
        $text = $this->part($zip, 'xl/sharedStrings.xml');
        if ($text === null) {
            return [];
        }
        $strings = [];
        $xml = $this->xml($text);
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'si') {
                $strings[] = $this->richText($xml, 'si');
            }
        }
        $xml->close();

        return $strings;
    }

    /** The text inside an element that may hold it in several runs. Phonetic guides are left out. */
    private function richText(XMLReader $xml, string $until): string
    {
        if ($xml->isEmptyElement) {
            return '';
        }
        $text = '';
        $inPhonetic = 0;
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === $until) {
                break;
            }
            if ($xml->localName === 'rPh') {
                $inPhonetic += $xml->nodeType === XMLReader::ELEMENT && ! $xml->isEmptyElement ? 1 : ($xml->nodeType === XMLReader::END_ELEMENT ? -1 : 0);
            }
            if ($inPhonetic === 0 && $xml->nodeType === XMLReader::ELEMENT && $xml->localName === 't' && ! $xml->isEmptyElement) {
                $text .= $xml->readString();
            }
        }

        return $text;
    }

    /**
     * Which cell styles show a date, and whether the workbook counts days from 1904.
     *
     * @return array{0: array<int, true>, 1: bool}
     */
    private function dateStyles(ZipArchive $zip): array
    {
        $since1904 = (bool) preg_match('/<(?:\w+:)?workbookPr\b[^>]*\bdate1904="(?:1|true)"/', (string) $this->part($zip, 'xl/workbook.xml'));
        $text = $this->part($zip, 'xl/styles.xml');
        if ($text === null) {
            return [[], $since1904];
        }
        $custom = [];
        $styles = [];
        $inCellStyles = false;
        $xml = $this->xml($text);
        while ($xml->read()) {
            if ($xml->localName === 'cellXfs') {
                $inCellStyles = $xml->nodeType === XMLReader::ELEMENT;
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'numFmt') {
                // What is in quotes or square brackets is literal text or a colour, not a date letter.
                $code = preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string) $xml->getAttribute('formatCode'));
                $custom[(int) $xml->getAttribute('numFmtId')] = (bool) preg_match('/[dmyh]/i', $code) && stripos($code, 'general') === false;
            } elseif ($inCellStyles && $xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'xf') {
                $format = (int) $xml->getAttribute('numFmtId');
                $styles[] = $custom[$format] ?? in_array($format, self::DATE_FORMATS, true);
            }
        }
        $xml->close();

        return [array_fill_keys(array_keys(array_filter($styles)), true), $since1904];
    }

    /**
     * @param  list<string>  $strings
     * @param  array<int, true>  $dateStyles
     * @return list<list<string>>
     */
    private function sheetRows(string $sheet, array $strings, array $dateStyles, bool $since1904, int $mostRows): array
    {
        $rows = [];
        $row = null;
        $withContent = 0;
        $xml = $this->xml($sheet);
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'row' && $row !== null) {
                $rows[] = $this->filled($row);
                // A row of formatted but empty cells is not a row of the import.
                $withContent += implode('', $row) === '' ? 0 : 1;
                $row = null;
                if ($withContent > $mostRows) {
                    $this->limit(array_fill(0, $withContent, 1), $mostRows);
                }
            } elseif ($xml->nodeType !== XMLReader::ELEMENT) {
                continue;
            } elseif ($xml->localName === 'row') {
                // Rows that Excel left out of the file are empty ones: they keep their place, so row numbers match what the person sees.
                $number = (int) $xml->getAttribute('r');
                while ($number > count($rows) + 1 && count($rows) < $mostRows * 4) {
                    $rows[] = [];
                }
                $row = [];
                if ($xml->isEmptyElement) {
                    $rows[] = [];
                    $row = null;
                }
            } elseif ($xml->localName === 'c' && $row !== null) {
                $column = $this->column((string) $xml->getAttribute('r'), count($row));
                if ($column < 200) {
                    $row[$column] = $this->cell($xml, $strings, $dateStyles, $since1904);
                }
            }
        }
        $xml->close();

        return $rows;
    }

    /** A cell's value as text. */
    private function cell(XMLReader $xml, array $strings, array $dateStyles, bool $since1904): string
    {
        $type = (string) $xml->getAttribute('t');
        $style = (int) $xml->getAttribute('s');
        if ($xml->isEmptyElement) {
            return '';
        }
        $value = '';
        while ($xml->read()) {
            if ($xml->nodeType === XMLReader::END_ELEMENT && $xml->localName === 'c') {
                break;
            }
            if ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'v' && ! $xml->isEmptyElement) {
                $value = $xml->readString();
            } elseif ($xml->nodeType === XMLReader::ELEMENT && $xml->localName === 'is') {
                $value = $this->richText($xml, 'is');
            }
        }
        $value = match ($type) {
            's' => $strings[(int) $value] ?? '',
            'b' => $value === '1' ? 'yes' : 'no',
            'e' => '',
            default => $value,
        };
        if (in_array($type, ['', 'n'], true) && is_numeric($value)) {
            return isset($dateStyles[$style]) ? $this->date((float) $value, $since1904) : $this->number($value);
        }

        return trim(str_replace("\u{00A0}", ' ', $value));
    }

    /** A number as a person would type it: 7185550101, not 7.185550101E9, and 12.5, not 12.500000000000002. */
    private function number(string $value): string
    {
        if (preg_match('/^-?\d+$/', $value)) {
            return $value;
        }
        $number = (float) $value;
        if (abs($number) < 1e15 && floor($number) === $number) {
            return number_format($number, 0, '.', '');
        }

        return rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');
    }

    /** Excel keeps a date as the number of days since the end of 1899, or since 1904 in old Mac workbooks. */
    private function date(float $days, bool $since1904): string
    {
        if ($days < 1) {
            return '';
        }
        $unixDays = (int) floor($days) - ($since1904 ? 24107 : 25569);

        return gmdate('Y-m-d', $unixDays * 86400);
    }

    /** The column a cell reference such as "C7" names, counted from 0. */
    private function column(string $reference, int $next): int
    {
        if (! preg_match('/^([A-Za-z]{1,3})\d+$/', $reference, $found)) {
            return $next;
        }
        $column = 0;
        foreach (str_split(strtoupper($found[1])) as $letter) {
            $column = $column * 26 + ord($letter) - 64;
        }

        return $column - 1;
    }

    /**
     * @param  array<int, string>  $row  cells by column, with gaps where Excel stored nothing
     * @return list<string>
     */
    private function filled(array $row): array
    {
        if ($row === []) {
            return [];
        }
        $cells = array_fill(0, max(array_keys($row)) + 1, '');
        foreach ($row as $column => $value) {
            $cells[$column] = $value;
        }

        return $cells;
    }

    private function xml(string $text): XMLReader
    {
        $xml = new XMLReader;
        // No network and no entity substitution: the file comes from outside.
        if (! $xml->XML($text, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new UnreadableSheet('This file is not an Excel workbook that can be read. Save it again as .xlsx and upload that file.');
        }

        return $xml;
    }

    /**
     * @param  array<int, mixed>  $rows
     */
    private function limit(array $rows, int $mostRows): void
    {
        if (count($rows) > $mostRows) {
            throw new UnreadableSheet('This file has more than '.($mostRows - 1).' rows. Split it into smaller files and upload them one after another.');
        }
    }
}
