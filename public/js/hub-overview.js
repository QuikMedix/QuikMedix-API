// The hub's overview keeps its numbers current: it asks for them again every 30 seconds and
// when the page is looked at again.
(function () {
    'use strict';

    var board = document.getElementById('hub-counts');
    var note = document.getElementById('hub-refreshed');
    if (!board) {
        return;
    }

    function refresh() {
        fetch(board.getAttribute('data-counts-url'), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (response) { return response.ok ? response.json() : Promise.reject(); })
            .then(function (counts) {
                Object.keys(counts).forEach(function (key) {
                    var number = board.querySelector('[data-count="' + key + '"]');
                    var tile = board.querySelector('[data-tile="' + key + '"]');
                    if (!number || !tile) { return; }
                    number.textContent = counts[key] === null ? '—' : String(counts[key]);
                    tile.classList.toggle('hub-alert', tile.getAttribute('data-alerts') === '1' && Number(counts[key]) > 0);
                });
                if (note) {
                    note.textContent = 'Refreshed at ' + new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
                }
            })
            .catch(function () {
                if (note) { note.textContent = 'Could not refresh. The numbers may be old.'; }
            });
    }

    setInterval(refresh, 30000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) { refresh(); }
    });
})();
