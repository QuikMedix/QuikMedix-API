// Run: node tests/smoke/hub-sort.js
// Exercise the hub sorting box with a stand-in page and server.
'use strict';
const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

let checks = 0;
const same = (actual, expected, what) => { assert.deepStrictEqual(JSON.parse(JSON.stringify(actual)), expected, what); checks++; };

function page(answers) {
  const sent = [];
  const box = { value: '', focus() {} };
  const message = { textContent: '', className: '' };
  const count = { textContent: '3' };
  let submit = null;
  const form = {
    getAttribute: () => '/hub/sort',
    querySelector: () => ({ value: 'csrf-1' }),
    addEventListener: (type, fn) => { submit = fn; },
  };
  const elements = { 'hub-sort': form, 'hub-sort-code': box, 'hub-sort-message': message };
  const document = { getElementById: (id) => elements[id] || null, querySelector: (selector) => (selector.includes('"A01"') ? count : null) };
  const fetch = (url, options) => {
    sent.push([url, options.headers['X-CSRF-TOKEN'], JSON.parse(options.body)]);
    const next = answers.shift();
    return next === 'offline' ? Promise.reject(new Error('offline')) : Promise.resolve({ ok: next[0], json: () => Promise.resolve(next[1]) });
  };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js/hub-sort.js'), 'utf8'), { document, fetch, JSON, Number, String, Promise });
  const scan = async (value) => { box.value = value; submit({ preventDefault() {} }); await new Promise((resolve) => setImmediate(resolve)); };
  return { sent, box, message, count, scan };
}

(async () => {
  // A package, then its bin: the first scan asks where it goes, the second confirms it and counts it.
  let p = page([[true, { message: 'Put order #30 in bin A01 (route Brooklyn), then scan the bin.', bin: 'A01' }], [true, { message: 'Order #30, bag 1, is in bin A01.', bin: 'A01' }]]);
  await p.scan(' 30_1 ');
  same([p.sent[0], p.message.textContent, p.message.className.includes('text-success'), p.box.value], [['/hub/sort', 'csrf-1', { code: '30_1', bin: null }], 'Put order #30 in bin A01 (route Brooklyn), then scan the bin.', true, ''], 'asks where the package goes');
  await p.scan('BIN-A01');
  same([p.sent[1][2], p.message.textContent, p.count.textContent], [{ code: '30_1', bin: 'BIN-A01' }, 'Order #30, bag 1, is in bin A01.', '4'], 'the bin scan goes with the package before it');

  // The wrong bin is refused in red and the package still waits for the right one.
  p = page([[true, { message: 'Put it in A01', bin: 'A01' }], [false, { message: 'Wrong bin. Order #30 belongs in bin A01 (route Brooklyn), not in B02.' }], [true, { message: 'ok', bin: 'A01' }]]);
  await p.scan('30_1');
  await p.scan('bin-b02');
  same([p.message.textContent, p.message.className.includes('text-danger'), p.count.textContent], ['Wrong bin. Order #30 belongs in bin A01 (route Brooklyn), not in B02.', true, '3'], 'wrong bin');
  await p.scan('BIN-A01');
  same([p.sent[2][2], p.count.textContent], [{ code: '30_1', bin: 'BIN-A01' }, '4'], 'the right bin still works afterwards');

  // A bin scanned with no package before it asks for the package and sends nothing.
  p = page([]);
  await p.scan('BIN-A01');
  same([p.sent.length, p.message.textContent], [0, 'Scan a package first, then its bin.'], 'bin first');

  // A package that is in no route is not remembered: the next bin scan has nothing to go with.
  p = page([[false, { message: 'Order #99 is not in a route that loads at the hub yet.' }]]);
  await p.scan('99_1');
  await p.scan('BIN-A01');
  same([p.sent.length, p.message.textContent], [1, 'Scan a package first, then its bin.'], 'unknown package');

  // An empty box sends nothing; a lost connection says so.
  p = page(['offline']);
  await p.scan('   ');
  same(p.sent.length, 0, 'empty');
  await p.scan('30_1');
  same(p.message.textContent, 'The scan did not reach the server. Check the connection and scan again.', 'offline');

  console.log('hub-sort: ' + checks + ' checks passed');
})();
