<?php

namespace Tests\Feature\Http\Controllers\Api;

use App\Actions\DispatchChat;
use App\Models\User;
use Chatify\Facades\ChatifyMessenger as Chatify;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Support\InsertsRows;
use Tests\Support\SpeaksMySql;
use Tests\TestCase;

/**
 * The driver app's chat with dispatch: the dashboard's Internal chat, shown to the driver as
 * one conversation.
 *
 * Dispatch here is Sam the superadmin and Lee the dispatcher. Ira is an admin whose account is
 * switched off, Pat works at a pharmacy, Dan is the driver and Eve is another driver.
 */
class DispatchChatTest extends TestCase
{
    use InsertsRows;
    use SpeaksMySql;

    private const int SAM = 1;

    private const int LEE = 2;

    private const int IRA = 3;

    private const int PAT = 4;

    private const int DAN = 20;

    private const int EVE = 21;

    protected function setUp(): void
    {
        parent::setUp();
        // The dashboard's chat stamps the sender with MySQL's now().
        $this->speakMySql();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        Carbon::setTestNow('2026-12-03 22:50:00');
        Chatify::partialMock()->shouldReceive('push')->andReturn(true)->byDefault();
        foreach ([self::SAM => ['Sam', 'superadmin', 1], self::LEE => ['Lee', 'logist', 1], self::IRA => ['Ira', 'admin', 0], self::PAT => ['Pat', 'medic', 1], self::DAN => ['Dan', 'driver', 1], self::EVE => ['Eve', 'driver', 1]] as $id => [$name, $role, $active]) {
            $this->row('users', ['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'role' => $role, 'isactive' => $active, 'isblocked' => 0, 'device_token' => $role === 'driver' ? strtolower($name).'-phone' : null]);
        }
    }

    protected function tearDown(): void
    {
        $this->stopSpeakingMySql();
        parent::tearDown();
    }

    private function as(int $userId): static
    {
        $this->app['auth']->forgetGuards();
        Passport::actingAs(User::findOrFail($userId));

        return $this;
    }

    private function wrote(int $from, int $to, string $text, string $at, bool $seen = false): string
    {
        $id = (string) Str::uuid();
        DB::table('ch_messages')->insert(['id' => $id, 'from_id' => $from, 'to_id' => $to, 'body' => htmlentities($text, ENT_QUOTES, 'UTF-8'), 'seen' => (int) $seen, 'created_at' => $at, 'updated_at' => $at]);

        return $id;
    }

    public function test_what_the_driver_writes_goes_to_every_active_dispatcher_and_shows_once(): void
    {
        Chatify::shouldReceive('push')->once()->with('private-chatify.'.self::SAM, 'messaging', \Mockery::type('array'))->andReturn(true);
        Chatify::shouldReceive('push')->once()->with('private-chatify.'.self::LEE, 'messaging', \Mockery::type('array'))->andReturn(true);

        $sent = $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => "  Nobody's home at 5 <Main> St & the gate is locked  "])->assertCreated();

        $sent->assertJsonPath('message.mine', true)->assertJsonPath('message.from', 'You')
            ->assertJsonPath('message.body', "Nobody's home at 5 <Main> St & the gate is locked")
            ->assertJsonPath('message.sent_at', '2026-12-03T22:50:00-05:00')->assertJsonPath('message.seen', false);
        // Not Ira, whose account is off, and not the pharmacy.
        $this->assertSame([self::SAM, self::LEE], DB::table('ch_messages')->where('from_id', self::DAN)->orderBy('to_id')->pluck('to_id')->map(fn ($id): int => (int) $id)->all());
        // Stored the way the dashboard's chat stores and shows text.
        $this->assertSame(['Nobody&#039;s home at 5 &lt;Main&gt; St &amp; the gate is locked'], DB::table('ch_messages')->distinct()->pluck('body')->all());

        $thread = $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk();
        $thread->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $sent->json('message.id'))->assertJsonPath('can_send', true);
    }

    public function test_the_conversation_is_everything_between_the_driver_and_dispatch_in_order(): void
    {
        // A delivery report: one copy to each dispatcher, a second apart. Lee has read hers.
        $this->wrote(self::DAN, self::SAM, "DELIVERY REPORT\nOrder #15", '2026-12-03 22:40:00');
        $this->wrote(self::DAN, self::LEE, "DELIVERY REPORT\nOrder #15", '2026-12-03 22:40:01', seen: true);
        $answer = $this->wrote(self::SAM, self::DAN, 'approved', '2026-12-03 22:41:00');
        $this->wrote(self::IRA, self::DAN, 'Earlier, from an account that is off now', '2026-12-01 09:00:00', seen: true);
        // The same words again later are a new message.
        $this->wrote(self::DAN, self::SAM, 'ok', '2026-12-03 22:42:00');
        $this->wrote(self::DAN, self::SAM, 'ok', '2026-12-03 22:45:00');
        // Not part of it: the pharmacy, another driver, and dispatch among themselves.
        $this->wrote(self::PAT, self::DAN, 'From the pharmacy', '2026-12-03 22:43:00');
        $this->wrote(self::EVE, self::SAM, 'From another driver', '2026-12-03 22:43:00');
        $this->wrote(self::SAM, self::EVE, 'To another driver', '2026-12-03 22:43:00');
        $this->wrote(self::SAM, self::LEE, 'Between dispatchers', '2026-12-03 22:43:00');

        $thread = $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk();

        $this->assertSame([
            ['Ira (Dispatch)', false, 'Earlier, from an account that is off now', true],
            ['You', true, "DELIVERY REPORT\nOrder #15", true],
            ['Sam (Dispatch)', false, 'approved', false],
            ['You', true, 'ok', false],
            ['You', true, 'ok', false],
        ], array_map(fn (array $message): array => [$message['from'], $message['mine'], $message['body'], $message['seen']], $thread->json('messages')));
        $thread->assertJsonPath('unread', 1)->assertJsonPath('messages.2.id', $answer)->assertJsonPath('messages.2.attachment', null)
            ->assertJsonPath('messages.2.sent_at', '2026-12-03T22:41:00-05:00');
    }

    public function test_opening_the_conversation_reads_what_dispatch_wrote_and_nothing_else(): void
    {
        $fromDispatch = $this->wrote(self::LEE, self::DAN, 'Call the patient again', '2026-12-03 22:41:00');
        $fromPharmacy = $this->wrote(self::PAT, self::DAN, 'From the pharmacy', '2026-12-03 22:43:00');
        $toAnother = $this->wrote(self::LEE, self::EVE, 'To another driver', '2026-12-03 22:43:00');
        $mine = $this->wrote(self::DAN, self::LEE, 'On my way', '2026-12-03 22:44:00');

        // The badge counts and reads nothing.
        $this->as(self::DAN)->getJson('/api/dispatch-chat/unread')->assertOk()->assertExactJson(['unread' => 1]);
        $this->assertSame(0, (int) DB::table('ch_messages')->where('id', $fromDispatch)->value('seen'));

        $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk()->assertJsonPath('unread', 1);

        $this->assertSame(1, (int) DB::table('ch_messages')->where('id', $fromDispatch)->value('seen'));
        foreach ([$fromPharmacy, $toAnother, $mine] as $untouched) {
            $this->assertSame(0, (int) DB::table('ch_messages')->where('id', $untouched)->value('seen'));
        }
        $this->as(self::DAN)->getJson('/api/dispatch-chat/unread')->assertExactJson(['unread' => 0]);
        $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertJsonPath('unread', 0)->assertJsonPath('messages.0.seen', true);
    }

    public function test_a_file_a_dispatcher_sent_comes_with_its_name_and_address(): void
    {
        $id = $this->wrote(self::SAM, self::DAN, '', '2026-12-03 22:41:00');
        DB::table('ch_messages')->where('id', $id)->update(['attachment' => json_encode(['new_name' => 'abc.png', 'old_name' => 'gate &amp; door.png'])]);

        $message = $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk()->json('messages.0');

        $this->assertSame('', $message['body']);
        $this->assertSame('gate & door.png', $message['attachment']['name']);
        $this->assertStringEndsWith('/abc.png', $message['attachment']['url']);
    }

    public function test_only_the_latest_messages_are_given(): void
    {
        $rows = [];
        for ($n = 1; $n <= DispatchChat::LIMIT + 5; $n++) {
            $rows[] = ['id' => (string) Str::uuid(), 'from_id' => self::SAM, 'to_id' => self::DAN, 'body' => "Message $n", 'seen' => 1, 'created_at' => Carbon::parse('2026-12-01 00:00:00')->addMinutes($n), 'updated_at' => now()];
        }
        DB::table('ch_messages')->insert($rows);

        $messages = $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk()->json('messages');

        $this->assertCount(DispatchChat::LIMIT, $messages);
        $this->assertSame('Message 6', $messages[0]['body']);
        $this->assertSame('Message '.(DispatchChat::LIMIT + 5), end($messages)['body']);
    }

    public function test_a_message_must_have_words_and_not_too_many(): void
    {
        $this->as(self::DAN)->postJson('/api/dispatch-chat', [])->assertUnprocessable();
        $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => "  \n "])->assertUnprocessable();
        $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => str_repeat('a', DispatchChat::MAX_LENGTH + 1)])->assertUnprocessable();
        $this->assertDatabaseCount('ch_messages', 0);

        $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => str_repeat('<', DispatchChat::MAX_LENGTH)])->assertCreated();
    }

    public function test_with_no_active_dispatcher_the_driver_is_told_to_call(): void
    {
        DB::table('users')->whereIn('id', [self::SAM, self::LEE])->update(['isblocked' => 1]);

        $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => 'Hello'])->assertStatus(409)->assertJsonPath('message', DispatchChat::NO_DISPATCHER);
        $this->assertDatabaseCount('ch_messages', 0);
        $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertOk()->assertJsonPath('can_send', false);
    }

    public function test_the_chat_is_the_drivers(): void
    {
        foreach ([self::SAM, self::PAT] as $notADriver) {
            $this->as($notADriver)->getJson('/api/dispatch-chat')->assertForbidden();
            $this->as($notADriver)->getJson('/api/dispatch-chat/unread')->assertForbidden();
            $this->as($notADriver)->postJson('/api/dispatch-chat', ['message' => 'Hello'])->assertForbidden();
        }
        $this->assertDatabaseCount('ch_messages', 0);
    }

    public function test_a_failing_dashboard_push_does_not_lose_the_drivers_message(): void
    {
        Chatify::shouldReceive('push')->andThrow(new \RuntimeException('Pusher is down'));

        $this->as(self::DAN)->postJson('/api/dispatch-chat', ['message' => 'Hello'])->assertCreated();

        $this->assertDatabaseCount('ch_messages', 2);
    }

    public function test_the_drivers_phone_is_told_when_a_dispatcher_answers_in_the_dashboard_chat(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);
        config(['services.fcm.credentials' => json_encode([
            'project_id' => 'quikmedix', 'client_email' => 'push@quikmedix.iam.gserviceaccount.com',
            'private_key' => $privateKey, 'token_uri' => 'https://oauth2.googleapis.com/token',
        ])]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'access-123', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/quikmedix/messages/1']),
        ]);
        $dashboard = fn (int $who) => $this->actingAs(User::findOrFail($who))->withSession(['user_2fa' => $who]);

        $dashboard(self::LEE)->post('/chat/sendMessage', ['id' => self::DAN, 'message' => 'Patient Jane Roe says leave it with the neighbour'])->assertOk();
        // To the pharmacy, and from the pharmacy to a driver: no push.
        $dashboard(self::LEE)->post('/chat/sendMessage', ['id' => self::PAT, 'message' => 'Hello'])->assertOk();
        $dashboard(self::PAT)->post('/chat/sendMessage', ['id' => self::DAN, 'message' => 'Hello'])->assertOk();

        $pushes = Http::recorded(fn (HttpRequest $request): bool => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $exchange): string => $exchange[0]['message']['token'].': '.$exchange[0]['message']['notification']['title'].': '.$exchange[0]['message']['notification']['body'])->values()->all();
        // The words of the message stay out of the push.
        $this->assertSame(['dan-phone: QuikMedix dispatch: You have a new message from dispatch. Open the app to read it.'], $pushes);
        $this->as(self::DAN)->getJson('/api/dispatch-chat')->assertJsonPath('messages.0.body', 'Patient Jane Roe says leave it with the neighbour')->assertJsonPath('messages.0.from', 'Lee (Dispatch)');
    }
}
