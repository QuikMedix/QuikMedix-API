<?php

namespace Tests\Feature\RouteOffers;

use App\Models\User;
use App\Support\ServiceMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Service Areas: which states have Same Day and which have Next Day, each switched by itself,
 * the hub a state's Next Day goes through, opening Same Day in every approved state at once, and
 * setting up the first hub. Super Admin only.
 */
class ServiceAreasTest extends TestCase
{
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        $this->row('offices', ['id' => 1, 'name' => 'Main Office', 'address' => '12 Court St, Brooklyn, NY 11201']);
        $this->row('offices', ['id' => 2, 'name' => 'Newark Depot', 'address' => '9 Broad St, Newark, NJ 07102']);
        foreach ([10 => 'superadmin', 13 => 'admin', 14 => 'dispadmin'] as $id => $role) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => "$role$id@example.test", 'role' => $role, 'isactive' => 1, 'isblocked' => 0, 'location' => '40.7,-74.0']);
        }
    }

    private function as(int $user): static
    {
        // Past the second sign-in step, which admin accounts are otherwise sent to first.
        return $this->actingAs(User::findOrFail($user))->withSession(['user_2fa' => $user]);
    }

    private function page(string $query = ''): string
    {
        return (string) $this->as(10)->get('/service-areas?ajax=1'.$query)->assertOk()->json('content');
    }

    /** A state's switches: [same day, next day, hub, compliance approved, ready to operate]. */
    private function state(string $code): array
    {
        $row = DB::table('service_states')->where('code', $code)->first();

        return [(int) $row->same_day, (int) $row->next_day, (int) $row->next_day_hub_id, (int) $row->compliance_approved, (int) $row->operational_ready];
    }

    /** Every state's switches, to tell that nothing changed. */
    private function all(): array
    {
        return DB::table('service_states')->orderBy('code')->get(['code', 'same_day', 'next_day', 'next_day_hub_id', 'pharmacy_registration', 'driver_registration', 'compliance_approved', 'operational_ready'])
            ->map(fn (object $row): array => array_map(fn (mixed $value): mixed => is_numeric($value) ? (int) $value : $value, (array) $row))->all();
    }

    /** What the page sends for every state as it stands, with changes laid over it (null: the box is not ticked). */
    private function form(array $changes = []): array
    {
        $states = [];
        foreach (DB::table('service_states')->get() as $row) {
            $states[$row->code] = ['listed' => '1', 'next_day_hub_id' => (string) $row->next_day_hub_id];
            foreach (ServiceMap::CONTROLS as $control) {
                if ($row->{$control}) {
                    $states[$row->code][$control] = '1';
                }
            }
        }
        foreach ($changes as $code => $set) {
            foreach ($set as $control => $value) {
                if ($value === null) {
                    unset($states[$code][$control]);
                } else {
                    $states[$code][$control] = $value;
                }
            }
        }

        return ['states' => $states];
    }

    public function test_as_installed_same_day_is_open_in_todays_three_states_and_next_day_waits_for_a_hub(): void
    {
        $this->assertSame(51, DB::table('service_states')->count());
        foreach (['NY', 'NJ', 'CT'] as $code) {
            $this->assertSame([1, 0, 0, 1, 1], $this->state($code), $code);
            $this->assertSame([1, 1], [(int) DB::table('service_states')->where('code', $code)->value('pharmacy_registration'), (int) DB::table('service_states')->where('code', $code)->value('driver_registration')]);
        }
        $this->assertSame(48, DB::table('service_states')->where(['same_day' => 0, 'next_day' => 0, 'pharmacy_registration' => 0, 'driver_registration' => 0, 'compliance_approved' => 0, 'operational_ready' => 0])->whereNull('next_day_hub_id')->count());
        $this->assertSame(0, DB::table('service_hubs')->count());

        $this->assertSame(['open' => true, 'why' => null, 'hub' => null], ServiceMap::availability('NY', ServiceMap::SAME_DAY));
        $this->assertSame(['open' => false, 'why' => 'Next Day delivery is not open in New York yet.', 'hub' => null], ServiceMap::availability('ny', ServiceMap::NEXT_DAY));
        $this->assertSame(['open' => false, 'why' => 'Same Day delivery is not open in Ohio yet.', 'hub' => null], ServiceMap::availability('OH', ServiceMap::SAME_DAY));
        $this->assertSame('The state of this address could not be told.', ServiceMap::availability(null, ServiceMap::SAME_DAY)['why']);
        $this->assertSame('The state of this address could not be told.', ServiceMap::availability('ZZ', ServiceMap::NEXT_DAY)['why']);
        // Every office is a hub that can be used, until it is taken out of use.
        $this->assertSame([[1, 'Main Office', true, []], [2, 'Newark Depot', true, []]], array_map(fn (object $hub): array => [(int) $hub->id, $hub->name, $hub->active, $hub->states], ServiceMap::hubs()));
    }

    public function test_only_a_super_admin_opens_the_page_or_changes_anything(): void
    {
        $this->get('/service-areas')->assertRedirect('/login');
        $before = $this->all();
        // The other roles are in the access list (tests/Feature/Auth/web-access.json).
        foreach ([13, 14] as $user) {
            $this->as($user)->get('/service-areas')->assertForbidden();
            $this->as($user)->post('/service-areas', $this->form(['NY' => ['same_day' => null]]))->assertForbidden();
            $this->as($user)->post('/service-areas/same-day-nationwide', ['confirm' => 1])->assertForbidden();
            $this->as($user)->post('/service-areas/launch', ['office_id' => 1])->assertForbidden();
            $this->as($user)->post('/service-areas/hub/1', [])->assertForbidden();
        }

        $this->assertSame($before, $this->all());
        $this->assertSame(['Main Office', 0], [DB::table('offices')->where('id', 1)->value('name'), DB::table('service_hubs')->count()]);
        $this->as(10)->get('/service-areas')->assertOk();
    }

    public function test_the_first_hub_becomes_the_brooklyn_hub_for_new_york_new_jersey_and_connecticut(): void
    {
        $this->as(10)->post('/service-areas/launch', ['office_id' => 99])->assertRedirect('/service-areas')->assertSessionHas('error', 'Choose the office that is the Brooklyn hub. A new one is added under Settings, Offices.');
        $this->as(10)->post('/service-areas/launch', [])->assertSessionHas('error');
        $this->assertSame([[1, 0, 0, 1, 1], 'Main Office'], [$this->state('NY'), DB::table('offices')->where('id', 1)->value('name')]);

        $this->as(10)->post('/service-areas/launch', ['office_id' => 1])->assertRedirect('/service-areas')
            ->assertSessionHas('service_notice', 'QuikMedix Brooklyn Hub is in use, and Next Day in New York, New Jersey and Connecticut goes through it.');

        $this->assertSame('QuikMedix Brooklyn Hub', DB::table('offices')->where('id', 1)->value('name'));
        $this->assertSame('Newark Depot', DB::table('offices')->where('id', 2)->value('name'));
        foreach (['NY', 'NJ', 'CT'] as $code) {
            $this->assertSame([1, 1, 1, 1, 1], $this->state($code), $code);
            $this->assertSame(['open' => true, 'why' => null, 'hub' => 1], ServiceMap::availability($code, ServiceMap::NEXT_DAY));
        }
        $this->assertSame([0, 0, 0, 0, 0], $this->state('PA'));
        $this->assertSame([1, 1, 10], [(int) DB::table('service_hubs')->where('office_id', 1)->value('active'), ServiceMap::hubFor('nj'), (int) DB::table('service_states')->where('code', 'NY')->value('updated_by')]);
        $this->assertSame([[2, 'Newark Depot', true, []], [1, 'QuikMedix Brooklyn Hub', true, ['CT', 'NJ', 'NY']]], array_map(fn (object $hub): array => [(int) $hub->id, $hub->name, $hub->active, $hub->states], ServiceMap::hubs()));
    }

    public function test_same_day_opens_only_where_approved_and_ready_and_next_day_only_with_a_hub_in_use(): void
    {
        $before = $this->all();
        // The page saved as it stands changes nothing.
        $this->as(10)->post('/service-areas', $this->form())->assertRedirect('/service-areas')->assertSessionHas('service_notice', 'The service areas are saved.');
        $this->assertSame($before, $this->all());

        $refused = fn (array $changes, string $why) => $this->as(10)->post('/service-areas', $this->form($changes))->assertRedirect('/service-areas')->assertSessionHas('error', $why)->assertSessionMissing('service_notice');
        // Refused whole: the changes for Alabama and Wyoming, which were allowed, are not saved either.
        $refused(['OH' => ['same_day' => '1'], 'AL' => ['pharmacy_registration' => '1'], 'WY' => ['pharmacy_registration' => '1']], 'Same Day cannot be opened in Ohio until it is marked as approved for compliance and ready to operate.');
        $refused(['OH' => ['same_day' => '1', 'compliance_approved' => '1']], 'Same Day cannot be opened in Ohio until it is marked as approved for compliance and ready to operate.');
        $refused(['OH' => ['same_day' => '1', 'operational_ready' => '1']], 'Same Day cannot be opened in Ohio until it is marked as approved for compliance and ready to operate.');
        $refused(['PA' => ['next_day' => '1']], 'Next Day cannot be opened in Pennsylvania without a hub that is in use.');
        $refused(['PA' => ['next_day' => '1', 'next_day_hub_id' => '99']], 'The hub chosen for Pennsylvania is not one of the hubs.');
        $this->assertSame($before, $this->all());

        $this->as(10)->post('/service-areas', $this->form(['OH' => ['same_day' => '1', 'compliance_approved' => '1', 'operational_ready' => '1'], 'PA' => ['next_day' => '1', 'next_day_hub_id' => '2', 'driver_registration' => '1']]))
            ->assertSessionHas('service_notice', 'The service areas are saved.')->assertSessionMissing('error');

        // Ohio has Same Day without a hub; Pennsylvania has Next Day through Newark without Same Day.
        $this->assertSame([[1, 0, 0, 1, 1], [0, 1, 2, 0, 0]], [$this->state('OH'), $this->state('PA')]);
        $pennsylvania = DB::table('service_states')->where('code', 'PA')->first();
        $this->assertSame([1, 0, 10], [(int) $pennsylvania->driver_registration, (int) $pennsylvania->pharmacy_registration, (int) $pennsylvania->updated_by]);
        $this->assertSame([true, null], [ServiceMap::availability('OH', ServiceMap::SAME_DAY)['open'], ServiceMap::availability('OH', ServiceMap::SAME_DAY)['hub']]);
        $this->assertSame(['open' => true, 'why' => null, 'hub' => 2], ServiceMap::availability('PA', ServiceMap::NEXT_DAY));
        $this->assertFalse(ServiceMap::availability('PA', ServiceMap::SAME_DAY)['open']);
        // The states nothing was changed for are as they were.
        $this->assertSame([[1, 0, 0, 1, 1], [0, 0, 0, 0, 0]], [$this->state('NY'), $this->state('TX')]);
    }

    public function test_closing_one_network_in_a_state_never_closes_the_other(): void
    {
        ServiceMap::launch(1, 10);

        $this->as(10)->post('/service-areas', $this->form(['NJ' => ['next_day' => null]]))->assertSessionHas('service_notice');
        $this->assertSame([1, 0, 1, 1, 1], $this->state('NJ'));
        $this->assertSame([true, 'Next Day delivery is not open in New Jersey yet.'], [ServiceMap::availability('NJ', ServiceMap::SAME_DAY)['open'], ServiceMap::availability('NJ', ServiceMap::NEXT_DAY)['why']]);

        $this->as(10)->post('/service-areas', $this->form(['CT' => ['same_day' => null]]))->assertSessionHas('service_notice');
        $this->assertSame([0, 1, 1, 1, 1], $this->state('CT'));
        $this->assertSame([false, true], [ServiceMap::availability('CT', ServiceMap::SAME_DAY)['open'], ServiceMap::availability('CT', ServiceMap::NEXT_DAY)['open']]);
        // New York, which neither change was about, has both.
        $this->assertSame([1, 1, 1, 1, 1], $this->state('NY'));

        // A state the form does not send is left alone.
        $some = $this->form(['TX' => ['compliance_approved' => '1']]);
        unset($some['states']['NY']);
        $this->as(10)->post('/service-areas', $some)->assertSessionHas('service_notice');
        $this->assertSame([[1, 1, 1, 1, 1], [0, 0, 0, 1, 0]], [$this->state('NY'), $this->state('TX')]);
    }

    public function test_same_day_opens_in_every_approved_state_in_one_step_and_next_day_is_not_touched(): void
    {
        ServiceMap::launch(1, 10);
        DB::table('service_states')->whereIn('code', ['CA', 'FL', 'TX'])->update(['compliance_approved' => true, 'operational_ready' => true]);
        // Approved but not ready, and ready but not approved: not opened.
        DB::table('service_states')->where('code', 'WA')->update(['compliance_approved' => true]);
        DB::table('service_states')->where('code', 'OR')->update(['operational_ready' => true]);
        $nextDay = DB::table('service_states')->orderBy('code')->get(['code', 'next_day', 'next_day_hub_id'])->toJson();

        // Not without the box ticked.
        $this->as(10)->post('/service-areas/same-day-nationwide', [])->assertRedirect('/service-areas')->assertSessionHas('error', 'Tick the box to confirm that Same Day is to be opened in every approved state.');
        $this->assertSame(3, DB::table('service_states')->where('same_day', true)->count());

        $this->as(10)->post('/service-areas/same-day-nationwide', ['confirm' => 1])->assertRedirect('/service-areas')
            ->assertSessionHas('service_notice', 'Same Day is now open in 3 more states. Next Day was not changed anywhere.');

        $this->assertSame(['CA', 'CT', 'FL', 'NJ', 'NY', 'TX'], DB::table('service_states')->where('same_day', true)->orderBy('code')->pluck('code')->all());
        $this->assertSame($nextDay, DB::table('service_states')->orderBy('code')->get(['code', 'next_day', 'next_day_hub_id'])->toJson());
        $this->assertSame(10, (int) DB::table('service_states')->where('code', 'CA')->value('updated_by'));
        // Again: nothing more to open.
        $this->as(10)->post('/service-areas/same-day-nationwide', ['confirm' => 1])
            ->assertSessionHas('service_notice', 'Same Day was open already in every state that is approved and ready. No state was changed.');
        DB::table('service_states')->where('code', 'WA')->update(['operational_ready' => true]);
        $this->as(10)->post('/service-areas/same-day-nationwide', ['confirm' => 1])->assertSessionHas('service_notice', 'Same Day is now open in 1 more state. Next Day was not changed anywhere.');
        $this->assertSame([1, 0, 0, 1, 1], $this->state('WA'));
    }

    public function test_a_hub_out_of_use_stops_next_day_in_its_states_and_never_their_same_day(): void
    {
        ServiceMap::launch(1, 10);
        $this->as(10)->post('/service-areas', $this->form(['PA' => ['next_day' => '1', 'next_day_hub_id' => '2']]))->assertSessionHas('service_notice');

        $this->as(10)->post('/service-areas/hub/1', [])->assertRedirect('/service-areas')
            ->assertSessionHas('service_notice', 'The hub is out of use. The states it serves have no Next Day until it is back or they are given another hub. Same Day is not affected.');

        $this->assertSame(['open' => false, 'why' => 'Next Day delivery in New York has no hub in use.', 'hub' => null], ServiceMap::availability('NY', ServiceMap::NEXT_DAY));
        $this->assertTrue(ServiceMap::availability('NY', ServiceMap::SAME_DAY)['open']);
        $this->assertNull(ServiceMap::hubFor('NY'));
        // Nothing was switched off for the state, so it is back the moment the hub is; the other hub's state goes on.
        $this->assertSame([1, 1, 1, 1, 1], $this->state('NY'));
        $this->assertTrue(ServiceMap::availability('PA', ServiceMap::NEXT_DAY)['open']);

        // The page can still be saved as it stands; a state cannot be opened on, or moved to, the hub that is out of use.
        $asItIs = $this->all();
        $this->as(10)->post('/service-areas', $this->form())->assertSessionHas('service_notice');
        $this->as(10)->post('/service-areas', $this->form(['PA' => ['next_day_hub_id' => '1']]))->assertSessionHas('error', 'Next Day cannot be opened in Pennsylvania without a hub that is in use.');
        $this->as(10)->post('/service-areas', $this->form(['NY' => ['next_day_hub_id' => '']]))->assertSessionHas('error', 'Next Day cannot be opened in New York without a hub that is in use.');
        $this->assertSame($asItIs, $this->all());

        $this->as(10)->post('/service-areas/hub/1', ['active' => 1])->assertSessionHas('service_notice', 'The hub is in use.');
        $this->assertSame(['open' => true, 'why' => null, 'hub' => 1], ServiceMap::availability('NY', ServiceMap::NEXT_DAY));
        $this->assertSame(1, DB::table('service_hubs')->count());

        $this->as(10)->post('/service-areas/hub/99', ['active' => 1])->assertNotFound();
        $this->as(10)->post('/service-areas/hub/abc', ['active' => 1])->assertNotFound();
        // An office that was removed serves nobody.
        DB::table('offices')->where('id', 2)->delete();
        $this->assertSame([null, 'Next Day delivery in Pennsylvania has no hub in use.'], [ServiceMap::hubFor('PA'), ServiceMap::availability('PA', ServiceMap::NEXT_DAY)['why']]);
    }

    public function test_the_page_shows_the_states_the_hubs_and_what_is_open(): void
    {
        ServiceMap::launch(1, 10);
        ServiceMap::setHubActive(2, false, 10);
        DB::table('service_states')->whereIn('code', ['GA', 'IL'])->update(['compliance_approved' => true, 'operational_ready' => true]);
        DB::table('service_states')->where('code', 'NJ')->update(['next_day' => false]);

        $page = $this->page();

        foreach (['id="same-day-open">3 of 51<', 'id="next-day-open">2 of 51<', 'id="same-day-waiting">2<', 'id="hubs-active">1<', 'action="/service-areas/same-day-nationwide"',
            'Open Same Day in the 2 approved states where it is not open yet.', 'action="/service-areas/hub/1"', 'action="/service-areas/hub/2"', 'action="/service-areas/launch"',
            'QuikMedix Brooklyn Hub', 'CT, NJ, NY', 'Newark Depot (out of use)', 'No state yet', 'Take out of use', 'Put in use', 'name="states[NY][listed]"', 'name="states[WY][next_day_hub_id]"',
            'District of Columbia', 'Save the service areas'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertMatchesRegularExpression('/name="states\[NY\]\[same_day\]"[^>]*\schecked/', $page);
        $this->assertMatchesRegularExpression('/name="states\[NY\]\[next_day\]"[^>]*\schecked/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="states\[NJ\]\[next_day\]"[^>]*\schecked/', $page);
        $this->assertDoesNotMatchRegularExpression('/name="states\[OH\]\[same_day\]"[^>]*\schecked/', $page);
        $this->assertMatchesRegularExpression('/name="states\[GA\]\[compliance_approved\]"[^>]*\schecked/', $page);
        $this->assertSame(51, substr_count($page, '[listed]'));
        $this->assertStringNotContainsString('service-check-answer', $page);
        $this->assertStringNotContainsString('hubs-none', $page);

        // What the page sends as it stands is accepted and changes nothing, with a hub out of use and a state closed.
        $before = $this->all();
        $this->as(10)->post('/service-areas', $this->form())->assertSessionHas('service_notice');
        $this->assertSame($before, $this->all());
    }

    public function test_an_address_or_zip_code_is_checked_on_the_page(): void
    {
        ServiceMap::launch(1, 10);

        $brooklyn = $this->page('&check='.urlencode('12 Court St, Brooklyn, NY 11201'));
        $this->assertStringContainsString('Same Day: open', $brooklyn);
        $this->assertStringContainsString('Next Day: open, through QuikMedix Brooklyn Hub', $brooklyn);

        $ohio = $this->page('&check=43215');
        $this->assertStringContainsString('<strong>Ohio</strong>', $ohio);
        $this->assertStringContainsString('Same Day: Same Day delivery is not open in Ohio yet.', $ohio);
        $this->assertStringContainsString('Next Day: Next Day delivery is not open in Ohio yet.', $ohio);

        $this->assertStringContainsString('could not be told. Add the ZIP code or the state.', $this->page('&check=somewhere'));
    }

    public function test_without_an_office_the_page_says_where_a_hub_is_added(): void
    {
        DB::table('offices')->delete();

        $page = $this->page();

        $this->assertStringContainsString('There is no hub yet.', $page);
        $this->assertStringContainsString('id="hubs-active">0<', $page);
        $this->assertStringNotContainsString('action="/service-areas/launch"', $page);
    }

    public function test_the_super_admin_has_the_link_in_the_menu(): void
    {
        // That nobody else has it is checked with the billing link beside it (BillingAdminTest).
        $this->as(10)->get('/service-areas')->assertOk()->assertSee('id="topnav-service-areas"', false);
    }
}
