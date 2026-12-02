// Run: node tests/smoke/route-builder.js
// What a drawing on the Create Routes map selects, and what the selection adds up to.
'use strict';
const assert = require('assert');
const path = require('path');
const core = require(path.join(__dirname, '../../public/js/route-builder.js'));

let checks = 0;
const same = (actual, expected, what) => { assert.deepStrictEqual(JSON.parse(JSON.stringify(actual)), expected, what); checks++; };

// A pharmacy at (40.65,-73.95) with three packages: ASAP, same day, next day. A package ready at
// the hub for a patient to the north, one already in another route, and one without a position.
const order = (id, values) => Object.assign({ id, service_id: 1, service: 'Next day', today: false, at: 'pharmacy', pharmacy: 1, patient: 100 + id, name: 'Patient ' + id, location: null, bags: 1, fridge: false, assignment: 'unassigned' }, values);
const data = () => ({
  hubs: [{ id: 1, name: 'Hub', location: '40.64,-73.94' }],
  pharmacies: [{ id: 1, name: 'Corner Pharmacy', location: '40.65,-73.95', packages: [1, 2, 3, 6, 7] }],
  orders: [
    order(1, { service_id: 3, service: 'ASAP', today: true, location: '40.70,-73.95' }),
    order(2, { service_id: 2, service: 'Same day', today: true, location: '40.652,-73.951', bags: 2 }),
    order(3, { location: '40.653,-73.952' }),
    order(4, { at: 'hub', location: '40.80,-73.95' }),
    order(5, { at: 'hub', location: '40.651,-73.949', patient: 102 }),
    order(6, { assignment: 'offered', held_by: 'Route BK-01', location: '40.6505,-73.9505' }),
    order(7, { service_id: 2, service: 'Same day', today: true }),
  ],
});
// A box around the pharmacy and the two nearby patients; the ASAP patient and the hub patient to the north are outside it.
const box = [{ lat: 40.64, lng: -73.96 }, { lat: 40.64, lng: -73.94 }, { lat: 40.66, lng: -73.94 }, { lat: 40.66, lng: -73.96 }];

same(core.point('40.65,-73.95'), { lat: 40.65, lng: -73.95 }, 'a position is read');
same([core.point(''), core.point(null), core.point('x,y'), core.point('40.65')], [null, null, null, null], 'what is not a position is not one');
same([core.inside({ lat: 40.65, lng: -73.95 }, box), core.inside({ lat: 40.70, lng: -73.95 }, box)], [true, false], 'inside and outside a boundary');

let state = core.create(data());
// Drawing around the pharmacy takes every package of it that can still be chosen, and the hub package for a patient inside.
same(core.addArea(state, box), [1, 2, 3, 5, 7], 'the drawing selects the pharmacy\'s packages and the hub package inside it');
let total = core.summary(state);
// One pharmacy visit is one pickup stop; its four packages are four packages, five bags to scan.
same([total.pickupStops, total.packages, total.bags], [1, 5, 6], 'stops and packages are counted apart');
// Deliveries: the ASAP patient, the same-day patient (who also gets the hub package), the same-day patient without a position. The next-day package rides to the hub.
same([total.deliveryStops, total.toHub], [3, 1], 'next-day packages from the pharmacy are not delivered by this route');
same(total.outside, [1], 'the ASAP delivery outside the drawing is named');
same(total.services, { ASAP: 1, 'Same day': 2, 'Next day': 2 }, 'packages by service level');
same(6 in state.selected, false, 'an order already in a route is not selected again');

// Manual add and remove.
same(core.toggle(state, [3]), true, 'a package is unticked by hand');
same(core.summary(state).ids, [1, 2, 5, 7], 'it left the route');
same(core.toggle(state, [4], true), true, 'a hub package outside the drawing is added by hand');
same(core.summary(state).outside, [1, 4], 'and counts as outside the drawing');
same(core.toggle(state, [6]), false, 'an order held by another route cannot be ticked');
same(core.toggle(state, [1, 2]), true, 'clicking a place with ticked orders unticks them all');
same(core.summary(state).ids, [4, 5, 7], 'both are off');
same(core.toggle(state, [1, 4]), true, 'clicking a place with a ticked and an unticked order ticks both');
same(core.summary(state).ids, [1, 4, 5, 7], 'both are on');

// Undo goes back one step at a time, the drawing itself last; then there is nothing to undo.
core.undo(state);
same(core.summary(state).ids, [4, 5, 7], 'the last step is undone');
core.undo(state); core.undo(state); core.undo(state);
same([core.summary(state).ids, state.areas.length], [[1, 2, 3, 5, 7], 1], 'back to what the drawing selected');
core.undo(state);
same([core.summary(state).ids, state.areas.length, core.undo(state)], [[], 0, false], 'the drawing is undone, and nothing is left to undo');

// Clear empties the route and can itself be undone.
core.addArea(state, box);
same([core.clear(state), core.summary(state).packages, state.areas.length], [true, 0, 0], 'clear removes the selection and the drawings');
same(core.clear(state), false, 'clearing nothing does nothing');
core.undo(state);
same(core.summary(state).packages, 5, 'clear is undone');

// A boundary of two corners is no boundary; one that holds nothing selects nothing.
state = core.create(data());
same([core.addArea(state, box.slice(0, 2)), state.areas.length], [[], 0], 'two corners select nothing');
same(core.addArea(state, [{ lat: 10, lng: 10 }, { lat: 10, lng: 11 }, { lat: 11, lng: 11 }]), [], 'an empty area selects nothing');

// A drawing around a same-day delivery, away from the pharmacy, takes the package: its pickup comes with it.
state = core.create(data());
same(core.addArea(state, [{ lat: 40.69, lng: -73.96 }, { lat: 40.69, lng: -73.94 }, { lat: 40.71, lng: -73.94 }, { lat: 40.71, lng: -73.96 }]), [1], 'the ASAP package is selected through its delivery');
total = core.summary(state);
same([total.pickupStops, total.deliveryStops, total.outside], [1, 1, []], 'with its pharmacy as the pickup stop');
// A next-day package still at its pharmacy is not selected through its patient: it is not delivered today.
same(core.idsInArea(state, [{ lat: 40.6525, lng: -73.9525 }, { lat: 40.6525, lng: -73.9515 }, { lat: 40.6535, lng: -73.9515 }, { lat: 40.6535, lng: -73.9525 }]), [], 'a next-day patient is not a stop today');

// Without a hub every package collected is delivered by the route.
const noHub = data();
noHub.hubs = [];
state = core.create(noHub);
core.addArea(state, box);
total = core.summary(state);
same([total.toHub, total.deliveryStops], [0, 4], 'without a hub the next-day package is delivered too');

console.log(`route-builder: ${checks} checks passed`);
