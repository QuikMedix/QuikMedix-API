<?php

namespace App\Console\Commands;

use App\Support\FirebaseMessaging;
use App\Support\Sms;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Square\SquareClient;
use Twilio\Exceptions\RestException;
use Twilio\Rest\Client as Twilio;

/**
 * Says whether this server takes real money, sends real texts and can send push notices: Square
 * in production and not its sandbox, Twilio with a live account and a number that can text, and
 * Firebase signed in.
 *
 * It only asks and reads. No charge is made, no text and no notice is sent, and nothing is
 * written. No key, token or secret is printed.
 */
class CheckLiveServices extends Command
{
    protected $signature = 'quikmedix:live-check';

    protected $description = 'Check that Square, Twilio and push are set up for real payments and real messages (reads only; sends and charges nothing)';

    public function handle(): int
    {
        $this->line('Application: environment "'.app()->environment().'", debug '.(config('app.debug') ? 'ON' : 'off').'.');
        if (config('app.debug')) {
            $this->warn('  APP_DEBUG is on: an error page would show settings to whoever sees it. Turn it off on a live server.');
        }
        $live = [$this->square(), $this->twilio(), $this->push()];
        $this->otherProcessors();

        $this->newLine();
        if (! in_array(false, $live, true)) {
            $this->info('All three are live. Nothing was charged or sent by this check: try one real payment and send one real text (sms:test) and notice (push:test) yourself.');

            return self::SUCCESS;
        }
        $this->error('Not everything is live. See the lines marked NOT LIVE above.');

        return self::FAILURE;
    }

    /** Square: the environment the server is set to, and whether its token reads its location there. */
    /**
     * The locations the access token may use, one line each, or null when Square does not list them (a token it refuses).
     *
     * @return list<string>|null
     */
    private function squareLocations(): ?array
    {
        try {
            $response = app(SquareClient::class)->getLocationsApi()->listLocations();
        } catch (\Throwable) {
            return null;
        }
        if (! $response->isSuccess()) {
            return null;
        }

        return array_values(array_map(
            fn ($place): string => $place->getId().'  '.($place->getBusinessName() ?: $place->getName()).', '.$place->getStatus(),
            $response->getResult()->getLocations() ?? [],
        ));
    }

    private function square(): bool
    {
        $this->newLine();
        $this->line('<options=bold>Square (card payments)</>');
        $environment = (string) config('app.SQUARE_ENVIRONMENT');
        $application = (string) config('app.SQUARE_APPLICATION_ID');
        $location = (string) config('app.SQUARE_LOCATION_ID');
        $missing = array_keys(array_filter(['SQUARE_ACCESS_TOKEN' => ! config('app.SQUARE_ACCESS_TOKEN'), 'SQUARE_APPLICATION_ID' => $application === '', 'SQUARE_LOCATION_ID' => $location === '']));
        if ($missing !== []) {
            return $this->notLive('Not set in the environment: '.implode(', ', $missing).'.');
        }
        $this->line("  Server mode (SQUARE_ENVIRONMENT): $environment.");
        // Square marks a sandbox application's id; the card form on the pages is built with it.
        $sandboxId = str_starts_with($application, 'sandbox-');
        $this->line('  Application id: '.($sandboxId ? 'a sandbox id.' : (str_starts_with($application, 'sq0idp-') ? 'a production id.' : 'not marked as sandbox.')));
        if ($sandboxId !== ($environment === 'sandbox')) {
            $this->warn('  The mode and the application id are not of the same kind: the card form would be refused.');
        }

        try {
            $response = app(SquareClient::class)->getLocationsApi()->retrieveLocation($location);
        } catch (\Throwable $problem) {
            return $this->notLive('Square could not be reached: '.$problem->getMessage());
        }
        if (! $response->isSuccess()) {
            $error = $response->getErrors()[0] ?? null;
            $said = $error === null ? 'no reason given' : trim($error->getCategory().' '.$error->getCode().': '.$error->getDetail());

            // The token may be good and the location not one of its account's: Square then lists the ones that are.
            $own = $this->squareLocations();
            if ($own !== null) {
                $this->line('  Access token: accepted by Square.');
                foreach ($own as $line) {
                    $this->line("  A location of this Square account: $line");
                }

                return $this->notLive("SQUARE_LOCATION_ID is not a location of the Square account this access token belongs to ($said). ".($own === [] ? 'The account has no location yet: create one in the Square Dashboard.' : 'Set SQUARE_LOCATION_ID to one of the ids above (a sandbox location id does not exist in production), then run "php artisan config:clear".'));
            }

            return $this->notLive("Square refused the access token for the $environment environment ($said). A sandbox token does not work in production, nor a production token in the sandbox.");
        }
        $place = $response->getResult()->getLocation();
        $cards = in_array('CREDIT_CARD_PROCESSING', $place->getCapabilities() ?? [], true);
        $this->line('  Location: '.($place->getBusinessName() ?: $place->getName()).', '.$place->getStatus().', '.$place->getCountry().', '.$place->getCurrency().', '.($cards ? 'takes cards.' : 'DOES NOT take cards yet.'));

        if ($environment !== 'production' || $sandboxId) {
            return $this->notLive('This is Square\'s sandbox: payments look real and move no money. For real money set SQUARE_ENVIRONMENT=production with the production access token, application id and location id, then run "php artisan config:clear".');
        }
        if ($place->getStatus() !== 'ACTIVE' || ! $cards) {
            return $this->notLive('The Square location is not active or cannot take cards yet. Finish its setup in the Square Dashboard.');
        }
        $this->info('  LIVE: a payment here charges a real card.');

        return true;
    }

    /** Twilio: whether the account is a full one, and whether the sending number is its own and can text. */
    private function twilio(): bool
    {
        $this->newLine();
        $this->line('<options=bold>Twilio (text messages)</>');
        $sms = app(Sms::class);
        $missing = array_keys(array_filter(['TWILIO_SID' => ! config('app.twilio_sid'), 'TWILIO_AUTH_TOKEN' => ! config('app.twilio_auth_token'), 'TWILIO_FROM_PHONE' => $sms->from() === null]));
        if ($missing !== []) {
            return $this->notLive('Not set or not usable in the environment: '.implode(', ', $missing).'.');
        }
        try {
            $account = app(Twilio::class)->api->v2010->accounts((string) config('app.twilio_sid'))->fetch();
            $numbers = app(Twilio::class)->incomingPhoneNumbers->read(['phoneNumber' => $sms->from()], 1);
        } catch (RestException $problem) {
            // 20008: Twilio's test credentials, which are accepted for sending and send nothing.
            return $this->notLive($problem->getCode() === 20008 ? 'These are Twilio TEST credentials: a text is accepted and never sent. Use the account\'s live SID and auth token.'
                : 'Twilio refused the credentials: '.$problem->getMessage());
        } catch (\Throwable $problem) {
            return $this->notLive('Twilio could not be reached: '.$problem->getMessage());
        }
        $this->line('  Account: '.$account->type.', '.$account->status.'.');
        $number = $numbers[0] ?? null;
        $texts = $number !== null && (bool) $number->capabilities?->getSms();
        $this->line('  Sends from '.$sms->from().': '.($number === null ? 'NOT a number of this account.' : ($texts ? 'a number of this account that can send texts.' : 'a number of this account that CANNOT send texts.')));

        if ($account->status !== 'active') {
            return $this->notLive('The Twilio account is '.$account->status.'.');
        }
        if ($account->type !== 'Full') {
            return $this->notLive('This is a Twilio trial account: texts go only to numbers verified in Twilio and start with a trial notice. Upgrade the account for real customers.');
        }
        if (! $texts) {
            return $this->notLive('TWILIO_FROM_PHONE has to be a number of this account that can send texts.');
        }
        $this->info('  LIVE: a text here is really sent and billed.');
        $this->line('  Not checked here: whether carriers accept the number (toll-free verification or A2P 10DLC registration). "php artisan sms:test <your phone>" shows it.');

        return true;
    }

    /** Push: whether the server can sign in to Firebase, and how many phones could be reached. */
    private function push(): bool
    {
        $this->newLine();
        $this->line('<options=bold>Push notifications (Firebase)</>');
        $problem = FirebaseMessaging::verifyCredentials();
        if ($problem !== null) {
            return $this->notLive($problem.' Until it is set, people are texted instead of notified.');
        }
        $phones = DB::table('users')->whereNotNull('device_token')->where('device_token', '!=', '')->count();
        $this->line('  Project: '.FirebaseMessaging::projectId().'. The server can sign in to it.');
        $this->line("  Phones signed in with notifications allowed: $phones.");
        $this->info('  LIVE: a notice goes to the real apps of this project.');
        $this->line('  Not checked here: whether Apple delivers to iPhones, which needs the APNs key uploaded to this Firebase project. "php artisan push:test <user id>" sends one to a phone.');

        return true;
    }

    /** What moves money and is not Square. */
    private function otherProcessors(): void
    {
        $this->newLine();
        $this->line('<options=bold>Authorize.net (older pages)</>');
        $this->warn('  Three staff pages still charge through Authorize.net and not Square, always in its live mode, with the account written in config/app.php:');
        $this->line('  Cards (/cards), a pharmacy\'s Refill (/payment-method/{pharmacy}/refill) and Pay order Co-pay on an order (/pay/copay/{order}).');
        $this->line('  Money taken there goes to that Authorize.net account. This check does not test it.');
    }

    private function notLive(string $why): bool
    {
        $this->error('  NOT LIVE: '.$why);

        return false;
    }
}
