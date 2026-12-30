<?php

namespace Tests\Unit\Support;

use App\Support\ServiceMap;
use PHPUnit\Framework\TestCase;

/**
 * Telling the state of an address, which decides the services it can have: by its ZIP code, or
 * by the state written at its end.
 */
class ServiceMapStatesTest extends TestCase
{
    public function test_there_are_fifty_states_and_the_district_and_the_launch_states_are_among_them(): void
    {
        $this->assertCount(51, ServiceMap::STATES);
        $this->assertSame(['NY', 'NJ', 'CT'], ServiceMap::LAUNCH_STATES);
        $this->assertSame([], array_diff(ServiceMap::LAUNCH_STATES, array_keys(ServiceMap::STATES)));
        $this->assertSame(['New York', 'District of Columbia'], [ServiceMap::STATES['NY'], ServiceMap::STATES['DC']]);
    }

    public function test_next_day_is_its_own_network_and_every_other_delivery_time_is_same_day(): void
    {
        $this->assertSame([ServiceMap::NEXT_DAY, ServiceMap::SAME_DAY, ServiceMap::SAME_DAY, ServiceMap::SAME_DAY, ServiceMap::SAME_DAY],
            [ServiceMap::network(1), ServiceMap::network('2'), ServiceMap::network(3), ServiceMap::network(4), ServiceMap::network(null)]);
    }

    public function test_a_zip_code_tells_its_state_in_every_state(): void
    {
        $zips = ['11201' => 'NY', '10001' => 'NY', '00501' => 'NY', '14850' => 'NY', '07102' => 'NJ', '08901' => 'NJ', '06510' => 'CT', '06901' => 'CT', '19103' => 'PA', '15213' => 'PA', '19801' => 'DE',
            '20001' => 'DC', '20500' => 'DC', '20190' => 'VA', '22030' => 'VA', '21201' => 'MD', '02108' => 'MA', '05501' => 'MA', '02903' => 'RI', '03101' => 'NH', '04101' => 'ME', '05401' => 'VT', '27601' => 'NC',
            '29201' => 'SC', '30301' => 'GA', '39815' => 'GA', '33101' => 'FL', '35203' => 'AL', '37201' => 'TN', '39201' => 'MS', '40202' => 'KY', '43215' => 'OH', '46204' => 'IN', '48201' => 'MI', '50309' => 'IA',
            '53202' => 'WI', '55401' => 'MN', '57501' => 'SD', '58501' => 'ND', '59601' => 'MT', '60601' => 'IL', '63101' => 'MO', '66101' => 'KS', '68102' => 'NE', '70112' => 'LA', '72201' => 'AR', '73102' => 'OK',
            '75201' => 'TX', '79901' => 'TX', '88501' => 'TX', '80202' => 'CO', '82001' => 'WY', '83702' => 'ID', '84101' => 'UT', '85001' => 'AZ', '87101' => 'NM', '89101' => 'NV', '90001' => 'CA', '96101' => 'CA',
            '96813' => 'HI', '97201' => 'OR', '98101' => 'WA', '99501' => 'AK', '25301' => 'WV'];
        $seen = [];
        foreach ($zips as $zip => $state) {
            $this->assertSame($state, ServiceMap::stateOfZip((string) $zip), "ZIP code $zip");
            $seen[$state] = true;
        }

        $this->assertSame([], array_values(array_diff(array_keys(ServiceMap::STATES), array_keys($seen))), 'Every state has a ZIP code checked.');
    }

    public function test_a_zip_code_is_read_with_its_four_more_digits_and_what_is_not_one_tells_nothing(): void
    {
        $this->assertSame(['NY', 'NJ'], [ServiceMap::stateOfZip('11201-1234'), ServiceMap::stateOfZip(' 07102 ')]);
        // Puerto Rico, a military post office, Guam: not states. Then what is no ZIP code at all.
        foreach (['00901', '09012', '96910', '99', 'abcde', '', '1120', '112011', null] as $zip) {
            $this->assertNull(ServiceMap::stateOfZip($zip), 'ZIP code '.var_export($zip, true));
        }
    }

    public function test_an_address_tells_its_state_by_its_zip_code_or_the_state_at_its_end(): void
    {
        $addresses = ['12 Court St, Brooklyn, NY 11201' => 'NY', '12 Court St, Brooklyn, NY 11201, USA' => 'NY', '9 Broad St, Newark, NJ' => 'NJ', '1 Main St, Stamford, Connecticut' => 'CT',
            '1 Main St, Stamford, connecticut 06901' => 'CT', '500 Elm Ave, Columbus, oh' => 'OH', '1600 Pennsylvania Avenue NW, Washington, DC 20500' => 'DC', '11201' => 'NY',
            '1 Infinite Loop, Cupertino, CA 95014-2083, United States' => 'CA',
            // A street named after a state does not decide it: the end of the address does.
            '5 New York Ave, Austin, TX' => 'TX', '77 West Virginia St, Reno, Nevada' => 'NV', '10 Main St, Charleston, West Virginia' => 'WV',
            // A ZIP code that is no state's leaves the written state.
            '12 Court St, Brooklyn, NY 00000' => 'NY'];
        foreach ($addresses as $address => $state) {
            $this->assertSame($state, ServiceMap::stateOfAddress((string) $address), $address);
        }
        foreach (['12 Court St, Brooklyn', '', '5 Main St, Springfield, United States', null] as $address) {
            $this->assertNull(ServiceMap::stateOfAddress($address), var_export($address, true));
        }
    }

    public function test_a_zip_code_given_apart_from_the_address_decides(): void
    {
        $this->assertSame(['NJ', 'CT', 'NJ'], [ServiceMap::stateOfAddress('12 Court St, Brooklyn, NY', '07102'), ServiceMap::stateOfAddress('somewhere', '06510'), ServiceMap::stateOfAddress('9 Broad St, Newark, NJ', 'nonsense')]);
    }
}
