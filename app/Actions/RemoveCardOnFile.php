<?php

namespace App\Actions;

use App\Models\PaymentAccount;
use App\Models\PharmacyPaymentAccount;
use App\Support\SquareCharge;
use Square\SquareClient;

/**
 * Removes a saved payment method: the card is disabled at Square, so that it can no longer be
 * charged, and what was kept of it here (the last four digits and Square's ids) is deleted.
 *
 * When Square cannot be asked, or refuses, nothing is deleted here: a card that says "removed"
 * and can still be charged would be worse than one that is still shown. A card Square does not
 * know in the environment the server is set to (one saved in the sandbox, say) is as good as
 * removed there.
 */
class RemoveCardOnFile
{
    public const string FAILED = 'The card could not be removed just now. Please try again in a minute.';

    public function __construct(private SquareClient $client) {}

    /**
     * @return string|null what went wrong, or null when it is removed (or nothing was saved)
     */
    public function handle(PharmacyPaymentAccount|PaymentAccount|null $account): ?string
    {
        if ($account === null || ! $account->exists) {
            return null;
        }
        $cardId = (string) $account->payment_profile_id;
        if ($cardId !== '') {
            try {
                $response = $this->client->getCardsApi()->disableCard($cardId);
            } catch (\Throwable $exception) {
                report($exception);

                return self::FAILED;
            }
            if (! $response->isSuccess() && ! SquareCharge::unknownHere(json_encode($response->getErrors()))) {
                report(new \RuntimeException('Square did not disable a saved card: '.json_encode($response->getErrors())));

                return self::FAILED;
            }
        }
        $account->delete();

        return null;
    }
}
