// The route offer form: counts the stops ticked, shows what the route would pay at the zone's
// rate, and ticks or clears every order at once. Two orders for one patient are one stop.
// Where the borough or county is chosen from a list, choosing one sets the rate and, unless a
// name was typed, the route's name.
(function () {
    var form = document.getElementById('offer-form');
    var pay = document.getElementById('offer-pay');
    var summary = document.getElementById('offer-summary');
    if (!form || !pay || !summary) {
        return;
    }
    var boxes = Array.prototype.slice.call(form.querySelectorAll('.offer-order'));
    var all = document.getElementById('offer-all');

    function refresh() {
        var patients = {};
        var orders = 0;
        boxes.forEach(function (box) {
            if (box.checked) {
                patients[box.getAttribute('data-patient')] = true;
                orders++;
            }
        });
        var stops = Object.keys(patients).length;
        var amount = (stops * parseFloat(pay.getAttribute('data-per-stop') || '0')).toFixed(2);
        pay.placeholder = amount;
        summary.textContent = stops + (stops === 1 ? ' stop' : ' stops') + ' ticked (' + orders + (orders === 1 ? ' order' : ' orders') + '), $' + amount + ' at the zone rate.';
        if (all) {
            all.checked = orders > 0 && orders === boxes.length;
        }
    }

    boxes.forEach(function (box) {
        box.addEventListener('change', refresh);
    });
    var zone = document.getElementById('offer-zone');
    var name = document.getElementById('offer-name');
    if (zone && name) {
        var chosen = function () { return zone.options[zone.selectedIndex]; };
        var suggested = chosen() ? chosen().getAttribute('data-name') : '';
        zone.addEventListener('change', function () {
            var option = chosen();
            if (!option) {
                return;
            }
            pay.setAttribute('data-per-stop', option.getAttribute('data-per-stop') || '0');
            // A name nobody typed over follows the borough or county.
            if (name.value === '' || name.value === suggested) {
                name.value = option.getAttribute('data-name');
            }
            suggested = option.getAttribute('data-name');
            refresh();
        });
    }
    if (all) {
        all.addEventListener('change', function () {
            boxes.forEach(function (box) {
                box.checked = all.checked;
            });
            refresh();
        });
    }
    refresh();
    // The map ticks orders too, and asks for the count to be brought up to date.
    window.routeOfferForm = { refresh: refresh };
})();
