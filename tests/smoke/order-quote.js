// The Cost box of the order forms: what it shows for each answer of the server. Run with: node tests/smoke/order-quote.js
const assert = require('assert');
const OrderQuote = require('../../public/js/order-quote.js');

let checks = 0;
const same = (actual, expected, what) => { assert.deepStrictEqual(actual, expected, what); checks++; };

// Money is a price or nothing: never "$NaN".
same(OrderQuote.money(12), '$12.00', 'a number');
same(OrderQuote.money('17.5'), '$17.50', 'a number as text');
same(OrderQuote.money(0), '$0.00', 'zero is a number the server may send; the box shows it only for an ok answer');
for (const not of [NaN, undefined, null, '', 'abc', Infinity]) {
    same(OrderQuote.money(not), null, `not a price: ${String(not)}`);
}

// A fee and what it is made of.
same(OrderQuote.describe(200, { ok: true, fee: 17.5, pricing: 'table', source: 'Plan Standard: price table',
    lines: [{ label: 'Outside NYC, 12.40 driving miles (up to 50), Same Day', amount: 15 }, { label: 'Refrigerated package', amount: 2.5 }] }),
{ badge: '$17.50', state: 'ok', retry: false, lines: ['Outside NYC, 12.40 driving miles (up to 50), Same Day: $15.00', 'Refrigerated package: $2.50', 'Plan Standard: price table'] }, 'a table price');
same(OrderQuote.describe(200, { ok: true, fee: 22, pricing: 'plan', source: 'Plan Old: area price and service markup', lines: [{ label: 'Plan Old: area price and service markup', amount: 22 }] }).lines,
    ['Plan Old: area price and service markup: $22.00'], 'an older price names its source once');

// What is missing, with a way to try again.
same(OrderQuote.describe(422, { ok: false, missing: ['the driving distance from QA Test Pharmacy 2 to the delivery address (the map service did not answer; try again)'] }),
    { badge: 'Not priced', state: 'missing', retry: true, lines: ['The delivery fee cannot be worked out yet. Missing: the driving distance from QA Test Pharmacy 2 to the delivery address (the map service did not answer; try again).'] }, 'the distance is missing');
same(OrderQuote.describe(422, { ok: false, missing: ['a customer: choose one to see the delivery fee'] }), { badge: '—', state: 'idle', retry: false, lines: ['Choose a customer to see the delivery fee.'] }, 'nobody chosen yet');

// Anything else is not a price either: an ok answer without a number, a server error, no connection.
for (const [status, body] of [[200, { ok: true }], [200, { ok: true, fee: 'NaN' }], [200, null], [500, null], [419, { message: 'expired' }], [0, null], [422, { ok: false }]]) {
    const shown = OrderQuote.describe(status, body);
    same([shown.badge, shown.state, shown.retry], ['Not priced', 'error', true], `status ${status}`);
    assert.ok(!/NaN|\$0\.00/.test(JSON.stringify(shown)), 'no NaN and no $0 in place of a price');
    checks++;
}

// The fields sent.
const field = (value, checked) => ({ value, checked });
const form = { querySelector: (selector) => ({ 'select[name="user"]': field('21'), 'select[name="delivery_time"]': field('2'), 'input[name="fridge"]': field('1', true),
    'input[name="type_driver"]:checked': field('1'), 'input[name="extra_charge_driver"]': field('') })[selector] || null };
same(OrderQuote.fields(form, '77'), { user: '21', delivery_time: '2', fridge: 1, type_driver: '1', extra_charge_driver: 0, order_id: '77' }, 'the fields the fee depends on');

console.log(`order-quote: ${checks} checks passed`);
