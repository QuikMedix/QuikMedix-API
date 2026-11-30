// Run: node tests/smoke/route-offer-form.js
// Exercise the route offer form's script with a stand-in page.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let checks = 0;
const check = (actual, expected, what) => { assert.deepStrictEqual(actual, expected, what); checks++; };

// Each order is [patient id, ticked]. zones, when given, is the list of [name, rate] to choose the borough or county from.
function page(orders, perStop, zones) {
  const listen = () => { const el = { handlers: {}, addEventListener(type, fn) { el.handlers[type] = fn; } }; return el; };
  const boxes = orders.map(([patient, checked]) => Object.assign(listen(), { checked, getAttribute: () => String(patient) }));
  const rate = { value: String(perStop) };
  const pay = { placeholder: '', getAttribute: () => rate.value, setAttribute: (key, value) => { rate.value = value; } };
  const summary = { textContent: '' };
  const all = Object.assign(listen(), { checked: false });
  const form = { querySelectorAll: () => boxes };
  const elements = { 'offer-form': form, 'offer-pay': pay, 'offer-summary': summary, 'offer-all': all };
  let zone = null;
  let name = null;
  if (zones) {
    const options = zones.map(([title, each]) => ({ getAttribute: (key) => (key === 'data-name' ? title : String(each)) }));
    zone = Object.assign(listen(), { options, selectedIndex: 0 });
    name = { value: zones[0][0] };
    elements['offer-zone'] = zone;
    elements['offer-name'] = name;
  }
  const document = { getElementById: (id) => elements[id] || null };
  const window = {};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/route-offer-form.js'), 'utf8'), { document, window });
  return { boxes, pay, summary, all, zone, name, window };
}

// Two orders for one patient are one stop; the pay shown is the stops at the zone rate.
let p = page([[101, true], [101, true], [102, true], [103, false]], 3.75);
check([p.summary.textContent, p.pay.placeholder, p.all.checked], ['2 stops ticked (3 orders), $7.50 at the zone rate.', '7.50', false], 'counts stops, not orders');

// Ticking one more order updates the count and the pay.
p.boxes[3].checked = true;
p.boxes[3].handlers.change();
check([p.summary.textContent, p.pay.placeholder, p.all.checked], ['3 stops ticked (4 orders), $11.25 at the zone rate.', '11.25', true], 'follows a tick');

// The box in the heading clears and ticks every order.
p.all.checked = false;
p.all.handlers.change();
check([p.boxes.map((box) => box.checked), p.summary.textContent, p.pay.placeholder], [[false, false, false, false], '0 stops ticked (0 orders), $0.00 at the zone rate.', '0.00'], 'clears every order');
p.all.checked = true;
p.all.handlers.change();
check([p.boxes.every((box) => box.checked), p.pay.placeholder], [true, '11.25'], 'ticks every order');

// One order is one stop, in the singular.
p = page([[101, true]], 4);
check(p.summary.textContent, '1 stop ticked (1 order), $4.00 at the zone rate.', 'singular');

// Choosing another borough or county changes the rate and the suggested name.
p = page([[101, true], [102, true]], 3.75, [['Brooklyn', 3.75], ['Bergen County', 5]]);
check([p.name.value, p.pay.placeholder], ['Brooklyn', '7.50'], 'starts on the first zone');
p.zone.selectedIndex = 1;
p.zone.handlers.change();
check([p.name.value, p.pay.placeholder, p.summary.textContent], ['Bergen County', '10.00', '2 stops ticked (2 orders), $10.00 at the zone rate.'], 'follows the zone chosen');

// A name that was typed is kept when the zone changes; the rate still follows.
p.name.value = 'Morning run';
p.zone.selectedIndex = 0;
p.zone.handlers.change();
check([p.name.value, p.pay.placeholder], ['Morning run', '7.50'], 'keeps a typed name');

// The map ticks orders itself and asks the form to recount.
p = page([[101, false], [102, false]], 3.75);
p.boxes[0].checked = true;
p.window.routeOfferForm.refresh();
check(p.summary.textContent, '1 stop ticked (1 order), $3.75 at the zone rate.', 'recounts when asked');

// On a page without the form the script does nothing.
const bare = {};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/route-offer-form.js'), 'utf8'), { document: { getElementById: () => null }, window: bare });
check(bare.routeOfferForm, undefined, 'nothing is set up without the form');

console.log('route-offer-form: ' + checks + ' checks passed');
