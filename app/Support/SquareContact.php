<?php

namespace App\Support;

/**
 * The phone number and e-mail address sent to Square with a new customer.
 *
 * They come from the pharmacy's or the person's profile, not from the card form, and Square
 * checks them harder than the profile pages do: it refuses the whole customer for a number it
 * finds invalid. A card needs neither, so what Square would not take is left out.
 */
final class SquareContact
{
    /**
     * The number as Square wants it ("+17185550123"), or null when it cannot be one.
     *
     * Profiles hold United States numbers typed any way: "(718) 555-0123", "718.555.0123",
     * "1 718 555 0123". A number typed with a plus sign and its country code is kept.
     */
    public static function phone(?string $typed): ?string
    {
        $typed = trim((string) $typed);
        $digits = preg_replace('/\D+/', '', $typed) ?? '';
        if (str_starts_with($typed, '+')) {
            return strlen($digits) >= 9 && strlen($digits) <= 15 ? '+'.$digits : null;
        }
        if (strlen($digits) === 11 && $digits[0] === '1') {
            $digits = substr($digits, 1);
        }
        // Ten digits, and neither the area code nor the exchange starts with 0 or 1.
        if (preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits) !== 1) {
            return null;
        }

        return '+1'.$digits;
    }

    public static function email(?string $typed): ?string
    {
        $typed = trim((string) $typed);

        return filter_var($typed, FILTER_VALIDATE_EMAIL) === false ? null : $typed;
    }

    /**
     * Which of the two Square refused, when that is all it refused: "phone", "email" or both.
     * Empty when Square's answer is about anything else, so nothing is hidden by trying again.
     *
     * @param  mixed  $errors  Square's errors, as its client gives them or already decoded
     * @return list<'phone'|'email'>
     */
    public static function refused(mixed $errors): array
    {
        $errors = json_decode((string) json_encode($errors), true);
        if (! is_array($errors) || $errors === []) {
            return [];
        }
        $refused = [];
        foreach ($errors as $error) {
            $code = is_array($error) ? (string) ($error['code'] ?? '') : '';
            $field = is_array($error) ? (string) ($error['field'] ?? '') : '';
            if ($code === 'INVALID_PHONE_NUMBER' || $field === 'phone_number') {
                $refused['phone'] = true;
            } elseif ($code === 'INVALID_EMAIL_ADDRESS' || $field === 'email_address') {
                $refused['email'] = true;
            } else {
                return [];
            }
        }

        return array_keys($refused);
    }
}
