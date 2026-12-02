// Create Routes: the map dispatch draws a route on.
// The page supplies window.routeBuilderPage: the day's orders, the pharmacies and the hubs.
// The first part works out what a drawing selects and what the selection adds up to; it has no
// page or map in it, and tests/smoke/route-builder.js runs it. The second part is the page.
(function (root) {
    'use strict';

    // "40.65,-73.95" as numbers, or null when it is not a position.
    function point(text) {
        var parts = typeof text === 'string' ? text.split(',') : [];
        var lat = parseFloat(parts[0]);
        var lng = parseFloat(parts[1]);
        return parts.length === 2 && isFinite(lat) && isFinite(lng) ? { lat: lat, lng: lng } : null;
    }

    // Whether a position lies inside a boundary given as its corners.
    function inside(position, corners) {
        var within = false;
        for (var i = 0, j = corners.length - 1; i < corners.length; j = i++) {
            var a = corners[i];
            var b = corners[j];
            if ((a.lat > position.lat) !== (b.lat > position.lat)
                && position.lng < (b.lng - a.lng) * (position.lat - a.lat) / (b.lat - a.lat) + a.lng) {
                within = !within;
            }
        }
        return within;
    }

    function create(data) {
        var state = { orders: {}, pharmacies: {}, hubs: data.hubs || [], selected: {}, areas: [], history: [], hasHub: (data.hubs || []).length > 0 };
        (data.orders || []).forEach(function (order) { state.orders[order.id] = order; });
        (data.pharmacies || []).forEach(function (pharmacy) { state.pharmacies[pharmacy.id] = pharmacy; });
        return state;
    }

    // Only an order nobody has yet can go into a route: one in another route or with a driver cannot be chosen twice.
    function canChoose(order) {
        return !!order && order.assignment === 'unassigned';
    }

    // Whether the route that collects or loads the order also delivers it. A next-day order still
    // at its pharmacy rides to the hub instead, when there is a hub.
    function deliveredOnRoute(state, order) {
        return order.at === 'hub' || order.today || !state.hasHub;
    }

    // The orders a boundary takes in: those loaded at the hub whose patient is inside it, every
    // package of a pharmacy inside it, and a same-day or ASAP package whose patient is inside it.
    function idsInArea(state, corners) {
        var ids = [];
        Object.keys(state.orders).forEach(function (id) {
            var order = state.orders[id];
            if (!canChoose(order)) {
                return;
            }
            var patient = point(order.location);
            var pharmacy = order.at === 'pharmacy' && state.pharmacies[order.pharmacy] ? point(state.pharmacies[order.pharmacy].location) : null;
            if ((pharmacy && inside(pharmacy, corners)) || (patient && deliveredOnRoute(state, order) && inside(patient, corners))) {
                ids.push(order.id);
            }
        });
        return ids;
    }

    function remember(state) {
        state.history.push({ selected: Object.assign({}, state.selected), areas: state.areas.slice() });
    }

    // Ticks or unticks orders. With no third argument each order flips, all together: if any is unticked, all are ticked.
    function toggle(state, ids, on) {
        ids = ids.filter(function (id) { return canChoose(state.orders[id]); });
        if (ids.length === 0) {
            return false;
        }
        if (on === undefined) {
            on = ids.some(function (id) { return !state.selected[id]; });
        }
        remember(state);
        ids.forEach(function (id) {
            if (on) { state.selected[id] = true; } else { delete state.selected[id]; }
        });
        return true;
    }

    // A finished drawing: everything it takes in is ticked, and the boundary is kept to tell what lies outside it.
    function addArea(state, corners) {
        if (corners.length < 3) {
            return [];
        }
        var ids = idsInArea(state, corners);
        remember(state);
        state.areas.push(corners);
        ids.forEach(function (id) { state.selected[id] = true; });
        return ids;
    }

    function undo(state) {
        var before = state.history.pop();
        if (!before) {
            return false;
        }
        state.selected = before.selected;
        state.areas = before.areas;
        return true;
    }

    function clear(state) {
        if (Object.keys(state.selected).length === 0 && state.areas.length === 0) {
            return false;
        }
        remember(state);
        state.selected = {};
        state.areas = [];
        return true;
    }

    function chosen(state) {
        return Object.keys(state.selected).map(function (id) { return state.orders[id]; }).filter(Boolean);
    }

    // What the ticked orders add up to. Stops and packages are counted apart: one pharmacy visit
    // collecting five packages is one pickup stop and five package scans.
    function summary(state) {
        var orders = chosen(state);
        var pharmacies = {};
        var patients = {};
        var services = {};
        var bags = 0;
        var outside = [];
        orders.forEach(function (order) {
            bags += order.bags || 1;
            services[order.service] = (services[order.service] || 0) + 1;
            if (order.at === 'pharmacy') {
                pharmacies[order.pharmacy] = true;
            }
            if (deliveredOnRoute(state, order)) {
                patients[order.patient] = true;
                var where = point(order.location);
                // A delivery the drawing did not take in: it is on the route because its package was chosen.
                if (where && state.areas.length > 0 && !state.areas.some(function (corners) { return inside(where, corners); })) {
                    outside.push(order.id);
                }
            }
        });
        return {
            packages: orders.length, bags: bags, pickupStops: Object.keys(pharmacies).length, deliveryStops: Object.keys(patients).length,
            toHub: orders.filter(function (order) { return !deliveredOnRoute(state, order); }).length,
            services: services, outside: outside, ids: orders.map(function (order) { return order.id; }),
        };
    }

    var core = { point: point, inside: inside, create: create, canChoose: canChoose, deliveredOnRoute: deliveredOnRoute, idsInArea: idsInArea, toggle: toggle, addArea: addArea, undo: undo, clear: clear, summary: summary };
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = core;
        return;
    }
    root.routeBuilderCore = core;

    // ---- The page ----

    var document = root.document;
    var page = root.routeBuilderPage;
    if (!page || !document.getElementById('route-builder')) {
        return;
    }
    var state = create(page);
    var COLORS = { next: '#0e46b7', same: '#f08c00', asap: '#c90016', pharmacy: '#19b313', hub: '#242424', held: '#9aa0a6' };
    var el = function (id) { return document.getElementById(id); };
    var maps = null;
    var map = null;
    var markers = { patients: {}, pharmacies: {}, hubs: [] };
    var shapes = [];
    var routeLine = null;
    var drawing = null;
    var previewed = '';

    function colorOf(order) {
        return !canChoose(order) ? COLORS.held : (order.service_id >= 3 ? COLORS.asap : (order.today ? COLORS.same : COLORS.next));
    }

    function text(tag, value, className) {
        var node = document.createElement(tag);
        node.textContent = value;
        if (className) { node.className = className; }
        return node;
    }

    function badge(order) {
        var node = text('span', order.service || 'Order', 'badge mr-1');
        node.style.background = colorOf(order);
        node.style.color = '#fff';
        return node;
    }

    function say(message) {
        el('builder-message').textContent = message;
    }

    // ---- The lists beside the map ----

    function packageRow(order) {
        var label = document.createElement('label');
        label.className = 'd-block mb-1';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.className = 'builder-package mr-1';
        box.value = order.id;
        box.checked = !!state.selected[order.id];
        box.disabled = !canChoose(order);
        box.addEventListener('change', function () {
            toggle(state, [order.id], box.checked);
            refresh();
        });
        label.appendChild(box);
        label.appendChild(badge(order));
        label.appendChild(document.createTextNode('#' + order.id + ' ' + order.name + (order.bags > 1 ? ', ' + order.bags + ' bags' : '') + (order.fridge ? ', refrigerated' : '')));
        var note = order.held_by ? order.held_by : (order.at === 'hub' ? 'at the hub' : (deliveredOnRoute(state, order) ? 'delivered today' : 'to the hub'));
        label.appendChild(text('span', ' · ' + note + (order.overdue ? ' · late' : '') + (order.location ? '' : ' · no map position'), 'text-muted small'));
        return label;
    }

    function renderLists() {
        var list = el('builder-packages');
        list.textContent = '';
        Object.keys(state.pharmacies).forEach(function (id) {
            var pharmacy = state.pharmacies[id];
            var orders = pharmacy.packages.map(function (orderId) { return state.orders[orderId]; }).filter(Boolean);
            if (orders.length === 0) {
                return;
            }
            var group = document.createElement('div');
            group.className = 'mb-3';
            var head = document.createElement('label');
            head.className = 'font-weight-bold d-block mb-1';
            var all = document.createElement('input');
            all.type = 'checkbox';
            all.className = 'mr-1';
            var free = orders.filter(canChoose);
            all.checked = free.length > 0 && free.every(function (order) { return state.selected[order.id]; });
            all.disabled = free.length === 0;
            all.addEventListener('change', function () {
                toggle(state, free.map(function (order) { return order.id; }), all.checked);
                refresh();
            });
            head.appendChild(all);
            head.appendChild(document.createTextNode('Pickup: ' + pharmacy.name + ' (' + orders.length + (orders.length === 1 ? ' package)' : ' packages)')));
            group.appendChild(head);
            orders.forEach(function (order) { group.appendChild(packageRow(order)); });
            list.appendChild(group);
        });
        var atHub = Object.keys(state.orders).map(function (id) { return state.orders[id]; }).filter(function (order) { return order.at === 'hub'; });
        if (atHub.length > 0) {
            var group = document.createElement('div');
            group.className = 'mb-3';
            group.appendChild(text('div', 'Ready at the hub (' + atHub.length + ')', 'font-weight-bold mb-1'));
            atHub.forEach(function (order) { group.appendChild(packageRow(order)); });
            list.appendChild(group);
        }
        if (list.children.length === 0) {
            list.appendChild(text('p', 'No order matches this day and these filters.', 'text-muted'));
        }
    }

    function renderSummary() {
        var total = summary(state);
        var stops = total.pickupStops + total.deliveryStops + (state.hasHub && total.packages > 0 ? 1 : 0);
        el('builder-stops').textContent = total.packages === 0 ? 'No stops yet' : stops + (stops === 1 ? ' stop: ' : ' stops: ')
            + total.pickupStops + (total.pickupStops === 1 ? ' pickup, ' : ' pickups, ') + total.deliveryStops + (total.deliveryStops === 1 ? ' delivery' : ' deliveries') + (state.hasHub ? ', and the hub last' : '');
        el('builder-packages-count').textContent = total.packages + (total.packages === 1 ? ' package' : ' packages') + ' (' + total.bags + (total.bags === 1 ? ' bag to scan' : ' bags to scan') + ')'
            + Object.keys(total.services).map(function (name) { return ', ' + total.services[name] + ' ' + name; }).join('')
            + (total.toHub > 0 ? ' · ' + total.toHub + ' carried to the hub' : '');
        var outside = el('builder-outside');
        outside.hidden = total.outside.length === 0;
        outside.textContent = total.outside.length === 0 ? '' : (total.outside.length === 1 ? 'One delivery is' : total.outside.length + ' deliveries are')
            + ' outside the drawing and on the route because the package was chosen: ' + total.outside.map(function (id) { return '#' + id + ' ' + state.orders[id].name; }).join(', ') + '.';
        var stale = total.ids.join(',') !== previewed;
        el('builder-preview-button').disabled = total.packages === 0;
        el('builder-publish').disabled = total.packages === 0 || stale;
        if (stale) {
            el('builder-preview').hidden = true;
            if (routeLine) { routeLine.setPath([]); }
        }
        el('builder-undo').disabled = state.history.length === 0 && !(drawing && drawing.path.length > 0);
        el('builder-clear').disabled = total.packages === 0 && state.areas.length === 0;
        return total;
    }

    // ---- The map ----

    function icon(color, shape, scale, strong) {
        var paths = { square: 'M -1 -1 L 1 -1 L 1 1 L -1 1 Z', diamond: 'M 0 -1.4 L 1.4 0 L 0 1.4 L -1.4 0 Z' };
        return { path: paths[shape] || maps.SymbolPath.CIRCLE, scale: scale, fillColor: color, fillOpacity: 1, strokeColor: strong ? '#000' : '#fff', strokeWeight: strong ? 3 : 1.5 };
    }

    function buildMarkers() {
        var bounds = new maps.LatLngBounds();
        var any = false;
        Object.keys(state.orders).forEach(function (id) {
            var order = state.orders[id];
            var where = point(order.location);
            // A next-day order still at its pharmacy has no delivery today: it shows at its pharmacy only.
            if (!where || !deliveredOnRoute(state, order)) {
                return;
            }
            var key = order.patient + ':' + order.location;
            var stop = markers.patients[key] || (markers.patients[key] = { orders: [], marker: null, where: where });
            stop.orders.push(order);
        });
        Object.keys(markers.patients).forEach(function (key) {
            var stop = markers.patients[key];
            stop.marker = new maps.Marker({ map: map, position: stop.where, title: stop.orders.map(function (order) { return '#' + order.id + ' ' + order.service + ' ' + order.name; }).join('\n') });
            stop.marker.addListener('click', function () {
                if (drawing) { return; }
                toggle(state, stop.orders.map(function (order) { return order.id; }));
                refresh();
            });
            bounds.extend(stop.where);
            any = true;
        });
        Object.keys(state.pharmacies).forEach(function (id) {
            var pharmacy = state.pharmacies[id];
            var where = point(pharmacy.location);
            if (!where) {
                return;
            }
            var marker = new maps.Marker({ map: map, position: where, zIndex: 900, title: 'Pickup: ' + pharmacy.name + ', ' + pharmacy.packages.length + (pharmacy.packages.length === 1 ? ' package' : ' packages'),
                label: { text: String(pharmacy.packages.length), color: '#fff', fontWeight: 'bold', fontSize: '11px' } });
            marker.addListener('click', function () {
                if (drawing) { return; }
                toggle(state, pharmacy.packages);
                refresh();
            });
            markers.pharmacies[id] = marker;
            bounds.extend(where);
            any = true;
        });
        state.hubs.forEach(function (hub) {
            var where = point(hub.location);
            if (!where) {
                return;
            }
            markers.hubs.push(new maps.Marker({ map: map, position: where, zIndex: 1000, title: 'Hub: ' + hub.name + ' (the last stop of every route)', icon: icon(COLORS.hub, 'diamond', 11),
                label: { text: 'H', color: '#fff', fontWeight: 'bold', fontSize: '11px' } }));
            bounds.extend(where);
            any = true;
        });
        if (any) {
            map.fitBounds(bounds);
        }
    }

    function paintMarkers() {
        if (!map) {
            return;
        }
        Object.keys(markers.patients).forEach(function (key) {
            var stop = markers.patients[key];
            var picked = stop.orders.some(function (order) { return state.selected[order.id]; });
            var urgent = stop.orders.slice().sort(function (a, b) { return b.service_id - a.service_id; })[0];
            stop.marker.setIcon(icon(colorOf(urgent), 'circle', picked ? 11 : 7, picked));
            stop.marker.setZIndex(picked ? 500 : 100);
        });
        Object.keys(markers.pharmacies).forEach(function (id) {
            var picked = state.pharmacies[id].packages.some(function (orderId) { return state.selected[orderId]; });
            markers.pharmacies[id].setIcon(icon(COLORS.pharmacy, 'square', picked ? 13 : 10, picked));
        });
        shapes.forEach(function (shape) { shape.setMap(null); });
        shapes = state.areas.map(function (corners) {
            return new maps.Polygon({ map: map, paths: corners, strokeColor: '#c90016', strokeOpacity: 0.9, strokeWeight: 2, fillColor: '#c90016', fillOpacity: 0.08, clickable: false });
        });
    }

    function stopDrawing() {
        if (!drawing) {
            return;
        }
        drawing.listeners.forEach(function (listener) { listener.remove(); });
        drawing.line.setMap(null);
        map.setOptions({ draggable: true, disableDoubleClickZoom: false, draggableCursor: null });
        drawing = null;
        el('builder-finish').hidden = true;
        ['builder-freehand', 'builder-corners'].forEach(function (id) { el(id).classList.remove('active'); });
    }

    function finishDrawing() {
        if (!drawing) {
            return;
        }
        var corners = drawing.path.slice();
        stopDrawing();
        if (corners.length < 3) {
            say('A boundary needs at least three corners. Nothing was selected.');
            refresh();
            return;
        }
        var ids = addArea(state, corners);
        say(ids.length === 0 ? 'No order is inside that boundary.' : ids.length + (ids.length === 1 ? ' package' : ' packages') + ' selected by the drawing.');
        refresh();
    }

    function startDrawing(freehand) {
        if (!map) {
            say('The map is not available. Tick the packages in the list.');
            return;
        }
        stopDrawing();
        drawing = { freehand: freehand, path: [], listeners: [], line: new maps.Polyline({ map: map, path: [], strokeColor: '#c90016', strokeWeight: 2, clickable: false }), down: false };
        map.setOptions({ draggable: !freehand, disableDoubleClickZoom: true, draggableCursor: 'crosshair' });
        el(freehand ? 'builder-freehand' : 'builder-corners').classList.add('active');
        var add = function (event) {
            drawing.path.push({ lat: event.latLng.lat(), lng: event.latLng.lng() });
            drawing.line.setPath(drawing.path);
            renderSummary();
        };
        if (freehand) {
            say('Hold the mouse button and draw around the orders. Let go to select them.');
            drawing.listeners.push(map.addListener('mousedown', function (event) { drawing.down = true; add(event); }));
            drawing.listeners.push(map.addListener('mousemove', function (event) { if (drawing.down) { add(event); } }));
            drawing.listeners.push(map.addListener('mouseup', function () { if (drawing.down) { finishDrawing(); } }));
        } else {
            say('Click each corner of the boundary, then Finish (or double-click the last corner).');
            el('builder-finish').hidden = false;
            drawing.listeners.push(map.addListener('click', add));
            drawing.listeners.push(map.addListener('dblclick', finishDrawing));
        }
    }

    // ---- Preview and publish ----

    function minutesText(minutes) {
        return minutes === null || minutes === undefined ? 'time unknown' : (minutes >= 60 ? Math.floor(minutes / 60) + ' h ' : '') + (minutes % 60) + ' min';
    }

    function showPreview(route, ids) {
        previewed = ids.join(',');
        var box = el('builder-preview');
        var list = el('builder-preview-stops');
        list.textContent = '';
        route.stops.forEach(function (stop) {
            var item = document.createElement('li');
            item.className = 'mb-1';
            item.appendChild(text('strong', stop.action + ': ' + stop.name));
            item.appendChild(text('span', stop.address ? ' · ' + stop.address : '', 'text-muted'));
            if (stop.pickup_by) {
                item.appendChild(text('span', ' · be there by ' + stop.pickup_by, 'text-muted'));
            }
            if (stop.final) {
                item.appendChild(text('span', ' · always the last stop', 'text-muted'));
            }
            if (stop.packages.length > 0) {
                var packages = document.createElement('div');
                packages.className = 'small';
                stop.packages.forEach(function (one) {
                    var order = state.orders[one.order_id] || { service: one.service, service_id: one.service_id, today: one.service_id >= 2, assignment: 'unassigned' };
                    packages.appendChild(badge(order));
                    packages.appendChild(document.createTextNode('#' + one.order_id + (one.bags > 1 ? ' (' + one.bags + ' bags)' : '') + (one.fridge ? ' refrigerated' : '') + '  '));
                });
                item.appendChild(packages);
            }
            list.appendChild(item);
        });
        el('builder-preview-totals').textContent = route.pickup_stops + (route.pickup_stops === 1 ? ' pickup, ' : ' pickups, ') + route.delivery_stops + (route.delivery_stops === 1 ? ' delivery' : ' deliveries')
            + (route.hub ? ', then ' + route.hub.name : '') + ' · ' + route.orders + (route.orders === 1 ? ' package' : ' packages') + ' (' + route.bags + (route.bags === 1 ? ' bag' : ' bags') + ')'
            + ' · ' + (route.miles === null ? 'miles unknown' : 'about ' + Math.round(route.miles) + ' miles') + ', ' + minutesText(route.minutes) + (route.by_road ? ' by road' : ' (estimated from straight lines)')
            + (route.pickup_window ? ' · pickups ' + route.pickup_window : '');
        el('builder-preview-hub').textContent = route.hub ? 'Final stop: ' + route.hub.name + ', ' + route.hub.address + '.' : 'No hub is set up, so the route ends at its last delivery.';
        el('builder-left-out').hidden = route.left_out.length === 0;
        el('builder-left-out').textContent = route.left_out.length === 0 ? '' : 'No longer waiting, and left out: ' + route.left_out.map(function (id) { return '#' + id; }).join(', ') + '.';
        if (!el('builder-name').value && route.zone_id) {
            el('builder-zone').value = String(route.zone_id);
        }
        if (!el('builder-pickup').value && route.pickup_window) {
            el('builder-pickup').value = route.pickup_window;
        }
        var zone = el('builder-zone').selectedOptions[0];
        if (zone && !el('builder-pay').dataset.touched) {
            el('builder-pay').value = (route.paid_stops * parseFloat(zone.dataset.pay || '0')).toFixed(2);
        }
        if (zone && !el('builder-name').dataset.touched) {
            el('builder-name').value = zone.dataset.name || '';
        }
        box.hidden = false;
        if (map) {
            var path = route.stops.map(function (stop) { return point(stop.location); }).filter(Boolean);
            if (!routeLine) {
                routeLine = new maps.Polyline({ map: map, strokeColor: '#242424', strokeOpacity: 0.85, strokeWeight: 3, clickable: false });
            }
            routeLine.setPath(path);
        }
        renderSummary();
    }

    function preview() {
        var ids = summary(state).ids;
        if (ids.length === 0) {
            return;
        }
        say('Working out the route...');
        var body = new URLSearchParams();
        body.append('_token', page.token);
        ids.forEach(function (id) { body.append('order_ids[]', id); });
        if (el('builder-hub').value) { body.append('hub_office_id', el('builder-hub').value); }
        body.append('date', page.date);
        root.fetch('/routes/preview', { method: 'POST', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, body: body, credentials: 'same-origin' })
            .then(function (response) {
                if (!response.ok) { throw new Error(String(response.status)); }
                return response.json();
            })
            .then(function (route) {
                say('');
                showPreview(route, ids);
            })
            .catch(function () {
                say('The preview could not be worked out. Check the connection and press Preview route again.');
            });
    }

    function refresh() {
        renderLists();
        renderSummary();
        paintMarkers();
    }

    el('builder-freehand').addEventListener('click', function () { startDrawing(true); });
    el('builder-corners').addEventListener('click', function () { startDrawing(false); });
    el('builder-finish').addEventListener('click', finishDrawing);
    el('builder-undo').addEventListener('click', function () {
        // While corners are being clicked, Undo takes back the last corner; otherwise the last selection.
        if (drawing && drawing.path.length > 0) {
            drawing.path.pop();
            drawing.line.setPath(drawing.path);
        } else {
            stopDrawing();
            undo(state);
        }
        refresh();
    });
    el('builder-clear').addEventListener('click', function () {
        stopDrawing();
        clear(state);
        say('');
        refresh();
    });
    el('builder-preview-button').addEventListener('click', preview);
    el('builder-hub').addEventListener('change', function () { previewed = ''; refresh(); });
    ['builder-name', 'builder-pay'].forEach(function (id) {
        el(id).addEventListener('input', function () { el(id).dataset.touched = '1'; });
    });
    el('builder-form').addEventListener('submit', function (event) {
        var ids = summary(state).ids;
        if (ids.length === 0 || ids.join(',') !== previewed) {
            event.preventDefault();
            say('Press Preview route and check it before publishing.');
            return;
        }
        var holder = el('builder-order-inputs');
        holder.textContent = '';
        ids.forEach(function (id) {
            var input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'order_ids[]';
            input.value = id;
            holder.appendChild(input);
        });
    });

    function startMap() {
        maps = root.google.maps;
        map = new maps.Map(el('builder-map'), { zoom: 11, center: { lat: 40.7128, lng: -74.006 }, clickableIcons: false, gestureHandling: 'greedy' });
        buildMarkers();
        refresh();
    }

    function mapFailed() {
        el('builder-map').hidden = true;
        say('The map could not load. The list still works: tick the packages there, preview and publish.');
    }

    refresh();
    if (root.google && root.google.maps) {
        startMap();
    } else {
        root.initRouteBuilderMap = startMap;
        var script = document.createElement('script');
        script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(page.mapsKey || '') + '&region=US&language=en&v=weekly&callback=initRouteBuilderMap';
        script.onerror = mapFailed;
        document.head.appendChild(script);
    }
})(this);
