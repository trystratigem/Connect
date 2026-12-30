(() => {
    'use strict';
    const config = window.SCGC_CONFIG || {};
    function createMapboxFinder(element, status, token) {
        const cache = new Map();
        const colors = {pantry:'#047b64',meal:'#b44724',delivery:'#74489a',event:'#1262ad'};
        const root = element.closest('.scgc-connect');
        let popup;
        let userPin;
        let origin;
        function details(cards, point) {
            const content = document.createElement('div');
            content.className = 'scgc-popup';
            cards.forEach(card => {
                const item = document.createElement('div');
                item.className = 'scgc-card';
                for (const node of card.children) {
                    if (!node.matches('button')) item.append(node.cloneNode(true));
                }
                content.append(item);
            });
            popup?.remove();
            popup = new window.mapboxgl.Popup({maxWidth:'320px',offset:20}).setLngLat(point).setDOMContent(content).addTo(map);
        }
        function distance(point) {
            const radians = degrees => degrees * Math.PI / 180;
            const dLat = radians(point[1]-origin[1]);
            const dLon = radians(point[0]-origin[0]);
            const a = Math.sin(dLat/2)**2 + Math.cos(radians(origin[1]))*Math.cos(radians(point[1]))*Math.sin(dLon/2)**2;
            return 7918 * Math.asin(Math.min(1,Math.sqrt(a)));
        }
        function sortNearby(cards) {
            if (!origin) return;
            const list = root.querySelector('.scgc-panel:not([hidden]) .scgc-list');
            const sorted = [...cards].sort((a,b) => Number(a.dataset.miles || Infinity) - Number(b.dataset.miles || Infinity));
            sorted.forEach(card => list.append(card));
        }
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
            root.dataset.mode = 'map';
            root.querySelectorAll('[data-mode]').forEach(button => button.setAttribute('aria-pressed',String(button.dataset.mode === 'map')));
            map.resize();
            details([card],point);
            map.flyTo({center: point, zoom: 15, duration: 500});
            element.scrollIntoView({block: 'nearest'});
            status.textContent = card.querySelector('h3').textContent;
        }

        async function render(cards) {
            const version = ++revision;
            popup?.remove();
            markers.forEach(marker => marker.remove());
            markers = [];
            const sites = new Map();
            cards.forEach(card => {
                const address = card.dataset.address;
                const button = card.querySelector('.scgc-show-map');
                if (button) button.hidden = !address || !window.mapboxgl;
                if (address) {
                    if (!sites.has(address)) sites.set(address, []);
                    sites.get(address).push(card);
                }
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
                        const group = batch[index][1];
                        const card = group[0];
                        if (origin) {
                            const miles = distance(point);
                            group.forEach(result => {
                                result.dataset.miles = miles;
                                const label = result.querySelector('.scgc-distance');
                                label.hidden = false;
                                label.textContent = miles.toFixed(1) + ' mi away';
                            });
                        }
                        const marker = new window.mapboxgl.Marker({color:colors[card.dataset.category]}).setLngLat(point).addTo(map);
                        const button = marker.getElement();
                        button.setAttribute('aria-label', card.querySelector('h3').textContent);
                        button.tabIndex = 0;
                        button.setAttribute('role','button');
                        const reveal = () => {
                            details(group,point);
                            element.closest('.scgc-panel').querySelectorAll('.scgc-highlight').forEach(item => item.classList.remove('scgc-highlight'));
                            card.classList.add('scgc-highlight');
                            if (card.offsetWidth) card.scrollIntoView({block:'nearest'});
                        };
                        button.addEventListener('click',reveal);
                        button.addEventListener('keydown',event => {
                            if (event.key === 'Enter' || event.key === ' ') {
                                event.preventDefault();
                                reveal();
                            }
                        });
                        markers.push(marker);
                        bounds.extend(point);
                    });
                }
                sortNearby(cards);
                if (markers.length) map.fitBounds(bounds, {padding:45, maxZoom:15, duration:0});
                status.textContent = markers.length + ' of ' + sites.size + ' addresses mapped.';
            } catch {
                element.hidden = true;
                status.textContent = 'Map unavailable. Use the list and directions links.';
            }
        }
        function nearby(point, cards) {
            origin = point;
            userPin?.remove();
            if (map && point) userPin = new window.mapboxgl.Marker({color:'#172d49'}).setLngLat(point).addTo(map);
            if (!origin) {
                cards.forEach(card => {
                    delete card.dataset.miles;
                    card.querySelector('.scgc-distance').hidden = true;
                    card.parentElement.append(card);
                });
            }
        }
        return {render, focus, nearby};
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
        const visible = () => cards.filter(card => !card.hidden);
        const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim();
        const now = panel.querySelector('.scgc-now');
        const near = panel.querySelector('.scgc-near');
        const dayButtons = Array.from(panel.querySelectorAll('[data-day]'));
        const refine = panel.querySelector('.scgc-refine');
        const options = panel.querySelector('.scgc-options');
        const dayNames = ['sun','mon','tue','wed','thu','fri','sat'];
        const clock = new Intl.DateTimeFormat('en-US', {timeZone:panel.dataset.zone,weekday:'short',day:'numeric',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
        const dayOf = iso => new Date(iso+'T12:00:00Z').getUTCDay();
        function matchesDay(card,day) {
            if (card.dataset.date) {
                const span = (Date.parse(card.dataset.until)-Date.parse(card.dataset.date))/86400000;
                return (day-dayOf(card.dataset.date)+7)%7 <= span;
            }
            return card.schedule.some(entry => entry.days.includes(day));
        }
        function openNow(card) {
            if (card.dataset.date) {
                const time = Date.now()/1000;
                return time >= Number(card.dataset.start) && time <= Number(card.dataset.end);
            }
            const parts = Object.fromEntries(clock.formatToParts(new Date()).map(part=>[part.type,part.value]));
            const day = dayNames.indexOf(parts.weekday.toLowerCase());
            const minute = Number(parts.hour)*60+Number(parts.minute);
            const week = Math.ceil(Number(parts.day)/7);
            return card.schedule.some(entry => entry.days.includes(day) && (!entry.weeks.length || entry.weeks.includes(week)) &&
                entry.start <= minute && minute < entry.end);
        }
        cards.forEach(card => {
            card.schedule = [];
            const lines = card.querySelector('.scgc-hours')?.innerText || '';
            for (const line of lines.toLowerCase().split(/[\n;]/)) {
                const firstTime = line.search(/\d{1,2}:\d\d\s*[ap]m/);
                if (firstTime === -1 || /closed|except|holiday|appointment|last |every other/.test(line)) continue;
                const rule = line.slice(0,firstTime);
                const days = [];
                const weeks = Array.from(rule.matchAll(/([1-5])(?:st|nd|rd|th)\b/g), match=>Number(match[1]));
                const words = Array.from(rule.matchAll(/\b(sun|mon|tue|wed|thu|fri|sat)[a-z]*/g));
                if (/daily|every day/.test(rule)) days.push(0,1,2,3,4,5,6);
                if (/weekdays/.test(rule)) days.push(1,2,3,4,5);
                words.forEach((word,index) => {
                    const value = dayNames.indexOf(word[1]);
                    const previous = words[index-1];
                    if (previous && /^\s*(?:-|–|to|through)\s*$/.test(rule.slice(previous.index+previous[0].length,word.index))) {
                        for (let i = (dayNames.indexOf(previous[1])+1)%7; i !== value; i=(i+1)%7) days.push(i);
                    }
                    days.push(value);
                });
                const minutes = (hour,min,am) => Number(hour)%12*60+Number(min)+(am==='pm'?720:0);
                for (const match of line.matchAll(/(\d{1,2}):(\d\d)\s*([ap]m)\s*[-–—]\s*(\d{1,2}):(\d\d)\s*([ap]m)/g)) {
                    card.schedule.push({days,weeks,start:minutes(...match.slice(1,4)),end:minutes(...match.slice(4,7))});
                }
            }
        });
        const filter = () => {
            const days = dayButtons.filter(button => button.getAttribute('aria-pressed') === 'true').map(button => Number(button.dataset.day));
            const terms = normalize(search.value).split(/\s+/).filter(Boolean);
            cards.forEach(card => {
                const content = normalize(card.textContent + ' ' + card.dataset.address);
                const services = card.querySelector('.scgc-services')?.textContent.split('\n').map(item => item.trim());
                const selected = service.value;
                const serviceMatch = !selected || (card.dataset.date ? selected === card.dataset.type : services?.includes(selected));
                const onDay = !days.length || days.some(day => matchesDay(card,day));
                const afterDate = !from?.value || card.dataset.until >= from.value;
                card.hidden = !serviceMatch || !onDay || !afterDate || !terms.every(term => content.includes(term)) ||
                    (now.getAttribute('aria-pressed') === 'true' && !openNow(card));
            });
            const count = visible().length;
            noResults.hidden = count > 0 || !cards.length;
            resultCount.textContent = count + ' of ' + cards.length + (panel.dataset.view === 'agencies' ? ' agencies' : ' distributions');
            reset.hidden = !service.value && !search.value && !from?.value && !days.length && now.getAttribute('aria-pressed') !== 'true' && near.getAttribute('aria-pressed') !== 'true';
        };
        const mapbox = config.mapbox && window.mapboxgl ? createMapboxFinder(mapElement, status, config.mapbox) : null;
        const refresh = async () => {
            if (panel.hidden) return;
            filter();
            const matches = visible();
            if (!cards.length) {
                panel.querySelector('.scgc-map-column').hidden = true;
                return;
            }
            if (mapbox) return mapbox.render(matches);
            panel.classList.add('scgc-list-only');
            panel.querySelector('.scgc-map-column').hidden = true;
        };
        let debounce;
        const changeFilters = () => {
            filter();
            clearTimeout(debounce);
            debounce = setTimeout(refresh, 250);
        };
        refine.addEventListener('click', () => {
            options.hidden = !options.hidden;
            refine.setAttribute('aria-expanded',String(!options.hidden));
            refine.querySelector('span').textContent = options.hidden ? '+' : '−';
        });
        for (const button of [now,...dayButtons]) {
            button.addEventListener('click', () => {
                button.setAttribute('aria-pressed',String(button.getAttribute('aria-pressed') !== 'true'));
                changeFilters();
            });
        }
        if (mapbox && navigator.geolocation) {
            near.hidden = false;
            near.addEventListener('click', () => {
                if (near.getAttribute('aria-pressed') === 'true') {
                    mapbox.nearby(null,cards);
                    near.setAttribute('aria-pressed','false');
                    changeFilters();
                    return;
                }
                near.disabled = true;
                navigator.geolocation.getCurrentPosition(position => {
                    near.disabled = false;
                    near.setAttribute('aria-pressed','true');
                    mapbox.nearby([position.coords.longitude,position.coords.latitude],cards);
                    changeFilters();
                }, () => {
                    near.disabled = false;
                    status.textContent = 'Location unavailable. Search by city or ZIP code.';
                }, {timeout:10000,maximumAge:60000});
            });
        }
        service?.addEventListener('change', changeFilters);
        search.addEventListener('input', changeFilters);
        from?.addEventListener('change', changeFilters);
        reset.addEventListener('click', () => {
            search.value = '';
            dayButtons.concat(now,near).forEach(button => button.setAttribute('aria-pressed','false'));
            mapbox?.nearby(null,cards);
            if (from) from.value = '';
            if (service) service.value = '';
            changeFilters();
            search.focus();
        });
        cards.forEach(card => {
            card.querySelector('.scgc-show-map')?.addEventListener('click', async () => {
                if (mapbox) return mapbox.focus(card);
            });
        });
        return refresh;
    };
    const init = () => {
        document.querySelectorAll('.scgc-connect').forEach(root => {
            const modes = root.querySelector('.scgc-modes');
            modes.hidden = !config.mapbox || !window.mapboxgl;
            root.dataset.mode = 'list';
            const panels = [...root.querySelectorAll('.scgc-panel')];
            const refreshers = panels.map(initPanel);
            const switches = [...root.querySelectorAll('.scgc-switch button')];
            modes.querySelectorAll('button').forEach(button => button.addEventListener('click', () => {
                root.dataset.mode = button.dataset.mode;
                modes.querySelectorAll('button').forEach(item => item.setAttribute('aria-pressed',String(item === button)));
                panels.forEach((panel,i) => { if (!panel.hidden) refreshers[i](); });
            }));
            const select = (value) => {
                root.dataset.mode = 'list';
                modes.querySelectorAll('button').forEach(item => item.setAttribute('aria-pressed',String(item.dataset.mode === 'list')));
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

