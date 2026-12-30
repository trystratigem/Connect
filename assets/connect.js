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
        const address = document.getElementById('scgc-address');
        const preview = document.getElementById('scgc-place-preview');
        const lookup = document.getElementById('scgc-geocode');
        const confirm = document.getElementById('scgc-confirm-place');
        const pinConfirmed = document.getElementById('scga-pin-confirmed');
        let revision = 0;
        let marker, map, candidate;
        let lastAddress = address.value.trim();
        let lastLookup = '';
        const reset = () => {
            revision++;
            candidate = null;
            confirm.hidden = true;
            input.value = '';
            if (pinConfirmed) pinConfirmed.value = '0';
            if (marker) marker.map = null;
            preview.hidden = true;
        };
        const show = async (place, token, pending = false) => {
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
            const label = [place.displayName, place.formattedAddress].filter(Boolean).join(' — ');
            status.textContent = label + (pending ? ' — verify the map and confirm this pin.' : ' — linked.');
        };
        const geocode = async (force = false) => {
            const query = address.value.trim();
            if (query.length < 8 || (!force && query === lastLookup)) return;
            lastLookup = query;
            reset();
            const token = revision;
            lookup.disabled = true;
            status.textContent = 'Looking up the address…';
            try {
                await loadMaps();
                const {Geocoder} = await google.maps.importLibrary('geocoding');
                const {results} = await new Geocoder().geocode({address: query});
                if (token !== revision) return;
                const result = results[0];
                const addressLevel = result?.types?.some(type => ['street_address', 'premise', 'subpremise'].includes(type));
                if (results.length !== 1 || !result?.place_id || result.partial_match || !addressLevel) {
                    status.textContent = 'No unique street address match. Add city, state and ZIP code, or select a result below.';
                    return;
                }
                candidate = result.place_id;
                await show({location: result.geometry.location, formattedAddress: result.formatted_address}, token, true);
                if (token === revision && candidate) confirm.hidden = false;
            } catch {
                if (token === revision) status.textContent = 'Address lookup unavailable. Check the Google API key and Geocoding API, or use the place search.';
            } finally {
                lookup.disabled = false;
            }
        };
        address.addEventListener('input', () => {
            if (address.value.trim() !== lastAddress) {
                lastAddress = address.value.trim();
                lastLookup = '';
                reset();
                status.textContent = 'Address changed. Verify a new map pin before publishing.';
            }
        });
        address.addEventListener('blur', () => {
            if (!input.value && config.key) geocode();
        });
        lookup.addEventListener('click', () => geocode(true));
        confirm.addEventListener('click', () => {
            if (!candidate) return;
            input.value = candidate;
            if (pinConfirmed) pinConfirmed.value = '1';
            candidate = null;
            confirm.hidden = true;
            status.textContent = 'Map pin confirmed. Save or publish this location to apply.';
        });
        document.getElementById('scgc-clear-place')?.addEventListener('click', () => {
            reset();
            lastLookup = address.value.trim();
            status.textContent = 'Google location removed. Save to apply.';
        });
        try {
            await loadMaps();
            const {PlaceAutocompleteElement} = await google.maps.importLibrary('places');
            const autocomplete = new PlaceAutocompleteElement();
            autocomplete.setAttribute('aria-label', 'Search Google Maps');
            search.append(autocomplete);
            autocomplete.addEventListener('gmp-select', async ({placePrediction}) => {
                reset();
                const token = revision;
                try {
                    status.textContent = 'Checking selected location…';
                    const place = placePrediction.toPlace();
                    await place.fetchFields({fields: ['id', 'displayName', 'formattedAddress', 'location']});
                    if (token !== revision) return;
                    if (!place.id || !place.location) throw new Error('Location unavailable');
                    candidate = place.id;
                    await show(place, token, true);
                    if (token === revision && candidate) confirm.hidden = false;
                } catch {
                    if (token === revision) status.textContent = 'Unable to verify this result. Try another search.';
                }
            });
            if (input.value) {
                const token = ++revision;
                const place = await details(input.value, ['displayName', 'formattedAddress', 'location']);
                await show(place, token);
            } else if (address.value.trim()) {
                geocode();
            } else status.textContent = 'Enter a street address or search by organization name.';
        } catch {
            status.textContent = 'Google Maps is unavailable. Check Connect settings and API restrictions. You can still save the staff-maintained address.';
        }
    };

    function createMapboxFinder(element, status, token) {
        const cache = new Map();
        let map;
        let markers = [];
        let revision = 0;

        // Keep temporary geocoding results only for this page view.
        async function locate(address) {
            if (!cache.has(address)) {
                const params = new URLSearchParams({q: address, limit: '1', autocomplete: 'false', access_token: token});
                const request = fetch('https://api.mapbox.com/search/geocode/v6/forward?' + params)
                    .then(response => {
                        if (!response.ok) throw new Error();
                        return response.json();
                    })
                    .then(data => data.features[0]?.geometry.coordinates)
                    .catch(() => { cache.delete(address); return null; });
                cache.set(address, request);
            }
            return cache.get(address);
        }

        async function focus(card) {
            const point = await locate(card.dataset.address);
            if (!point || !map) {
                status.textContent = 'Could not locate this address. Use the directions link.';
                return;
            }
            map.flyTo({center: point, zoom: 15, duration: 500});
            element.scrollIntoView({block: 'nearest'});
            status.textContent = card.querySelector('h3').textContent;
        }

        async function render(cards) {
            const version = ++revision;
            markers.forEach(marker => marker.remove());
            markers = [];
            const sites = new Map();
            cards.forEach(card => {
                const address = card.dataset.address;
                const button = card.querySelector('.scgc-show-map');
                if (button) button.hidden = !address || !window.mapboxgl;
                if (address && !sites.has(address)) sites.set(address, card);
            });
            if (!window.mapboxgl || !sites.size) {
                element.hidden = true;
                status.textContent = 'Use the list and directions links to find food.';
                return;
            }
            element.hidden = false;
            try {
                if (!map) {
                    map = new window.mapboxgl.Map({container: element, accessToken: token, style: 'mapbox://styles/mapbox/streets-v12', center: [-80.38,27.45], zoom: 8});
                    map.addControl(new window.mapboxgl.NavigationControl());
                    map.on('error', () => { status.textContent = 'Map unavailable. Use the directions links.'; });
                }
                map.resize();
                status.textContent = 'Finding locations…';
                const bounds = new window.mapboxgl.LngLatBounds();
                const entries = Array.from(sites.entries());
                for (let i = 0; i < entries.length; i += 5) {
                    const batch = entries.slice(i,i+5);
                    const points = await Promise.all(batch.map(([address]) => locate(address)));
                    if (revision !== version) return;
                    points.forEach((point,index) => {
                        if (!point) return;
                        const card = batch[index][1];
                        const marker = new window.mapboxgl.Marker({color:'#087561'}).setLngLat(point).addTo(map);
                        const button = marker.getElement();
                        button.setAttribute('aria-label', card.querySelector('h3').textContent);
                        button.addEventListener('click', () => {
                            card.scrollIntoView({block:'nearest'});
                            card.querySelector('.scgc-show-map')?.focus({preventScroll:true});
                        });
                        markers.push(marker);
                        bounds.extend(point);
                    });
                }
                if (markers.length) map.fitBounds(bounds, {padding:45, maxZoom:15, duration:0});
                status.textContent = markers.length + ' of ' + sites.size + ' addresses mapped.';
            } catch {
                element.hidden = true;
                status.textContent = 'Map unavailable. Use the list and directions links.';
            }
        }
        return {render, focus};
    }

    const initPanel = (panel) => {
        const cards = Array.from(panel.querySelectorAll('.scgc-card'));
        const service = panel.querySelector('.scgc-service');
        const search = panel.querySelector('.scgc-search');
        const status = panel.querySelector('.scgc-map-status');
        const mapElement = panel.querySelector('.scgc-map');
        const noResults = panel.querySelector('.scgc-no-results');
        const resultCount = panel.querySelector('.scgc-result-count');
        const from = panel.querySelector('.scgc-from');
        const reset = panel.querySelector('.scgc-reset');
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
        const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim();
        const filter = () => {
            const terms = normalize(search.value).split(/\s+/).filter(Boolean);
            cards.forEach(card => {
                const content = normalize(card.textContent);
                const services = card.querySelector('.scgc-services')?.textContent.split('\n').map(item => item.trim());
                card.hidden = Boolean(service?.value && !services?.includes(service.value)) || !terms.every(term => content.includes(term)) ||
                    Boolean(from?.value && card.dataset.date < from.value);
            });
            const count = visible().length;
            noResults.hidden = count > 0 || !cards.length;
            resultCount.textContent = count + ' of ' + cards.length + (panel.dataset.view === 'agencies' ? ' agencies' : ' distributions');
            reset.hidden = !service?.value && !search.value && !from?.value;
        };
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
        const mapbox = config.mapbox ? createMapboxFinder(mapElement, status, config.mapbox) : null;
        const refresh = async () => {
            const token = ++generation;
            if (panel.hidden) return;
            filter();
            const matches = visible();
            if (!cards.length) {
                panel.querySelector('.scgc-map-column').hidden = true;
                return;
            }
            if (mapbox) return mapbox.render(matches);
            matches.forEach(card => {const button = card.querySelector('.scgc-show-map'); if (button) button.hidden = !config.key;});
            if (!config.key) {status.textContent = 'Map unavailable. Use the location list and directions links.'; mapElement.hidden = true; return;}
            if (!matches.some(card => card.dataset.place)) {
                pins.forEach(pin => {pin.map = null;});
                mapElement.hidden = true;
                status.textContent = 'No verified map pins available for these results.';
                return;
            }
            mapElement.hidden = false;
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
                if (token === generation) {
                    mapElement.hidden = true;
                    matches.forEach(card => {const button = card.querySelector('.scgc-show-map'); if (button) button.hidden = true;});
                    status.textContent = 'Map unavailable. Use the location list and directions links.';
                }
            }
        };
        let debounce;
        const changeFilters = () => {
            generation++;
            filter();
            clearTimeout(debounce);
            debounce = setTimeout(refresh, 250);
        };
        service?.addEventListener('change', changeFilters);
        search.addEventListener('input', changeFilters);
        from?.addEventListener('change', changeFilters);
        reset.addEventListener('click', () => {
            search.value = '';
            if (from) from.value = '';
            if (service) service.value = '';
            changeFilters();
            search.focus();
        });
        cards.forEach(card => {
            card.querySelector('.scgc-show-map')?.addEventListener('click', async () => {
                if (mapbox) return mapbox.focus(card);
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

