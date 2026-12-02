// Run: node tests/smoke/close-tab.js
// The Close button: closes a tab a script opened, otherwise goes back to where the user was.
'use strict';
const assert = require('assert');
const path = require('path');
const closeTab = require(path.join(__dirname, '../../public/js/close-tab.js'));

let checks = 0;
const same = (actual, expected, what) => { assert.deepStrictEqual(actual, expected, what); checks++; };

function win(options = {}) {
  const store = {};
  const w = {
    closed: false,
    went: null,
    timers: [],
    location: { origin: 'https://app.example.test', pathname: '/drivers/9/packages', assign(url) { w.went = url; } },
    sessionStorage: options.noStorage
      ? { getItem() { throw new Error('blocked'); }, setItem() { throw new Error('blocked'); } }
      : { getItem: key => (key in store ? store[key] : null), setItem(key, value) { store[key] = value; } },
    // A browser closes only a tab a script opened.
    close() { if (options.opened) w.closed = true; },
    setTimeout(run) { w.timers.push(run); },
    store,
  };
  return w;
}
const runTimers = w => w.timers.splice(0).forEach(run => run());

// Reached by scanning on the Hub page: the tab cannot be closed, so Close goes back to the Hub page.
let w = win();
closeTab.remember(w, { referrer: 'https://app.example.test/hub?tab=sort' });
closeTab.leave(w, '/');
same(w.went, null, 'nothing happens before the browser has had its chance to close the tab');
runTimers(w);
same([w.closed, w.went], [false, '/hub?tab=sort'], 'goes back to the page the user came from');

// A reload, or a form sent from the page itself, does not forget where the user came from.
closeTab.remember(w, { referrer: 'https://app.example.test/drivers/9/packages' });
same(w.store.closeTabReturn, '/hub?tab=sort', 'a referrer that is this page changes nothing');
closeTab.remember(w, { referrer: '' });
same(w.store.closeTabReturn, '/hub?tab=sort', 'no referrer changes nothing');

// Another site as the referrer is not a place to go back to.
w = win();
closeTab.remember(w, { referrer: 'https://elsewhere.example/page' });
closeTab.leave(w, '/hub');
runTimers(w);
same(w.went, '/hub', 'the fallback is used when the user came from another site');

// Opened directly, with nothing remembered: the fallback, or the dashboard when none is given.
w = win();
closeTab.leave(w, '/hub');
runTimers(w);
same(w.went, '/hub', 'the fallback is used when nothing is remembered');
w = win();
closeTab.leave(w, '');
runTimers(w);
same(w.went, '/', 'the dashboard when there is no fallback');

// A tab a script opened is closed and goes nowhere.
w = win({ opened: true });
closeTab.remember(w, { referrer: 'https://app.example.test/hub' });
closeTab.leave(w, '/');
runTimers(w);
same([w.closed, w.went], [true, null], 'a tab opened by a script is closed');

// Storage switched off in the browser: no error, and the fallback is used.
w = win({ noStorage: true });
closeTab.remember(w, { referrer: 'https://app.example.test/hub' });
closeTab.leave(w, '/hub');
runTimers(w);
same(w.went, '/hub', 'works without storage');

// The button is found by its attribute, also when the click lands on something inside it.
w = win();
let onClick = null;
const doc = { referrer: 'https://app.example.test/', addEventListener(type, run) { if (type === 'click') onClick = run; } };
closeTab.start(w, doc);
let prevented = 0;
const button = { getAttribute: name => (name === 'data-close-tab' ? '/hub' : null) };
onClick({ target: { closest: () => null }, preventDefault() { prevented++; } });
same([prevented, w.timers.length], [0, 0], 'a click elsewhere does nothing');
onClick({ target: { closest: selector => (selector === '[data-close-tab]' ? button : null) }, preventDefault() { prevented++; } });
runTimers(w);
same([prevented, w.went], [1, '/'], 'the button goes back to the dashboard the user came from');

console.log(`close-tab: ${checks} checks passed`);
