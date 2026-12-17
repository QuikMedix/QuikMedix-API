<?php

namespace Tests\Feature\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\FakesSquare;
use Tests\Support\InsertsRows;
use Tests\TestCase;

/**
 * Saving a card for a pharmacy (web) and for a patient (mobile API), and paying a copay with the
 * saved card, with a stand-in for Square. Saving a card makes a customer, charges one dollar to
 * prove the card, stores the card and refunds the dollar.
 */
class SquareCardsTest extends TestCase
{
    use FakesSquare;
    use InsertsRows;

    private const FORM = ['type' => 'card', 'name' => 'Pat Payer', 'address' => '1 Main St, Apt 2, Brooklyn', 'zip' => '11201', 'card' => 'cnon:token'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        config(['app.SQUARE_LOCATION_ID' => 'LOC-1']);
        Redis::shouldReceive('get')->andReturn(null);
        Redis::shouldReceive('setex')->andReturn(true);
        $this->row('users', ['id' => 1, 'email' => 'root@example.test', 'role' => 'superadmin', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 2, 'email' => 'pat@example.test', 'phone' => '(718) 555-0102', 'role' => 'user', 'isactive' => 1, 'isblocked' => 0]);
        $this->row('pharmacys', ['id' => 1, 'name' => 'Corner Pharmacy', 'email' => 'corner@example.test', 'phone' => '(718) 555-0101', 'isactive' => 1, 'isblocked' => 0]);
    }

    private function copayOrder(): void
    {
        $this->row('statuses', ['id' => 2]);
        $this->row('delivery_methods', ['id' => 1]);
        $this->row('delivery_times', ['id' => 1]);
        $this->row('orders', ['id' => 5, 'pharmacy_id' => 1, 'user_id' => 2, 'driver_id' => 1, 'statuse_id' => 2, 'delivery_method_id' => 1, 'delivery_time_id' => 1, 'copay' => 12.29, 'statuse_copay' => 2]);
    }

    private function asAdmin(): static
    {
        return $this->actingAs(User::findOrFail(1));
    }

    private function asPatient(): static
    {
        return $this->actingAs(User::findOrFail(2), 'api');
    }

    public function test_saving_a_pharmacy_card_makes_a_customer_proves_the_card_with_a_dollar_and_refunds_it(): void
    {
        $this->fakeSquare();

        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertOk()->assertViewHas('success', 'Payment Method successfully added!')->assertViewHas('error', '');

        $customer = $this->square['createCustomer'][0];
        $this->assertSame(['Pat', 'Payer', 'corner@example.test', '+17185550101', '1', 'Pharmacy #1'], [$customer->getGivenName(), $customer->getFamilyName(), $customer->getEmailAddress(), $customer->getPhoneNumber(), $customer->getReferenceId(), $customer->getNote()]);
        $address = $customer->getAddress();
        $this->assertSame(['1 Main St', ' Apt 2', ' Brooklyn', 'NY', '11201', 'US'], [$address->getAddressLine1(), $address->getAddressLine2(), $address->getLocality(), $address->getAdministrativeDistrictLevel1(), $address->getPostalCode(), $address->getCountry()]);
        $charge = $this->square['createPayment'][0];
        $this->assertSame(['cnon:token', 'cust_new', 100, 'USD', 'LOC-1', 'Authorization Card'], [$charge->getSourceId(), $charge->getCustomerId(), $charge->getAmountMoney()->getAmount(), $charge->getAmountMoney()->getCurrency(), $charge->getLocationId(), $charge->getNote()]);
        $card = $this->square['createCard'][0];
        $this->assertSame(['pay_123', 'Pat Payer', 'cust_new'], [$card->getSourceId(), $card->getCard()->getCardholderName(), $card->getCard()->getCustomerId()]);
        $refund = $this->square['refundPayment'][0];
        $this->assertSame(['pay_123', 100], [$refund->getPaymentId(), $refund->getAmountMoney()->getAmount()]);
        foreach (['createCustomer', 'createPayment', 'createCard', 'refundPayment'] as $call) {
            $this->assertCount(1, $this->square[$call], $call);
        }
        $this->assertSame(
            ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_new', 'payment_id' => 'pay_123', 'payment_profile_id' => 'card_new', 'card' => '4242'],
            (array) DB::table('payment_pharmacy_accounts')->first(['pharmacy_id', 'type', 'profile_id', 'payment_id', 'payment_profile_id', 'card'])
        );
    }

    public function test_a_pharmacy_that_already_has_a_square_customer_keeps_it(): void
    {
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'bank', 'profile_id' => 'cust_old']);
        $this->fakeSquare();

        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('success', 'Payment Method successfully added!');

        // Square was asked whether it still has the customer, and it has.
        $this->assertSame(['cust_old'], $this->square['retrieveCustomer']);
        $this->assertCount(0, $this->square['createCustomer']);
        $this->assertSame('cust_old', $this->square['createPayment'][0]->getCustomerId());
        $this->assertSame(['card', 'cust_old', 'card_new'], array_values((array) DB::table('payment_pharmacy_accounts')->first(['type', 'profile_id', 'payment_profile_id'])));
        $this->assertSame(1, DB::table('payment_pharmacy_accounts')->count());
    }

    public function test_a_profile_phone_or_email_that_square_refuses_does_not_stop_a_card_from_being_saved(): void
    {
        // The phone and e-mail sent with a new customer are the profile's, not the card form's, and Square checks them harder.
        $badPhone = ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_PHONE_NUMBER', 'detail' => 'Expected phone_number to be a valid phone number', 'field' => 'phone_number'];
        $badEmail = ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_EMAIL_ADDRESS', 'detail' => 'Expected email_address to be a valid email address', 'field' => 'email_address'];
        $sent = fn (): array => array_map(fn ($customer): array => [$customer->getPhoneNumber(), $customer->getEmailAddress()], $this->square['createCustomer']);
        $saved = fn (): array => array_values((array) DB::table('payment_pharmacy_accounts')->first(['profile_id', 'payment_profile_id', 'card']));

        // Square refuses the phone: the customer is made without it, with everything else, and the card is saved.
        $this->fakeSquare(['createCustomer' => fn ($asked) => $asked->getPhoneNumber() === null ? 'cust_new' : [$badPhone]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertOk()->assertViewHas('success', 'Payment Method successfully added!')->assertViewHas('error', '');
        $this->assertSame([['+17185550101', 'corner@example.test'], [null, 'corner@example.test']], $sent());
        $this->assertSame(['Pat', 'Payer', '1', 'Pharmacy #1', '11201'], [$this->square['createCustomer'][1]->getGivenName(), $this->square['createCustomer'][1]->getFamilyName(), $this->square['createCustomer'][1]->getReferenceId(), $this->square['createCustomer'][1]->getNote(), $this->square['createCustomer'][1]->getAddress()->getPostalCode()]);
        $this->assertSame(['cust_new', 'card_new', '4242'], $saved());
        $this->assertCount(1, $this->square['createPayment']);

        // Both refused: both are left out, in one more request.
        DB::table('payment_pharmacy_accounts')->delete();
        $this->fakeSquare(['createCustomer' => fn ($asked) => $asked->getPhoneNumber() === null && $asked->getEmailAddress() === null ? 'cust_new' : [$badPhone, $badEmail]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('success', 'Payment Method successfully added!');
        $this->assertSame([['+17185550101', 'corner@example.test'], [null, null]], $sent());

        // The same for a patient in the app.
        $this->fakeSquare(['createCustomer' => fn ($asked) => $asked->getPhoneNumber() === null ? 'cust_new' : [$badPhone]]);
        $this->asPatient()->postJson('/api/cards/add', self::FORM)->assertOk()->assertExactJson(['message' => 'Payment Method successfully added!']);
        $this->assertSame([['+17185550102', 'pat@example.test'], [null, 'pat@example.test']], $sent());

        // What cannot be a phone number or an e-mail address is not sent in the first place.
        DB::table('payment_pharmacy_accounts')->delete();
        DB::table('pharmacys')->where('id', 1)->update(['phone' => '123-456-7890', 'email' => 'none']);
        $this->fakeSquare();
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('success', 'Payment Method successfully added!');
        $this->assertSame([[null, null]], $sent());
        DB::table('pharmacys')->where('id', 1)->update(['phone' => '(718) 555-0101', 'email' => 'corner@example.test']);

        // Square refuses something else, alone or beside the phone: it is told as Square said it, and not asked again.
        $other = ['category' => 'INVALID_REQUEST_ERROR', 'code' => 'INVALID_VALUE', 'detail' => 'Postal code is not valid', 'field' => 'address.postal_code'];
        foreach ([[$other], [$badPhone, $other]] as $errors) {
            DB::table('payment_pharmacy_accounts')->delete();
            $this->fakeSquare(['createCustomer' => $errors]);
            $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('error', json_encode($errors))->assertViewHas('success', '');
            $this->assertCount(1, $this->square['createCustomer']);
            $this->assertCount(0, $this->square['createPayment']);
            $this->assertSame(0, DB::table('payment_pharmacy_accounts')->count());
        }

        // Square is asked a second time once only, and only when there was something to leave out.
        $this->fakeSquare(['createCustomer' => [$badPhone]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('error', json_encode([$badPhone]));
        $this->assertSame([['+17185550101', 'corner@example.test'], [null, 'corner@example.test']], $sent());
        DB::table('pharmacys')->where('id', 1)->update(['phone' => '']);
        $this->fakeSquare(['createCustomer' => [$badPhone]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('error', json_encode([$badPhone]));
        $this->assertSame([[null, 'corner@example.test']], $sent());
        $this->assertSame(0, DB::table('payment_pharmacy_accounts')->count());
    }

    public function test_a_profile_phone_is_sent_to_square_in_the_form_it_takes_or_not_at_all(): void
    {
        $cases = [
            '(718) 555-0123' => '+17185550123',
            '718.555.0123' => '+17185550123',
            '7185550123' => '+17185550123',
            '1 718 555 0123' => '+17185550123',
            '+1 (718) 555-0123' => '+17185550123',
            ' 718-555-0123 ' => '+17185550123',
            '+998 90 123 45 67' => '+998901234567',
            // Placeholders and mistypings a profile page lets through.
            '' => null,
            '0000000000' => null,
            '1234567890' => null,
            '718-155-0123' => null,
            '555-0123' => null,
            '718 555 01234' => null,
            '2 718 555 0123' => null,
            'none' => null,
            '+1234' => null,
            '+1234567890123456' => null,
        ];
        foreach ($cases as $typed => $expected) {
            $this->assertSame($expected, \App\Support\SquareContact::phone((string) $typed), "phone [$typed]");
        }
        $this->assertNull(\App\Support\SquareContact::phone(null));

        foreach (['pat@example.test' => 'pat@example.test', ' pat@example.test ' => 'pat@example.test', '' => null, 'none' => null, 'pat@' => null, 'pat example@x.test' => null] as $typed => $expected) {
            $this->assertSame($expected, \App\Support\SquareContact::email((string) $typed), "email [$typed]");
        }
        $this->assertNull(\App\Support\SquareContact::email(null));

        // Only a refusal that is about these two fields, and nothing else, is one to try again without them.
        $this->assertSame(['phone'], \App\Support\SquareContact::refused([['code' => 'INVALID_PHONE_NUMBER']]));
        $this->assertSame(['phone'], \App\Support\SquareContact::refused([['code' => 'INVALID_VALUE', 'field' => 'phone_number']]));
        $this->assertSame(['email'], \App\Support\SquareContact::refused([['code' => 'INVALID_EMAIL_ADDRESS', 'field' => 'email_address']]));
        $this->assertSame(['phone', 'email'], \App\Support\SquareContact::refused([['code' => 'INVALID_PHONE_NUMBER'], ['code' => 'INVALID_EMAIL_ADDRESS']]));
        foreach ([[], null, 'nonsense', [['code' => 'CARD_DECLINED']], [['code' => 'INVALID_PHONE_NUMBER'], ['code' => 'UNAUTHORIZED']], [['code' => 'INVALID_VALUE', 'field' => 'address.postal_code']]] as $other) {
            $this->assertSame([], \App\Support\SquareContact::refused($other));
        }
        // Square's client gives its errors as objects.
        $this->assertSame(['phone'], \App\Support\SquareContact::refused([tap(new \Square\Models\Error('INVALID_REQUEST_ERROR', 'INVALID_PHONE_NUMBER'), fn ($error) => $error->setField('phone_number'))]));
    }

    public function test_a_customer_saved_in_squares_other_environment_is_replaced_when_the_card_is_saved_again(): void
    {
        // Saved while the server was set to Square's sandbox; the server is live now and Square does not have them.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_sandbox', 'payment_id' => 'pay_sandbox', 'payment_profile_id' => 'card_sandbox', 'card' => '1111']);
        $this->row('payment_accounts', ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_sandbox_2', 'payment_profile_id' => 'card_sandbox_2', 'card' => '2222']);
        $notFound = [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Customer with ID `cust_sandbox` not found.']];

        $this->fakeSquare(['retrieveCustomer' => $notFound]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('success', 'Payment Method successfully added!')->assertViewHas('error', '');
        $this->assertSame(['cust_sandbox'], $this->square['retrieveCustomer']);
        $this->assertCount(1, $this->square['createCustomer']);
        $this->assertSame('cust_new', $this->square['createPayment'][0]->getCustomerId());
        $this->assertSame('cust_new', $this->square['createCard'][0]->getCard()->getCustomerId());
        $this->assertSame(['card', 'cust_new', 'pay_123', 'card_new', '4242'], array_values((array) DB::table('payment_pharmacy_accounts')->first(['type', 'profile_id', 'payment_id', 'payment_profile_id', 'card'])));
        $this->assertSame(1, DB::table('payment_pharmacy_accounts')->count());

        // The same for a patient in the app.
        $this->fakeSquare(['retrieveCustomer' => $notFound]);
        $this->asPatient()->postJson('/api/cards/add', self::FORM)->assertOk();
        $this->assertSame(['cust_new', 'card_new', '4242'], array_values((array) DB::table('payment_accounts')->first(['profile_id', 'payment_profile_id', 'card'])));

        // A card that the new charge refuses leaves no card of the old customer behind as if it could be charged.
        DB::table('payment_pharmacy_accounts')->update(['profile_id' => 'cust_sandbox', 'payment_profile_id' => 'card_sandbox', 'card' => '1111']);
        $this->fakeSquare(['retrieveCustomer' => $notFound, 'createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('error', '[{"code":"CARD_DECLINED"}]');
        $this->assertSame(['cust_new', null, null], array_values((array) DB::table('payment_pharmacy_accounts')->first(['profile_id', 'payment_profile_id', 'card'])));

        // When Square cannot say whether it has the customer, nothing is replaced and nothing is charged.
        DB::table('payment_pharmacy_accounts')->update(['profile_id' => 'cust_live', 'payment_profile_id' => 'card_live', 'card' => '3333']);
        $this->fakeSquare(['retrieveCustomer' => [['category' => 'AUTHENTICATION_ERROR', 'code' => 'UNAUTHORIZED']]]);
        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('error', '[{"category":"AUTHENTICATION_ERROR","code":"UNAUTHORIZED"}]')->assertViewHas('success', '');
        $this->assertSame([0, 0], [count($this->square['createCustomer']), count($this->square['createPayment'])]);
        $this->assertSame(['cust_live', 'card_live', '3333'], array_values((array) DB::table('payment_pharmacy_accounts')->first(['profile_id', 'payment_profile_id', 'card'])));
    }

    public function test_switching_a_pharmacy_to_a_bank_account_only_needs_the_customer(): void
    {
        $this->fakeSquare();

        $this->asAdmin()->post('/payment-method/1', ['type' => 'bank'] + self::FORM)->assertOk()->assertViewHas('error', '');

        $this->assertCount(1, $this->square['createCustomer']);
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame(['bank', 'cust_new', null], array_values((array) DB::table('payment_pharmacy_accounts')->first(['type', 'profile_id', 'payment_profile_id'])));
    }

    public function test_each_refusal_while_saving_a_pharmacy_card_stops_there_and_is_reported(): void
    {
        $declined = [['code' => 'DECLINED']];
        $cases = [
            'incomplete form' => [[], ['name' => ''], 'All Payment Method input is required.', [0, 0, 0, 0], null],
            'no card token' => [[], ['card' => ''], 'All Payment Method input is required.', [0, 0, 0, 0], null],
            'customer refused' => [['createCustomer' => $declined], [], '[{"code":"DECLINED"}]', [1, 0, 0, 0], null],
            'charge refused' => [['createPayment' => $declined], [], '[{"code":"DECLINED"}]', [1, 1, 0, 0], ['cust_new', null, null]],
            'charge not completed' => [['createPayment' => 'FAILED'], [], 'Payment not completed!', [1, 1, 0, 0], ['cust_new', null, null]],
            'card refused' => [['createCard' => $declined], [], '[{"code":"DECLINED"}]', [1, 1, 1, 0], ['cust_new', 'pay_123', null]],
            'refund refused' => [['refundPayment' => $declined], [], 'Payment Method successfully added, but refund payment not completed. [{"code":"DECLINED"}]', [1, 1, 1, 1], ['cust_new', 'pay_123', 'card_new']],
        ];
        foreach ($cases as $name => [$script, $form, $error, $calls, $stored]) {
            DB::table('payment_pharmacy_accounts')->delete();
            $this->fakeSquare($script);

            $this->asAdmin()->post('/payment-method/1', $form + self::FORM)->assertOk()->assertViewHas('error', $error)->assertViewHas('success', '');

            $this->assertSame($calls, array_map('count', [$this->square['createCustomer'], $this->square['createPayment'], $this->square['createCard'], $this->square['refundPayment']]), $name);
            $row = DB::table('payment_pharmacy_accounts')->first(['profile_id', 'payment_id', 'payment_profile_id']);
            $this->assertSame($stored, $row === null ? null : array_values((array) $row), $name);
        }
    }

    public function test_a_pending_dollar_charge_is_enough_to_save_a_pharmacy_card(): void
    {
        $this->fakeSquare(['createPayment' => 'PENDING']);

        $this->asAdmin()->post('/payment-method/1', self::FORM)->assertViewHas('success', 'Payment Method successfully added!');

        $this->assertSame('card_new', DB::table('payment_pharmacy_accounts')->value('payment_profile_id'));
    }

    public function test_a_patient_saves_a_card_from_the_app(): void
    {
        $this->fakeSquare();

        $this->asPatient()->postJson('/api/cards/add', self::FORM)->assertOk()->assertExactJson(['message' => 'Payment Method successfully added!']);

        $customer = $this->square['createCustomer'][0];
        $this->assertSame(['Pat', 'Payer', 'pat@example.test', '+17185550102', '2', 'User #2'], [$customer->getGivenName(), $customer->getFamilyName(), $customer->getEmailAddress(), $customer->getPhoneNumber(), $customer->getReferenceId(), $customer->getNote()]);
        $this->assertSame(['cnon:token', 'cust_new', 100, 'Authorization Card'], [$this->square['createPayment'][0]->getSourceId(), $this->square['createPayment'][0]->getCustomerId(), $this->square['createPayment'][0]->getAmountMoney()->getAmount(), $this->square['createPayment'][0]->getNote()]);
        $this->assertSame(['pay_123', 100], [$this->square['refundPayment'][0]->getPaymentId(), $this->square['refundPayment'][0]->getAmountMoney()->getAmount()]);
        $this->assertSame(
            ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_new', 'payment_id' => 'pay_123', 'payment_profile_id' => 'card_new', 'card' => '4242'],
            (array) DB::table('payment_accounts')->first(['user_id', 'type', 'profile_id', 'payment_id', 'payment_profile_id', 'card'])
        );
    }

    public function test_each_refusal_while_a_patient_saves_a_card_is_a_400_with_the_reason(): void
    {
        $declined = [['code' => 'DECLINED']];
        $cases = [
            'incomplete form' => [[], ['zip' => ''], 'All card input is required.', null],
            'no card token' => [[], ['card' => ''], 'All card input is required.', null],
            'customer refused' => [['createCustomer' => $declined], [], '[{"code":"DECLINED"}]', null],
            'charge refused' => [['createPayment' => $declined], [], '[{"code":"DECLINED"}]', ['cust_new', null, null]],
            'charge not completed' => [['createPayment' => 'CANCELED'], [], 'Payment not completed!', ['cust_new', null, null]],
            'card refused' => [['createCard' => $declined], [], '[{"code":"DECLINED"}]', ['cust_new', 'pay_123', null]],
            'refund refused' => [['refundPayment' => $declined], [], 'Payment Method successfully added, but refund payment not completed. [{"code":"DECLINED"}]', ['cust_new', 'pay_123', 'card_new']],
        ];
        foreach ($cases as $name => [$script, $form, $message, $stored]) {
            DB::table('payment_accounts')->delete();
            $this->fakeSquare($script);

            $this->asPatient()->postJson('/api/cards/add', $form + self::FORM)->assertStatus(400)->assertExactJson(['message' => $message, 'errors' => 'Bad Request']);

            $row = DB::table('payment_accounts')->first(['profile_id', 'payment_id', 'payment_profile_id']);
            $this->assertSame($stored, $row === null ? null : array_values((array) $row), $name);
        }
    }

    public function test_a_patient_pays_a_copay_with_the_saved_card(): void
    {
        $this->row('payment_accounts', ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2']);
        $this->copayOrder();
        $this->fakeSquare();

        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertOk()->assertExactJson(['message' => 'OK']);

        $charge = $this->square['createPayment'][0];
        $this->assertSame(['card_2', 'cust_2', 1229, 'USD', 'LOC-1', 'Pay Copay #5', true], [$charge->getSourceId(), $charge->getCustomerId(), $charge->getAmountMoney()->getAmount(), $charge->getAmountMoney()->getCurrency(), $charge->getLocationId(), $charge->getNote(), $charge->getAutocomplete()]);
        $this->assertCount(1, $this->square['createPayment']);
        $this->assertSame(3, (int) DB::table('orders')->where('id', 5)->value('statuse_copay'));
        $this->assertSame(['order_id' => 5, 'transaction_id' => 'pay_123', 'type' => 'copay'], (array) DB::table('payments')->first(['order_id', 'transaction_id', 'type']));

        // A copay that is paid is not charged a second time.
        $this->fakeSquare();
        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertForbidden();
        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_a_copay_stays_unpaid_when_square_refuses_or_does_not_complete_the_charge(): void
    {
        $this->row('payment_accounts', ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2']);
        $this->copayOrder();

        $this->fakeSquare(['createPayment' => [['code' => 'DECLINED']]]);
        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertStatus(400)->assertExactJson(['message' => 'Transaction Failed: [{"code":"DECLINED"}]', 'errors' => 'Error']);

        // A card Square does not have (saved in its other environment) is, for the app, a card that is not on file: it asks for one.
        $this->fakeSquare(['createPayment' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND', 'detail' => 'Card on file not found.']]]);
        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertForbidden()->assertExactJson(['message' => 'Card not added', 'errors' => 'Forbidden']);
        $this->assertSame('The saved card is not on file with the payment service any more. Add the card again, then pay.', (new \App\Support\SquareCharge(errors: '[{"code":"CUSTOMER_NOT_FOUND"}]'))->failure());
        // One error of another kind among them, and it is told as Square told it.
        $this->assertSame('[{"code":"NOT_FOUND"},{"code":"CARD_DECLINED"}]', (new \App\Support\SquareCharge(errors: '[{"code":"NOT_FOUND"},{"code":"CARD_DECLINED"}]'))->failure());

        // Pending is not enough for a copay: only a completed or approved charge marks it paid.
        $this->fakeSquare(['createPayment' => 'PENDING']);
        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertStatus(400)->assertExactJson(['message' => 'Payment not completed!', 'errors' => 'Error']);

        $this->assertSame(2, (int) DB::table('orders')->where('id', 5)->value('statuse_copay'));
        $this->assertSame(0, DB::table('payments')->count());
    }

    public function test_a_copay_cannot_be_paid_without_a_saved_card(): void
    {
        $this->copayOrder();
        $this->fakeSquare();

        $this->asPatient()->postJson('/api/orders/copay/pay/5')->assertForbidden()->assertJsonPath('message', 'Card not added');

        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_the_billing_report_shows_each_payments_status_at_square(): void
    {
        $this->row('pharmacy_payments', ['pharmacy_id' => 1, 'amount' => 20, 'transaction_id' => 'pay_abc', 'type' => 'refill']);
        $this->row('pharmacy_payments', ['pharmacy_id' => 1, 'amount' => 30, 'transaction_id' => 'pay_def', 'type' => 'refill']);
        $this->row('pharmacy_payments', ['pharmacy_id' => 1, 'amount' => 40, 'transaction_id' => 'balance', 'type' => 'pay']);
        $this->fakeSquare(['getPayment' => 'COMPLETED']);

        $payments = $this->asAdmin()->get('/reports/billing')->assertOk()->viewData('payments');

        // Newest first; the one paid from the balance is not looked up.
        $this->assertEqualsCanonicalizing(['pay_abc', 'pay_def'], $this->square['getPayment']);
        $this->assertSame([null, 'COMPLETED', 'COMPLETED'], $payments->map(fn ($payment) => $payment->status ?? null)->all());
    }

    public function test_staff_charge_a_copay_to_the_customers_saved_card_at_square(): void
    {
        $this->row('payment_accounts', ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2', 'card' => '4242']);
        $this->row('users', ['id' => 3, 'email' => 'dispatch@example.test', 'role' => 'logist', 'name' => 'Dana', 'last_name' => 'Dispatch', 'isactive' => 1, 'isblocked' => 0]);
        $this->copayOrder();
        $this->fakeSquare();

        // The page names the card by its last four digits and the amount: the co-pay and the 4% this page has always added.
        $page = $this->actingAs(User::findOrFail(3))->get('/pay/copay/5')->assertOk();
        $page->assertSee('Customer\'s card: •••• 4242', false)->assertSee('Charge $12.78 to this card')->assertSee('Co-pay $12.29');

        $this->actingAs(User::findOrFail(3))->post('/pay/copay/5', ['pay' => '1'])->assertOk()->assertSee('window.close()', false);

        $charge = $this->square['createPayment'][0];
        $this->assertSame(['card_2', 'cust_2', 1278, 'USD', 'LOC-1', 'Pay Copay #5', true], [$charge->getSourceId(), $charge->getCustomerId(), $charge->getAmountMoney()->getAmount(), $charge->getAmountMoney()->getCurrency(), $charge->getLocationId(), $charge->getNote(), $charge->getAutocomplete()]);
        $this->assertCount(1, $this->square['createPayment']);
        $this->assertSame(3, (int) DB::table('orders')->where('id', 5)->value('statuse_copay'));
        $this->assertSame(['order_id' => 5, 'transaction_id' => 'pay_123', 'type' => 'copay'], (array) DB::table('payments')->first(['order_id', 'transaction_id', 'type']));
        $this->assertSame(['copay', 'Co-pay charged to the customer\'s saved card from the order page: $12.78.', 3, 'Dana Dispatch', 'dispatch'], array_values((array) DB::table('order_events')->where('order_id', 5)->first(['kind', 'text', 'actor_id', 'actor_name', 'actor_role'])));

        // A co-pay that is paid is not charged a second time.
        $this->fakeSquare();
        $this->actingAs(User::findOrFail(3))->post('/pay/copay/5', ['pay' => '1'])->assertForbidden();
        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_a_copay_stays_unpaid_when_the_charge_from_the_order_page_does_not_go_through(): void
    {
        $this->row('payment_accounts', ['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2', 'card' => '4242']);
        $this->copayOrder();
        $cases = [
            'declined' => [['createPayment' => [['code' => 'CARD_DECLINED']]], 'Transaction Failed: [{"code":"CARD_DECLINED"}]'],
            'pending' => [['createPayment' => 'PENDING'], 'Payment not completed!'],
            'a card Square does not have' => [['createPayment' => [['category' => 'INVALID_REQUEST_ERROR', 'code' => 'NOT_FOUND']]], 'The saved card is not on file with the payment service any more. Add the card again, then pay.'],
        ];
        foreach ($cases as $name => [$script, $error]) {
            $this->fakeSquare($script);
            $this->asAdmin()->post('/pay/copay/5', ['pay' => '1'])->assertOk()->assertViewHas('error', $error)->assertSee('Charge $12.78 to this card');
            $this->assertCount(1, $this->square['createPayment'], $name);
        }

        // While the customer's app (or a second click) is paying the same co-pay, nothing is charged here.
        $this->fakeSquare();
        $held = Cache::lock('pay-copay:5', 120);
        $this->assertTrue($held->get());
        $this->asAdmin()->post('/pay/copay/5', ['pay' => '1'])->assertOk()->assertViewHas('error', 'This copay is already being paid.');
        $held->release();
        $this->assertCount(0, $this->square['createPayment']);

        // No card, a bank account, or a card that was never stored at Square: nothing to charge.
        foreach ([['payment_profile_id' => null], ['type' => 'bank']] as $unusable) {
            DB::table('payment_accounts')->update($unusable + ['type' => 'card', 'payment_profile_id' => 'card_2']);
            $this->asAdmin()->post('/pay/copay/5', ['pay' => '1'])->assertViewHas('error', 'The customer has no card on file. Add the card below, then pay.')->assertSee('The customer has no card on file')->assertDontSee('to this card');
        }
        DB::table('payment_accounts')->delete();
        $this->asAdmin()->post('/pay/copay/5', ['pay' => '1'])->assertViewHas('error', 'The customer has no card on file. Add the card below, then pay.');
        $this->assertCount(0, $this->square['createPayment']);

        $this->assertSame(2, (int) DB::table('orders')->where('id', 5)->value('statuse_copay'));
        $this->assertSame(0, DB::table('payments')->count());
        $this->assertSame(0, DB::table('order_events')->count());

        // Neither the pharmacy's staff nor a driver charge a customer's card.
        DB::table('payment_accounts')->insert(['user_id' => 2, 'type' => 'card', 'profile_id' => 'cust_2', 'payment_profile_id' => 'card_2', 'card' => '4242']);
        foreach (['medic', 'driver', 'user'] as $id => $role) {
            $this->row('users', ['id' => 30 + $id, 'email' => "$role@example.test", 'role' => $role, 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
            $this->actingAs(User::findOrFail(30 + $id))->post('/pay/copay/5', ['pay' => '1'])->assertForbidden();
        }
        $this->assertCount(0, $this->square['createPayment']);
    }

    public function test_staff_save_a_customers_card_through_squares_form_and_no_card_number_reaches_the_server(): void
    {
        $this->copayOrder();
        $this->fakeSquare();

        // The page holds Square's form and no field for a card number, expiry date or security code.
        $page = $this->asAdmin()->get('/pay/copay/5')->assertOk();
        $page->assertSee('https://web.squarecdn.com/v1/square.js', false)->assertSee('id="card-container"', false)->assertSee('name="card" id="card-token"', false);
        foreach (['name="ncard"', 'name="ccv"', 'name="expire"', 'payment.js', 'Authorize'] as $gone) {
            $page->assertDontSee($gone, false);
        }
        config(['app.SQUARE_ENVIRONMENT' => 'sandbox']);
        $this->asAdmin()->get('/pay/copay/5')->assertSee('https://sandbox.web.squarecdn.com/v1/square.js', false);
        $this->asAdmin()->get('/cards')->assertSee('https://sandbox.web.squarecdn.com/v1/square.js', false);
        config(['app.SQUARE_ENVIRONMENT' => 'production']);

        // A card number typed the old way is not taken, sent or stored.
        $this->asAdmin()->post('/pay/copay/5', ['ncard' => '4111 1111 1111 1111', 'name' => 'Pat Payer', 'expire' => '12/2030', 'ccv' => '123', 'address' => '1 Main St', 'zip' => '11201'])
            ->assertOk()->assertViewHas('error', 'All card input is required.')->assertViewHas('success', '');
        foreach (['name', 'address', 'zip', 'card'] as $missing) {
            $this->asAdmin()->post('/pay/copay/5', [$missing => ' '] + self::FORM)->assertViewHas('error', 'All card input is required.');
        }
        $this->assertSame([0, 0], [count($this->square['createCustomer']), count($this->square['createPayment'])]);
        $this->assertSame(0, DB::table('payment_accounts')->count());

        // Square's token saves the card for the customer of the order, by the same steps as in the app.
        $this->asAdmin()->post('/pay/copay/5', self::FORM)->assertOk()->assertViewHas('success', 'Card successfully added!')->assertViewHas('error', '')
            ->assertSee('Customer\'s card: •••• 4242', false)->assertSee('Charge $12.78 to this card');
        $customer = $this->square['createCustomer'][0];
        $this->assertSame(['pat@example.test', '2', 'User #2'], [$customer->getEmailAddress(), $customer->getReferenceId(), $customer->getNote()]);
        $this->assertSame(['cnon:token', 100], [$this->square['createPayment'][0]->getSourceId(), $this->square['createPayment'][0]->getAmountMoney()->getAmount()]);
        $this->assertCount(1, $this->square['refundPayment']);
        $this->assertSame([2, 'card', 'cust_new', 'card_new', '4242'], array_values((array) DB::table('payment_accounts')->first(['user_id', 'type', 'profile_id', 'payment_profile_id', 'card'])));
        // Saving a card charges no co-pay.
        $this->assertSame(2, (int) DB::table('orders')->where('id', 5)->value('statuse_copay'));

        // The card is on file even when only the refund of the confirming dollar failed, and staff are told of the refund.
        $this->fakeSquare(['refundPayment' => [['code' => 'REFUND_DECLINED']]]);
        $this->asAdmin()->post('/pay/copay/5', self::FORM)->assertViewHas('success', 'Card successfully added!')
            ->assertViewHas('error', 'Payment Method successfully added, but refund payment not completed. [{"code":"REFUND_DECLINED"}]');
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->asAdmin()->post('/pay/copay/5', self::FORM)->assertViewHas('success', '')->assertViewHas('error', '[{"code":"CARD_DECLINED"}]');
    }

    public function test_a_staff_members_own_card_is_saved_at_square(): void
    {
        $this->fakeSquare();

        $this->asAdmin()->get('/cards')->assertOk()->assertSee('Add a card')->assertSee('id="card-container"', false)->assertDontSee('name="ncard"', false)->assertDontSee('Card on file');
        $this->asAdmin()->post('/cards', ['ncard' => '4111111111111111', 'name' => 'Root', 'expire' => '12/2030', 'ccv' => '123', 'address' => '1 Main St', 'zip' => '11201'])->assertViewHas('error', 'All card input is required.');
        $this->assertSame(0, DB::table('payment_accounts')->count());

        $this->asAdmin()->post('/cards', self::FORM)->assertOk()->assertViewHas('success', 'Card successfully added!')->assertSee('Card on file: •••• 4242', false)->assertSee('Replace the card');
        $this->assertSame(['root@example.test', '1', 'User #1'], [$this->square['createCustomer'][0]->getEmailAddress(), $this->square['createCustomer'][0]->getReferenceId(), $this->square['createCustomer'][0]->getNote()]);
        $this->assertSame([1, 'card', 'cust_new', 'card_new', '4242'], array_values((array) DB::table('payment_accounts')->first(['user_id', 'type', 'profile_id', 'payment_profile_id', 'card'])));
    }

    public function test_a_staff_member_removes_the_own_card(): void
    {
        $this->fakeSquare();
        $this->asAdmin()->post('/cards', self::FORM)->assertOk()->assertSee('id="remove-card"', false)->assertSee('Remove card');

        $this->asAdmin()->post('/cards', ['remove' => '1'])->assertOk()->assertViewHas('success', 'Card removed. It can no longer be charged.')
            ->assertDontSee('Card on file')->assertDontSee('id="remove-card"', false)->assertSee('Add a card');
        $this->assertSame([['card_new'], 0], [$this->square['disableCard'], DB::table('payment_accounts')->count()]);

        // When Square refuses, the card stays on file.
        $this->asAdmin()->post('/cards', self::FORM)->assertOk();
        $this->fakeSquare(['disableCard' => [['code' => 'INTERNAL_SERVER_ERROR']]]);
        $this->asAdmin()->post('/cards', ['remove' => '1'])->assertOk()->assertViewHas('error', 'The card could not be removed just now. Please try again in a minute.')->assertSee('Card on file: •••• 4242', false);
        $this->assertSame(1, DB::table('payment_accounts')->count());
    }

    public function test_a_pharmacy_removes_its_payment_method_and_autopay_is_switched_off_with_it(): void
    {
        $this->fakeSquare();
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_1', 'card' => '4242']);
        $this->row('users', ['id' => 7, 'email' => 'mia@example.test', 'role' => 'medic', 'pharmacy_id' => 1, 'isactive' => 1, 'isblocked' => 0]);
        $this->row('users', ['id' => 8, 'email' => 'zed@example.test', 'role' => 'medic', 'pharmacy_id' => 2, 'isactive' => 1, 'isblocked' => 0]);
        $this->assertNull(\App\Billing\AutoPay::turnOn(1, 7));
        $own = fn (): static => $this->actingAs(User::findOrFail(7));

        $own()->get('/payment-method/1')->assertOk()->assertSee('Payment Method: Card - XXXX4242')->assertSee('id="remove-payment-method"', false)->assertSee('Remove Payment Method');
        // Another pharmacy's account cannot remove it.
        $this->actingAs(User::findOrFail(8))->post('/payment-method/1', ['remove' => '1'])->assertForbidden();
        $this->assertSame([1, []], [DB::table('payment_pharmacy_accounts')->count(), $this->square['disableCard']]);

        $own()->post('/payment-method/1', ['remove' => '1'])->assertOk()
            ->assertViewHas('success', 'Payment method removed. It can no longer be charged. AutoPay was switched off, since it needs a card on file.')
            ->assertDontSee('Payment Method: Card')->assertDontSee('id="remove-payment-method"', false);
        $this->assertSame([['card_1'], 0, false], [$this->square['disableCard'], DB::table('payment_pharmacy_accounts')->count(), \App\Billing\AutoPay::isOn(1)]);

        // A bank account has nothing at Square to disable.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'bank', 'profile_id' => 'cust_1', 'payment_profile_id' => '', 'card' => '']);
        $own()->get('/payment-method/1')->assertSee('Payment Method: Bank Account')->assertSee('id="remove-payment-method"', false);
        $own()->post('/payment-method/1', ['remove' => '1'])->assertOk()->assertViewHas('success', 'Payment method removed. It can no longer be charged.');
        $this->assertSame([0, 1], [DB::table('payment_pharmacy_accounts')->count(), count($this->square['disableCard'])]);

        // When Square refuses, the card stays on file and nothing else changes.
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_1', 'payment_profile_id' => 'card_2', 'card' => '1111']);
        $this->assertNull(\App\Billing\AutoPay::turnOn(1, 7));
        $this->fakeSquare(['disableCard' => [['code' => 'INTERNAL_SERVER_ERROR']]]);
        $own()->post('/payment-method/1', ['remove' => '1'])->assertOk()->assertViewHas('error', 'The card could not be removed just now. Please try again in a minute.')->assertSee('Payment Method: Card - XXXX1111');
        $this->assertSame([1, true], [DB::table('payment_pharmacy_accounts')->count(), \App\Billing\AutoPay::isOn(1)]);
    }

    public function test_the_refill_window_adds_to_a_pharmacys_balance_from_its_saved_card_at_square(): void
    {
        DB::table('pharmacys')->where('id', 1)->update(['balance' => 10]);
        $this->row('payment_pharmacy_accounts', ['pharmacy_id' => 1, 'type' => 'card', 'profile_id' => 'cust_ph', 'payment_profile_id' => 'card_ph', 'card' => '4242']);

        $this->fakeSquare();
        $this->asAdmin()->post('/payment-method/1/refill', ['pay' => '1', 'amount' => '50.555'])->assertOk()->assertSee('window.close()', false)->assertSee('/billing/1', false);
        $charge = $this->square['createPayment'][0];
        $this->assertSame(['card_ph', 'cust_ph', 5056, 'Refill #1'], [$charge->getSourceId(), $charge->getCustomerId(), $charge->getAmountMoney()->getAmount(), $charge->getNote()]);
        $this->assertSame('60.56', number_format((float) DB::table('pharmacys')->where('id', 1)->value('balance'), 2));
        $this->assertSame([1, '50.56', 'pay_123', 'refill'], [(int) DB::table('pharmacy_payments')->value('pharmacy_id'), number_format((float) DB::table('pharmacy_payments')->value('amount'), 2), DB::table('pharmacy_payments')->value('transaction_id'), DB::table('pharmacy_payments')->value('type')]);

        // A refused charge, an amount under a dollar and a bank account add nothing.
        $this->fakeSquare(['createPayment' => [['code' => 'CARD_DECLINED']]]);
        $this->asAdmin()->post('/payment-method/1/refill', ['pay' => '1', 'amount' => '20'])->assertOk()->assertViewHas('error', '[{"code":"CARD_DECLINED"}]');
        $this->fakeSquare();
        $this->asAdmin()->post('/payment-method/1/refill', ['pay' => '1', 'amount' => '0.5'])->assertViewHas('error', 'Enter a refill amount of at least $1.00.');
        $this->asAdmin()->post('/payment-method/1/refill', ['amount' => '20'])->assertViewHas('error', '');
        DB::table('payment_pharmacy_accounts')->update(['type' => 'bank']);
        $this->asAdmin()->post('/payment-method/1/refill', ['pay' => '1', 'amount' => '20'])->assertViewHas('error', 'PAYMENT METHOD BANK ACCOUNT CAN`T REFILL BALANCE.');
        $this->assertCount(0, $this->square['createPayment']);
        $this->assertSame('60.56', number_format((float) DB::table('pharmacys')->where('id', 1)->value('balance'), 2));
        $this->assertSame(1, DB::table('pharmacy_payments')->count());
    }

    public function test_no_page_charges_through_another_processor_and_no_processor_key_is_kept_in_the_code(): void
    {
        $this->assertNull(config('app.MERCHANT_LOGIN_ID'));
        $this->assertNull(config('app.MERCHANT_TRANSACTION_KEY'));
        foreach (['app/Http/Controllers/PaymentController.php', 'config/app.php', 'composer.json', 'resources/views/card/add.blade.php', 'resources/views/card/pay-copay.blade.php'] as $file) {
            $this->assertStringNotContainsStringIgnoringCase('authorize', (string) preg_replace('/Authorization|authorized/i', '', (string) file_get_contents(base_path($file))), $file);
        }
    }
}
