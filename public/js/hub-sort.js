// Sorting at the hub. Staff scan a package, read the bin, put the package in it and scan the
// bin. A handheld scanner types the code and presses Enter, so one box takes both: a code that
// starts with BIN is the bin for the package scanned before it.
(function () {
    'use strict';

    var form = document.getElementById('hub-sort');
    var box = document.getElementById('hub-sort-code');
    var message = document.getElementById('hub-sort-message');
    if (!form || !box || !message) {
        return;
    }
    var token = form.querySelector('input[name="_token"]');
    var pending = '';

    function say(text, good) {
        message.textContent = text;
        message.className = 'font-size-18 font-weight-bold ' + (good ? 'text-success' : 'text-danger');
    }

    function send(code, bin) {
        return fetch(form.getAttribute('action'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.value : '' },
            body: JSON.stringify({ code: code, bin: bin || null })
        }).then(function (response) {
            return response.json().then(function (answer) { return { ok: response.ok, answer: answer }; });
        });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        var value = box.value.trim();
        box.value = '';
        if (value === '') {
            return;
        }
        var isBin = /^bin/i.test(value);
        if (isBin && pending === '') {
            say('Scan a package first, then its bin.', false);
            return;
        }
        send(isBin ? pending : value, isBin ? value : null).then(function (result) {
            say(result.answer.message || 'That did not work. Scan again.', result.ok);
            if (!isBin) {
                // A package that has a bin waits for the bin's scan; one that has none is forgotten.
                pending = result.ok ? value : '';
                return;
            }
            if (result.ok) {
                pending = '';
                var row = document.querySelector('tr[data-bin="' + result.answer.bin + '"] .hub-sorted-count');
                if (row) {
                    row.textContent = String(Number(row.textContent) + 1);
                }
            }
        }).catch(function () {
            say('The scan did not reach the server. Check the connection and scan again.', false);
        });
        box.focus();
    });
})();
