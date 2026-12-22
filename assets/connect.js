(() => {
    'use strict';
    const config = window.SCGC_CONFIG || {};
    let mapsPromise;
    const loadMaps = () => {
        if (window.google?.maps?.importLibrary) return Promise.resolve();
        if (!config.key) return Promise.reject(new Error('Google Maps is not configured.'));
        if (mapsPromise) return mapsPromise;
        mapsPromise = new Promise((resolve, reject) => {
            const callback = 'scgcMapsReady';
            const script = document.createElement('script');
            const timer = window.setTimeout(() => reject(new Error('Google Maps did not respond.')), 20000);
            window[callback] = () => { window.clearTimeout(timer); delete window[callback]; resolve(); };
            script.src = 'https://maps.googleapis.com/maps/api/js?' + new URLSearchParams({key: config.key, v: 'weekly', loading: 'async', callback});
            script.async = true;
            script.onerror = () => { window.clearTimeout(timer); reject(new Error('Google Maps could not load.')); };
            document.head.append(script);
        });
        return mapsPromise;
    };
    const details = async (id, fields) => {
        const {Place} = await google.maps.importLibrary('places');
        const place = new Place({id});
        await place.fetchFields({fields});
        return place;
    };
    const createMap = async (element, position) => {
        const {Map} = await google.maps.importLibrary('maps');
        return new Map(element, {center: position || {lat: 27.5, lng: -81.5}, zoom: position ? 15 : 7, mapId: config.mapId || 'DEMO_MAP_ID', streetViewControl: false, mapTypeControl: false});
    };
    const initAdmin = async () => {
        const search = document.getElementById('scgc-place-search');
        if (!search) return;
        const status = document.getElementById('scgc-place-status');
        const input = document.getElementById('scgc-place_id');
        const preview = document.getElementById('scgc-place-preview');
        let revision = 0;
        let marker;
        let map;
        const show = async (place, token) => {
            if (!place.location || token !== revision) return;
            const {AdvancedMarkerElement} = await google.maps.importLibrary('marker');
            if (token !== revision) return;
            preview.hidden = false;
            if (!map) map = await createMap(preview, place.location);
            if (token !== revision) return;
            if (marker) marker.map = null;
            marker = new AdvancedMarkerElement({map, position: place.location, title: place.displayName || 'Selected location'});
            map.setCenter(place.location);
            map.setZoom(16);
            status.textContent = [place.displayName, place.formattedAddress].filter(Boolean).join(' — ');
        };
        document.getElementById('scgc-clear-place')?.addEventListener('click', () => {
            revision++;
            input.value = '';
            if (marker) marker.map = null;
            preview.hidden = true;
            status.textContent = 'Google location removed. Save to apply.';
        });
        try {
            await loadMaps();
            const {PlaceAutocompleteElement} = await google.maps.importLibrary('places');
            const autocomplete = new PlaceAutocompleteElement();
            autocomplete.setAttribute('aria-label', 'Search Google Maps');
            search.append(autocomplete);
            autocomplete.addEventListener('gmp-select', async ({placePrediction}) => {
                const token = ++revision;
                try {
                    status.textContent = 'Checking selected location…';
                    const place = placePrediction.toPlace();
                    await place.fetchFields({fields: ['id', 'displayName', 'formattedAddress', 'location']});
                    if (token !== revision) return;
                    if (!place.id || !place.location) throw new Error('Location unavailable');
                    input.value = place.id;
                    await show(place, token);
                } catch {
                    if (token === revision) status.textContent = 'Unable to verify this result. Try another search.';
                }
            });
            if (input.value) {
                const token = ++revision;
                const place = await details(input.value, ['displayName', 'formattedAddress', 'location']);
                await show(place, token);
            } else status.textContent = 'Search by organization name or street address.';
        } catch {
            status.textContent = 'Google Maps is unavailable. Check Connect settings and API restrictions. You can still save the staff-maintained address.';
        }
    };

    const initPanel = (panel) => {
        const cards = Array.from(panel.querySelectorAll('.scgc-card'));
        const search = panel.querySelector('.scgc-search');
        const status = panel.querySelector('.scgc-map-status');
        const mapElement = panel.querySelector('.scgc-map');
        const noResults = panel.querySelector('.scgc-no-results');
        const placePromises = new Map();
        const pins = new Map();
        let map;
        let ready;
        let generation = 0;
        const getPlace = (id) => {
            if (!placePromises.has(id)) placePromises.set(id, details(id, ['location', 'formattedAddress']).catch(error => {placePromises.delete(id); throw error;}));
            return placePromises.get(id);
        };
        const ensureMap = () => {
            if (!ready) ready = (async () => {
                await loadMaps();
                map = await createMap(mapElement);
                await google.maps.importLibrary('marker');
                return map;
            })();
            return ready;
        };
        const visible = () => cards.filter(card => !card.hidden);
        const addPin = async (card) => {
            const id = card.dataset.place;
            if (!id) return null;
            const place = await getPlace(id);
            if (!place.location) return null;
            const address = card.querySelector('.scgc-address');
            if (address && !address.textContent.trim()) address.textContent = place.formattedAddress || '';
            if (!pins.has(id)) {
                const marker = new google.maps.marker.AdvancedMarkerElement({position: place.location, title: card.querySelector('h3').textContent, gmpClickable: true});
                marker.addEventListener('gmp-click', () => {
                    const target = visible().find(item => item.dataset.place === id);
                    if (target) { target.scrollIntoView({block: 'nearest', behavior: 'smooth'}); target.classList.add('scgc-highlight'); setTimeout(() => target.classList.remove('scgc-highlight'), 1500); }
                });
                pins.set(id, marker);
            }
            return pins.get(id);
        };
        const refresh = async () => {
            const token = ++generation;
            if (panel.hidden) return;
            const matches = visible();
            matches.forEach(card => {const button = card.querySelector('.scgc-show-map'); if (button) button.hidden = !config.key;});
            if (!config.key) {status.textContent = 'Map unavailable. Use the location list and directions links.'; mapElement.hidden = true; return;}
            try {
                await ensureMap();
                const candidates = matches.filter(card => card.dataset.place).filter((card, i, set) => set.findIndex(item => item.dataset.place === card.dataset.place) === i);
                // Bound initial Place Details requests. Additional locations can be selected individually.
                const chosen = candidates.slice(0, 25);
                const results = await Promise.allSettled(chosen.map(addPin));
                if (token !== generation || panel.hidden) return;
                pins.forEach(pin => {pin.map = null;});
                const bounds = new google.maps.LatLngBounds();
                let count = 0;
                results.forEach(result => {
                    if (result.status === 'fulfilled' && result.value) {result.value.map = map; bounds.extend(result.value.position); count++;}
                });
                if (count === 1) {map.setCenter(bounds.getCenter()); map.setZoom(15);}
                else if (count > 1) map.fitBounds(bounds, 50);
                status.textContent = count ? (count + ' mapped location' + (count === 1 ? '' : 's') + (candidates.length > 25 ? '. Showing up to 25; select any result to locate it.' : '.')) : 'No verified map pins available for these results.';
            } catch {
                if (token === generation) status.textContent = 'Map unavailable. Use the location list and directions links.';
            }
        };
        let debounce;
        search.addEventListener('input', () => {
            const query = search.value.trim().toLocaleLowerCase();
            cards.forEach(card => {card.hidden = !card.textContent.toLocaleLowerCase().includes(query);});
            noResults.hidden = visible().length > 0 || !cards.length;
            clearTimeout(debounce);
            debounce = setTimeout(refresh, 300);
        });
        cards.forEach(card => {
            card.querySelector('.scgc-show-map')?.addEventListener('click', async () => {
                try {
                    await ensureMap();
                    const pin = await addPin(card);
                    if (!pin) throw new Error();
                    pin.map = map;
                    map.setCenter(pin.position);
                    map.setZoom(16);
                    status.textContent = 'Showing ' + card.querySelector('h3').textContent;
                    mapElement.scrollIntoView({block: 'nearest', behavior: 'smooth'});
                } catch {status.textContent = 'This location could not be resolved. Try the directions link.';}
            });
        });
        return refresh;
    };
    const init = () => {
        initAdmin();
        document.querySelectorAll('.scgc-connect').forEach(root => {
            const panels = [...root.querySelectorAll('.scgc-panel')];
            const refreshers = panels.map(initPanel);
            const switches = [...root.querySelectorAll('.scgc-switch button')];
            const select = (value) => {
                switches.forEach(button => button.setAttribute('aria-pressed', String(button.dataset.view === value)));
                panels.forEach((panel, i) => {panel.hidden = panel.dataset.view !== value; if (!panel.hidden) refreshers[i]();});
            };
            switches.forEach(button => button.addEventListener('click', () => select(button.dataset.view)));
            if (switches.length) select(switches[0].dataset.view);
            else refreshers.forEach(refresh => refresh());
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, {once:true});
    else init();
})();
