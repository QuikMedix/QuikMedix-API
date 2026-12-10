<?php

namespace App\Actions;

use Illuminate\Support\Facades\Log;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Reads the patient, the co-pay and the prescriptions from a pharmacy's delivery slip (a PDF).
 *
 * The reading knows one layout: the slip the pharmacy system prints, with the address first,
 * the phone lines after it, the patient as "LAST, FIRST", and the prescriptions between the
 * "Rf#" heading and "Total Rx Count:". Any other PDF is not that slip. It is reported as not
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
            $pages = (new Parser())->parseFile($path)->getPages();
            $text = $pages === [] ? [] : $pages[0]->getDataTm();
            $lines = array_column($text, 1);
            // Without both headings the positions below would be read from some other document.
            if (! in_array('Rf#', $lines, true) || ! in_array('Total Rx Count:', $lines, true)) {
                return $this->unrecognised('the slip headings "Rf#" and "Total Rx Count:" are not in it');
            }

            return ['recognised' => true] + $this->read($text);
        } catch (Throwable $problem) {
            return $this->unrecognised($problem->getMessage());
        }
    }

    /**
     * The positions of the known layout, as the import has always read them.
     *
     * @param  array<int, array{0: array<int, string>, 1: string}>  $text  each piece of text with its place on the page
     * @return array{patient: array<string, string>, copay: float, rxs: list<array{rx_date: string, rx_id: string}>}
     */
    private function read(array $text): array
    {
        $named = strpos($text[11][1], ',') === false ? $text[12][1] : $text[11][1];
        $address = $text[0][1];
        $words = explode(' ', $address);
        $end = array_search('Total Rx Count:', array_column($text, 1));
        $rxs = [];
        for ($i = array_search('Rf#', array_column($text, 1)) + 1; $i < $end - 1; $i++) {
            if (floatval($text[$i][0][4]) > 9 && floatval($text[$i][0][4]) < 20) {
                $rx = ['rx_date' => date('Y-m-d', strtotime($text[$i][1])), 'rx_id' => ''];
                for ($i2 = $i + 1; $i2 < $end - 1; $i2++) {
                    if (floatval($text[$i2][0][4]) > 47 && floatval($text[$i2][0][4]) < 59) {
                        $rx['rx_id'] = $text[$i2][1];
                        for ($i3 = $i2 + 1; $i3 < $end - 1; $i3++) {
                            if (floatval($text[$i3][0][4]) > 106 && floatval($text[$i3][0][4]) < 120) {
                                $rx['rx_id'] .= '-'.$text[$i3][1];
                                break;
                            }
                        }
                        break;
                    }
                }
                $rxs[] = $rx;
            }
        }

        return [
            'patient' => [
                'name' => str_replace(' ', '', explode(',', $named)[0]),
                'last_name' => str_replace(' ', '', explode(',', $named)[1]),
                'phone' => strpos($text[2][1], 'Cell#: () -') !== false ? str_replace('Ph#: ', '', $text[1][1]) : str_replace('Cell#: ', '', $text[2][1]),
                'home_phone' => '',
                'address' => $address,
                'apartment' => strpos($address, 'APT') !== false ? str_replace(' ', '', explode(',', explode('APT', $address)[1])[0]) : '',
                'zip' => (string) end($words),
            ],
            'copay' => floatval(preg_replace("/[^-0-9\.]/", '', $text[$end + 1][1])),
            'rxs' => $rxs,
        ];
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
