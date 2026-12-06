// Scanning at the hub: receiving packages and sorting them into bins. A handheld scanner types
// a code and presses Enter, so one box takes every scan and nothing has to be clicked.
//
// Receiving: every scan is a package. Sorting: a package, then the bin it was put in; a code
// that starts with BIN is the bin for the package scanned before it. After the bin is checked
// the page is ready for the next package.
(function (root, factory) {
    'use strict';
    var api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else {
        root.HubScan = api;
        if (root.document) {
            api.start(root.document, root);
        }
    }
})(typeof self !== 'undefined' ? self : this, function () {
    'use strict';

    // What one scan means. state.pending is the package that waits for its bin.
    // Answers what to send, or what to say when nothing is sent.
    function read(mode, state, value) {
        var code = String(value || '').trim();
        if (code === '') {
            return { send: null, say: null };
        }
        var isBin = /^bin/i.test(code);
        if (mode === 'receive') {
            return isBin ? { send: null, say: 'That is a bin. Scan a package.' } : { send: { code: code } };
        }
        if (isBin && !state.pending) {
            return { send: null, say: 'Scan a package first, then its bin.' };
        }
        return isBin ? { send: { code: state.pending, bin: code }, bin: true } : { send: { code: code, bin: null }, bin: false };
    }

    // What the page shows in large letters after an answer, and whether it went well.
    function show(mode, wasBin, ok, answer) {
        answer = answer || {};
        var where = answer.bin ? 'BIN ' + answer.bin : '';
        if (!ok) {
            return { big: answer.bin ? where : 'STOP', good: false, detail: answer.storage ? 'Put it on ' + answer.storage : (answer.shelf || '') };
        }
        if (mode === 'receive') {
            return { big: answer.bin ? where : (answer.storage ? answer.storage.toUpperCase() : 'RECEIVED'), good: true, detail: answer.next || '' };
        }
        if (wasBin) {
            return { big: 'IN ' + where, good: true, detail: 'Scan the next package.' };
        }
        return { big: where, good: true, detail: [answer.shelf, answer.fridge ? 'Refrigerated' + (answer.storage ? ': ' + answer.storage : '') : null].filter(Boolean).join(' · ') };
    }

    // How far the sorting is, as a whole number of percent.
    function percent(sorted, total) {
        return total > 0 ? Math.min(100, Math.round(sorted * 100 / total)) : 0;
    }

    function start(document, window) {
        var form = document.getElementById('hub-scan');
        var box = document.getElementById('hub-scan-code');
        var big = document.getElementById('hub-scan-big');
        var message = document.getElementById('hub-scan-message');
        if (!form || !box || !big || !message) {
            return;
        }
        var mode = form.getAttribute('data-mode') === 'receive' ? 'receive' : 'sort';
        var token = form.querySelector('input[name="_token"]');
        var state = { pending: '' };
        var audio = null;

        // A short high tone for a good scan, two low ones for a refused one.
        function beep(good) {
            try {
                var Context = window.AudioContext || window.webkitAudioContext;
                if (!Context) { return; }
                audio = audio || new Context();
                [0].concat(good ? [] : [0.18]).forEach(function (at) {
                    var tone = audio.createOscillator();
                    var gain = audio.createGain();
                    tone.frequency.value = good ? 880 : 220;
                    gain.gain.value = 0.15;
                    tone.connect(gain);
                    gain.connect(audio.destination);
                    tone.start(audio.currentTime + at);
                    tone.stop(audio.currentTime + at + (good ? 0.12 : 0.14));
                });
            } catch (error) { /* no sound on this device */ }
        }

        function say(shown, text) {
            big.textContent = shown.big || ' ';
            big.className = 'hub-big ' + (shown.good ? 'hub-good' : 'hub-bad');
            message.textContent = [text, shown.detail].filter(Boolean).join(' ');
            message.className = 'font-size-18 font-weight-bold mt-2 ' + (shown.good ? 'text-success' : 'text-danger');
            beep(shown.good);
        }

        function progress(answer) {
            // The route's row: a route may have more than one bin, so the row is found by the route.
            var row = (answer.route_id && document.querySelector('tr[data-route="' + answer.route_id + '"]')) || document.querySelector('tr[data-bin="' + answer.bin + '"]');
            if (row && !answer.duplicate) {
                var count = row.querySelector('.hub-sorted-count');
                count.textContent = String(Number(count.textContent) + 1);
                if (Number(count.textContent) >= Number(row.getAttribute('data-bags'))) {
                    row.querySelector('.hub-ready-badge').hidden = false;
                }
                var sorted = document.getElementById('hub-progress-sorted');
                var total = document.getElementById('hub-progress-total');
                var bar = document.getElementById('hub-progress-bar');
                if (sorted && total && bar) {
                    sorted.textContent = String(Number(sorted.textContent) + 1);
                    bar.style.width = percent(Number(sorted.textContent), Number(total.textContent)) + '%';
                }
            }
        }

        // What everyone at the table has sorted, read again every few seconds: the counts on this
        // page follow the other scanners too, and a route added in Dispatch is noticed.
        function follow() {
            var url = form.getAttribute('data-progress-url');
            if (mode !== 'sort' || !url) { return; }
            fetch(url, { headers: { 'Accept': 'application/json' } }).then(function (response) {
                return response.ok ? response.json() : null;
            }).then(function (now) {
                if (!now) { return; }
                apply(document, now);
            }).catch(function () { /* the next round tries again */ });
        }
        if (window.setInterval) { window.setInterval(follow, 8000); }

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var step = read(mode, state, box.value);
            box.value = '';
            box.focus();
            if (!step.send) {
                if (step.say) { say({ big: 'STOP', good: false }, step.say); }
                return;
            }
            fetch(form.getAttribute('action'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.value : '' },
                body: JSON.stringify(step.send)
            }).then(function (response) {
                return response.json().then(function (answer) { return { ok: response.ok, answer: answer }; });
            }).then(function (result) {
                say(show(mode, step.bin, result.ok, result.answer), result.answer.message || 'That did not work. Scan again.');
                if (mode === 'sort') {
                    if (!step.bin) {
                        // A package that has a bin waits for the bin's scan; one that has none is forgotten.
                        state.pending = result.ok ? step.send.code : '';
                    } else if (result.ok) {
                        state.pending = '';
                        progress(result.answer);
                    }
                }
            }).catch(function () {
                say({ big: 'STOP', good: false }, 'The scan did not reach the server. Check the connection and scan again.');
            });
        });
        // The box keeps the cursor, so the next scan lands in it whatever was touched.
        document.addEventListener('click', function (event) {
            if (!/^(INPUT|SELECT|TEXTAREA|A|BUTTON)$/.test(event.target.tagName)) { box.focus(); }
        });
    }

    // Puts the server's counts on the page. Answers whether a route is on the page that the
    // server no longer lists, or the other way round: the page then asks to be opened again.
    function apply(document, now) {
        var stale = false;
        (now.routes || []).forEach(function (route) {
            var row = document.querySelector('tr[data-route="' + route.id + '"]');
            if (!row) { stale = true; return; }
            // A bin added to the route at another scanner is not on this page yet.
            var shown = row.querySelector('[data-route-bins]');
            if (shown && route.bins && shown.getAttribute('data-route-bins') !== route.bins.join(',')) { stale = true; }
            row.querySelector('.hub-sorted-count').textContent = String(route.sorted);
            row.querySelector('.hub-ready-badge').hidden = !(route.bags > 0 && route.sorted >= route.bags);
        });
        var sorted = document.getElementById('hub-progress-sorted');
        var total = document.getElementById('hub-progress-total');
        var bar = document.getElementById('hub-progress-bar');
        if (sorted && total && bar) {
            sorted.textContent = String(now.sorted);
            total.textContent = String(now.bags);
            bar.style.width = percent(now.sorted, now.bags) + '%';
        }
        var note = document.getElementById('hub-progress-stale');
        if (note) { note.hidden = !stale; }
        return stale;
    }

    return { read: read, show: show, percent: percent, apply: apply, start: start };
});
