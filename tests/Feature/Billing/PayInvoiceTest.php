<?php

namespace Tests\Feature\Billing;

use App\Billing\AutoPay;
use App\Billing\BillingCalendar;
use App\Billing\IssueWeekInvoices;
use App\Billing\PayInvoice;
use App\Console\Tasks\ChargeWeeklyInvoices;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWeekRows;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Paying a weekly invoice: the prepaid balance first, the saved card at Square for the rest;
 * never charged twice, whatever is clicked twice, answers late or stops half way; and AutoPay,
 * which is the pharmacy's choice. Square is a stand-in: no real charge is made.
 */
class PayInvoiceTest extends TestCase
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
        $this->billingWeekRows();
        config(['billing.weekly_invoices' => true]);
        $week = BillingCalendar::lastClosedWeek(now());
        // Corner Pharmacy: $44.21, with $10.00 of prepaid balance and a card. Zeta Drugs: $9.00, no balance, no card.
        IssueWeekInvoices::handle($week['from'], $week['to']);
        $this->corner = (int) DB::table('billing_invoices')->where('pharmacy_id', 1)->value('id');
        $this->zeta = (int) DB::table('billing_invoices')->where('pharmacy_id', 2)->value('id');
        $this->card(1);
        $this->fakeSquare();
    }

    private function card(int $pharmacy, string $type = 'card'): void
    {
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => $pharmacy, 'type' => $type, 'profile_id' => 'cust_'.$pharmacy, 'payment_profile_id' => 'card_'.$pharmacy, 'card' => '4242']);
    }

    /** An invoice of an earlier week, written as the weekly run would have. */
    private function invoiceOf(int $pharmacy, string $weekFrom, float $total): int
    {
        return (int) DB::table('billing_invoices')->insertGetId(['pharmacy_id' => $pharmacy, 'week_from' => $weekFrom, 'week_to' => Carbon::parse($weekFrom)->addDays(6)->toDateString(),
            'line_count' => 1, 'charges' => $total, 'copay_credit' => 0, 'total' => $total, 'status' => 'open', 'created_at' => now()]);
    }

    private function balance(int $pharmacy, ?float $set = null): float
    {
        if ($set !== null) {
            DB::table('pharmacys')->where('id', $pharmacy)->update(['balance' => $set]);
        }

        return round((float) DB::table('pharmacys')->where('id', $pharmacy)->value('balance'), 2);
    }

    /** @return array{0: string, 1: float, 2: float} outcome, from the balance, to the card */
    private function pay(int $invoice, string $kind = 'manual', ?int $by = null): array
    {
        $result = PayInvoice::handle($invoice, $kind, $by);

        return [$result['outcome'], $result['balance_applied'], $result['charged']];
    }

    /** @return array{0: string, 1: float, 2: float} status, from the balance, charged */
    private function invoice(int $id): array
    {
        $invoice = DB::table('billing_invoices')->where('id', $id)->first();

        return [$invoice->status, (float) $invoice->balance_applied, (float) $invoice->charged];
    }

    /** @return list<array{0: string, 1: string, 2: float, 3: float}> kind, status, to the card, from the balance */
    private function attempts(int $invoice): array
    {
        return DB::table('billing_payments')->where('billing_invoice_id', $invoice)->orderBy('id')->get()
            ->map(fn (object $attempt): array => [$attempt->kind, $attempt->status, (float) $attempt->amount, (float) $attempt->balance_applied])->all();
    }

    /** @return list<array{0: string, 1: ?string, 2: int, 3: ?string}> what Square was asked to charge: card, customer, cents, note */
    private function charged(): array
    {
        return array_map(fn ($asked): array => [$asked->getSourceId(), $asked->getCustomerId(), $asked->getAmountMoney()->getAmount(), $asked->getNote()], $this->square['createPayment']);
    }

    public function test_the_prepaid_balance_is_used_first_and_the_card_is_charged_the_rest(): void
    {
        $this->assertSame(['paid', 10.0, 34.21], $this->pay($this->corner, 'manual', 1));

        $this->assertSame([['card_1', 'cust_1', 3421, 'Weekly invoice #'.$this->corner]], $this->charged());
        $key = $this->square['createPayment'][0]->getIdempotencyKey();
        $this->assertStringStartsWith('weekly-'.$this->corner.'-', $key);
        $this->assertLessThanOrEqual(45, strlen($key));
        $this->assertSame(['paid', 10.0, 34.21], $this->invoice($this->corner));
        $this->assertSame('2026-12-15 12:00:00', (string) DB::table('billing_invoices')->where('id', $this->corner)->value('paid_at'));
        $this->assertSame(0.0, $this->balance(1));
        $attempt = DB::table('billing_payments')->first();
        $this->assertSame([$this->corner, 1, 'manual', 34.21, 10.0, 'completed', 'pay_123', null, 1, $key, '2026-12-15 12:00:00'], [(int) $attempt->billing_invoice_id, (int) $attempt->pharmacy_id, $attempt->kind, (float) $attempt->amount,
            (float) $attempt->balance_applied, $attempt->status, $attempt->square_payment_id, $attempt->error, (int) $attempt->created_by, $attempt->idempotency_key, (string) $attempt->finished_at]);

        // A paid invoice is not paid again, and an invoice that does not exist is not paid at all.
        $this->assertSame(['already_paid', 10.0, 34.21], $this->pay($this->corner));
        $this->assertSame(['missing', 0.0, 0.0], $this->pay(999));
        $this->assertCount(1, $this->square['createPayment']);
        $this->assertSame(1, DB::table('billing_payments')->count());
    }

    public function test_while_one_payment_of_an_invoice_runs_another_does_nothing(): void
    {
        $held = Cache::lock('billing-pay:'.$this->corner, 120);
        $this->assertTrue($held->get());

        $this->assertSame(['busy', 0.0, 0.0], $this->pay($this->corner));

        $held->release();
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame([10.0, 0], [$this->balance(1), DB::table('billing_payments')->count()]);
        $this->assertSame(['paid', 10.0, 34.21], $this->pay($this->corner));
    }

    public function test_without_a_card_nothing_is_charged_unless_the_balance_covers_the_invoice_whole(): void
    {
        $result = PayInvoice::handle($this->zeta);
        $this->assertSame(['no_card', 'There is no card on file to charge $9.00. Add a card as the payment method, then pay.'], [$result['outcome'], $result['message']]);
        // The attempt is kept, with why.
        $this->assertSame([['manual', 'failed', 9.0, 0.0]], $this->attempts($this->zeta));
        $this->assertSame($result['message'], DB::table('billing_payments')->value('error'));

        // A bank account is not a card.
        $this->card(2, 'bank');
        $this->assertSame(['no_card', 0.0, 0.0], $this->pay($this->zeta));
        $this->assertSame(['open', 0.0, 0.0], $this->invoice($this->zeta));
        $this->assertCount(0, $this->square['createPayment']);

        // Enough prepaid balance: paid without a card, and the rest of the balance is not touched.
        $this->balance(2, 20);
        $result = PayInvoice::handle($this->zeta);
        $this->assertSame(['paid', 'Paid from the prepaid balance. No card was charged.', 9.0, 0.0], [$result['outcome'], $result['message'], $result['balance_applied'], $result['charged']]);
        $this->assertSame(11.0, $this->balance(2));
        $this->assertSame(['paid', 9.0, 0.0], $this->invoice($this->zeta));
        $this->assertSame(['manual', 'completed', 0.0, 9.0], $this->attempts($this->zeta)[2]);
        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_a_balance_below_zero_is_a_debt_and_the_card_is_charged_the_invoice_and_no_more(): void
    {
        $this->balance(1, -40);

        $this->assertSame(['paid', 0.0, 44.21], $this->pay($this->corner));

        $this->assertSame(4421, $this->charged()[0][2]);
        $this->assertSame(-40.0, $this->balance(1));
    }

    public function test_a_refused_charge_gives_the_balance_back_and_leaves_the_invoice_to_be_paid(): void
    {
        $declined = [['category' => 'PAYMENT_METHOD_ERROR', 'code' => 'CARD_DECLINED']];
        $this->fakeSquare(['createPayment' => $declined]);

        $result = PayInvoice::handle($this->corner);

        $this->assertSame(['failed', json_encode($declined), 0.0, 0.0], [$result['outcome'], $result['message'], $result['balance_applied'], $result['charged']]);
        $this->assertSame(10.0, $this->balance(1));
        $this->assertSame(['open', 0.0, 0.0], $this->invoice($this->corner));
        $this->assertNull(DB::table('billing_invoices')->where('id', $this->corner)->value('paid_at'));
        $this->assertSame([['manual', 'failed', 34.21, 10.0]], $this->attempts($this->corner));
        $this->assertSame(json_encode($declined), DB::table('billing_payments')->value('error'));
        $firstKey = $this->square['createPayment'][0]->getIdempotencyKey();

        // Paying again is a new charge of its own.
        $this->fakeSquare();
        $this->assertSame(['paid', 10.0, 34.21], $this->pay($this->corner));
        $this->assertNotSame($firstKey, $this->square['createPayment'][0]->getIdempotencyKey());
        $this->assertSame([['manual', 'failed', 34.21, 10.0], ['manual', 'completed', 34.21, 10.0]], $this->attempts($this->corner));
        $this->assertSame(0.0, $this->balance(1));
    }

    public function test_while_square_has_not_finished_a_payment_no_other_charge_is_made_and_its_end_is_kept(): void
    {
        $this->fakeSquare(['createPayment' => 'PENDING']);
        $this->assertSame(['processing', 10.0, 34.21], $this->pay($this->corner));
        $this->assertSame(['processing', 0.0, 0.0], $this->invoice($this->corner));
        $this->assertSame([0.0, [['manual', 'pending', 34.21, 10.0]]], [$this->balance(1), $this->attempts($this->corner)]);

        // Still pending, or Square does not answer: nothing more is charged.
        foreach (['PENDING', [['code' => 'SERVICE_UNAVAILABLE']]] as $answer) {
            $this->fakeSquare(['getPayment' => $answer]);
            $this->assertSame(['processing', 10.0, 34.21], $this->pay($this->corner));
            $this->assertSame([['pay_123'], 0], [$this->square['getPayment'], count($this->square['createPayment'])]);
        }
        $this->assertSame(0.0, $this->balance(1));

        // It completed.
        $this->fakeSquare(['getPayment' => 'COMPLETED']);
        $this->assertSame(['paid', 10.0, 34.21], $this->pay($this->corner));
        $this->assertSame(['paid', 10.0, 34.21], $this->invoice($this->corner));
        $this->assertSame([['manual', 'completed', 34.21, 10.0]], $this->attempts($this->corner));
        $this->assertCount(0, $this->square['createPayment']);

        // Another invoice, whose pending payment ends refused: the balance comes back and it can be paid again.
        $this->balance(1, 4);
        $other = $this->invoiceOf(1, '2026-11-30', 30);
        $this->fakeSquare(['createPayment' => 'PENDING']);
        $this->pay($other);
        $this->fakeSquare(['getPayment' => 'FAILED']);
        $result = PayInvoice::handle($other);
        $this->assertSame(['failed', 'The payment did not go through (failed).'], [$result['outcome'], $result['message']]);
        $this->assertSame([4.0, ['open', 0.0, 0.0], [['manual', 'failed', 26.0, 4.0]]], [$this->balance(1), $this->invoice($other), $this->attempts($other)]);
    }

    public function test_when_squares_answer_is_lost_the_same_charge_is_asked_again_and_never_a_second_one(): void
    {
        $this->fakeSquare(['createPayment' => fn () => throw new \RuntimeException('timeout')]);
        $this->assertSame(['unknown', 10.0, 34.21], $this->pay($this->corner));
        // The balance stays set aside and the invoice is not paid: whether Square charged is not known.
        $this->assertSame([0.0, ['open', 0.0, 0.0], [['manual', 'started', 34.21, 10.0]]], [$this->balance(1), $this->invoice($this->corner), $this->attempts($this->corner)]);
        $key = $this->square['createPayment'][0]->getIdempotencyKey();

        // Money added to the balance meanwhile does not change what this attempt charges.
        $this->balance(1, 50);
        $this->fakeSquare();
        $this->assertSame(['paid', 10.0, 34.21], $this->pay($this->corner));
        // The same key: Square answers with the payment it made, if it made one, and charges nothing more.
        $this->assertSame([$key, 3421], [$this->square['createPayment'][0]->getIdempotencyKey(), $this->square['createPayment'][0]->getAmountMoney()->getAmount()]);
        $this->assertSame([50.0, [['manual', 'completed', 34.21, 10.0]]], [$this->balance(1), $this->attempts($this->corner)]);

        // When the answer to asking again is a refusal, the balance comes back.
        $this->balance(1, 3);
        $other = $this->invoiceOf(1, '2026-11-30', 30);
        $this->fakeSquare(['createPayment' => fn () => throw new \RuntimeException('timeout')]);
        $this->pay($other);
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->assertSame(['failed', 0.0, 0.0], $this->pay($other));
        $this->assertSame([3.0, [['manual', 'failed', 27.0, 3.0]]], [$this->balance(1), $this->attempts($other)]);

        // When the card was taken off before the answer was known, Square is not asked and the balance comes back.
        $third = $this->invoiceOf(1, '2026-11-23', 30);
        $this->fakeSquare(['createPayment' => fn () => throw new \RuntimeException('timeout')]);
        $this->pay($third);
        DB::table('payment_pharmacy_accounts')->where('pharmacy_id', 1)->delete();
        $this->fakeSquare();
        $this->assertSame(['failed', 0.0, 0.0], $this->pay($third));
        $this->assertSame([3.0, 0], [$this->balance(1), count($this->square['createPayment'])]);
    }

    public function test_the_command_says_what_it_would_do_and_pays_only_when_confirmed(): void
    {
        $this->assertSame(0, Artisan::call('quikmedix:billing-pay', ['invoice' => (string) $this->corner]));
        $printed = Artisan::output();
        foreach (['Weekly invoice #'.$this->corner.' of Corner Pharmacy (#1), 2026-12-07 to 2026-12-13: $44.21, open.', '  From the prepaid balance ($10.00): $10.00.', '  To the card ending 4242: $34.21.',
            'Nothing was charged. Run it again with --confirm to pay it; the card is then charged for real.'] as $line) {
            $this->assertStringContainsString($line."\n", $printed);
        }
        $this->assertSame([0, 0, 10.0], [count($this->square['createPayment']), DB::table('billing_payments')->count(), $this->balance(1)]);

        $this->assertSame(0, Artisan::call('quikmedix:billing-pay', ['invoice' => (string) $this->corner, '--confirm' => true]));
        $this->assertStringContainsString("  Paid: $34.21 charged to the card and $10.00 from the prepaid balance.\n", Artisan::output());
        $this->assertSame(['paid', 10.0, 34.21], $this->invoice($this->corner));

        // No card: it says so and ends as a failure.
        $this->assertSame(0, Artisan::call('quikmedix:billing-pay', ['invoice' => (string) $this->zeta]));
        $this->assertStringContainsString("  To the card (none on file): $9.00.\n", Artisan::output());
        $this->assertSame(1, Artisan::call('quikmedix:billing-pay', ['invoice' => (string) $this->zeta, '--confirm' => true]));
        $this->assertStringContainsString('There is no card on file to charge $9.00.', Artisan::output());
        $this->assertSame(1, Artisan::call('quikmedix:billing-pay', ['invoice' => '999', '--confirm' => true]));
        $this->assertSame(1, Artisan::call('quikmedix:billing-pay', ['invoice' => 'x', '--confirm' => true]));

        // Switched off, nothing is paid.
        config(['billing.weekly_invoices' => false]);
        $this->card(2);
        $this->assertSame(1, Artisan::call('quikmedix:billing-pay', ['invoice' => (string) $this->zeta, '--confirm' => true]));
        $this->assertStringContainsString('Weekly invoices are switched off on this server (BILLING_WEEKLY_INVOICES). Nothing was charged.', Artisan::output());
        $this->assertSame(['open', 0.0, 0.0], $this->invoice($this->zeta));
        $this->assertCount(1, $this->square['createPayment']);
    }

    public function test_autopay_is_the_pharmacys_choice_needs_a_card_and_says_who_turned_it_on(): void
    {
        $this->assertFalse(AutoPay::isOn(1));
        // No payment method, and a bank account.
        $this->card(3, 'bank');
        $this->assertSame([AutoPay::NEEDS_CARD, AutoPay::NEEDS_CARD, false, false], [AutoPay::turnOn(2, 1), AutoPay::turnOn(3, 1), AutoPay::isOn(2), AutoPay::isOn(3)]);

        $this->assertNull(AutoPay::turnOn(1, 2));
        $this->assertTrue(AutoPay::isOn(1));
        $account = DB::table('billing_accounts')->first();
        $this->assertSame([1, '2026-12-15 12:00:00', 2], [(int) $account->pharmacy_id, (string) $account->autopay_since, (int) $account->autopay_by]);
        // Turning it on again keeps who and when.
        $this->travelTo(Carbon::parse('2026-12-16 09:00:00', 'America/New_York'));
        AutoPay::turnOn(1, 1);
        $this->assertSame(['2026-12-15 12:00:00', 2], [(string) DB::table('billing_accounts')->value('autopay_since'), (int) DB::table('billing_accounts')->value('autopay_by')]);

        AutoPay::turnOff(1);
        $this->assertFalse(AutoPay::isOn(1));
        $this->assertSame([null, null, 1], [DB::table('billing_accounts')->value('autopay_since'), DB::table('billing_accounts')->value('autopay_by'), DB::table('billing_accounts')->count()]);

        // By hand, until the billing page has the switch.
        $this->assertSame(0, Artisan::call('quikmedix:billing-autopay', ['pharmacy' => '1', 'state' => 'on']));
        $this->assertStringContainsString('AutoPay is on for Corner Pharmacy (#1)', Artisan::output());
        $this->assertTrue(AutoPay::isOn(1));
        $this->assertSame(1, Artisan::call('quikmedix:billing-autopay', ['pharmacy' => '2', 'state' => 'on']));
        $this->assertStringContainsString(AutoPay::NEEDS_CARD, Artisan::output());
        $this->assertSame([1, 1], [Artisan::call('quikmedix:billing-autopay', ['pharmacy' => '1', 'state' => 'maybe']), Artisan::call('quikmedix:billing-autopay', ['pharmacy' => '77', 'state' => 'on'])]);
        $this->assertSame(0, Artisan::call('quikmedix:billing-autopay', ['pharmacy' => '1', 'state' => 'off']));
        $this->assertFalse(AutoPay::isOn(1));
    }

    public function test_on_tuesday_morning_the_weeks_invoices_of_pharmacies_on_autopay_are_paid_once_and_only_those(): void
    {
        $at = fn (string $moment) => $this->travelTo(Carbon::parse($moment, 'America/New_York'));
        $task = new ChargeWeeklyInvoices;
        // An older unpaid invoice of a pharmacy on AutoPay, and a third pharmacy on AutoPay that pays by hand on Monday.
        $older = $this->invoiceOf(1, '2026-11-30', 30);
        $quiet = $this->invoiceOf(3, '2026-12-07', 12);
        $this->card(3);
        AutoPay::turnOn(1, 1);
        AutoPay::turnOn(3, 1);
        $this->balance(1, 0);

        // AutoPay switched off on the server: nothing is charged.
        $at('2026-12-15 10:05:00');
        $task();
        $this->assertCount(0, $this->square['createPayment']);

        config(['billing.autopay' => true]);
        // Not before Tuesday 10:00 AM.
        $at('2026-12-15 09:59:59');
        $task();
        $this->assertCount(0, $this->square['createPayment']);

        $this->assertSame(['paid', 0.0, 12.0], $this->pay($quiet, 'manual', 1));
        $this->fakeSquare();
        $at('2026-12-15 10:05:00');
        $task();

        // The week's invoice of the pharmacy on AutoPay, and nothing else: not the pharmacy that did not turn it on,
        // not the older invoice, not the one already paid by hand.
        $this->assertSame([['card_1', 'cust_1', 4421, 'Weekly invoice #'.$this->corner]], $this->charged());
        $this->assertSame([['paid', 0.0, 44.21], ['open', 0.0, 0.0], ['open', 0.0, 0.0], ['paid', 0.0, 12.0]], [$this->invoice($this->corner), $this->invoice($this->zeta), $this->invoice($older), $this->invoice($quiet)]);
        $this->assertSame([['autopay', 'completed', 44.21, 0.0]], $this->attempts($this->corner));
        $this->assertNull(DB::table('billing_payments')->where('billing_invoice_id', $this->corner)->value('created_by'));
        $this->assertSame(0, DB::table('billing_payments')->whereIn('billing_invoice_id', [$this->zeta, $older])->count());

        // The next hours charge nothing more.
        $at('2026-12-15 11:05:00');
        $task();
        $this->assertCount(1, $this->square['createPayment']);
    }

    public function test_a_failed_automatic_charge_is_not_repeated_and_unfinished_payments_are_finished_by_the_schedule(): void
    {
        config(['billing.autopay' => true]);
        $task = new ChargeWeeklyInvoices;
        AutoPay::turnOn(1, 1);
        $this->travelTo(Carbon::parse('2026-12-15 10:05:00', 'America/New_York'));

        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $task();
        $task();
        $this->assertCount(1, $this->square['createPayment']);
        $this->assertSame([['open', 0.0, 0.0], [['autopay', 'failed', 34.21, 10.0]], 10.0], [$this->invoice($this->corner), $this->attempts($this->corner), $this->balance(1)]);

        // A payment by hand that Square had not finished is asked about by the schedule and kept, with AutoPay off as well.
        config(['billing.autopay' => false]);
        $this->card(2);
        $this->fakeSquare(['createPayment' => 'PENDING']);
        $this->assertSame(['processing', 0.0, 9.0], $this->pay($this->zeta, 'manual', 1));
        $this->fakeSquare(['getPayment' => 'COMPLETED']);
        $task();
        $this->assertSame(['paid', 0.0, 9.0], $this->invoice($this->zeta));
        $this->assertCount(0, $this->square['createPayment']);

        // With weekly invoices switched off the schedule does nothing at all.
        $other = $this->invoiceOf(2, '2026-11-30', 30);
        $this->fakeSquare(['createPayment' => 'PENDING']);
        $this->pay($other);
        config(['billing.weekly_invoices' => false]);
        $this->fakeSquare(['getPayment' => 'COMPLETED']);
        $task();
        $this->assertSame([[], 'processing'], [$this->square['getPayment'], $this->invoice($other)[0]]);
    }

    public function test_after_a_bank_holiday_autopay_charges_a_business_day_later(): void
    {
        config(['billing.autopay' => true]);
        $task = new ChargeWeeklyInvoices;
        AutoPay::turnOn(1, 1);
        // The week of January 11, 2027: Monday the 18th is Martin Luther King Jr. Day, so invoices on Tuesday and the charge on Wednesday.
        $invoice = $this->invoiceOf(1, '2027-01-11', 20);

        foreach (['2027-01-19 10:05:00', '2027-01-20 09:05:00'] as $early) {
            $this->travelTo(Carbon::parse($early, 'America/New_York'));
            $task();
        }
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame('open', $this->invoice($invoice)[0]);

        $this->travelTo(Carbon::parse('2027-01-20 10:05:00', 'America/New_York'));
        $task();
        $this->assertSame(['paid', 10.0, 10.0], $this->invoice($invoice));
        // The invoice of the earlier week stays for the pharmacy to pay: only the week that just ended is charged by itself.
        $this->assertSame('open', $this->invoice($this->corner)[0]);
    }
}
