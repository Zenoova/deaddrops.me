import { Controller } from '@hotwired/stimulus';
import { createBasemap } from '../lib/basemap.js';

const VIEW_STORAGE_KEY = 'deaddrops:view';

// Below Tailwind's "sm" breakpoint the drawer is a bottom sheet (see templates/map/index.html.twig).
const MOBILE_QUERY = window.matchMedia('(max-width: 639.98px)');
// Pulling the bottom sheet down by more than this closes it.
const SWIPE_CLOSE_DISTANCE = 80;

const PALETTES = {
    light: { fg: '#171717', bg: '#ffffff', dead: '#a3a3a3', found: '#eab308', notFound: '#1e3a8a' },
    dark: { fg: '#fafafa', bg: '#0a0a0a', dead: '#525252', found: '#facc15', notFound: '#1e3a8a' },
};

const STATUSES = ['working', 'unconfirmed', 'dead'];
const STATUSES_KEY = 'deaddrops.map.statuses';

/*
 * Drives the full-screen map rendered by Symfony UX Map (Leaflet):
 *  - loads the drops of the visible area from the API (/api/markers): zoomed out, the server groups them in clusters
 *    (drawn as counts), zoomed in they come one by one (drawn on a canvas);
 *  - draws the background (white or black map, following the theme), see lib/basemap.js;
 *  - opens drops and the "add a drop" form in the drawer (a Turbo Frame inside the oddwhy Drawer);
 *  - lets the user pick the position of a new drop on the map;
 *  - shows the user's own position (it never leaves the browser);
 *  - flies to the places picked in the city search.
 *
 * The drawer is a side panel on large screens and a bottom sheet on small ones (swipe its handle down to close it).
 */
export default class extends Controller {
    static targets = ['map', 'sheet', 'dialog', 'frame', 'counter', 'handle', 'locateButton', 'statusItem', 'randomButton'];

    static values = {
        markersUrl: String,
        randomUrl: String,
        showUrl: String,
        newUrl: String,
        homeUrl: String,
        homeTitle: String,
        basemap: Object,
        openUrl: String,
        selectedId: Number,
        restoreView: Boolean,
        premium: Boolean,
    };

    map = null;
    basemap = null;
    L = null;
    markers = new Map(); // drop id => canvas dot
    clusters = new Map(); // cluster key => Leaflet marker with a count
    renderer = null;
    pickMarker = null;
    creating = false;
    fetchController = null;
    fetchTimer = null;
    locationWatch = null;
    locationMarker = null;
    locationAccuracy = null;
    lastLocation = null;
    flyToNextLocation = false;

    connect() {
        this.themeObserver = new MutationObserver(() => this.applyTheme());
        this.themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
        this.onDialogClose = () => this.drawerClosed();
        this.dialogTarget.addEventListener('close', this.onDialogClose);
    }

    disconnect() {
        this.themeObserver?.disconnect();
        this.dialogTarget.removeEventListener('close', this.onDialogClose);
        this.fetchController?.abort();
        clearTimeout(this.fetchTimer);
        this.basemap?.destroy();
        this.basemap = null;
        this.stopLocating();
        this.map = null;
    }

    // --- Map ---------------------------------------------------------------

    mapConnected(event) {
        const { map, L } = event.detail;
        this.map = map;
        this.L = L;
        this.renderer = L.canvas({ padding: 0.5, tolerance: 8 });
        // The background loads on its own: a failure there must never prevent the drops from showing.
        createBasemap(L, map, { ...this.basemapValue, dark: this.isDark() })
            .then((basemap) => {
                if (this.map !== map) {
                    // The page changed while the background was loading.
                    basemap.destroy();

                    return;
                }
                this.basemap = basemap;
                basemap.setDark(this.isDark());
            })
            .catch((error) => console.error('The map background could not be loaded.', error));

        if (this.restoreViewValue) {
            this.restoreView();
        }

        map.on('moveend', () => {
            this.saveView();
            this.scheduleFetch();
        });
        map.on('click', (e) => this.mapClicked(e));

        this.fetchMarkers();
        this.resumeLocating();

        if (this.openUrlValue) {
            // A drop page opened directly comes with its drawer already rendered by the server.
            const preloaded = this.frameTarget.querySelector('[data-deaddrop-panel]') !== null;
            this.openDrawer(this.openUrlValue, { push: false, load: !preloaded });
            // Opened on a drop: the map is centered on it, move it out from under the drawer.
            if (this.selectedIdValue) {
                requestAnimationFrame(() => this.reveal(map.getCenter(), false));
            }
        }
    }

    isDark() {
        return document.documentElement.classList.contains('dark');
    }

    applyTheme() {
        this.basemap?.setDark(this.isDark());
        this.markers.forEach((marker, id) => marker.setStyle(this.markerStyle(marker.options.status, id === this.selectedIdValue, marker.options.progress)));
    }

    palette() {
        return this.isDark() ? PALETTES.dark : PALETTES.light;
    }

    markerStyle(status, selected = false, progress = null) {
        const p = this.palette();
        const base = { renderer: this.renderer, status, progress, bubblingMouseEvents: false };
        const size = selected ? 4 : 0;

        // Where the member stands: yellow when they found the drop, dark blue when they looked for it in vain
        if (progress === 'found' || progress === 'not_found') {
            const found = progress === 'found';

            return { ...base, radius: (status === 'dead' ? 5 : 6) + size, weight: 2, color: found && !selected ? p.bg : p.fg, fillColor: found ? p.found : p.notFound, fillOpacity: 1, opacity: 1 };
        }

        if (status === 'working') {
            return { ...base, radius: 6 + size, weight: 2, color: selected ? p.fg : p.bg, fillColor: p.fg, fillOpacity: 1, opacity: 1 };
        }
        if (status === 'dead') {
            return { ...base, radius: 4 + size, weight: selected ? 2 : 0, color: p.fg, fillColor: p.dead, fillOpacity: 0.9, opacity: 1 };
        }

        return { ...base, radius: 5 + size, weight: 2, color: p.fg, fillColor: p.bg, fillOpacity: 1, opacity: 1 };
    }

    /**
     * The statuses the member chose to see (Premium): all of them until they choose, and for everybody else.
     */
    shownStatuses() {
        if (!this.premiumValue) {
            return [...STATUSES];
        }
        try {
            const saved = JSON.parse(localStorage.getItem(STATUSES_KEY) ?? 'null');
            const valid = Array.isArray(saved) ? STATUSES.filter((status) => saved.includes(status)) : [];

            return valid.length > 0 ? valid : [...STATUSES];
        } catch {
            return [...STATUSES];
        }
    }

    statusQuery() {
        const shown = this.shownStatuses();

        return shown.length === STATUSES.length ? '' : `&status=${shown.join(',')}`;
    }

    /** Ticks the menu items the member chose. */
    statusItemTargetConnected(item) {
        const checked = this.shownStatuses().includes(item.dataset.status);
        item.setAttribute('aria-checked', String(checked));
        item.querySelector('[data-checkbox-indicator]')?.toggleAttribute('hidden', !checked);
    }

    /** A status was ticked or unticked in the menu (after the menu itself updated the item). */
    toggleStatus() {
        const shown = this.statusItemTargets.filter((item) => item.getAttribute('aria-checked') === 'true').map((item) => item.dataset.status);
        if (shown.length === 0) {
            // At least one status stays: an empty map would look broken
            this.statusItemTargets.forEach((item) => this.statusItemTargetConnected(item));

            return;
        }
        try {
            localStorage.setItem(STATUSES_KEY, JSON.stringify(shown));
        } catch {
            // The choice is then kept until the page is reloaded
        }
        this.fetchMarkers();
    }

    /**
     * "A random drop" button: flies to a drop picked by the server and opens it.
     */
    async random() {
        if (!this.map || this.creating || this.randomLoading) {
            return;
        }
        this.randomLoading = true;
        this.randomButtonTarget.disabled = true;
        try {
            const response = await fetch(this.randomUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) {
                return;
            }
            const drop = await response.json();
            const target = this.L.latLng(drop.latitude, drop.longitude);
            this.select(drop.id);
            // Once there, move the drop out from under the drawer
            this.map.once('moveend', () => this.reveal(target));
            this.map.flyTo(target, Math.max(this.map.getZoom(), 15));
        } catch (error) {
            console.error(error);
        } finally {
            this.randomLoading = false;
            this.randomButtonTarget.disabled = false;
        }
    }

    scheduleFetch() {
        clearTimeout(this.fetchTimer);
        this.fetchTimer = setTimeout(() => this.fetchMarkers(), 250);
    }

    async fetchMarkers() {
        if (!this.map) {
            return;
        }

        // On the first load the container may not be laid out yet: the bounds would be a single point.
        this.map.invalidateSize({ pan: false });
        const size = this.map.getSize();
        if (!size.x || !size.y) {
            requestAnimationFrame(() => this.fetchMarkers());

            return;
        }

        const bounds = this.map.getBounds().pad(0.25);
        const bbox = [
            bounds.getWest(),
            Math.max(-90, bounds.getSouth()),
            bounds.getEast(),
            Math.min(90, bounds.getNorth()),
        ].map((n) => n.toFixed(5)).join(',');

        this.fetchController?.abort();
        this.fetchController = new AbortController();

        try {
            const zoom = Math.round(this.map.getZoom());
            const response = await fetch(`${this.markersUrlValue}?bbox=${encodeURIComponent(bbox)}&zoom=${zoom}${this.statusQuery()}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: this.fetchController.signal,
            });
            if (!response.ok) {
                return;
            }
            this.renderMarkers(await response.json());
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.error(error);
            }
        }
    }

    renderMarkers(rows) {
        const seenDrops = new Set();
        const seenClusters = new Set();
        let total = 0;

        for (const row of rows) {
            total += row.count;
            if (row.count > 1) {
                seenClusters.add(row.key);
                this.renderCluster(row);
                continue;
            }

            const id = row.deaddropId;
            seenDrops.add(id);
            const existing = this.markers.get(id);
            if (existing) {
                existing.setLatLng([row.latitude, row.longitude]);
                if (existing.options.status !== row.status || existing.options.progress !== (row.progress ?? null)) {
                    existing.setStyle(this.markerStyle(row.status, id === this.selectedIdValue, row.progress ?? null));
                }
                continue;
            }

            const marker = this.L.circleMarker([row.latitude, row.longitude], this.markerStyle(row.status, id === this.selectedIdValue, row.progress ?? null));
            marker.on('click', () => this.select(id));
            marker.addTo(this.map);
            this.markers.set(id, marker);
        }

        this.markers.forEach((marker, id) => {
            if (!seenDrops.has(id)) {
                marker.remove();
                this.markers.delete(id);
            }
        });
        this.clusters.forEach((marker, key) => {
            if (!seenClusters.has(key)) {
                marker.remove();
                this.clusters.delete(key);
            }
        });

        if (this.hasCounterTarget) {
            this.counterTarget.textContent = `${total.toLocaleString()} drop${total === 1 ? '' : 's'} in view`;
        }
    }

    renderCluster(row) {
        const existing = this.clusters.get(row.key);
        if (existing) {
            existing.setLatLng([row.latitude, row.longitude]);
            if (existing.options.count !== row.count) {
                existing.options.count = row.count;
                existing.setIcon(this.clusterIcon(row));
            }

            return;
        }

        const marker = this.L.marker([row.latitude, row.longitude], {
            icon: this.clusterIcon(row),
            count: row.count,
            title: `${row.count.toLocaleString()} drops, ${row.working.toLocaleString()} working`,
            riseOnHover: true,
        });
        // Zoom in on the cluster to split it.
        marker.on('click', () => {
            if (!this.creating) {
                this.map.flyTo(marker.getLatLng(), Math.min(this.map.getZoom() + 2, this.map.getMaxZoom()));
            }
        });
        marker.addTo(this.map);
        this.clusters.set(row.key, marker);
    }

    clusterIcon({ count }) {
        const size = count < 10 ? 30 : count < 100 ? 36 : count < 1000 ? 44 : 52;
        const label = count < 1000 ? String(count) : `${(count / 1000).toFixed(count < 10000 ? 1 : 0)}k`;

        return this.L.divIcon({
            className: '',
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
            html: `<span class="flex size-full cursor-pointer items-center justify-center rounded-full border-2 border-background bg-foreground text-xs font-semibold text-background shadow-md ring-4 ring-foreground/15 transition hover:scale-110">${label}</span>`,
        });
    }

    restoreView() {
        try {
            const view = JSON.parse(localStorage.getItem(VIEW_STORAGE_KEY) || 'null');
            if (view && Number.isFinite(view.lat) && Number.isFinite(view.lng) && Number.isFinite(view.zoom)) {
                this.map.setView([view.lat, view.lng], view.zoom, { animate: false });
            }
        } catch {
            localStorage.removeItem(VIEW_STORAGE_KEY);
        }
    }

    saveView() {
        const center = this.map.getCenter();
        localStorage.setItem(VIEW_STORAGE_KEY, JSON.stringify({ lat: center.lat, lng: center.lng, zoom: this.map.getZoom() }));
    }

    // --- Map actions ------------------------------------------------------

    /*
     * "Add the visible drops to a list": puts the visible area in the link before Turbo follows it.
     */
    withVisibleBounds(event) {
        if (!this.map) {
            return;
        }
        const bounds = this.map.getBounds();
        const bbox = [
            bounds.getWest(),
            Math.max(-90, bounds.getSouth()),
            bounds.getEast(),
            Math.min(90, bounds.getNorth()),
        ].map((n) => n.toFixed(5)).join(',');
        const url = new URL(event.currentTarget.href, window.location.href);
        url.searchParams.set('bbox', bbox);
        event.currentTarget.href = url.toString();
    }

    // --- Place search -----------------------------------------------------

    /*
     * A place was picked in the search box (see place_search_controller.js).
     */
    goToPlace(event) {
        const { latitude, longitude, zoom } = event.detail;
        this.map?.flyTo([latitude, longitude], zoom);
    }

    // --- User position ----------------------------------------------------

    /*
     * "Show my position" button: starts following the position and centers the map on it.
     */
    locate() {
        if (!navigator.geolocation || !this.map) {
            return;
        }
        if (this.lastLocation) {
            this.map.flyTo(this.lastLocation, Math.max(this.map.getZoom(), 15));
        } else {
            this.flyToNextLocation = true;
        }
        this.startLocating();
    }

    /*
     * The user already allowed the location for this site: show the dot right away, without moving the map.
     */
    async resumeLocating() {
        try {
            const permission = await navigator.permissions?.query({ name: 'geolocation' });
            if (permission?.state === 'granted') {
                this.startLocating();
            }
        } catch {
            // Permissions API not available: wait for the button.
        }
    }

    startLocating() {
        if (this.locationWatch !== null || !navigator.geolocation) {
            return;
        }
        this.setLocateState('searching');
        this.locationWatch = navigator.geolocation.watchPosition(
            (position) => this.locationFound(position),
            (error) => this.locationFailed(error),
            { enableHighAccuracy: true, timeout: 20000, maximumAge: 10000 },
        );
    }

    stopLocating() {
        if (this.locationWatch !== null) {
            navigator.geolocation.clearWatch(this.locationWatch);
            this.locationWatch = null;
        }
        this.locationMarker?.remove();
        this.locationAccuracy?.remove();
        this.locationMarker = null;
        this.locationAccuracy = null;
    }

    locationFound({ coords }) {
        if (!this.map) {
            return;
        }
        const latlng = [coords.latitude, coords.longitude];
        this.lastLocation = latlng;

        if (!this.locationMarker) {
            this.locationAccuracy = this.L.circle(latlng, {
                radius: coords.accuracy,
                color: '#3b82f6',
                weight: 1,
                opacity: 0.5,
                fillColor: '#3b82f6',
                fillOpacity: 0.1,
                interactive: false,
            }).addTo(this.map);
            this.locationMarker = this.L.marker(latlng, {
                icon: this.L.divIcon({
                    className: '',
                    html: '<span class="relative flex size-4"><span class="absolute inline-flex size-full animate-ping rounded-full bg-blue-500/60"></span><span class="relative inline-flex size-4 rounded-full border-2 border-white bg-blue-500 shadow-md"></span></span>',
                    iconSize: [16, 16],
                    iconAnchor: [8, 8],
                }),
                interactive: false,
                keyboard: false,
                zIndexOffset: 1000,
                title: 'Your position',
            }).addTo(this.map);
        } else {
            this.locationMarker.setLatLng(latlng);
            this.locationAccuracy.setLatLng(latlng).setRadius(coords.accuracy);
        }

        this.setLocateState('active');
        if (this.flyToNextLocation) {
            this.flyToNextLocation = false;
            this.map.flyTo(latlng, Math.max(this.map.getZoom(), 15));
        }
    }

    locationFailed(error) {
        if (error.code === error.PERMISSION_DENIED) {
            this.stopLocating();
            this.setLocateState('denied');
        } else if (!this.lastLocation) {
            // Position unavailable or too slow: keep watching, it may come later.
            this.setLocateState('searching');
        }
        this.flyToNextLocation = false;
    }

    setLocateState(state) {
        if (!this.hasLocateButtonTarget) {
            return;
        }
        const button = this.locateButtonTarget;
        button.dataset.state = state;
        const titles = {
            searching: 'Looking for your position…',
            active: 'Center on my position',
            denied: 'Location is blocked: allow it in your browser settings',
        };
        button.title = titles[state] ?? 'Show my position';
        button.setAttribute('aria-label', button.title);
    }

    // --- Drawer ------------------------------------------------------------

    select(id) {
        if (this.creating) {
            return;
        }
        this.setSelected(id);
        this.openDrawer(`${this.showUrlValue}${id}`);
        const marker = this.markers.get(id);
        if (marker) {
            this.reveal(marker.getLatLng());
        }
    }

    /*
     * Pans the map so a point is not hidden by the drawer: in the top part of the screen above the bottom sheet,
     * or to the right of the side panel.
     */
    reveal(latlng, animate = true) {
        if (!this.map) {
            return;
        }
        const size = this.map.getSize();
        const point = this.map.latLngToContainerPoint(latlng);
        let dx = 0;
        let dy = 0;

        if (MOBILE_QUERY.matches) {
            const sheetTop = size.y * 0.3; // the sheet is at most 70% of the screen high
            const headerBottom = 64;
            dx = point.x - size.x / 2;
            dy = point.y - (headerBottom + sheetTop) / 2;
        } else {
            const panelRight = this.dialogTarget.getBoundingClientRect().width || 448;
            const visibleCenter = panelRight + (size.x - panelRight) / 2;
            if (point.x < panelRight + 40) {
                dx = point.x - visibleCenter;
            }
        }

        if (Math.abs(dx) > 1 || Math.abs(dy) > 1) {
            this.map.panBy([dx, dy], { animate });
        }
    }

    // --- Bottom sheet swipe ---------------------------------------------------

    dragStart(event) {
        if (!MOBILE_QUERY.matches) {
            return;
        }
        const dialog = this.dialogTarget;
        const startY = event.clientY;
        let distance = 0;
        dialog.style.transition = 'none';
        this.handleTarget.setPointerCapture?.(event.pointerId);

        const move = (e) => {
            distance = Math.max(0, e.clientY - startY);
            dialog.style.transform = `translateY(${distance}px)`;
        };
        const end = () => {
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);
            dialog.style.transition = '';

            if (distance > SWIPE_CLOSE_DISTANCE) {
                // Slide out from where the finger left it, then close.
                dialog.style.transform = 'translateY(100%)';
                dialog.addEventListener('transitionend', () => {
                    dialog.style.transform = '';
                    this.closeDrawer();
                }, { once: true });
                setTimeout(() => {
                    if (dialog.style.transform) {
                        dialog.style.transform = '';
                        this.closeDrawer();
                    }
                }, 400);
            } else {
                dialog.style.transform = '';
            }
        };

        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', end);
        window.addEventListener('pointercancel', end);
    }

    setSelected(id) {
        const previous = this.markers.get(this.selectedIdValue);
        previous?.setStyle(this.markerStyle(previous.options.status, false, previous.options.progress));
        this.selectedIdValue = id || 0;
        const current = this.markers.get(this.selectedIdValue);
        if (current) {
            current.setStyle(this.markerStyle(current.options.status, true, current.options.progress));
            current.bringToFront();
        }
    }

    openDrawer(url, { push = true, load = true } = {}) {
        if (push && window.location.pathname !== url) {
            window.history.pushState({ drawer: url }, '', url);
        }
        if (!load) {
            // Already there
        } else if (this.frameTarget.getAttribute('src') === url) {
            this.frameTarget.reload();
        } else {
            this.frameTarget.src = url;
        }

        const dialog = this.dialogTarget;
        dialog.removeAttribute('data-closing');
        if (!dialog.open) {
            // Non-modal: the map stays usable while the drawer is open.
            dialog.show();
        }
    }

    closeDrawer() {
        if (this.dialogTarget.open) {
            this.dialogTarget.close();
        }
    }

    drawerClosed() {
        this.stopCreating();
        this.setSelected(0);
        if (this.homeTitleValue) {
            document.title = this.homeTitleValue;
        }
        if (window.location.pathname !== this.homeUrlValue) {
            window.history.pushState({}, '', this.homeUrlValue);
        }
    }

    popState() {
        const path = window.location.pathname;
        // A drop, or the logbook form of a drop
        const match = path.match(/^\/d\/(\d+)(?:\/log)?$/);
        if (match) {
            this.setSelected(Number(match[1]));
            this.openDrawer(path, { push: false });
        } else if (path === this.newUrlValue) {
            this.openDrawer(path, { push: false });
        } else {
            this.closeDrawer();
        }
    }

    frameLoaded(event) {
        if (event.target !== this.frameTarget) {
            return;
        }
        const frame = this.frameTarget;
        // Read from the content: Turbo keeps the attributes of the frame element from one drop to the next.
        const id = Number(frame.querySelector('[data-deaddrop-panel]')?.dataset.deaddropPanel || 0);
        const title = frame.querySelector('[data-deaddrop-title]')?.dataset.deaddropTitle;
        if (title) {
            document.title = title;
        }
        const isForm = frame.querySelector('[data-pick]') !== null;

        if (isForm) {
            this.startPicking();
        } else {
            this.stopCreating();
        }

        if (id) {
            // The logbook form gives its own URL; going there adds a history entry so "back" returns to the drop.
            const url = frame.querySelector('[data-deaddrop-url]')?.dataset.deaddropUrl || `${this.showUrlValue}${id}`;
            if (window.location.pathname !== url) {
                const entering = url.endsWith('/log');
                window.history[entering ? 'pushState' : 'replaceState']({ drawer: url }, '', url);
            }
            frame.querySelector('.overflow-y-auto')?.scrollTo(0, 0);
            this.setSelected(id);
            // A drop was added or its status changed: refresh the dots.
            this.fetchMarkers();
        }
    }

    // --- Adding a drop -----------------------------------------------------

    startCreating() {
        this.setSelected(0);
        this.openDrawer(this.newUrlValue);
    }

    startPicking() {
        this.creating = true;
        this.mapTarget.style.cursor = 'crosshair';
        this.pickInputs().forEach((input) => {
            input.addEventListener('change', this.onPickInputChange ??= () => this.syncPickFromInputs());
        });
        this.syncPickFromInputs();
    }

    stopCreating() {
        this.creating = false;
        if (this.mapTarget) {
            this.mapTarget.style.cursor = '';
        }
        this.pickMarker?.remove();
        this.pickMarker = null;
    }

    pickInputs() {
        return [
            this.frameTarget.querySelector('[data-pick="latitude"]'),
            this.frameTarget.querySelector('[data-pick="longitude"]'),
        ].filter(Boolean);
    }

    mapClicked(event) {
        if (!this.creating) {
            return;
        }
        this.placePick(event.latlng);
    }

    placePick(latlng) {
        const wrapped = latlng.wrap();
        const [lat, lng] = this.pickInputs();
        if (!lat || !lng) {
            return;
        }
        lat.value = wrapped.lat.toFixed(7);
        lng.value = wrapped.lng.toFixed(7);
        this.syncPickFromInputs();
    }

    syncPickFromInputs() {
        const [lat, lng] = this.pickInputs().map((input) => parseFloat(input.value));
        if (!Number.isFinite(lat) || !Number.isFinite(lng)) {
            return;
        }
        if (!this.pickMarker) {
            this.pickMarker = this.L.marker([lat, lng], {
                draggable: true,
                autoPan: true,
                icon: this.L.divIcon({
                    className: '',
                    html: '<span class="block size-5 -translate-y-1 rounded-full border-4 border-background bg-foreground shadow-lg ring-2 ring-foreground"></span>',
                    iconSize: [20, 20],
                    iconAnchor: [10, 10],
                }),
            }).addTo(this.map);
            this.pickMarker.on('dragend', () => this.placePick(this.pickMarker.getLatLng()));
        } else {
            this.pickMarker.setLatLng([lat, lng]);
        }
    }
}
