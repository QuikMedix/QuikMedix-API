// Scanning at the hub: what one scan means and what the page shows for the answer.
const assert = require('assert');
const HubScan = require('../../public/js/hub-scan.js');

let checks = 0;
const same = (actual, expected, what) => { assert.deepStrictEqual(actual, expected, what); checks += 1; };

// Receiving: every scan is a package; a bin is not.
same(HubScan.read('receive', {}, ' 33_1 '), { send: { code: '33_1' } }, 'a package is sent');
same(HubScan.read('receive', {}, 'BIN-A01').send, null, 'a bin is not received');
same(HubScan.read('receive', {}, '   '), { send: null, say: null }, 'nothing scanned, nothing said');

// Sorting: a package, then its bin.
same(HubScan.read('sort', { pending: '' }, '33_1'), { send: { code: '33_1', bin: null }, bin: false }, 'the package asks where it goes');
same(HubScan.read('sort', { pending: '33_1' }, 'bin-a01'), { send: { code: '33_1', bin: 'bin-a01' }, bin: true }, 'the bin confirms the package before it');
same(HubScan.read('sort', { pending: '' }, 'BIN-A01'), { send: null, say: 'Scan a package first, then its bin.' }, 'a bin with no package before it');
same(HubScan.read('sort', { pending: '33_1' }, '34_1').send, { code: '34_1', bin: null }, 'another package takes the place of the one that waited');

// What is shown in large letters.
same(HubScan.show('sort', false, true, { bin: 'A01', shelf: 'Shelf A' }), { big: 'BIN A01', good: true, detail: 'Shelf A' }, 'the bin and its shelf');
same(HubScan.show('sort', false, true, { bin: 'A01', shelf: null, fridge: true, storage: 'Fridge 1' }).detail, 'Refrigerated: Fridge 1', 'a refrigerated package names its storage');
same(HubScan.show('sort', true, true, { bin: 'A01' }), { big: 'IN BIN A01', good: true, detail: 'Scan the next package.' }, 'placed, and ready for the next');
same(HubScan.show('sort', true, false, { bin: 'A01' }).big, 'BIN A01', 'the wrong bin shows the right one');
same(HubScan.show('sort', false, false, { storage: 'Exceptions shelf' }), { big: 'STOP', good: false, detail: 'Put it on Exceptions shelf' }, 'a package with no route');
same(HubScan.show('receive', false, true, { bin: 'B02', next: 'Sort it into bin B02.' }), { big: 'BIN B02', good: true, detail: 'Sort it into bin B02.' }, 'received, with where it goes');
same(HubScan.show('receive', false, true, { next: 'It waits for a route.' }).big, 'RECEIVED', 'received with no route yet');
same(HubScan.show('receive', false, false, {}).big, 'STOP', 'a refused package');

same([HubScan.percent(0, 0), HubScan.percent(1, 3), HubScan.percent(3, 3), HubScan.percent(5, 3)], [0, 33, 100, 100], 'progress in percent');

// Following the other scanners: the server's counts are put on the page.
const cell = () => ({ textContent: '0', hidden: true, style: {} });
const row = { count: cell(), badge: cell(), querySelector(what) { return what === '.hub-sorted-count' ? this.count : this.badge; } };
const parts = { 'hub-progress-sorted': cell(), 'hub-progress-total': cell(), 'hub-progress-bar': cell(), 'hub-progress-stale': cell() };
const page = { querySelector: (what) => (what === 'tr[data-route="7"]' ? row : null), getElementById: (id) => parts[id] };
same(HubScan.apply(page, { sorted: 3, bags: 4, routes: [{ id: 7, bin: 'A01', sorted: 3, bags: 3 }] }), false, 'every route of the server is on the page');
same([row.count.textContent, row.badge.hidden, parts['hub-progress-sorted'].textContent, parts['hub-progress-total'].textContent, parts['hub-progress-bar'].style.width, parts['hub-progress-stale'].hidden],
    ['3', false, '3', '4', '75%', true], 'the counts, the Ready badge and the bar follow');
same(HubScan.apply(page, { sorted: 3, bags: 6, routes: [{ id: 7, bin: 'A01', sorted: 3, bags: 3 }, { id: 8, bin: 'A02', sorted: 0, bags: 2 }] }), true, 'a route made since the page was opened');
same(parts['hub-progress-stale'].hidden, false, 'the page says to open it again');
// A bin added to a route at another scanner: the row is found by the route, and the page says it is behind.
const shown = { getAttribute: () => 'A01' };
const wide = { count: cell(), badge: cell(), querySelector(what) { return what === '.hub-sorted-count' ? this.count : (what === '[data-route-bins]' ? shown : this.badge); } };
const page2 = { querySelector: (what) => (what === 'tr[data-route="7"]' ? wide : null), getElementById: (id) => parts[id] };
same(HubScan.apply(page2, { sorted: 1, bags: 3, routes: [{ id: 7, bin: 'A01', bins: ['A01'], sorted: 1, bags: 3 }] }), false, 'the same bins as on the page');
same(HubScan.apply(page2, { sorted: 1, bags: 3, routes: [{ id: 7, bin: 'A01', bins: ['A01', 'A02'], sorted: 1, bags: 3 }] }), true, 'a bin was added to the route');

console.log(`hub-scan: ${checks} checks passed`);
