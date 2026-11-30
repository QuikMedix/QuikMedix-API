// Run: node tests/smoke/route-offer-map.js
// Exercise the Route Offers map with stand-ins for Google Maps and the page.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const read = (name) => fs.readFileSync(path.join(__dirname, '../../public/js', name), 'utf8');

let checks = 0;
const plain = (value) => JSON.parse(JSON.stringify(value === undefined ? null : value));
const same = (actual, expected, what) => { assert.deepStrictEqual(plain(actual), plain(expected), what); checks++; };

// orders: [id, patient, location, pharmacy, pharmacyLocation, ticked]
function page(orders, options = {}) {
  const trace = { maps: [], markers: [], lines: [], scripts: [], fitted: null, formRefreshes: 0, areaDone: null };
  class LatLng { constructor(lat, lng) { this.latitude = lat; this.longitude = lng; } lat() { return this.latitude; } lng() { return this.longitude; } equals(o) { return o.lat() === this.lat() && o.lng() === this.lng(); } }
  class Marker {
    constructor(o) { this.options = o; this.icon = o.icon; this.label = o.label || null; this.listeners = {}; trace.markers.push(this); }
    setIcon(icon) { this.icon = icon; }
    setLabel(label) { this.label = label; }
    addListener(name, fn) { this.listeners[name] = fn; }
  }
  class Polyline { constructor(o) { this.options = o; this.path = o.path; trace.lines.push(this); } setPath(p) { this.path = p; } }
  class Bounds {
    constructor() { this.points = []; }
    extend(p) { this.points.push(p); }
    getNorthEast() { return new LatLng(Math.max(...this.points.map((p) => p.lat)), Math.max(...this.points.map((p) => p.lng))); }
    getSouthWest() { return new LatLng(Math.min(...this.points.map((p) => p.lat)), Math.min(...this.points.map((p) => p.lng))); }
  }
  const google = { maps: {
    LatLng, Marker, Polyline, LatLngBounds: Bounds, Point: class { constructor(x, y) { this.x = x; this.y = y; } }, SymbolPath: { CIRCLE: 'circle' },
    ControlPosition: { TOP_CENTER: 'top' },
    Map: class {
      constructor(element, o) { this.element = element; this.options = o; this.controls = { top: { push() {}, getArray: () => [], removeAt() {} } }; trace.maps.push(this); }
      fitBounds(bounds) { trace.fitted = bounds.points; }
      setCenter(p) { trace.fitted = [p]; }
      setZoom() {}
      addListener() { return { remove() {} }; }
      setOptions() {}
      get() { return ''; }
    },
    // The stand-in area is a box: [south, west, north, east].
    geometry: { poly: { containsLocation: (point, box) => point.lat() >= box[0] && point.lat() <= box[2] && point.lng() >= box[1] && point.lng() <= box[3] } },
  } };
  const listen = () => { const el = { handlers: {}, addEventListener(type, fn) { (el.handlers[type] = el.handlers[type] || []).push(fn); } }; return el; };
  const boxes = orders.map(([id, , , , , checked]) => Object.assign(listen(), { value: String(id), checked: !!checked }));
  const message = { textContent: '', hidden: true };
  const all = listen();
  const elements = { 'offer-map': options.noMap ? null : { id: 'offer-map' }, 'offer-map-message': message, 'offer-all': all };
  const document = {
    getElementById: (id) => elements[id] || null,
    querySelectorAll: () => boxes,
    createElement: () => { const node = { append() {}, addEventListener() {}, setAttribute() {}, hidden: false }; return node; },
    head: { appendChild: (script) => trace.scripts.push(script) },
  };
  const window = {
    document,
    routeOfferPage: { mapsKey: 'key 1', orders: orders.map(([id, patient, location, pharmacy, pharmacyLocation]) => ({ id, patient, name: 'Patient ' + patient, location, pharmacy, pharmacy_name: 'Pharmacy ' + pharmacy, pharmacy_location: pharmacyLocation })) },
    routeOfferForm: { refresh: () => { trace.formRefreshes++; } },
  };
  if (!options.loadLater) { window.google = google; }
  window.window = window;
  const context = vm.createContext(window);
  vm.runInContext(read('route-map-tools.js'), context);
  // The area tool is the shared one; here only its "finished" hand-over matters.
  context.routeMapTools.areaSelector = (map, done) => { trace.areaDone = done; return { destroy() {} }; };
  vm.runInContext(read('route-offer-map.js'), context);
  return { trace, boxes, message, all, context, google };
}

const describe = (marker) => [marker.options.title, marker.icon.fillColor, marker.label && marker.label.text];
const P1 = '40.6500,-73.9500';
const P2 = '40.6600,-73.9600';
// Three patients nearer and farther from pharmacy 1, one order at pharmacy 2, one order without a position.
const orders = [
  [30, 102, '40.7000,-73.9000', 1, P1, false],
  [31, 101, '40.6510,-73.9500', 1, P1, false],
  [32, 103, '40.6700,-73.9300', 1, P1, false],
  [33, 101, '40.6510,-73.9500', 1, P1, false],
  [35, 103, '40.6700,-73.9300', 2, P2, false],
  [36, 104, null, 1, P1, false],
];

// The map shows one pin for each patient with a position and one for each pharmacy; nothing is ticked.
let p = page(orders);
same([p.trace.maps.length, p.trace.maps[0].element.id], [1, 'offer-map'], 'one map in #offer-map');
same(p.trace.markers.map(describe), [
  ['Pharmacy 1', '#19b313', 'P'], ['Pharmacy 2', '#19b313', 'P'],
  ['Patient 101', '#0e46b7', null], ['Patient 102', '#0e46b7', null], ['Patient 103', '#0e46b7', null],
], 'pharmacies in green, waiting stops in blue without a number');
same(p.trace.lines[0].path, [], 'no route line until something is ticked');
same(p.trace.fitted.length, 3, 'the map is fitted to the three mapped stops');
same([p.message.hidden, p.message.textContent], [false, '1 order has no map position and is not on the map. Tick it in the list below.'], 'says what is not on the map');

// Clicking a pin ticks every order of that patient, numbers the stop and draws the line from its pharmacy.
const pin = (title) => p.trace.markers.find((marker) => marker.options.title === title);
pin('Patient 101').listeners.click();
same(p.boxes.map((box) => box.checked), [false, true, false, true, false, false], 'both orders of the patient are ticked');
same(describe(pin('Patient 101')), ['Patient 101', '#c90016', '1'], 'the ticked stop is red and numbered');
same(p.trace.lines[0].path, [{ lat: 40.65, lng: -73.95 }, { lat: 40.651, lng: -73.95 }], 'the line runs from the pharmacy to the stop');
same(p.trace.formRefreshes, 1, 'the form recounts');

// Clicking it again clears it.
pin('Patient 101').listeners.click();
same([p.boxes.some((box) => box.checked), describe(pin('Patient 101')), p.trace.lines[0].path], [false, ['Patient 101', '#0e46b7', null], []], 'a second click clears the stop');

// Drawing an area ticks the stops inside it and leaves the others.
p.trace.areaDone([40.64, -73.96, 40.68, -73.92]);
same(p.boxes.map((box) => box.checked), [false, true, true, true, true, false], 'the two stops inside the area are ticked, the far one and the unmapped one are not');
// Pharmacy 1 has three ticked orders and pharmacy 2 one, so 1 comes first; then the stop nearest pharmacy 2, then the other.
same(p.trace.lines[0].path, [
  { lat: 40.65, lng: -73.95 }, { lat: 40.66, lng: -73.96 }, { lat: 40.651, lng: -73.95 }, { lat: 40.67, lng: -73.93 },
], 'busiest pharmacy first, then the nearest stop each time');
same([describe(pin('Patient 101'))[2], describe(pin('Patient 103'))[2], describe(pin('Patient 102'))[2]], ['1', '2', null], 'stops are numbered in route order');

// A second area adds to what is ticked.
p.trace.areaDone([40.69, -73.91, 40.71, -73.89]);
same([p.boxes[0].checked, describe(pin('Patient 102'))[2]], [true, '3'], 'a second area adds its stop at the end');

// A tick made in the list moves the pin too; the form is not asked to recount itself.
const before = p.trace.formRefreshes;
p.boxes[0].checked = false;
p.boxes[0].handlers.change.forEach((fn) => fn());
same([describe(pin('Patient 102')), p.trace.formRefreshes - before], [['Patient 102', '#0e46b7', null], 0], 'the list drives the map');
p.boxes.forEach((box) => { box.checked = false; });
p.all.handlers.change.forEach((fn) => fn());
same(p.trace.lines[0].path, [], 'clearing everything in the list clears the line');

// Orders ticked when the page opens are drawn at once, and with every order mapped nothing is said.
p = page(orders.slice(0, 5).map((order, index) => order.slice(0, 5).concat(index < 2)));
same([p.trace.lines[0].path.length, p.message.hidden], [3, true], 'ticked orders are drawn on opening');

// Without Google Maps on the page yet, its script is requested with the key and the callback that draws the map.
p = page(orders, { loadLater: true });
same([p.trace.maps.length, p.trace.scripts.length], [0, 1], 'the Maps script is requested once');
assert(p.trace.scripts[0].src.includes('key=key%201') && p.trace.scripts[0].src.includes('libraries=geometry') && p.trace.scripts[0].src.includes('callback=initRouteOfferMap')); checks++;
p.context.google = p.google;
p.context.initRouteOfferMap();
same(p.trace.maps.length, 1, 'the callback draws the map');

// If the script cannot be fetched the page says so and the list keeps working.
p = page(orders, { loadLater: true });
p.trace.scripts[0].onerror();
same([p.message.hidden, p.message.textContent], [false, 'The map could not load. The list below still works: tick the orders there.'], 'a failed load is reported');

// On a view without the map nothing is requested.
p = page(orders, { noMap: true });
same([p.trace.maps.length, p.trace.scripts.length], [0, 0], 'no map element, nothing happens');

console.log('route-offer-map: ' + checks + ' checks passed');
