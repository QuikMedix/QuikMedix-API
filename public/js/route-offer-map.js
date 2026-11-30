// The map on the Route Offers page. Every waiting order with a map position is a pin; a pin's
// orders are ticked by clicking it or by drawing an area around it, and the line through the
// ticked stops shows the route as the driver would get it: the pharmacies, then each time the
// nearest stop. The list under the map stays in step, and works without the map too.
// The page supplies window.routeOfferPage and loads route-map-tools.js and route-offer-form.js first.
(function (window, document) {
    'use strict';

    var TICKED = '#c90016';
    var WAITING = '#0e46b7';
    var PHARMACY = '#19b313';

    function say(text) {
        var message = document.getElementById('offer-map-message');
        if (message) {
            message.textContent = text;
            message.hidden = text === '';
        }
    }

    // Near enough to put the stops of one region in order; not a road distance.
    function apart(a, b) {
        var north = a.lat - b.lat;
        var east = (a.lng - b.lng) * Math.cos(a.lat * Math.PI / 180);
        return north * north + east * east;
    }

    function init() {
        var element = document.getElementById('offer-map');
        var page = window.routeOfferPage;
        var tools = window.routeMapTools;
        if (!element || !page || !tools || !window.google || !window.google.maps) {
            return;
        }
        var maps = window.google.maps;
        var boxes = {};
        Array.prototype.forEach.call(document.querySelectorAll('.offer-order'), function (box) {
            boxes[box.value] = box;
        });

        // One stop for each patient, with the boxes of all their orders.
        var stops = {};
        var pharmacies = {};
        var unmapped = 0;
        page.orders.forEach(function (order) {
            var box = boxes[String(order.id)];
            if (!box) {
                return;
            }
            var stop = stops[order.patient] || (stops[order.patient] = { name: order.name, point: tools.point(order.location), orders: [], marker: null });
            stop.orders.push({ box: box, pharmacy: order.pharmacy });
            if (!stop.point) {
                unmapped++;
            }
            if (!pharmacies[order.pharmacy]) {
                pharmacies[order.pharmacy] = { name: order.pharmacy_name, point: tools.point(order.pharmacy_location) };
            }
        });
        var list = Object.keys(stops).map(function (patient) { return stops[patient]; });
        var mapped = list.filter(function (stop) { return stop.point; });

        function ticked(stop) {
            return stop.orders.some(function (order) { return order.box.checked; });
        }

        // The pharmacies of the ticked orders, the busiest first, then each time the nearest ticked stop.
        function route() {
            var counts = {};
            list.forEach(function (stop) {
                stop.orders.forEach(function (order) {
                    if (order.box.checked) {
                        counts[order.pharmacy] = (counts[order.pharmacy] || 0) + 1;
                    }
                });
            });
            var path = Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; })
                .map(function (id) { return pharmacies[id].point; }).filter(Boolean);
            var at = path.length ? path[path.length - 1] : null;
            var left = mapped.filter(ticked);
            var visits = [];
            while (left.length) {
                var next = 0;
                if (at) {
                    for (var i = 1; i < left.length; i++) {
                        if (apart(at, left[i].point) < apart(at, left[next].point)) {
                            next = i;
                        }
                    }
                }
                at = left[next].point;
                visits.push(left.splice(next, 1)[0]);
            }
            return { path: path.concat(visits.map(function (stop) { return stop.point; })), visits: visits };
        }

        var map = new maps.Map(element, { zoom: 11, center: tools.center(page.orders.map(function (order) { return order.location; })) });
        var line = new maps.Polyline({ map: map, path: [], strokeColor: TICKED, strokeOpacity: 0.8, strokeWeight: 3, clickable: false });

        Object.keys(pharmacies).forEach(function (id) {
            if (pharmacies[id].point) {
                new maps.Marker({
                    map: map, position: pharmacies[id].point, title: pharmacies[id].name || 'Pharmacy',
                    icon: tools.icon(PHARMACY), label: { text: 'P', color: '#fff', fontWeight: 'bold', fontSize: '10px' }
                });
            }
        });

        function redraw() {
            var planned = route();
            mapped.forEach(function (stop) {
                var position = planned.visits.indexOf(stop);
                stop.marker.setIcon(tools.icon(position === -1 ? WAITING : TICKED, position === -1 ? 9 : 12));
                stop.marker.setLabel(position === -1 ? null : { text: String(position + 1), color: '#fff', fontWeight: 'bold', fontSize: '10px' });
            });
            line.setPath(planned.path);
        }

        function refresh() {
            redraw();
            if (window.routeOfferForm) {
                window.routeOfferForm.refresh();
            }
        }

        mapped.forEach(function (stop) {
            stop.marker = new maps.Marker({ map: map, position: stop.point, title: stop.name || 'Patient', icon: tools.icon(WAITING, 9) });
            // A click ticks every order of the stop, or clears them when the stop is ticked already.
            stop.marker.addListener('click', function () {
                var tick = !ticked(stop);
                stop.orders.forEach(function (order) { order.box.checked = tick; });
                refresh();
            });
        });

        tools.areaSelector(map, function (area) {
            mapped.forEach(function (stop) {
                if (maps.geometry.poly.containsLocation(new maps.LatLng(stop.point.lat, stop.point.lng), area)) {
                    stop.orders.forEach(function (order) { order.box.checked = true; });
                }
            });
            refresh();
        });

        // Ticks made in the list move the pins and the line too.
        Object.keys(boxes).forEach(function (id) {
            boxes[id].addEventListener('change', redraw);
        });
        var all = document.getElementById('offer-all');
        if (all) {
            all.addEventListener('change', redraw);
        }

        tools.fitStops(map, mapped.map(function (stop) { return stop.point.lat + ',' + stop.point.lng; }));
        redraw();
        say(unmapped === 0 ? '' : unmapped + (unmapped === 1 ? ' order has' : ' orders have') + ' no map position and ' + (unmapped === 1 ? 'is' : 'are') + ' not on the map. Tick ' + (unmapped === 1 ? 'it' : 'them') + ' in the list below.');
    }

    function failed() {
        say('The map could not load. The list below still works: tick the orders there.');
    }

    function load() {
        if (!document.getElementById('offer-map') || !window.routeOfferPage) {
            return;
        }
        if (window.google && window.google.maps) {
            if (window.google.maps.geometry) {
                init();
            } else {
                window.google.maps.importLibrary('geometry').then(init).catch(failed);
            }
            return;
        }
        window.initRouteOfferMap = init;
        var script = document.createElement('script');
        script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(window.routeOfferPage.mapsKey || '')
            + '&region=US&language=en&libraries=geometry&v=weekly&callback=initRouteOfferMap';
        script.onerror = failed;
        document.head.appendChild(script);
    }

    load();
})(window, document);
