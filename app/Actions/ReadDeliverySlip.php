<?php

namespace App\Actions;

use App\Support\PdfStamper;
use DateTime;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads the patient, the co-pay and the prescriptions from a pharmacy's delivery slip (a PDF).
 *
 * The slip is the one the pharmacy system prints: the patient as "LAST, FIRST", the address,
 * "Ph#:" and "Cell#:" lines, and a table of prescriptions under the headings "Date Filled",
 * "Rx#" and "Rf#", closed by "Total Rx Count:". It is read by those words, not by where a piece
 * of text happens to sit in the file, so slips printed with other margins or in another order
 * are read the same. A PDF without the headings is not that slip: it is reported as not
 * recognised, with nothing filled in, so that the order can be typed in by hand; it is never an
 * error.
 */
class ReadDeliverySlip
{
    /**
     * @return array{recognised: bool, patient: array{name: string, last_name: string, phone: string, home_phone: string, address: string, apartment: string, zip: string}, copay: float, rxs: list<array{rx_date: string, rx_id: string}>}
     */
    public function handle(string $path): array
    {
        try {
            // Each piece of text with where it is on the page, in the order the file holds them.
            $read = $this->read(app(PdfStamper::class)->layout((string) file_get_contents($path))['runs']);

            return $read === null ? $this->unrecognised('the slip headings "Rf#" and "Total Rx Count:" are not in it') : ['recognised' => true] + $read;
        } catch (Throwable $problem) {
            return $this->unrecognised($problem->getMessage());
        }
    }

    /**
     * @param  list<array{x: float, y: float, text: string}>  $runs  each piece of text with its place on the page, in the order the file holds them
     * @return array{patient: array<string, string>, copay: float, rxs: list<array{rx_date: string, rx_id: string}>}|null null when the headings of the slip are not there
     */
    private function read(array $runs): ?array
    {
        $refillHeading = $this->first($runs, '/^Rf\s*#$/i');
        $total = $this->first($runs, '/^Total Rx Count\b/i');
        if ($refillHeading === null || $total === null) {
            return null;
        }

        $phoneLine = $this->first($runs, '/^Ph\s*#\s*:/i');
        $cellLine = $this->first($runs, '/^Cell\s*#\s*:/i');
        $address = $this->address($runs, $phoneLine);
        [$first, $last] = $this->patientName($runs);
        $cell = $cellLine === null ? '' : $this->phone($runs[$cellLine]['text']);

        return [
            'patient' => [
                'name' => $first,
                'last_name' => $last,
                'phone' => $cell !== '' ? $cell : ($phoneLine === null ? '' : $this->phone($runs[$phoneLine]['text'])),
                'home_phone' => '',
                'address' => $address,
                'apartment' => preg_match('/(?:\bAPT\.?|\bAPARTMENT|\bUNIT|\bSTE\.?|\bSUITE|#)\s*([A-Za-z0-9\-]+)/i', $address, $found) ? $found[1] : '',
                'zip' => preg_match_all('/\b(\d{5})(?:-\d{4})?\b/', $address, $found) ? end($found[1]) : '',
            ],
            'copay' => $this->copay($runs, $total),
            'rxs' => $this->prescriptions($runs, $refillHeading, $total),
        ];
    }

    /**
     * The index of the first piece of text that matches.
     *
     * @param  list<array{x: float, y: float, text: string}>  $runs
     */
    private function first(array $runs, string $pattern, int $from = 0): ?int
    {
        for ($index = $from; $index < count($runs); $index++) {
            if (preg_match($pattern, $runs[$index]['text'])) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The patient as the slip prints it, "LAST, FIRST": the line under "PATIENT :", or the first
     * line of two names with a comma between them.
     *
     * @return array{0: string, 1: string} first and last name
     */
    private function patientName(array $runs): array
    {
        $isName = fn (string $text): bool => (bool) preg_match('/^[\p{L}][\p{L} .\'\-]*,\s*[\p{L}][\p{L} .\'\-]*$/u', $text);
        $names = array_values(array_filter($runs, fn (array $run): bool => $isName($run['text'])));
        if ($names === []) {
            return ['', ''];
        }
        $label = $this->first($runs, '/^PATIENT\s*:?$/i');
        if ($label !== null) {
            // The one printed nearest to the label, should the pharmacy's own name have a comma in it too.
            usort($names, fn (array $a, array $b): int => hypot($a['x'] - $runs[$label]['x'], $a['y'] - $runs[$label]['y']) <=> hypot($b['x'] - $runs[$label]['x'], $b['y'] - $runs[$label]['y']));
        }
        [$last, $first] = array_map('trim', explode(',', $names[0]['text'], 2));

        return [$first, $last];
    }

    /** The delivery address: the line the slip prints before "Ph#:". */
    private function address(array $runs, ?int $phoneLine): string
    {
        if ($phoneLine !== null && $phoneLine > 0 && preg_match('/\d/', $runs[$phoneLine - 1]['text']) && ! str_contains($runs[$phoneLine - 1]['text'], ':')) {
            // Everything printed on that line, should the file hold the line in more than one piece.
            $line = array_values(array_filter($runs, fn (array $run): bool => abs($run['y'] - $runs[$phoneLine - 1]['y']) < 1.5 && abs($run['x'] - $runs[$phoneLine - 1]['x']) < 320));
            usort($line, fn (array $a, array $b): int => $a['x'] <=> $b['x']);

            return implode(' ', array_column($line, 'text'));
        }
        // Otherwise the line that reads like one: a house number first, a ZIP code last, and not the pharmacy's own in the page heading.
        $candidates = array_values(array_filter($runs, fn (array $run): bool => (bool) preg_match('/^\d+\s.*,.*\b\d{5}(-\d{4})?$/', $run['text'])));

        return $candidates === [] ? '' : $candidates[count($candidates) - 1]['text'];
    }

    /** A phone line's number as "(718) 555-0148", or nothing when the line has no number, as in "Cell#: () -". */
    private function phone(string $line): string
    {
        $digits = preg_replace('/\D/', '', (string) preg_replace('/^[^:]*:/', '', $line));
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? '('.substr($digits, 0, 3).') '.substr($digits, 3, 3).'-'.substr($digits, 6) : '';
    }

    /**
     * What the patient pays: the amount printed with "Total Pat. Amt:" or beside it on its line.
     * A slip without that label has the amount as the piece of text after "Total Rx Count:".
     */
    private function copay(array $runs, int $total): float
    {
        $amount = fn (string $text): ?float => preg_match('/(-?\d[\d,]*\.\d{2})\s*$/', $text, $found) ? (float) str_replace(',', '', $found[1]) : null;
        $label = $this->first($runs, '/^Total Pat/i');
        if ($label !== null) {
            $beside = array_values(array_filter($runs, fn (array $run): bool => abs($run['y'] - $runs[$label]['y']) < 3 && $run['x'] > $runs[$label]['x'] && $amount($run['text']) !== null));
            usort($beside, fn (array $a, array $b): int => $a['x'] <=> $b['x']);

            return $amount($runs[$label]['text']) ?? ($beside === [] ? 0.0 : (float) $amount($beside[0]['text']));
        }

        return isset($runs[$total + 1]) ? (float) ($amount($runs[$total + 1]['text']) ?? 0.0) : 0.0;
    }

    /**
     * The prescriptions: each line between the headings and "Total Rx Count:" that starts with a
     * date. A value belongs to the heading it is printed nearest to. rx_id is "<Rx#>-<Rf#>".
     *
     * @return list<array{rx_date: string, rx_id: string}>
     */
    private function prescriptions(array $runs, int $refillHeading, int $total): array
    {
        $headingLine = $runs[$refillHeading]['y'];
        $headings = array_values(array_filter($runs, fn (array $run): bool => abs($run['y'] - $headingLine) < 3));
        $nearestHeading = function (array $run) use ($headings): string {
            usort($headings, fn (array $a, array $b): int => abs($a['x'] - $run['x']) <=> abs($b['x'] - $run['x']));

            return $headings[0]['text'];
        };
        [$top, $bottom] = [max($headingLine, $runs[$total]['y']), min($headingLine, $runs[$total]['y'])];
        $lines = [];
        foreach ($runs as $run) {
            if ($run['y'] < $top - 3 && $run['y'] > $bottom + 3) {
                $lines[(string) round($run['y'])][] = $run;
            }
        }

        $rxs = [];
        foreach ($lines as $line) {
            $date = null;
            $number = '';
            $refill = '';
            foreach ($line as $run) {
                $heading = $nearestHeading($run);
                if ($date === null && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})$#', $run['text'], $found)) {
                    $date = DateTime::createFromFormat(strlen($found[3]) === 4 ? '!n/j/Y' : '!n/j/y', $run['text']) ?: null;
                } elseif ($number === '' && preg_match('/^Rx\s*#$/i', $heading) && preg_match('/^[A-Za-z0-9\-]+$/', $run['text'])) {
                    $number = $run['text'];
                } elseif ($refill === '' && preg_match('/^Rf\s*#$/i', $heading) && preg_match('/^\d{1,4}$/', $run['text'])) {
                    $refill = $run['text'];
                }
            }
            // A line whose pieces run into one another is read as a whole: date, Rx#, Rf#, in the order of the headings.
            usort($line, fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            if (($date === null || $number === '') && preg_match('#^(\d{1,2}/\d{1,2}/(\d{2}|\d{4}))\s+([A-Za-z0-9\-]+)(?:\s+(\d{1,4})(?=\s|$))?#', implode(' ', array_column($line, 'text')), $found)) {
                $date = DateTime::createFromFormat(strlen($found[2]) === 4 ? '!n/j/Y' : '!n/j/y', $found[1]) ?: null;
                [$number, $refill] = [$found[3], $found[4] ?? ''];
            }
            if ($date !== null && $number !== '') {
                $rxs[] = ['rx_date' => $date->format('Y-m-d'), 'rx_id' => $number.($refill === '' ? '' : '-'.$refill)];
            }
        }

        return $rxs;
    }

    /**
     * @return array{recognised: false, patient: array<string, string>, copay: float, rxs: list<never>}
     */
    private function unrecognised(string $why): array
    {
        Log::info('Delivery slip upload: the PDF is not a slip the import can read.', ['why' => $why]);

        return ['recognised' => false, 'patient' => ['name' => '', 'last_name' => '', 'phone' => '', 'home_phone' => '', 'address' => '', 'apartment' => '', 'zip' => ''], 'copay' => 0.0, 'rxs' => []];
    }
}
