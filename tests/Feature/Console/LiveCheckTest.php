<?php

namespace Tests\Feature\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Square\Apis\LocationsApi;
use Square\Http\ApiResponse;
use Square\Models\Error;
use Square\Models\ListLocationsResponse;
use Square\Models\Location;
use Square\Models\RetrieveLocationResponse;
use Square\SquareClient;
use Tests\TestCase;
use Twilio\Http\Client as TwilioHttp;
use Twilio\Http\Response;
use Twilio\Rest\Client as Twilio;

/**
 * "php artisan quikmedix:live-check": whether this server takes real money, sends real texts and
 * can send push notices. It asks Square for its location, Twilio for its account and number, and
 * Google for a sign-in, and reads how many phones are signed in. It charges, sends and writes
 * nothing, and prints no secret.
 *
 * Square, Twilio and Google are stand-ins here that record what they were asked.
 */
class LiveCheckTest extends TestCase
{
    /** @var list<string> what Twilio was asked, as "METHOD address" */
    private array $twilioAsked = [];

    /** @var list<string> what Square was asked */
    private array $squareAsked = [];

    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('users', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('device_token')->nullable();
        });
        DB::table('users')->insert([['device_token' => 'phone-a'], ['device_token' => 'phone-b'], ['device_token' => null], ['device_token' => '']]);

        config(['app.debug' => false, 'app.SQUARE_ENVIRONMENT' => 'production', 'app.SQUARE_ACCESS_TOKEN' => 'EAAA-square-secret-token', 'app.SQUARE_APPLICATION_ID' => 'sq0idp-live-app', 'app.SQUARE_LOCATION_ID' => 'LOC1',
            'app.twilio_sid' => 'AC0123456789', 'app.twilio_auth_token' => 'twilio-secret-token', 'app.twilio_from_phone' => '8888988284']);
        $this->square();
        $this->twilio();
        $this->firebase();
    }

    /** @param  array<string, mixed>|list<Error>  $location  what Square knows of the location, or its errors */
    /**
     * @param  array<int|string, mixed>  $location  what Square answers for the location: its fields, or a list of errors
     * @param  array<string, string>|null  $own  the locations Square lists for the token (id => status), or null when it refuses to list
     */
    private function square(array $location = [], ?array $own = null): void
    {
        $response = Mockery::mock(ApiResponse::class);
        $refused = isset($location[0]);
        $response->shouldReceive('isSuccess')->andReturn(! $refused);
        $response->shouldReceive('getErrors')->andReturn($refused ? $location : []);
        if (! $refused) {
            $location += ['name' => 'QuikMedix', 'status' => 'ACTIVE', 'country' => 'US', 'currency' => 'USD', 'capabilities' => ['CREDIT_CARD_PROCESSING']];
            $place = new Location;
            $place->setName($location['name']);
            $place->setStatus($location['status']);
            $place->setCountry($location['country']);
            $place->setCurrency($location['currency']);
            $place->setCapabilities($location['capabilities']);
            $response->shouldReceive('getResult')->andReturn(tap(new RetrieveLocationResponse, fn ($result) => $result->setLocation($place)));
        }
        // Only the location may be asked for: anything else, a payment above all, fails the test.
        $locations = Mockery::mock(LocationsApi::class);
        $locations->shouldReceive('retrieveLocation')->andReturnUsing(function (string $id) use ($response) {
            $this->squareAsked[] = "retrieveLocation $id";

            return $response;
        });
        $list = Mockery::mock(ApiResponse::class);
        $list->shouldReceive('isSuccess')->andReturn($own !== null);
        $list->shouldReceive('getResult')->andReturn(tap(new ListLocationsResponse, fn ($result) => $result->setLocations($own === [] ? null : array_map(function (string $id, string $status) {
            $place = new Location;
            $place->setId($id);
            $place->setName("Shop $id");
            $place->setStatus($status);

            return $place;
        }, array_keys($own ?? []), $own ?? []))));
        $locations->shouldReceive('listLocations')->andReturnUsing(function () use ($list) {
            $this->squareAsked[] = 'listLocations';

            return $list;
        });
        $client = Mockery::mock(SquareClient::class);
        $client->shouldReceive('getLocationsApi')->andReturn($locations);
        $this->app->bind(SquareClient::class, fn () => $client);
    }

    /**
     * @param  array<string, mixed>  $account  what Twilio knows of the account; "refusal" answers every request with that error
     * @param  array<string, bool>|null  $number  what the sending number can do, or null when it is not the account's
     */
    private function twilio(array $account = [], ?array $number = ['sms' => true, 'mms' => true, 'voice' => true, 'fax' => false]): void
    {
        $account += ['type' => 'Full', 'status' => 'active'];
        $asked = function (string $request): void {
            $this->twilioAsked[] = $request;
        };
        $http = new class($asked, $account, $number) implements TwilioHttp
        {
            public function __construct(private \Closure $asked, private array $account, private ?array $number) {}

            public function request(string $method, string $url, array $params = [], array $data = [], array $headers = [], ?string $user = null, ?string $password = null, ?int $timeout = null, $authStrategy = null): Response
            {
                ($this->asked)($method.' '.$url);
                if (isset($this->account['refusal'])) {
                    return new Response(403, json_encode($this->account['refusal'] + ['status' => 403]));
                }
                if (str_contains($url, 'IncomingPhoneNumbers')) {
                    return new Response(200, json_encode(['incoming_phone_numbers' => $this->number === null ? [] : [['sid' => 'PN1', 'phone_number' => '+18888988284', 'capabilities' => $this->number]],
                        'page' => 0, 'page_size' => 1, 'first_page_uri' => '/first', 'next_page_uri' => null, 'previous_page_uri' => null, 'uri' => '/first']));
                }

                return new Response(200, json_encode(['sid' => 'AC0123456789', 'friendly_name' => 'QuikMedix'] + $this->account));
            }
        };
        $this->app->bind(Twilio::class, fn () => new Twilio('AC0123456789', 'twilio-secret-token', null, null, $http));
    }

    private function firebase(int $googleAnswers = 200): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        config(['services.fcm.credentials' => json_encode(['project_id' => 'quikmedix-live', 'client_email' => 'push@quikmedix.iam.gserviceaccount.com', 'private_key' => $privateKey, 'token_uri' => 'https://oauth2.googleapis.com/token'])]);
        Cache::flush();
        // Each call starts from nothing: an answer set up before does not answer in its place.
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['oauth2.googleapis.com/*' => Http::response($googleAnswers === 200 ? ['access_token' => 'google-secret-access', 'expires_in' => 3600] : ['error' => 'invalid_grant'], $googleAnswers)]);
    }

    /** @return array{0: int, 1: string} the exit code and everything printed */
    private function check(): array
    {
        $code = Artisan::call('quikmedix:live-check');

        return [$code, Artisan::output()];
    }

    public function test_a_server_set_up_for_production_is_said_to_be_live_and_only_reading_was_done(): void
    {
        [$code, $printed] = $this->check();

        $this->assertSame(0, $code, $printed);
        foreach (['Application: environment "testing", debug off.', 'Server mode (SQUARE_ENVIRONMENT): production.', 'Application id: a production id.', 'Location: QuikMedix, ACTIVE, US, USD, takes cards.',
            'LIVE: a payment here charges a real card.', 'Account: Full, active.', 'Sends from +18888988284: a number of this account that can send texts.', 'LIVE: a text here is really sent and billed.',
            'Project: quikmedix-live. The server can sign in to it.', 'Phones signed in with notifications allowed: 2.', 'LIVE: a notice goes to the real apps of this project.',
            'needs the APNs key uploaded to this Firebase project', 'toll-free verification or A2P 10DLC registration',
            'All three are live. Nothing was charged or sent by this check'] as $line) {
            $this->assertStringContainsString($line, $printed);
        }
        // Every page charges at Square now: there is no other processor to warn about.
        $this->assertStringNotContainsString('Authorize.net', $printed);
        $this->assertStringNotContainsString('NOT LIVE', $printed);

        // Square was asked for its location and nothing else; Twilio was only read from; Google was only signed in to.
        $this->assertSame(['retrieveLocation LOC1'], $this->squareAsked);
        $this->assertCount(2, $this->twilioAsked);
        foreach ($this->twilioAsked as $request) {
            $this->assertStringStartsWith('GET https://api.twilio.com/2010-04-01/Accounts/AC0123456789', $request);
            $this->assertStringNotContainsString('Messages', $request);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'oauth2.googleapis.com/token'));
        $this->assertSame(4, DB::table('users')->count());
        // No key, token or secret is printed.
        foreach (['EAAA-square-secret-token', 'twilio-secret-token', 'google-secret-access', 'PRIVATE KEY', 'sq0idp-live-app'] as $secret) {
            $this->assertStringNotContainsString($secret, $printed);
        }
    }

    public function test_squares_sandbox_is_not_live_however_well_it_answers(): void
    {
        config(['app.SQUARE_ENVIRONMENT' => 'sandbox', 'app.SQUARE_APPLICATION_ID' => 'sandbox-sq0idb-test']);
        [$code, $printed] = $this->check();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Server mode (SQUARE_ENVIRONMENT): sandbox.', $printed);
        $this->assertStringContainsString('Application id: a sandbox id.', $printed);
        $this->assertStringContainsString("NOT LIVE: This is Square's sandbox: payments look real and move no money.", $printed);
        $this->assertStringContainsString('set SQUARE_ENVIRONMENT=production', $printed);
        $this->assertStringNotContainsString('a payment here charges a real card', $printed);
        // The other two are still looked at and said to be live.
        $this->assertStringContainsString('LIVE: a text here is really sent and billed.', $printed);
        $this->assertStringContainsString('Not everything is live.', $printed);

        // Production mode with a sandbox application id: the card form would be built for the sandbox.
        config(['app.SQUARE_ENVIRONMENT' => 'production']);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The mode and the application id are not of the same kind: the card form would be refused.', $printed);
        $this->assertStringContainsString("NOT LIVE: This is Square's sandbox", $printed);
    }

    public function test_a_token_square_refuses_a_location_that_cannot_take_cards_and_missing_settings_are_not_live(): void
    {
        $this->square([tap(new Error('AUTHENTICATION_ERROR', 'UNAUTHORIZED'), fn (Error $error) => $error->setDetail('This request could not be authorized.'))]);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: Square refused the access token for the production environment (AUTHENTICATION_ERROR UNAUTHORIZED: This request could not be authorized.). A sandbox token does not work in production', $printed);

        $this->assertStringNotContainsString('Access token: accepted', $printed);
        $this->assertSame(['retrieveLocation LOC1', 'listLocations'], $this->squareAsked);

        // The token is good and the location is not one of its account's (a sandbox location id left in place): the ones that are, are listed.
        $forbidden = [tap(new Error('AUTHENTICATION_ERROR', 'FORBIDDEN'), fn (Error $error) => $error->setDetail('Access forbidden to the requested location.'))];
        $this->square($forbidden, ['LPROD1' => 'ACTIVE', 'LPROD2' => 'INACTIVE']);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Access token: accepted by Square.', $printed);
        $this->assertStringContainsString('A location of this Square account: LPROD1  Shop LPROD1, ACTIVE', $printed);
        $this->assertStringContainsString('A location of this Square account: LPROD2  Shop LPROD2, INACTIVE', $printed);
        $this->assertStringContainsString('NOT LIVE: SQUARE_LOCATION_ID is not a location of the Square account this access token belongs to (AUTHENTICATION_ERROR FORBIDDEN: Access forbidden to the requested location.). Set SQUARE_LOCATION_ID to one of the ids above', $printed);
        $this->assertStringNotContainsString('refused the access token', $printed);
        $this->assertStringNotContainsString('LIVE: a payment here', $printed);

        $this->square($forbidden, []);
        $printed = $this->check()[1];
        $this->assertStringContainsString('The account has no location yet: create one in the Square Dashboard.', $printed);
        $this->assertStringNotContainsString('A location of this Square account', $printed);

        foreach ([['status' => 'INACTIVE'], ['capabilities' => []]] as $unready) {
            $this->square($unready);
            [$code, $printed] = $this->check();
            $this->assertSame(1, $code);
            $this->assertStringContainsString('NOT LIVE: The Square location is not active or cannot take cards yet.', $printed);
        }
        $this->square(['capabilities' => []]);
        $this->assertStringContainsString('USD, DOES NOT take cards yet.', $this->check()[1]);

        $this->square();
        $this->squareAsked = [];
        config(['app.SQUARE_ACCESS_TOKEN' => null, 'app.SQUARE_LOCATION_ID' => '']);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: Not set in the environment: SQUARE_ACCESS_TOKEN, SQUARE_LOCATION_ID.', $printed);
        $this->assertSame([], $this->squareAsked);
    }

    public function test_twilio_is_live_only_with_a_full_active_account_and_a_number_of_its_own_that_can_text(): void
    {
        $this->twilio(['type' => 'Trial']);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Account: Trial, active.', $printed);
        $this->assertStringContainsString('NOT LIVE: This is a Twilio trial account: texts go only to numbers verified in Twilio and start with a trial notice.', $printed);
        // Square is still said to be live.
        $this->assertStringContainsString('LIVE: a payment here charges a real card.', $printed);

        $this->twilio(['status' => 'suspended']);
        $this->assertStringContainsString('NOT LIVE: The Twilio account is suspended.', $this->check()[1]);

        $this->twilio([], null);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Sends from +18888988284: NOT a number of this account.', $printed);
        $this->assertStringContainsString('NOT LIVE: TWILIO_FROM_PHONE has to be a number of this account that can send texts.', $printed);

        $this->twilio([], ['sms' => false, 'mms' => false, 'voice' => true, 'fax' => false]);
        $this->assertStringContainsString('a number of this account that CANNOT send texts.', $this->check()[1]);

        // Twilio's test credentials take a text and send nothing.
        $this->twilio(['refusal' => ['code' => 20008, 'message' => 'Resource not accessible with Test Account Credentials']]);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: These are Twilio TEST credentials: a text is accepted and never sent.', $printed);
        $this->twilio(['refusal' => ['code' => 20003, 'message' => 'Authenticate']]);
        $this->assertStringContainsString('NOT LIVE: Twilio refused the credentials:', $this->check()[1]);

        $this->twilio();
        $this->twilioAsked = [];
        config(['app.twilio_auth_token' => null, 'app.twilio_from_phone' => '12345']);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: Not set or not usable in the environment: TWILIO_AUTH_TOKEN, TWILIO_FROM_PHONE.', $printed);
        $this->assertSame([], $this->twilioAsked);
    }

    public function test_push_is_live_only_when_the_server_can_sign_in_to_firebase(): void
    {
        config(['services.fcm.credentials' => null]);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: FCM_CREDENTIALS is missing or is not a valid service account JSON (file path or raw JSON). Until it is set, people are texted instead of notified.', $printed);
        $this->assertStringNotContainsString('Phones signed in', $printed);

        $this->firebase(googleAnswers: 400);
        [$code, $printed] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('NOT LIVE: Google rejected the service account:', $printed);
    }

    public function test_debug_left_on_is_pointed_out(): void
    {
        config(['app.debug' => true]);
        [$code, $printed] = $this->check();
        $this->assertStringContainsString('debug ON.', $printed);
        $this->assertStringContainsString('APP_DEBUG is on: an error page would show settings to whoever sees it.', $printed);
        // It is a warning: the three services are what the answer is about.
        $this->assertSame(0, $code);
    }
}
