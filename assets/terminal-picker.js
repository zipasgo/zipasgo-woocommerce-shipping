/**
 * Parcel machine picker for classic and block checkout.
 *
 * Classic checkout: the server prints a .ctp-row under the chosen rate.
 * Block checkout: the row is added under the shipping options when the chosen rate carries a terminal list.
 * Leaflet and its clustering plugin are loaded only when the picker is first opened.
 */
(function () {
    'use strict';

    var cfg = window.carrierTerminalPicker;
    if (!cfg) {
        return;
    }
    var t = cfg.i18n;
    var chosen = cfg.chosen || {};
    var PAGE = 100;

    function sprintf(text, value) {
        return String(text).replace(/%[sd]/, value);
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    function addressLine(term) {
        var place = [term.postcode, term.city].filter(Boolean).join(' ');
        var address = term.address || '';
        if (place && term.city && address.toLowerCase().indexOf(String(term.city).toLowerCase()) === -1) {
            address = address ? address + ', ' + place : place;
        }
        return address;
    }

    function km(distance) {
        return sprintf(t.km, Number(distance).toFixed(distance < 10 ? 2 : 1));
    }

    var ICON_PIN = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M12 2a7 7 0 0 0-7 7c0 5 7 13 7 13s7-8 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 12 6.5a2.5 2.5 0 0 1 0 5z"/></svg>';
    var ICON_SEARCH = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M16 16l4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';
    var ICON_LOCATE = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><circle cx="12" cy="12" r="4" fill="currentColor"/><circle cx="12" cy="12" r="8" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 1v4M12 19v4M1 12h4M19 12h4" stroke="currentColor" stroke-width="1.8"/></svg>';
    var ICON_LOCKER = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.6" d="M3 4h18v16H3zM9 4v16M15 4v16M3 10h6M15 10h6M3 15h6M15 15h6"/></svg>';

    // ------------------------------------------------------------------ rows

    function renderRow(row) {
        var set = row.getAttribute('data-ctp-set');
        var data = row.getAttribute('data-ctp-terminal');
        if (data) {
            try {
                chosen[set] = JSON.parse(data);
            } catch (e) {
                // keep what the script already knows
            }
        }
        row.removeAttribute('data-ctp-terminal');
        row.setAttribute('data-ctp-ready', '1');

        var country = row.getAttribute('data-ctp-country');
        var term = chosen[set];
        if (term && country && term.country && term.country !== country) {
            term = null;
        }

        row.innerHTML = '';
        row.classList.toggle('is-chosen', !!term);
        var icon = el('span', 'ctp-row__icon');
        icon.innerHTML = term ? ICON_LOCKER : ICON_PIN;
        var text = el('span', 'ctp-row__text');
        var button = el('button', 'ctp-row__button', term ? t.change : t.select);
        button.type = 'button';
        if (term) {
            text.appendChild(el('strong', '', term.name));
            text.appendChild(el('span', '', addressLine(term)));
        } else {
            text.appendChild(el('strong', '', t.choose));
        }
        button.addEventListener('click', function (event) {
            event.preventDefault();
            picker.open(set, button);
        });
        row.appendChild(icon);
        row.appendChild(text);
        row.appendChild(button);
    }

    function renderRows(set) {
        var rows = document.querySelectorAll('.ctp-row');
        for (var i = 0; i < rows.length; i++) {
            if (!set || rows[i].getAttribute('data-ctp-set') === set) {
                renderRow(rows[i]);
            }
        }
    }

    // Classic checkout replaces the order review after every change: render new rows as they appear.
    new MutationObserver(function () {
        var rows = document.querySelectorAll('.ctp-row:not([data-ctp-ready])');
        for (var i = 0; i < rows.length; i++) {
            renderRow(rows[i]);
        }
        scheduleBlocks();
    }).observe(document.body, { childList: true, subtree: true });

    // ------------------------------------------------------------------ block checkout

    var blocksQueued = false;
    function scheduleBlocks() {
        if (blocksQueued) {
            return;
        }
        blocksQueued = true;
        window.requestAnimationFrame(function () {
            blocksQueued = false;
            syncBlocks();
        });
    }

    function rateMeta(rate, key) {
        var meta = rate && rate.meta_data ? rate.meta_data : [];
        for (var i = 0; i < meta.length; i++) {
            if (meta[i].key === key) {
                return meta[i].value;
            }
        }
        return '';
    }

    function syncBlocks() {
        var data = window.wp && window.wp.data;
        if (!data || !document.querySelector('.wc-block-checkout')) {
            return;
        }
        var cart = data.select('wc/store/cart');
        if (!cart || !cart.getShippingRates) {
            return;
        }

        var packages = cart.getShippingRates() || [];
        var customer = cart.getCustomerData ? cart.getCustomerData() : {};
        var country = customer && customer.shippingAddress ? customer.shippingAddress.country : '';
        var anchors = document.querySelectorAll('.wc-block-checkout .wc-block-components-shipping-rates-control__package');
        if (!anchors.length) {
            anchors = document.querySelectorAll('.wc-block-checkout .wc-block-components-shipping-rates-control');
        }

        packages.forEach(function (pkg, index) {
            var rate = (pkg.shipping_rates || []).filter(function (r) { return r.selected; })[0];
            var set = rate && rate.method_id === cfg.methodId ? rateMeta(rate, cfg.rateMeta) : '';
            var anchor = anchors[index] || anchors[anchors.length - 1];
            var row = document.querySelector('.ctp-row[data-ctp-package="' + index + '"]');

            if (!set || !anchor) {
                if (row) {
                    row.parentNode.removeChild(row);
                }
                return;
            }
            if (!row) {
                row = el('div', 'ctp-row ctp-row--blocks');
                row.setAttribute('data-ctp-package', String(index));
            }
            if (anchor.nextSibling !== row) {
                anchor.parentNode.insertBefore(row, anchor.nextSibling);
            }
            if (row.getAttribute('data-ctp-set') !== set || row.getAttribute('data-ctp-country') !== (country || '') || !row.hasAttribute('data-ctp-ready')) {
                row.setAttribute('data-ctp-set', set);
                row.setAttribute('data-ctp-country', country || '');
                renderRow(row);
            }
        });
    }

    if (window.wp && window.wp.data && window.wp.data.subscribe) {
        window.wp.data.subscribe(scheduleBlocks);
    }
    scheduleBlocks();

    // ------------------------------------------------------------------ Leaflet

    var leafletPromise = null;
    function loadLeaflet() {
        if (window.L && window.L.markerClusterGroup) {
            return Promise.resolve(window.L);
        }
        if (leafletPromise) {
            return leafletPromise;
        }
        cfg.leaflet.css.forEach(function (href) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            document.head.appendChild(link);
        });
        leafletPromise = cfg.leaflet.js.reduce(function (chain, src) {
            return chain.then(function () {
                // Another plugin may have loaded Leaflet already.
                if (src.indexOf('markercluster') === -1 && window.L) {
                    return null;
                }
                return new Promise(function (resolve, reject) {
                    var script = document.createElement('script');
                    script.src = src;
                    script.onload = resolve;
                    script.onerror = reject;
                    document.head.appendChild(script);
                });
            });
        }, Promise.resolve()).then(function () {
            if (!window.L || !window.L.markerClusterGroup) {
                throw new Error('Leaflet missing');
            }
            return window.L;
        });
        leafletPromise.catch(function () {
            leafletPromise = null;
        });
        return leafletPromise;
    }

    // ------------------------------------------------------------------ picker

    var picker = (function () {
        var root, dialog, list, status, origin, search, foot, footName, footAddress, footNote, confirm, mapBox, mapNote;
        var map = null, cluster = null, originMarker = null, markers = {};
        var state = { set: '', rows: [], shown: 0, selected: null, opener: null, request: 0 };

        function build() {
            root = el('div', 'ctp-modal');
            root.hidden = true;
            dialog = el('div', 'ctp-dialog');
            dialog.setAttribute('role', 'dialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', 'ctp-title');
            dialog.tabIndex = -1;

            // Header bar across the dialog.
            var head = el('div', 'ctp-head');
            var badge = el('span', 'ctp-head__icon');
            badge.innerHTML = ICON_LOCKER;
            var title = el('h2', 'ctp-title', t.title);
            title.id = 'ctp-title';
            var close = el('button', 'ctp-close');
            close.type = 'button';
            close.setAttribute('aria-label', t.close);
            close.innerHTML = '&times;';
            close.addEventListener('click', hide);
            head.appendChild(badge);
            head.appendChild(title);
            head.appendChild(close);

            // Body: map, then the list panel.
            var body = el('div', 'ctp-body');
            mapBox = el('div', 'ctp-map');
            mapNote = el('p', 'ctp-map__note');
            mapNote.hidden = true;
            mapBox.appendChild(mapNote);

            var side = el('div', 'ctp-side');
            var form = el('form', 'ctp-search');
            form.setAttribute('role', 'search');
            var lens = el('span', 'ctp-search__icon');
            lens.innerHTML = ICON_SEARCH;
            search = el('input');
            search.type = 'search';
            search.placeholder = t.search;
            search.setAttribute('aria-label', t.search);
            var go = el('button', 'ctp-search__go', t.searchBtn);
            go.type = 'submit';
            var locate = el('button', 'ctp-locate');
            locate.type = 'button';
            locate.title = t.locate;
            locate.setAttribute('aria-label', t.locate);
            locate.innerHTML = ICON_LOCATE;
            locate.addEventListener('click', useLocation);
            form.appendChild(lens);
            form.appendChild(search);
            form.appendChild(go);
            form.appendChild(locate);
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var q = search.value.trim();
                load(q ? { q: q } : {});
            });

            var meta = el('div', 'ctp-meta');
            origin = el('span', 'ctp-origin');
            status = el('span', 'ctp-status');
            status.setAttribute('aria-live', 'polite');
            meta.appendChild(status);
            meta.appendChild(origin);
            list = el('div', 'ctp-list');
            list.setAttribute('role', 'radiogroup');
            list.setAttribute('aria-label', t.title);

            side.appendChild(form);
            side.appendChild(meta);
            side.appendChild(list);
            body.appendChild(mapBox);
            body.appendChild(side);

            // Footer bar across the dialog.
            foot = el('div', 'ctp-foot');
            var footText = el('div', 'ctp-foot__text');
            footName = el('strong');
            footAddress = el('span');
            footNote = el('em');
            footText.appendChild(footName);
            footText.appendChild(footAddress);
            footText.appendChild(footNote);
            confirm = el('button', 'ctp-confirm', t.confirm);
            confirm.type = 'button';
            confirm.addEventListener('click', save);
            foot.appendChild(footText);
            foot.appendChild(confirm);

            dialog.appendChild(head);
            dialog.appendChild(body);
            dialog.appendChild(foot);
            root.appendChild(dialog);
            root.addEventListener('mousedown', function (event) {
                if (event.target === root) {
                    hide();
                }
            });
            root.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    hide();
                } else if (event.key === 'Tab') {
                    trapFocus(event);
                }
            });
            document.body.appendChild(root);
        }

        function trapFocus(event) {
            var items = dialog.querySelectorAll('button:not([disabled]), input:not([disabled]), [tabindex="0"]');
            if (!items.length) {
                return;
            }
            var first = items[0];
            var last = items[items.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }

        function open(set, opener) {
            if (!root) {
                build();
            }
            state.set = set;
            state.opener = opener || null;
            state.selected = chosen[set] ? chosen[set].id : null;
            search.value = '';
            root.hidden = false;
            document.documentElement.classList.add('ctp-open');
            // The dialog, not the search box: on phones a focused input opens the keyboard over the map.
            dialog.focus();
            initMap();
            load({});
        }

        function hide() {
            if (!root || root.hidden) {
                return;
            }
            root.hidden = true;
            document.documentElement.classList.remove('ctp-open');
            if (state.opener && document.body.contains(state.opener)) {
                state.opener.focus();
            }
        }

        function initMap() {
            loadLeaflet().then(function (L) {
                mapNote.hidden = true;
                if (!map) {
                    var canvas = el('div', 'ctp-map__canvas');
                    mapBox.appendChild(canvas);
                    map = L.map(canvas, { zoomControl: true });
                    L.tileLayer(cfg.tiles, {
                        maxZoom: 18,
                        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>'
                    }).addTo(map);
                    map.setView([55, 24], 6);
                }
                setTimeout(function () {
                    map.invalidateSize();
                    drawMarkers();
                }, 0);
            }).catch(function () {
                mapNote.textContent = t.mapFailed;
                mapNote.hidden = false;
            });
        }

        function load(params) {
            var id = ++state.request;
            status.textContent = t.loading;
            list.innerHTML = '';
            var url = cfg.terminalsUrl + (cfg.terminalsUrl.indexOf('?') === -1 ? '?' : '&') + 'set=' + encodeURIComponent(state.set);
            Object.keys(params).forEach(function (key) {
                url += '&' + key + '=' + encodeURIComponent(params[key]);
            });

            fetch(url, { credentials: 'same-origin' }).then(function (response) {
                return response.json();
            }).then(function (body) {
                if (id !== state.request) {
                    return;
                }
                if (!body || !body.success) {
                    status.textContent = body && body.data && body.data.message ? body.data.message : t.failed;
                    return;
                }
                var data = body.data;
                state.rows = (data.terminals || []).map(function (r) {
                    return { id: r[0], name: r[1], address: r[2], city: r[3], postcode: r[4], lat: r[5], lng: r[6], distance: r[7], description: r[8], country: data.country };
                });
                state.origin = data.origin || null;
                state.source = data.source;
                state.shown = Math.max(PAGE, indexOf(state.selected) + 1);

                origin.textContent = data.source === 'location' ? t.yourPlace : (data.label || '');
                if (!data.matched) {
                    status.textContent = t.noMatch;
                } else if (!state.rows.length) {
                    status.textContent = t.none;
                } else if (data.capped && data.within) {
                    status.textContent = t.capped.replace('%1$s', state.rows.length).replace('%2$s', cfg.radius);
                } else {
                    status.textContent = sprintf(data.within ? t.within : t.nearestOnly, cfg.radius);
                }
                renderList();
                renderFoot();
                drawMarkers();
            }).catch(function () {
                if (id === state.request) {
                    status.textContent = t.failed;
                }
            });
        }

        function useLocation() {
            if (!navigator.geolocation) {
                status.textContent = t.noLocation;
                return;
            }
            status.textContent = t.locating;
            navigator.geolocation.getCurrentPosition(function (position) {
                load({ lat: position.coords.latitude, lng: position.coords.longitude });
            }, function () {
                status.textContent = t.noLocation;
            }, { timeout: 10000, maximumAge: 300000 });
        }

        function indexOf(id) {
            for (var i = 0; i < state.rows.length; i++) {
                if (state.rows[i].id === id) {
                    return i;
                }
            }
            return -1;
        }

        function renderList() {
            list.innerHTML = '';
            var lastCity = null;
            var rows = state.rows.slice(0, state.shown);
            rows.forEach(function (row) {
                var city = String(row.city || '').toUpperCase();
                if (city !== lastCity) {
                    list.appendChild(el('div', 'ctp-city', city));
                    lastCity = city;
                }
                var item = el('label', 'ctp-item');
                item.setAttribute('data-id', String(row.id));
                var radio = el('input');
                radio.type = 'radio';
                radio.className = 'ctp-sr';
                radio.name = 'ctp-terminal';
                radio.value = String(row.id);
                radio.checked = row.id === state.selected;
                radio.addEventListener('change', function () {
                    select(row.id, false);
                });
                var text = el('span', 'ctp-item__text');
                text.appendChild(el('span', 'ctp-item__name', row.name));
                text.appendChild(el('span', 'ctp-item__address', row.address));
                item.appendChild(radio);
                item.appendChild(text);
                item.appendChild(el('span', 'ctp-item__distance', km(row.distance)));
                item.appendChild(el('span', 'ctp-item__check'));
                item.classList.toggle('is-selected', row.id === state.selected);
                list.appendChild(item);
            });
            if (state.rows.length > state.shown) {
                var more = el('button', 'ctp-more', t.more);
                more.type = 'button';
                more.addEventListener('click', function () {
                    state.shown += PAGE;
                    renderList();
                });
                list.appendChild(more);
            }
        }

        function current() {
            var i = indexOf(state.selected);
            if (i !== -1) {
                return state.rows[i];
            }
            var saved = chosen[state.set];
            return saved && saved.id === state.selected ? saved : null;
        }

        function renderFoot() {
            var row = current();
            foot.classList.toggle('has-selection', !!row);
            confirm.disabled = !row;
            footName.textContent = row ? row.name : '';
            footAddress.textContent = row ? addressLine(row) : '';
            footNote.textContent = row && row.description && !/^\d+$/.test(row.description) ? row.description : '';
        }

        function select(id, fromMap) {
            state.selected = id;
            var i = indexOf(id);
            if (i >= state.shown) {
                state.shown = i + 1;
                renderList();
            }
            var items = list.querySelectorAll('.ctp-item');
            for (var k = 0; k < items.length; k++) {
                var on = items[k].getAttribute('data-id') === String(id);
                items[k].classList.toggle('is-selected', on);
                items[k].querySelector('input').checked = on;
                if (on && fromMap) {
                    items[k].scrollIntoView({ block: 'nearest' });
                }
            }
            renderFoot();
            highlightMarker(fromMap);
        }

        function pinIcon(L, selected) {
            // Round marker centred on the machine; the chosen one is larger.
            var size = selected ? 34 : 24;
            return L.divIcon({ className: 'ctp-pin' + (selected ? ' is-selected' : ''), html: '<span>' + ICON_LOCKER + '</span>', iconSize: [size, size], iconAnchor: [size / 2, size / 2], popupAnchor: [0, -size / 2] });
        }

        function popupContent(row) {
            var box = el('div', 'ctp-popup');
            box.appendChild(el('strong', '', row.name));
            box.appendChild(el('span', '', addressLine(row)));
            box.appendChild(el('small', '', sprintf(t.id, row.id)));
            return box;
        }

        function drawMarkers() {
            var L = window.L;
            if (!map || !L || !L.markerClusterGroup || root.hidden) {
                return;
            }
            if (cluster) {
                map.removeLayer(cluster);
            }
            if (originMarker) {
                map.removeLayer(originMarker);
                originMarker = null;
            }
            markers = {};
            cluster = L.markerClusterGroup({
                showCoverageOnHover: false,
                maxClusterRadius: 50,
                spiderfyOnMaxZoom: true,
                iconCreateFunction: function (group) {
                    var count = group.getChildCount();
                    var size = count < 10 ? 34 : (count < 100 ? 40 : 48);
                    return L.divIcon({ className: 'ctp-cluster', html: '<span>' + count + '</span>', iconSize: [size, size] });
                }
            });
            state.rows.forEach(function (row) {
                var marker = L.marker([row.lat, row.lng], { icon: pinIcon(L, row.id === state.selected), title: row.name, keyboard: false });
                marker.bindPopup(popupContent(row));
                marker.on('click', function () {
                    select(row.id, true);
                });
                markers[row.id] = marker;
                cluster.addLayer(marker);
            });
            map.addLayer(cluster);

            var points = state.rows.slice(0, 10).map(function (row) { return [row.lat, row.lng]; });
            if (state.origin && state.source !== 'country') {
                originMarker = L.circleMarker(state.origin, { radius: 9, color: '#ffffff', weight: 4, fillColor: '#2f6fed', fillOpacity: 1 })
                    .bindTooltip(state.source === 'location' ? t.yourPlace : t.yourAddress)
                    .addTo(map);
                points.push(state.origin);
            }
            if (state.selected !== null && markers[state.selected]) {
                highlightMarker(false);
            } else if (points.length) {
                map.fitBounds(points, { padding: [40, 40], maxZoom: 14 });
            }
        }

        function highlightMarker(fromMap) {
            var L = window.L;
            if (!map || !L) {
                return;
            }
            Object.keys(markers).forEach(function (id) {
                markers[id].setIcon(pinIcon(L, String(state.selected) === id));
            });
            var marker = markers[state.selected];
            if (!marker) {
                return;
            }
            if (fromMap) {
                marker.openPopup();
                return;
            }
            cluster.zoomToShowLayer(marker, function () {
                marker.openPopup();
            });
        }

        function save() {
            var row = current();
            if (!row) {
                return;
            }
            confirm.disabled = true;
            var body = new FormData();
            body.append('nonce', cfg.nonce);
            body.append('set', state.set);
            body.append('id', String(row.id));
            fetch(cfg.selectUrl, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (response) {
                return response.json();
            }).then(function (result) {
                if (!result || !result.success) {
                    status.textContent = result && result.data && result.data.message ? result.data.message : t.failed;
                    confirm.disabled = false;
                    return;
                }
                chosen[state.set] = result.data.terminal;
                renderRows(state.set);
                hide();
            }).catch(function () {
                status.textContent = t.failed;
                confirm.disabled = false;
            });
        }

        return { open: open };
    }());

    renderRows();
}());
