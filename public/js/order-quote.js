/*
 * The Cost box of the order forms. The fee is asked of the server, which works it out the same
 * way it prices the saved order; this file only shows the answer. When the fee cannot be worked
 * out it says what is missing and offers to try again. It never shows $0 or "NaN" for a price.
 */
(function (root) {
    'use strict';

    // "$12.00" for a number, null for anything that is not a price.
    function money(amount) {
        var number = typeof amount === 'number' ? amount : parseFloat(amount);
        return isFinite(number) ? '$' + number.toFixed(2) : null;
    }

    // What the box shows for an answer: the badge, the lines under it, and whether to offer a retry.
    //   status: the HTTP status, or 0 when the request did not get through
    //   body:   the parsed answer, or null
    function describe(status, body) {
        if (status === 200 && body && body.ok === true && money(body.fee) !== null) {
            var lines = (body.lines || []).map(function (line) {
                return line.label + (money(line.amount) === null ? '' : ': ' + money(line.amount));
            });
            if (body.pricing === 'table' && body.source) { lines.push(body.source); }
            return { badge: money(body.fee), state: 'ok', lines: lines, retry: false };
        }
        if (status === 422 && body && body.missing && body.missing.length) {
            var choose = body.missing.length === 1 && /^a customer/.test(body.missing[0]);
            return {
                badge: choose ? '—' : 'Not priced',
                state: choose ? 'idle' : 'missing',
                lines: choose ? ['Choose a customer to see the delivery fee.'] : ['The delivery fee cannot be worked out yet. Missing: ' + body.missing.join('; ') + '.'],
                retry: !choose
            };
        }
        return { badge: 'Not priced', state: 'error', lines: ['The delivery fee could not be fetched' + (status ? ' (the server answered ' + status + ')' : '') + '. Try again.'], retry: true };
    }

    // The fields of the form the fee depends on.
    function fields(form, orderId) {
        function value(selector) { var field = form.querySelector(selector); return field ? field.value : ''; }
        var fridge = form.querySelector('input[name="fridge"]');
        var driver = form.querySelector('input[name="type_driver"]:checked');
        return {
            user: value('select[name="user"]'), delivery_time: value('select[name="delivery_time"]'), fridge: fridge && fridge.checked ? 1 : 0,
            type_driver: driver ? driver.value : 1, extra_charge_driver: value('input[name="extra_charge_driver"]') || 0, order_id: orderId || ''
        };
    }

    function start(document, window, options) {
        var badge = document.getElementById('tariff');
        var detail = document.getElementById('tariff-detail');
        var retry = document.getElementById('tariff-retry');
        var form = badge ? badge.closest('form') || document : null;
        if (!badge || !detail || !options || !options.url) { return null; }
        var latest = 0;

        function show(shown) {
            badge.textContent = shown.badge;
            badge.setAttribute('data-state', shown.state);
            detail.textContent = '';
            shown.lines.forEach(function (line) {
                var row = document.createElement('div');
                row.textContent = line;
                detail.appendChild(row);
            });
            if (retry) { retry.hidden = !shown.retry; }
        }

        function ask() {
            var sent = fields(form, options.orderId);
            var mine = ++latest;
            if (!sent.user) { show(describe(422, { missing: ['a customer: choose one to see the delivery fee'] })); return; }
            badge.textContent = '…';
            badge.setAttribute('data-state', 'wait');
            var token = document.querySelector('input[name="_token"]');
            window.fetch(options.url, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.value : '', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(sent)
            }).then(function (response) {
                return response.json().catch(function () { return null; }).then(function (body) { return [response.status, body]; });
            }).catch(function () {
                return [0, null];
            }).then(function (answer) {
                // An older answer does not overwrite a newer question.
                if (mine === latest) { show(describe(answer[0], answer[1])); }
            });
        }

        var timer = null;
        function soon() { window.clearTimeout(timer); timer = window.setTimeout(ask, 200); }
        ['select[name="user"]', 'select[name="delivery_time"]', 'input[name="fridge"]', 'input[name="type_driver"]', 'input[name="extra_charge_driver"]'].forEach(function (selector) {
            // The customer picker announces its change through jQuery, which a plain listener does not hear.
            if (window.jQuery) { window.jQuery(form).find(selector).on('change', soon); return; }
            Array.prototype.forEach.call(form.querySelectorAll(selector), function (field) {
                field.addEventListener('change', soon);
            });
        });
        if (retry) { retry.addEventListener('click', ask); }
        ask();
        return { ask: ask };
    }

    var api = { money: money, describe: describe, fields: fields, start: start };
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
    root.OrderQuote = api;
}(typeof window !== 'undefined' ? window : globalThis));
