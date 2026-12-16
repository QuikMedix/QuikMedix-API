<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Refilling the balance from a pharmacy's saved card, with a stand-in for Square: what is asked of
 * Square, and what the application records for each kind of answer. (Paying a weekly invoice is
 * in Tests\Feature\Billing\PayInvoiceTest.)
 */
class SquareBillingTest extends TestCase
{
    use FakesSquare;
    use InsertsRows;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['app.SQUARE_LOCATION_ID' => 'LOC-1']);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        $this->row('users', ['id' => 1, 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'isactive' => 1, 'isblocked' => 0, 'balance' => -50]);
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1']);
        $this->actingAs(User::findOrFail(1));
    }

    public function test_a_refill_charges_the_amount_and_adds_it_to_the_balance(): void
    {
        $this->fakeSquare();

        $this->post('/billing/1', ['refill-amount' => '25.50'])->assertRedirect('/billing/1')->assertSessionHas('error', '');

        $this->assertCount(1, $this->square['createPayment']);
        $this->assertSame([2550, 'card_1', 'cust_1'], [$this->square['createPayment'][0]->getAmountMoney()->getAmount(), $this->square['createPayment'][0]->getSourceId(), $this->square['createPayment'][0]->getCustomerId()]);
        $this->assertEqualsWithDelta(-24.5, (float) DB::table('pharmacys')->where('id', 1)->value('balance'), 0.001);
        $this->assertSame(['pay_123'], DB::table('pharmacy_payments')->pluck('transaction_id')->all());
    }

    public function test_a_refill_needs_a_saved_card(): void
    {
        $this->fakeSquare();
        DB::table('payment_pharmacy_accounts')->where('pharmacy_id', 1)->update(['type' => 'bank']);
        $this->post('/billing/1', ['refill-amount' => '25'])->assertSessionHas('error', 'PAYMENT METHOD BANK ACCOUNT CAN`T REFILL BALANCE.');

        DB::table('payment_pharmacy_accounts')->delete();
        $this->post('/billing/1', ['refill-amount' => '25'])->assertSessionHas('error', 'PAYMENT METHOD IS EMPTY! PLEASE, ADD YOUR PAYMENT METHOD.');

        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame(0, DB::table('pharmacy_payments')->count());
    }

    public function test_a_refused_refill_changes_nothing_and_says_so(): void
    {
        $this->fakeSquare(['createPayment' => 'FAILED']);
        $this->post('/billing/1', ['refill-amount' => '25'])->assertRedirect('/billing/1')->assertSessionHas('error', 'Payment not completed!');
        $this->assertCount(1, $this->square['createPayment']);

        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->post('/billing/1', ['refill-amount' => '25'])->assertSessionHas('error', '[{"code":"CARD_DECLINED"}]');

        $this->assertCount(1, $this->square['createPayment']);

        $this->fakeSquare();
        $this->post('/billing/1', ['refill-amount' => '0.50'])->assertSessionHas('error', 'Enter a refill amount of at least $1.00.');
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame(0, DB::table('pharmacy_payments')->count());
        $this->assertEqualsWithDelta(-50.0, (float) DB::table('pharmacys')->where('id', 1)->value('balance'), 0.001);
    }
}
