<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads the barcode on the back of a US or Canadian driver's license (PDF417, the AAMVA
 * card standard): the holder's name and the day the license expires.
 *
 * A barcode says what is printed on the card. It cannot say that the card is genuine or that
 * the license is not suspended.
 */
final class DriverLicenseBarcode
{
    /**
     * @return array{first: string, last: string, expires: ?Carbon}|null null when this is not a license barcode
     */
    public static function read(string $barcode): ?array
    {
        $fields = [];
        foreach (preg_split('/[\r\n\x1e\x1d]+/', $barcode) ?: [] as $line) {
            $line = trim($line);
            // The first field follows the header on the same line: "ANSI 636001...DL00410278DLDAQ123".
            if (str_starts_with($line, 'ANSI ') || str_starts_with($line, 'AAMVA')) {
                $line = (string) preg_replace('/^.*?(?:DL|ID)(?=D[A-Z]{2})(?!.*(?:DL|ID)D[A-Z]{2})/', '', $line);
            }
            if (preg_match('/^(D[A-Z]{2})(.*)$/', $line, $match) === 1) {
                $fields[$match[1]] ??= trim($match[2]);
            }
        }
        // An older card holds the whole name in one field: "LAST,FIRST,MIDDLE".
        $whole = array_map(trim(...), explode(',', $fields['DAA'] ?? ''));
        $last = $fields['DCS'] ?? $fields['DAB'] ?? $whole[0] ?? '';
        $first = $fields['DAC'] ?? $fields['DCT'] ?? $whole[1] ?? '';
        if ($last === '' || $first === '') {
            return null;
        }

        return ['first' => $first, 'last' => $last, 'expires' => self::date($fields['DBA'] ?? '')];
    }

    /**
     * Whether the name on the license is the name on the driver's account: the family name and
     * the first given name, whatever the capitals, accents left as written.
     */
    public static function sameName(string $first, string $last, string $accountName): bool
    {
        $words = fn (string $text): array => array_values(array_filter(preg_split('/[^\p{L}]+/u', mb_strtoupper($text)) ?: []));
        $account = $words($accountName);

        return array_intersect($words($last), $account) !== [] && in_array($words($first)[0] ?? '', $account, true);
    }

    /** US cards write the month first (MMDDYYYY), Canadian ones the year (YYYYMMDD). */
    private static function date(string $digits): ?Carbon
    {
        if (preg_match('/^\d{8}$/', $digits) !== 1) {
            return null;
        }
        try {
            return (int) substr($digits, 0, 2) > 12 ? Carbon::createFromFormat('!Ymd', $digits) : Carbon::createFromFormat('!mdY', $digits);
        } catch (Throwable) {
            return null;
        }
    }
}
