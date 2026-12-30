<?php

namespace Tests\Feature\RouteOffers;

use App\Support\ServiceMap;
use Illuminate\Support\Facades\DB;

/**
 * A route that delivers packages waiting at a hub, published without a hub chosen, works from
 * the hub that serves its zone's state (Service Areas).
 */
class ServiceAreaRoutesTest extends HubRouteTest
{
    private function publishWithoutAHub(int $orderId): object
    {
        $this->asDispatch()->post('/route-offers', ['zone_id' => self::ZONE, 'order_ids' => [$orderId]])->assertSessionHasNoErrors()->assertSessionHas('success');

        return DB::table('route_offers')->orderByDesc('id')->first();
    }

    public function test_a_route_from_the_hub_takes_the_hub_of_its_state_and_the_first_office_without_one(): void
    {
        $this->add('offices', ['id' => 2, 'name' => 'Second Hub', 'address' => '200 Hub St, Brooklyn', 'location' => '40.6450,-73.9450', 'phone' => '7182222222']);
        foreach ([30 => 101, 31 => 102, 32 => 103] as $order => $patient) {
            $this->order($order, $patient, ['statuse_id' => 7]);
        }

        // New York has no hub of its own yet: the first office, as it has always been.
        $this->assertNull(ServiceMap::hubFor('NY'));
        $this->assertSame(self::HUB, (int) $this->publishWithoutAHub(30)->hub_office_id);

        DB::table('service_states')->where('code', 'NY')->update(['next_day_hub_id' => 2]);
        $this->assertSame(2, (int) $this->publishWithoutAHub(31)->hub_office_id);

        // Its hub taken out of use: the first office again.
        ServiceMap::setHubActive(2, false, 1);
        $this->assertSame(self::HUB, (int) $this->publishWithoutAHub(32)->hub_office_id);
    }

    public function test_a_hub_that_is_chosen_for_the_route_is_the_one_it_works_from(): void
    {
        $this->add('offices', ['id' => 2, 'name' => 'Second Hub', 'address' => '200 Hub St, Brooklyn', 'location' => '40.6450,-73.9450', 'phone' => '7182222222']);
        DB::table('service_states')->where('code', 'NY')->update(['next_day_hub_id' => 2]);
        $this->order(30, 101, ['statuse_id' => 7]);

        $this->assertSame(self::HUB, (int) $this->publish([30])->hub_office_id);
    }
}
