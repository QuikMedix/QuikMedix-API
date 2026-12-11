<?php

namespace App\Actions;

use App\Exceptions\CannotStampPdf;
use App\Support\OrderStatus;
use App\Support\PdfStamper;
use Illuminate\Support\Facades\DB;

/**
 * Puts the proof of a delivery onto the pharmacy's own delivery slip: who received it, the date
 * and time, the signature taken at the door and who delivered it, each beside its label on the
 * slip ("Receiver's Name:", "Date:", "Time:", "Receiver's Signature:", "Delivered By:").
 *
 * The pharmacy downloads the signed slip and files it in its pharmacy system. A slip without
 * those labels gets the same facts in the widest empty band of its page.
 */
class SignDeliverySlip
{
    /** The slip's labels, each a piece of text of its own: alone, or with the line of underscores it is followed by. */
    private const array LABELS = [
        'name' => '/^Receiver.?s Name\s*:?[\s_.]*$/i', 'signature' => '/^Receiver.?s Signature\s*:?[\s_.]*$/i', 'by' => '/^Delivered By\s*:?[\s_.]*$/i',
        'date' => '/^Date\s*:?[\s_.]*$/i', 'time' => '/^Time\s*:?[\s_.]*$/i',
    ];

    public function __construct(private PdfStamper $stamper) {}

    /**
     * @param  object  $order  the orders row
     * @param  string  $slip  the PDF as it was uploaded
     * @return string the PDF with the delivery written on it
     *
     * @throws CannotStampPdf when the order is not delivered yet, or the PDF cannot be written on
     */
    public function handle(object $order, string $slip): string
    {
        if ((int) $order->statuse_id !== OrderStatus::DELIVERED) {
            throw new CannotStampPdf('the order is not delivered');
        }
        $layout = $this->stamper->layout($slip);
        $values = $this->values($order);
        [$texts, $pictures] = $this->besideLabels($layout, $values) ?? $this->inEmptyBand($layout, $values);

        return $this->stamper->stamp($slip, $texts, $pictures);
    }

    /**
     * What is written: the facts of the delivery as the order holds them.
     *
     * @return array{name: string, date: string, time: string, by: string, signature: ?string}
     */
    private function values(object $order): array
    {
        $patient = DB::table('users')->where('id', $order->user_id)->first(['name', 'last_name']);
        $driver = empty($order->driver_id) ? null : DB::table('users')->where('id', $order->driver_id)->first(['name', 'last_name']);
        $signature = empty($order->signature_photo) ? null : public_path(ltrim((string) $order->signature_photo, '/'));
        $signature = $signature !== null && is_file($signature) ? $signature : null;
        $finished = empty($order->finish) ? null : strtotime((string) $order->finish);
        // The driver records who signed: the patient, or someone for the patient ("Mother", "Doorman").
        $signer = trim((string) ($order->signature_type ?? ''));

        return [
            'name' => $signature === null ? '' : ($signer === '' || strcasecmp($signer, 'Patient') === 0 ? trim(($patient->name ?? '').' '.($patient->last_name ?? '')) : $signer),
            'date' => $finished ? date('m/d/Y', $finished) : '',
            'time' => $finished ? date('g:i A', $finished) : '',
            'by' => $driver === null ? '' : trim($driver->name.' '.$driver->last_name),
            'signature' => $signature,
        ];
    }

    /**
     * Each value beside its label. Where the slip rules a line after a label, the value is written on that line.
     *
     * @param  array{runs: list<array{text: string, x: float, y: float, size: float}>, rules: list<array{x1: float, x2: float, y: float}>, width: float, height: float}  $layout
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}|null null when the slip has no line for a signature
     */
    private function besideLabels(array $layout, array $values): ?array
    {
        $found = [];
        foreach (self::LABELS as $key => $pattern) {
            $matches = array_values(array_filter($layout['runs'], fn (array $run): bool => (bool) preg_match($pattern, $run['text'])));
            if ($matches === []) {
                continue;
            }
            // "Date:" and "Time:" are the ones on the receiver's lines, not a column heading elsewhere on the slip.
            if (in_array($key, ['date', 'time'], true)) {
                $anchors = array_filter([$found['name'] ?? null, $found['signature'] ?? null]);
                $matches = array_values(array_filter($matches, fn (array $run): bool => array_filter($anchors, fn (array $anchor): bool => abs($run['y'] - $anchor['y']) < $anchor['size'] * 1.5) !== []));
                if ($matches === []) {
                    continue;
                }
            }
            $found[$key] = $matches[0];
        }
        if (! isset($found['signature'])) {
            return null;
        }

        $texts = [];
        $pictures = [];
        foreach ($found as $key => $label) {
            $onLine = array_values(array_filter($layout['rules'], fn (array $rule): bool => $rule['x1'] > $label['x'] && abs($rule['y'] - $label['y']) <= $label['size'] * 0.8));
            usort($onLine, fn (array $a, array $b): int => $a['x1'] <=> $b['x1']);
            $after = array_values(array_filter($layout['runs'], fn (array $run): bool => $run['x'] > $label['x'] + 1 && abs($run['y'] - $label['y']) < 3));
            usort($after, fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            if ($onLine !== []) {
                [$left, $right, $base] = [$onLine[0]['x1'] + 2, $onLine[0]['x2'], $onLine[0]['y'] + 2];
            } elseif (str_contains($label['text'], '_')) {
                // The line is typed with underscores after the label: the value goes over them.
                $left = $label['x'] + PdfStamper::width((string) preg_replace('/_.*$/', '', $label['text']), $label['size']) * 0.93 + 2;
                [$right, $base] = [$label['x'] + PdfStamper::width($label['text'], $label['size']) * 0.93, $label['y'] + 1.5];
            } else {
                // No ruled line: after the label's last letter, as far as the next label or the margin.
                $left = $label['x'] + strlen($label['text']) * $label['size'] * 0.45 + $label['size'] * 0.5;
                [$right, $base] = [($after[0]['x'] ?? $layout['width'] - 30) - 6, $label['y']];
            }
            if ($right - $left < 20) {
                continue;
            }
            if ($key === 'signature') {
                if ($values['signature'] !== null) {
                    // As tall as the room up to the line above allows.
                    $above = array_filter(array_map(fn (array $run): float => $run['y'] - $label['y'], $layout['runs']), fn (float $gap): bool => $gap > $label['size'] * 0.9);
                    $pictures[] = ['path' => $values['signature'], 'x' => $left, 'y' => $base - 1, 'width' => min($right - $left, 190), 'height' => max(16.0, min(46.0, ($above === [] ? 40 : min($above)) - 5))];
                }

                continue;
            }
            for ($size = min($label['size'], 11.0); $size > 5 && PdfStamper::width($values[$key], $size) > $right - $left; $size -= 0.5) {
                // Smaller until it fits its line.
            }
            $texts[] = ['text' => $values[$key], 'x' => $left, 'y' => $base, 'size' => $size];
        }

        return [$texts, $pictures];
    }

    /**
     * The same facts in one block, in the tallest band of the page that has no text.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function inEmptyBand(array $layout, array $values): array
    {
        $lines = array_values(array_unique(array_map(fn (array $run): float => round($run['y']), $layout['runs'])));
        $lines = [...$lines, 24.0, $layout['height'] - 24];
        rsort($lines);
        $top = $layout['height'] - 24;
        $tallest = 0;
        for ($index = 0; $index < count($lines) - 1; $index++) {
            if ($lines[$index] - $lines[$index + 1] > $tallest) {
                [$tallest, $top] = [$lines[$index] - $lines[$index + 1], $lines[$index]];
            }
        }
        $line = $top - 22;
        $facts = array_filter(['Received by' => $values['name'], 'Date' => $values['date'], 'Time' => $values['time'], 'Delivered by' => $values['by']]);
        $text = implode('     ', array_map(fn (string $label, string $value): string => $label.': '.$value, array_keys($facts), $facts));
        for ($size = 9.0; $size > 5 && PdfStamper::width($text, $size) > $layout['width'] - 72; $size -= 0.5) {
            // Smaller until it fits the page.
        }
        $texts = [['text' => $text, 'x' => 36.0, 'y' => $line, 'size' => $size]];
        $pictures = [];
        if ($values['signature'] !== null) {
            $texts[] = ['text' => 'Signature:', 'x' => 36.0, 'y' => $line - 30, 'size' => 9.0];
            $pictures[] = ['path' => $values['signature'], 'x' => 86.0, 'y' => $line - 44, 'width' => 190.0, 'height' => 38.0];
        }

        return [$texts, $pictures];
    }
}
