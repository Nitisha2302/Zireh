@livewireScripts
<script src="{{ asset('assets/vendor/libs/jquery/jquery.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/popper/popper.js') }}"></script>
<script src="{{ asset('assets/vendor/js/bootstrap.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/node-waves/node-waves.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/pickr/pickr.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/perfect-scrollbar/perfect-scrollbar.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/hammer/hammer.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/i18n/i18n.js') }}"></script>

<script src="{{ asset('assets/vendor/js/menu.js') }}"></script>

<!-- endbuild -->

<!-- Vendors JS -->
<script src="{{ asset('assets/vendor/libs/@form-validation/popular.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/@form-validation/bootstrap5.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/@form-validation/auto-focus.js') }}"></script>

<!-- Vendors JS -->
<script src="{{ asset('assets/vendor/libs/select2/select2.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/tagify/tagify.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/bootstrap-select/bootstrap-select.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/typeahead-js/typeahead.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/bloodhound/bloodhound.js') }}"></script>

<!-- Main JS -->
<script src="{{ asset('assets/js/main.js') }}"></script>

<!-- Page JS -->
<script src="{{ asset('assets/js/pages-auth.js') }}"></script>
<script src="{{ asset('assets/js/forms-selects.js') }}"></script>
<script src="{{ asset('assets/js/forms-tagify.js') }}"></script>
<script src="{{ asset('assets/js/forms-typeahead.js') }}"></script>

<script src="{{ asset('assets/vendor/libs/moment/moment.js') }}"></script>
<script src="{{ asset('assets/vendor/libs/bootstrap-daterangepicker/bootstrap-daterangepicker.js') }}"></script>
{{-- <script src="{{ asset('assets/vendor/libs/jquery-timepicker/jquery-timepicker.js') }}"></script> --}}
{{-- <script src="{{ asset('assets/vendor/libs/pickr/pickr.js') }}"></script> --}}
{{-- <script src="{{ asset('assets/js/forms-pickers.js') }}"></script> --}}
<script>
    document.addEventListener('DOMContentLoaded', initializeAdminMobileMenu);
    document.addEventListener('livewire:navigated', initializeAdminMobileMenu);

    function initializeAdminMobileMenu() {
        const html = document.documentElement;
        const overlay = document.querySelector('.layout-overlay');
        const toggles = document.querySelectorAll('.layout-menu-toggle');
        const mobileBreakpoint = 1200;

        if (!overlay || !toggles.length) {
            return;
        }

        toggles.forEach(toggle => {
            if (toggle.dataset.mobileMenuBound === 'true') {
                return;
            }

            toggle.dataset.mobileMenuBound = 'true';
            toggle.addEventListener('click', event => {
                if (window.innerWidth >= mobileBreakpoint) {
                    return;
                }

                event.preventDefault();
                html.classList.toggle('layout-menu-expanded');
            });
        });

        if (overlay.dataset.mobileMenuBound !== 'true') {
            overlay.dataset.mobileMenuBound = 'true';
            overlay.addEventListener('click', () => {
                html.classList.remove('layout-menu-expanded');
            });
        }

        if (window.__adminMobileMenuResizeBound !== true) {
            window.__adminMobileMenuResizeBound = true;
            window.addEventListener('resize', () => {
                if (window.innerWidth >= mobileBreakpoint) {
                    html.classList.remove('layout-menu-expanded');
                }
            });
        }
    }
</script>
<script
    src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
    crossorigin=""
></script>
<script>
    window.__cargoMapInstances = window.__cargoMapInstances || {};

    window.createOpenStreetMapTileLayer = function () {
        return window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors',
        });
    };

    window.searchOpenStreetMapLocation = async function (query) {
        const trimmed = (query || '').trim();
        if (!trimmed) {
            return null;
        }

        const url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=' + encodeURIComponent(trimmed);
        const response = await fetch(url, {
            headers: {
                'Accept': 'application/json',
            },
        });

        if (!response.ok) {
            throw new Error('OpenStreetMap search request failed with status ' + response.status);
        }

        const results = await response.json();
        if (!Array.isArray(results) || results.length === 0) {
            return null;
        }

        const lat = Number(results[0].lat);
        const lng = Number(results[0].lon);
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
            return null;
        }

        return {
            lat: Number(lat.toFixed(7)),
            lng: Number(lng.toFixed(7)),
            displayName: results[0].display_name || trimmed,
        };
    };

    window.initOrUpdateCargoRouteMap = function (elId, tracking) {
        if (!tracking || !tracking.route || !window.L) {
            return;
        }
        const container = document.getElementById(elId);
        if (!container) {
            return;
        }

        const route = tracking.route;
        const poly = Array.isArray(route.polyline) ? route.polyline : [];
        if (poly.length < 2) {
            return;
        }

        let state = window.__cargoMapInstances[elId];
        if (!state || state.container !== container) {
            if (state && state.map) {
                try { state.map.remove(); } catch (e) {}
            }
            const map = window.L.map(container, {
                zoomControl: true,
                attributionControl: false,
                scrollWheelZoom: false,
            });
            window.L.control.attribution({ prefix: false }).addTo(map);
            window.createOpenStreetMapTileLayer().addTo(map);
            state = {
                container: container,
                map: map,
                layerGroup: window.L.layerGroup().addTo(map),
                fitted: false,
                routeSignature: null,
            };
            window.__cargoMapInstances[elId] = state;
        }

        state.layerGroup.clearLayers();

        const fullLatLngs = poly.map(pt => [pt.lat, pt.lng]);
        window.L.polyline(fullLatLngs, {
            color: '#94a3b8',
            weight: 4,
            opacity: 0.7,
            dashArray: '6, 8',
        }).addTo(state.layerGroup);

        const progress = Math.max(0, Math.min(1, Number(tracking.progress || 0)));
        const activeLatLngs = [];
        for (let i = 0; i < poly.length; i++) {
            const pt = poly[i];
            if (pt.t <= progress) {
                activeLatLngs.push([pt.lat, pt.lng]);
            } else {
                if (activeLatLngs.length > 0 && route.truck) {
                    activeLatLngs.push([route.truck.lat, route.truck.lng]);
                }
                break;
            }
        }
        if (progress >= 1.0 && activeLatLngs.length < fullLatLngs.length) {
            activeLatLngs.splice(0, activeLatLngs.length, ...fullLatLngs);
        }

        if (activeLatLngs.length >= 2) {
            window.L.polyline(activeLatLngs, {
                color: progress >= 1 ? '#28c76f' : '#0d6efd',
                weight: 5,
                opacity: 0.95,
            }).addTo(state.layerGroup);
        }

        const pins = Array.isArray(route.pins) ? route.pins : [];
        pins.forEach(pin => {
            const reached = progress + 0.0001 >= Number(pin.t || 0);
            const marker = window.L.circleMarker([pin.lat, pin.lng], {
                radius: 6,
                color: '#ffffff',
                weight: 2,
                fillColor: reached ? '#28c76f' : '#64748b',
                fillOpacity: 1,
            }).addTo(state.layerGroup);
            if (pin.label) {
                marker.bindTooltip(pin.label, { direction: 'top' });
            }
        });

        if (route.truck) {
            const stage = tracking.tracking_stage || '';
            const badgeClass = progress >= 1
                ? 'is-arrived'
                : (stage === 'arrived_at_border' || stage === 'sorting' ? 'is-paused' : '');
            const truckHtml = `<div class="cargo-truck-badge ${badgeClass}">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M5 17h14v-5H5z"/><path d="M5 12l2-5h7l2 5"/><circle cx="7.5" cy="17.5" r="2.5"/><circle cx="16.5" cy="17.5" r="2.5"/>
                </svg>
            </div>`;
            const truckIcon = window.L.divIcon({
                className: 'cargo-truck-marker-wrap',
                html: truckHtml,
                iconSize: [34, 34],
                iconAnchor: [17, 17],
            });
            window.L.marker([route.truck.lat, route.truck.lng], {
                icon: truckIcon,
                zIndexOffset: 500,
            }).addTo(state.layerGroup);
        }

        const routeSignature = fullLatLngs.map(pt => `${pt[0]},${pt[1]}`).join('|');
        if (!state.fitted || state.routeSignature !== routeSignature) {
            state.map.fitBounds(window.L.latLngBounds(fullLatLngs), { padding: [24, 24] });
            state.fitted = true;
            state.routeSignature = routeSignature;
        }
        setTimeout(() => state.map.invalidateSize(), 60);
    };

    window.__warehousePickerMaps = window.__warehousePickerMaps || {};

    window.initWarehouseCoordinateMap = function (elId, options) {
        if (!window.L) {
            return null;
        }
        const container = document.getElementById(elId);
        if (!container) {
            return null;
        }

        const hasCoords = options.lat !== null && options.lat !== '' && options.lng !== null && options.lng !== '';
        const initLat = hasCoords ? Number(options.lat) : Number(options.defaultLat || 38.5598);
        const initLng = hasCoords ? Number(options.lng) : Number(options.defaultLng || 68.7870);
        const initZoom = hasCoords ? (options.readonly ? 14 : 12) : 6;
        const isReadonly = Boolean(options.readonly);

        let state = window.__warehousePickerMaps[elId];
        if (state && state.container === container) {
            return state;
        }
        if (state && state.map) {
            try { state.map.remove(); } catch (e) {}
        }

        const map = window.L.map(container, {
            center: [initLat, initLng],
            zoom: initZoom,
            attributionControl: false,
            scrollWheelZoom: false,
        });

        window.L.control.attribution({ prefix: false }).addTo(map);
        window.createOpenStreetMapTileLayer().addTo(map);

        const marker = window.L.marker([initLat, initLng], {
            draggable: !isReadonly,
        });

        if (hasCoords || !isReadonly) {
            marker.addTo(map);
        }

        const publishCoords = (latlng) => {
            if (typeof options.onSelect === 'function') {
                options.onSelect(
                    Number(latlng.lat.toFixed(7)),
                    Number(latlng.lng.toFixed(7))
                );
            }
        };

        if (!isReadonly) {
            map.on('click', (event) => {
                if (!map.hasLayer(marker)) {
                    marker.addTo(map);
                }
                marker.setLatLng(event.latlng);
                publishCoords(event.latlng);
            });

            marker.on('dragend', () => {
                publishCoords(marker.getLatLng());
            });
        }

        state = {
            container,
            map,
            marker,
            setPosition(lat, lng, pan = true) {
                const parsedLat = Number(lat);
                const parsedLng = Number(lng);
                if (!Number.isFinite(parsedLat) || !Number.isFinite(parsedLng)) {
                    return;
                }
                if (!map.hasLayer(marker)) {
                    marker.addTo(map);
                }
                marker.setLatLng([parsedLat, parsedLng]);
                if (pan) {
                    map.setView([parsedLat, parsedLng], Math.max(map.getZoom(), 11));
                }
            },
            clearPosition() {
                marker.setLatLng([Number(options.defaultLat || 38.5598), Number(options.defaultLng || 68.7870)]);
                map.setView([Number(options.defaultLat || 38.5598), Number(options.defaultLng || 68.7870)], 5);
            },
        };

        window.__warehousePickerMaps[elId] = state;
        setTimeout(() => map.invalidateSize(), 80);

        return state;
    };
</script>
