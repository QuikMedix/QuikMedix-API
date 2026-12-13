<?php

namespace App\Support;

/**
 * What Square answered to one charge.
 */
final readonly class SquareCharge
{
    public const string CARD_UNKNOWN = 'The saved card is not on file with the payment service any more. Add the card again, then pay.';

    /**
     * @param  string|null  $errors  Square's errors as JSON when it refused the charge
     */
    public function __construct(
        public ?string $paymentId = null,
        public ?string $status = null,
        public ?string $errors = null,
    ) {}

    /** The money has moved. */
    public function completed(): bool
    {
        return in_array($this->status, ['COMPLETED', 'APPROVED'], true);
    }

    /** The money has moved or is on its way, as a bank payment is for some days. */
    public function completedOrPending(): bool
    {
        return $this->completed() || $this->status === 'PENDING';
    }

    /** What to tell the person when the charge did not go through. */
    public function failure(): string
    {
        return $this->cardUnknown() ? self::CARD_UNKNOWN : ($this->errors ?? 'Payment not completed!');
    }

    /**
     * Square does not have the saved card or its customer: it was saved in Square's other
     * environment (the sandbox, before the server went live) or removed at Square.
     */
    public function cardUnknown(): bool
    {
        return self::unknownHere($this->errors);
    }

    /**
     * Whether every error Square gave says that it does not have what was named.
     *
     * @param  string|false|null  $errors  Square's errors as JSON
     */
    public static function unknownHere(string|false|null $errors): bool
    {
        $list = json_decode((string) $errors, true);
        if (! is_array($list) || $list === []) {
            return false;
        }
        foreach ($list as $error) {
            if (! is_array($error) || ! str_ends_with((string) ($error['code'] ?? ''), 'NOT_FOUND')) {
                return false;
            }
        }

        return true;
    }
}
