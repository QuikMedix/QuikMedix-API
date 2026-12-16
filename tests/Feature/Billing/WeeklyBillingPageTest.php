<?php

namespace Tests\Feature\Billing;

use App\Billing\AutoPay;
use App\Billing\BillingCalendar;
use App\Billing\IssueWeekInvoices;
use App\Http\Controllers\WeeklyBillingController;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\BillingWeekRows;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * The weekly invoices on a pharmacy's billing page: what is owed and when, each invoice with its
 * lines, Pay Now, and the AutoPay switch; for the pharmacy's own staff and the managers only.
 * While they are in use the older invoices are neither shown nor paid from the page.
 */
class WeeklyBillingPageTest extends TestCase
{
    use BillingWeekRows;
    use FakesSquare;
    use InsertsRows;

    private int $corner;

    private int $zeta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        Redis::spy();
        $this->billingWeekRows();
        $this->row('plans', ['id' => 1, 'name' => 'Standard']);
        $this->row('offices', ['id' => 1]);
        foreach ([10 => ['superadmin', 0], 11 => ['medic', 1], 12 => ['medic', 2]] as $id => [$role, $pharmacy]) {
            $this->row('users', ['id' => $id, 'name' => ucfirst($role), 'email' => "$role$id@example.test", 'role' => $role, 'pharmacy_id' => $pharmacy, 'isactive' => 1, 'isblocked' => 0, 'location' => '40.7,-74.0']);
        }
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1', 'card' => '4242']);
        config(['billing.weekly_invoices' => true]);
        $week = BillingCalendar::lastClosedWeek(now());
        // Corner Pharmacy: $44.21, with $10.00 of prepaid balance and a card. Zeta Drugs: $9.00, no balance, no card.
        IssueWeekInvoices::handle($week['from'], $week['to']);
        $this->corner = (int) DB::table('billing_invoices')->where('pharmacy_id', 1)->value('id');
        $this->zeta = (int) DB::table('billing_invoices')->where('pharmacy_id', 2)->value('id');
        $this->fakeSquare();
    }

    private function as(int $user): static
    {
        return $this->actingAs(User::findOrFail($user));
    }

    /** The page's own part, without the dashboard around it. */
    private function content(int $user, string $path): string
    {
        return (string) $this->as($user)->get($path.'?ajax=1')->assertOk()->json('content');
    }

    public function test_the_billing_page_shows_the_weekly_invoices_and_not_the_older_ones(): void
    {
        DB::table('pharmacys')->where('id', 1)->update(['balance' => 0]);

        $page = $this->content(11, '/billing/1');

        foreach ([
            'Weekly invoices', 'id="weekly-outstanding">$44.21<', 'to pay by Tue, Dec 15, 10:00 AM', 'id="weekly-unbilled">$8.00<', 'id="weekly-next-invoice">Mon, Dec 21<',
            'Dec 7 – Dec 13, 2026', 'Waiting for payment', 'due Tue, Dec 15, 10:00 AM', 'action="/billing/1/weekly/'.$this->corner.'/pay"', 'href="/billing/1/weekly/'.$this->corner.'"',
            'AutoPay is <strong>off</strong>. Weekly invoices are paid with Pay Now', 'I authorize QuikMedix to charge the card ending 4242', 'action="/billing/1/autopay"',
        ] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        // The older invoice of the pharmacy (#3, unpaid) is not listed, cannot be paid here, and the balance is not rewritten from it.
        foreach (['Waiting payment', 'name="paid"', 'corrections-change', 'Payment history', 'weekly/'.$this->zeta] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }
        $this->assertSame(0.0, (float) DB::table('pharmacys')->where('id', 1)->value('balance'));
        $this->assertStringNotContainsString('Create Invoice', $this->content(10, '/billing/1'));

        // A pharmacy with no card and nothing paid.
        $page = $this->content(12, '/billing/2');
        $this->assertStringContainsString('id="weekly-outstanding">$9.00<', $page);
        $this->assertStringContainsString('To use it, add a card as the payment method above', $page);
        $this->assertStringNotContainsString('weekly/'.$this->corner, $page);
        // A pharmacy with nothing at all.
        $this->assertStringContainsString('No invoices yet. The first one is made on Monday, December 21.', $this->content(10, '/billing/3'));

        // With weekly invoices switched off, the page is as it was.
        config(['billing.weekly_invoices' => false]);
        $page = $this->content(10, '/billing/1');
        $this->assertStringContainsString('Create Invoice', $page);
        $this->assertStringContainsString('Waiting payment', $page);
        $this->assertStringNotContainsString('Weekly invoices', $page);
    }

    public function test_pay_now_pays_the_invoice_and_the_page_says_how_it_went(): void
    {
        $this->as(11)->post('/billing/1/weekly/'.$this->corner.'/pay')->assertRedirect('/billing/1')
            ->assertSessionHas('billing_notice', 'Invoice #'.$this->corner.': Paid: $34.21 charged to the card and $10.00 from the prepaid balance.');

        $this->assertSame([['card_1', 3421]], array_map(fn ($asked): array => [$asked->getSourceId(), $asked->getAmountMoney()->getAmount()], $this->square['createPayment']));
        $this->assertSame(['paid', 11], [DB::table('billing_invoices')->where('id', $this->corner)->value('status'), (int) DB::table('billing_payments')->value('created_by')]);
        $page = $this->content(11, '/billing/1');
        foreach (['id="weekly-outstanding">$0.00<', 'nothing to pay', 'Dec 15, 2026:', '$34.21 card', '$10.00 balance', 'Payment history', 'pay_123'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertStringNotContainsString('/pay"', $page);

        // Paid already: said so, and nothing more is charged.
        $this->as(11)->post('/billing/1/weekly/'.$this->corner.'/pay')->assertSessionHas('billing_notice', 'Invoice #'.$this->corner.': This invoice is paid already.');
        $this->assertCount(1, $this->square['createPayment']);

        // No card on file: the page says so as an error.
        $this->as(12)->post('/billing/2/weekly/'.$this->zeta.'/pay')->assertRedirect('/billing/2')
            ->assertSessionHas('error', 'Invoice #'.$this->zeta.': There is no card on file to charge $9.00. Add a card as the payment method, then pay.');
        $this->assertStringContainsString('There is no card on file to charge $9.00.', $this->content(12, '/billing/2'));

        // A refused card.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2', 'card' => '1111']);
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->as(10)->post('/billing/2/weekly/'.$this->zeta.'/pay')->assertSessionHas('error', 'Invoice #'.$this->zeta.': [{"code":"CARD_DECLINED"}]');
        $this->assertSame('open', DB::table('billing_invoices')->where('id', $this->zeta)->value('status'));
    }

    public function test_only_the_pharmacys_own_staff_and_the_managers_reach_its_invoices(): void
    {
        $paths = ['get' => ['/billing/1/weekly/'.$this->corner], 'post' => ['/billing/1/weekly/'.$this->corner.'/pay', '/billing/1/autopay']];
        // Another pharmacy's staff, and a driver.
        foreach ([12, 1] as $user) {
            foreach ($paths as $method => $list) {
                foreach ($list as $path) {
                    $this->as($user)->{$method}($path, ['autopay' => 'on', 'authorize' => '1'])->assertForbidden();
                }
            }
        }
        // An invoice is reached through its own pharmacy only, and what is not a number is no invoice.
        $this->as(12)->post('/billing/2/weekly/'.$this->corner.'/pay')->assertNotFound();
        $this->as(12)->get('/billing/2/weekly/'.$this->corner)->assertNotFound();
        $this->as(10)->get('/billing/1/weekly/abc')->assertNotFound();
        $this->as(10)->get('/billing/1/weekly/999999')->assertNotFound();
        $this->as(10)->post('/billing/999/autopay', ['autopay' => 'off'])->assertNotFound();

        // With weekly invoices switched off there is nothing behind these addresses.
        config(['billing.weekly_invoices' => false]);
        foreach ($paths as $method => $list) {
            foreach ($list as $path) {
                $this->as(10)->{$method}($path, ['autopay' => 'on', 'authorize' => '1'])->assertNotFound();
            }
        }

        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame(['open', false, 0], [DB::table('billing_invoices')->where('id', $this->corner)->value('status'), AutoPay::isOn(1), DB::table('billing_payments')->count()]);
    }

    public function test_autopay_is_turned_on_with_the_authorization_and_a_card_and_off_at_any_time(): void
    {
        // Without the box ticked it stays off.
        $this->as(11)->post('/billing/1/autopay', ['autopay' => 'on'])->assertRedirect('/billing/1')->assertSessionHas('error', WeeklyBillingController::AUTHORIZE_FIRST);
        $this->assertFalse(AutoPay::isOn(1));

        $this->as(11)->post('/billing/1/autopay', ['autopay' => 'on', 'authorize' => '1'])->assertRedirect('/billing/1')
            ->assertSessionHas('billing_notice', 'AutoPay is on. Each weekly invoice is paid by itself: prepaid balance first, the saved card for the rest.');
        $this->assertTrue(AutoPay::isOn(1));
        $this->assertSame(11, (int) DB::table('billing_accounts')->where('pharmacy_id', 1)->value('autopay_by'));
        $page = $this->content(11, '/billing/1');
        foreach (['id="weekly-autopay-state">On<', 'AutoPay is <strong>on</strong> since Dec 15, 2026', 'then the card ending 4242 for the rest', 'Turn AutoPay off', 'AutoPay is on. Each weekly invoice is paid by itself'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertStringNotContainsString('I authorize QuikMedix', $page);

        $this->as(11)->post('/billing/1/autopay', ['autopay' => 'off'])->assertSessionHas('billing_notice', 'AutoPay is off. Weekly invoices are paid with Pay Now.');
        $this->assertFalse(AutoPay::isOn(1));

        // Without a card it cannot be turned on, by the pharmacy or by a manager.
        foreach ([12, 10] as $user) {
            $this->as($user)->post('/billing/2/autopay', ['autopay' => 'on', 'authorize' => '1'])->assertRedirect('/billing/2')->assertSessionHas('error', AutoPay::NEEDS_CARD);
        }
        $this->assertFalse(AutoPay::isOn(2));
        // Turning it on charges nothing.
        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_an_invoice_opens_with_every_line_its_date_and_charge_and_how_it_was_paid(): void
    {
        $page = $this->content(11, '/billing/1/weekly/'.$this->corner);

        foreach ([
            'Invoice #'.$this->corner, 'Deliveries from Monday, December 7 to Sunday, December 13, 2026', 'id="invoice-total">$44.21<', 'Waiting for payment: due Tuesday, December 15, 10:00 AM',
            'action="/billing/1/weekly/'.$this->corner.'/pay"', 'Mon, Dec 7, 2:00 PM', 'href="/orders/1/show/5"', 'ASAP', '1st attempt: customer unavailable', '$25.00', '2nd attempt: delivered', '$6.00',
            'href="/orders/1/show/9"', '$9.50', 'id="invoice-charges">$56.50<', 'Co-pay collected for the pharmacy', '-$12.29', 'id="invoice-copay-credit">-$12.29<', 'id="invoice-due">$44.21<',
            'Download / Print', 'href="/feedback"',
        ] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        // What is not on the invoice is not on its page: the order of the next week, the ones already billed, the one without a price.
        foreach (['show/7"', 'show/10"', 'show/11"', 'show/8"', 'Paid from the prepaid balance', 'id="invoice-payments"'] as $absent) {
            $this->assertStringNotContainsString($absent, $page);
        }

        $this->as(11)->post('/billing/1/weekly/'.$this->corner.'/pay');
        $page = $this->content(10, '/billing/1/weekly/'.$this->corner);
        foreach (['Paid Dec 15, 2026', 'id="invoice-balance-applied">$10.00<', 'id="invoice-charged">$34.21<', 'id="invoice-payments"', 'Pay Now', 'pay_123'] as $shown) {
            $this->assertStringContainsString($shown, $page);
        }
        $this->assertStringNotContainsString('/pay"', $page);
    }

    public function test_the_older_invoices_cannot_be_paid_marked_or_corrected_from_the_page_while_weekly_invoices_are_in_use(): void
    {
        $older = fn (): array => array_values((array) DB::table('invoices')->where('id', 3)->first(['payed', 'corrections']));
        $before = $older();

        foreach ([['pay' => 1, 'invoice_id' => 3], ['paid' => 1, 'type' => 'cash', 'invoice_id' => 3], ['corrections-change' => 5, 'invoice_id' => 3], ['remove' => 1, 'invoice_id' => 3]] as $action) {
            $this->as(10)->post('/billing/1', $action)->assertRedirect('/billing/1')->assertSessionHas('error', 'Invoices are now paid from the weekly invoices on this page.');
        }

        $this->assertSame($before, $older());
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame(0, DB::table('pharmacy_payments')->count());
        $this->assertSame(10.0, (float) DB::table('pharmacys')->where('id', 1)->value('balance'));
    }
}
