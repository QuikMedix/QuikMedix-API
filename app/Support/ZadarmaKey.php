<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Zadarma_API\Api;

/**
 * The key the dashboard's phone widget signs in to Zadarma with.
 *
 * It was asked of Zadarma on every page a staff member opened. Zadarma limits how often it may
 * be asked, and its refusal broke the page. The key is good for days, so it is asked for once
 * and kept; when Zadarma does not give one, the page opens without the phone and Zadarma is not
 * asked again for a few minutes.
 */
final class ZadarmaKey
{
    /** How long a key is kept: half a day (Zadarma's keys last three days). */
    private const int KEEP_SECONDS = 43200;

    /** How long Zadarma is left alone after it gave no key. */
    private const int RETRY_SECONDS = 300;

    /**
     * @param  string|null  $sip  the line the widget calls from
     * @param  (callable(string): mixed)|null  $ask  asks Zadarma for the key of a line; Zadarma's own API when left out
     * @return array{key: string}|string the key in the shape the widget reads, or '' when Zadarma is not set up or gave none
     */
    public static function for(?string $sip, ?callable $ask = null): array|string
    {
        $account = (string) config('services.zadarma.key');
        if ($account === '' || empty($sip)) {
            return '';
        }
        $name = 'zadarma:webrtc-key:'.sha1($account.'|'.$sip);
        $kept = Cache::get($name);
        if ($kept === null) {
            try {
                $answer = ($ask ?? fn (string $line): mixed => (new Api($account, (string) config('services.zadarma.secret')))->getWebrtcKey($line))($sip);
                $kept = (string) (is_object($answer) ? ($answer->key ?? '') : (is_array($answer) ? ($answer['key'] ?? '') : ''));
            } catch (\Throwable $exception) {
                report($exception);
                $kept = '';
            }
            Cache::put($name, $kept, $kept === '' ? self::RETRY_SECONDS : self::KEEP_SECONDS);
        }

        return $kept === '' ? '' : ['key' => $kept];
    }
}
