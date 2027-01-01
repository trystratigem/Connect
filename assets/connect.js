(() => {
    'use strict';
    const config = window.SCGC_CONFIG || {};
    function paintSymbol(element, image) {
        if (!element || !image || !/^[a-z0-9+/]+=*$/i.test(image)) return;
        element.classList.add('scgc-symbol');
        element.style.setProperty('--marker-mask','url("data:image/svg+xml;base64,' + image + '")');
    }

    function createMapboxFinder(element, status, token, palette) {
        const cache = new Map();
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
                    if (node.matches('.scgc-show-map')) continue;
                    const copy = node.cloneNode(true);
                    if (copy.matches('.scgc-info')) {
                        copy.removeAttribute('aria-describedby');
                        copy.setAttribute('aria-expanded','false');
                    }
                    item.append(copy);
                }
                item.querySelectorAll('.scgc-show-map').forEach(control => control.remove());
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
        let firstRender = true;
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
                if (button) button.hidden = !address || card.dataset.cancelled === '1' || !window.mapboxgl;
                if (address && card.dataset.cancelled !== '1') {
                    if (!sites.has(address)) sites.set(address, []);
                    sites.get(address).push(card);
                }
            });
            if (!cards.length) {
                status.textContent = 'No locations match your filters.';
                return;
            }
            element.closest('.scgc-panel').classList.remove('scgc-list-only');
            if (!window.mapboxgl || !sites.size) {
                element.closest('.scgc-panel').classList.add('scgc-list-only');
                element.hidden = true;
                status.textContent = 'Use the list and directions links to find food.';
                return;
            }
            element.hidden = false;
            try {
                if (!map) {
                    map = new window.mapboxgl.Map({container: element, accessToken: token, style: 'mapbox://styles/mapbox/streets-v12', center: [-80.38,27.45], zoom: 8});
                    map.addControl(new window.mapboxgl.NavigationControl());
                    if (window.mapboxgl.FullscreenControl && document.fullscreenEnabled) {
                        map.addControl(new window.mapboxgl.FullscreenControl({container:element}), 'top-left');
                    }
                    if (!document.fullscreenEnabled && window.HTMLDialogElement) {
                        const dialog = document.createElement('dialog');
                        dialog.className = 'scgc-map-dialog';
                        const parent = element.parentNode;
                        parent.append(dialog);
                        const expand = document.createElement('button');
                        expand.type = 'button';
                        expand.className = 'scgc-expand';
                        expand.setAttribute('aria-expanded','false');
                        expand.setAttribute('aria-label','Full screen map');
                        element.append(expand);
                        expand.addEventListener('click', () => {
                            if (dialog.open) return dialog.close();
                            popup?.remove();
                            dialog.append(element);
                            dialog.showModal();
                            expand.setAttribute('aria-label','Exit full screen');
                            expand.setAttribute('aria-expanded','true');
                            map.resize();
                            expand.focus();
                        });
                        dialog.addEventListener('close', () => {
                            parent.prepend(element);
                            expand.setAttribute('aria-label','Full screen map');
                            expand.setAttribute('aria-expanded','false');
                            map.resize();
                            expand.focus();
                        });
                    }
                    map.on('error', () => {
                        status.textContent = 'Map unavailable. Use the directions links in the list.';
                        if (!map.isStyleLoaded()) element.closest('.scgc-panel').classList.add('scgc-list-only');
                    });
                    map.on('load', () => {
                        element.closest('.scgc-panel').classList.remove('scgc-list-only');
                        map.resize();
                    });
                }
                map.resize();
                status.textContent = 'Finding locations…';
                const bounds = new window.mapboxgl.LngLatBounds();
                const animate = firstRender;
                firstRender = false;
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
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'scgc-dot';
                        const kinds = new Set(group.flatMap(item=>item.choices));
                        button.style.setProperty('--pin', card.dataset.color);
                        const face = document.createElement('span');
                        face.className = 'scgc-face';
                        const active = [...new Map(group.flatMap(item=>item.renderedIcons || [])
                            .map(symbol=>[symbol.index,symbol])).values()].slice(0,3);
                        if (active.length) {
                            button.classList.add('scgc-symbol-pin');
                            face.classList.add('scgc-symbols');
                            for (const entry of active) {
                                const glyph = document.createElement('i');
                                glyph.setAttribute('aria-hidden','true');
                                glyph.style.setProperty('--pin',entry.color);
                                paintSymbol(glyph,entry.image);
                                face.append(glyph);
                            }
                        } else if (kinds.size > 1 && !config.color) {
                            const slices = [...kinds].map((kind, i) =>
                                palette[kind % palette.length] + ' ' +
                                (100*i/kinds.size) + '% ' + (100*(i+1)/kinds.size) + '%');
                            face.style.background = 'conic-gradient(' + slices.join(',') + ')';
                        }
                        button.append(face);
                        if (animate) face.hidden = true;
                        const marker = new window.mapboxgl.Marker({element:button,anchor:'center'}).setLngLat(point).addTo(map);
                        button.setAttribute('aria-label', card.querySelector('h3').textContent);
                        button.tabIndex = 0;
                        button.setAttribute('role','button');
                        const reveal = () => {
                            details(group,point);
                            element.closest('.scgc-panel').querySelectorAll('.scgc-highlight').forEach(item => item.classList.remove('scgc-highlight'));
                            card.classList.add('scgc-highlight');
                            if (card.offsetWidth) card.scrollIntoView({block:'nearest'});
                        };
                        button.addEventListener('mouseenter', () => details(group,point));
                        button.addEventListener('click',reveal);
                        markers.push(marker);
                        bounds.extend(point);
                    });
                }
                sortNearby(cards);
                if (!markers.length) {
                    element.closest('.scgc-panel').classList.add('scgc-list-only');
                    status.textContent = 'No matching pins. Use the list and directions links.';
                    return;
                }
                map.fitBounds(bounds, {padding:45, maxZoom:15, duration:0});
                if (animate) {
                    markers.forEach((marker, index) => {
                        const face = marker.getElement().firstElementChild;
                        face.hidden = false;
                        face.style.setProperty("--delay", (index * 55 % 480) + "ms");
                        face.classList.add("scgc-enter");
                    });
                }
                status.textContent = markers.length + ' of ' + sites.size + ' addresses mapped.';
            } catch {
                element.hidden = true;
                element.closest('.scgc-panel').classList.add('scgc-list-only');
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

    function initCalendar(panel) {
        const calendar = panel.querySelector('.scgc-calendar');
        if (!calendar) return () => {};
        const agenda = calendar.querySelector('.scgc-agenda');
        const grid = calendar.querySelector('.scgc-month-grid');
        const heading = calendar.querySelector('h3');
        const filters = [...calendar.querySelectorAll('select[data-group]')];
        const reset = calendar.querySelector('.scgc-reset');
        const stops = JSON.parse(calendar.dataset.stops);
        // Civil dates use UTC arithmetic so a visitor's time zone cannot shift a stop.
        const date = key => new Date(key + 'T00:00:00Z');
        const iso = day => day.toISOString().slice(0,10);
        const add = (day,n) => new Date(day.getTime()+n*86400000);
        const weekday = day => (day.getUTCDay()+6)%7;
        const label = (day,options) => day.toLocaleDateString('en-US',{timeZone:'UTC',...options});
        const full = day => label(day,{weekday:'long',month:'long',day:'numeric',year:'numeric'});
        const clock = time => {
            const [hour,minutes] = time.split(':');
            return (Number(hour)%12 || 12) + ':' + minutes + (hour<12 ? ' AM' : ' PM');
        };
        const closed = new Set(JSON.parse(calendar.dataset.closed || '[]'));
        const zone = calendar.dataset.zone || 'UTC';
        const fixed = zone.match(/^([+-])(\d{2}):(\d{2})$/);
        const minutes = fixed ? (Number(fixed[2])*60+Number(fixed[3]))*(fixed[1]==='-'?-1:1) : 0;
        const local = new Intl.DateTimeFormat('en-US',{
            timeZone:fixed?'UTC':zone,year:'numeric',month:'2-digit',day:'2-digit',
            hour:'2-digit',minute:'2-digit',hourCycle:'h23'
        });
        function siteTime() {
            if (!calendar.dataset.zone) return {day:calendar.dataset.today, time:'00:00'};
            const values = Object.fromEntries(local.formatToParts(new Date(Date.now()+minutes*60000)).map(part=>[part.type,part.value]));
            return {day:values.year+'-'+values.month+'-'+values.day,time:values.hour+':'+values.minute};
        }
        let today = date(siteTime().day);
        const monday = day => add(day,-weekday(day));
        const inMonth = day => iso(day).slice(0,7) === iso(today).slice(0,7);
        function allowed(day) {
            const delta = (monday(day)-monday(today))/86400000;
            return delta>=0 && delta<=28;
        }
        let selected = today;
        let view = calendar.dataset.periodStart === 'month' ? 'month' : 'week';
        const make = (tag,cls,text) => {
            const node = document.createElement(tag);
            node.className = cls;
            if (text !== undefined) node.textContent = text;
            return node;
        };

        function occurrences(start,limit) {
            const days = new Map();
            const firstKey = iso(start), limitKey = iso(limit);
            for (const stop of stops) {
                if (filters.some(input=>input.value && !stop.groups?.[input.dataset.group]?.includes(input.value))) continue;
                const dates = new Set(Object.keys(stop.changes || {}));
                const offset = (stop.day - weekday(start) + 7)%7;
                for (let d=add(start,offset); d<limit; d=add(d,7)) dates.add(iso(d));
                for (const original of dates) {
                    const change = stop.changes?.[original] || {};
                    const actual = change.date || original;
                    if (actual < firstKey || actual >= limitKey) continue;
                    if (!days.has(actual)) days.set(actual,[]);
                    const occurrence = {...stop,...change,original};
                    if (closed.has(actual)) occurrence.status = 'Cancelled';
                    days.get(actual).push(occurrence);
                }
            }
            for (const visits of days.values()) visits.sort((a,b)=>a.start.localeCompare(b.start));
            return days;
        }

        function updateActive() {
            const now = siteTime();
            const instant = now.day+'T'+now.time;
            if (!grid.hidden) {
                grid.querySelectorAll('[data-calendar-day]').forEach(cell=>{
                    const live = cell.dataset.calendarDay === now.day &&
                        cell.times.some(stop=>stop.status!=='Cancelled' && stop.start<=now.time && now.time<stop.end);
                    cell.classList.toggle('scgc-live-day',live);
                });
            }
            agenda.querySelectorAll('[data-start]').forEach(card=>{
                const active = card.dataset.start <= instant && instant < card.dataset.end;
                card.classList.toggle('scgc-live',active);
                card.querySelector('.scgc-live-label').hidden = !active;
            });
        }

        function dayCard(key,visits) {
            const block = make('div','scgc-market-day');
            const day = date(key);
            if (key === iso(today)) block.classList.add('scgc-today');
            block.append(make('h4','',label(day,{weekday:'long',month:'short',day:'numeric'})));
            for (const stop of visits) {
                const card = make('article','scgc-stop');
                if (stop.status) {
                    const cancelled = stop.status === 'Cancelled';
                    const message = cancelled ? 'Cancelled' : 'Rescheduled from ' + label(date(stop.original),{month:'short',day:'numeric'});
                    card.append(make('strong',cancelled?'scgc-cancel':'scgc-moved',message));
                }
                const title = make('h5','');
                const destination = 'https://www.google.com/maps/dir/?api=1&destination=' + encodeURIComponent(stop.address);
                const directions = text => {
                    const link = make('a','scgc-stop-directions',text);
                    link.href = destination;
                    link.target = '_blank';
                    link.rel = 'noopener noreferrer';
                    link.setAttribute('aria-label',text+' · Get directions to '+stop.name);
                    return link;
                };
                title.append(directions(stop.name));
                const address = make('p','');
                address.append(directions(stop.display_address || stop.address));
                card.append(make('time','',clock(stop.start)+' – '+clock(stop.end)),title,address);
                if (stop.status !== 'Cancelled') {
                    card.dataset.start = key+'T'+stop.start;
                    card.dataset.end = key+'T'+stop.end;
                    card.append(make('strong','scgc-live-label','Happening now'));
                }
                block.append(card);
            }
            return block;
        }

        function monthGrid(first,limit,days) {
            grid.replaceChildren();
            for (const day of ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']) grid.append(make('span','scgc-weekday',day));
            for (let i=0;i<weekday(first);i++) grid.append(make('span',''));
            for (let d=first;d<limit;d=add(d,1)) {
                const key = iso(d);
                const visits = days.get(key) || [];
                const cell = make('button','scgc-day-cell',String(d.getUTCDate()));
                cell.type = 'button';
                cell.dataset.calendarDay = key;
                cell.times = visits;
                cell.setAttribute('aria-pressed',String(key===iso(selected)));
                if (key===iso(today)) cell.setAttribute('aria-current','date');
                const active = visits.filter(visit=>visit.status!=='Cancelled').length;
                const cancelled = visits.length-active;
                const counts = [];
                if (active) counts.push(active + (active===1?' stop':' stops'));
                if (cancelled) counts.push(cancelled+' cancelled');
                if (visits.length) {
                    const count = make('span','scgc-day-total',String(visits.length));
                    count.append(make('span','scgc-day-unit',visits.length===1?' stop':' stops'));
                    cell.append(count);
                    if (!active) cell.classList.add('scgc-day-off');
                }
                cell.setAttribute('aria-label',full(d)+', '+(counts.join(', ') || 'No stops'));
                cell.addEventListener('click',()=>{
                    selected = d;
                    grid.querySelector('[aria-pressed=true]')?.setAttribute('aria-pressed','false');
                    cell.setAttribute('aria-pressed','true');
                    showDay(days);
                    updateActive();
                });
                grid.append(cell);
            }
        }
        function showDay(days) {
            const key = iso(selected);
            agenda.replaceChildren(dayCard(key,days.get(key) || []));
            if (!days.has(key)) agenda.append(make('p','scgc-muted','No stops for this date.'));
        }
        function render(pickFirst=false) {
            const weekly = view === 'week';
            if (!weekly && !inMonth(selected)) selected = today;
            if (weekly && !allowed(selected)) selected = today;
            const first = weekly ? add(selected,-weekday(selected)) : new Date(Date.UTC(selected.getUTCFullYear(),selected.getUTCMonth(),1));
            const limit = weekly ? add(first,7) : new Date(Date.UTC(first.getUTCFullYear(),first.getUTCMonth()+1,1));
            const days = occurrences(first,limit);
            const keys = [...days.keys()].sort();
            const short = new Intl.DateTimeFormat('en-US',{timeZone:'UTC',month:'short',day:'numeric',year:'numeric'});
            const last = add(limit,-1);
            heading.textContent = weekly
                ? (short.formatRange ? short.formatRange(first,last) : short.format(first)+' – '+short.format(last))
                : label(first,{month:'long',year:'numeric'});
            calendar.querySelectorAll('[data-step]').forEach(button => {
                button.hidden = !weekly;
                button.disabled = !allowed(add(first,Number(button.dataset.step)*7));
            });
            calendar.querySelectorAll('[data-period]').forEach(button => button.setAttribute('aria-pressed',String(view===button.dataset.period)));
            if (reset) reset.hidden = filters.every(input=>!input.value);
            grid.hidden = weekly;
            agenda.replaceChildren();
            if (weekly) {
                for (const key of keys) agenda.append(dayCard(key,days.get(key)));
                if (!keys.length) agenda.append(make('p','scgc-muted','No stops for this week.'));
            } else {
                if (pickFirst && keys.length && !days.has(iso(selected))) {
                    selected = date(keys.find(key=>key>=iso(selected)) || keys[0]);
                }
                monthGrid(first,limit,days);
                showDay(days);
            }
            updateActive();
        }
        calendar.querySelectorAll('[data-period]').forEach(button => button.addEventListener('click',()=>{
            view = button.dataset.period;
            render(true);
        }));
        calendar.querySelectorAll('[data-step]').forEach(button => button.addEventListener('click',()=>{
            const next = add(selected,Number(button.dataset.step)*7);
            if (view!=='week' || !allowed(next)) return;
            selected = next;
            render(true);
        }));
        calendar.querySelector('[data-current]').addEventListener('click',()=>{selected=today;render();});
        filters.forEach(input=>input.addEventListener('change',()=>render(true)));
        reset?.addEventListener('click',()=>{filters.forEach(input=>input.value='');render(true);});
        function tick() {
            const now = siteTime();
            if (now.day !== iso(today)) {
                const wasToday = iso(selected) === iso(today);
                today = date(now.day);
                if (wasToday) selected = today;
                render();
            } else updateActive();
        }
        let initialized = false;
        return () => {
            if (initialized) return tick();
            initialized = true;
            render(true);
            if (calendar.dataset.zone) {
                const timer = window.setInterval(()=>{
                    if (!calendar.isConnected) return window.clearInterval(timer);
                    if (!panel.hidden) tick();
                },15000);
            }
        };
    }

    const initPanel = (panel) => {
        const cards = Array.from(panel.querySelectorAll('.scgc-card'));
        const search = panel.querySelector('.scgc-search');
        const status = panel.querySelector('.scgc-map-status');
        const mapElement = panel.querySelector('.scgc-map');
        const noResults = panel.querySelector('.scgc-no-results');
        const resultCount = panel.querySelector('.scgc-result-count');
        const from = panel.querySelector('.scgc-from');
        const reset = panel.querySelector('.scgc-reset');
        const visible = () => cards.filter(card => !card.hidden);
        const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase().trim();
        const zip = panel.querySelector('.scgc-zip');
        const near = panel.querySelector('.scgc-near');
        const dayButtons = [...panel.querySelectorAll('[data-day]')];
        const choices = [...panel.querySelectorAll('[data-choice]')];
        const groups = Array.from(panel.querySelectorAll('select[data-group]'));
        const refine = panel.querySelector('.scgc-refine');
        const options = panel.querySelector('.scgc-options');
        const toolbar = panel.querySelector('.scgc-toolbar');
        if (window.ResizeObserver) {
            const observer = new ResizeObserver(() => {
                const collapsible = getComputedStyle(refine).display !== 'none';
                options.hidden = collapsible && refine.getAttribute('aria-expanded') !== 'true';
                if (!collapsible) {
                    refine.setAttribute('aria-expanded','false');
                }
            });
            observer.observe(toolbar);
        }
        const weekdays = ['sun','mon','tue','wed','thu','fri','sat'];
        const palette = config.color ? [config.color] : ['#137261','#c54d21','#6644ad','#1460a9','#ab2265','#087895','#826209'];
        const names = new Map();
        function serviceIndex(value) {
            const key = normalize(value).trim();
            if (names.has(key)) return names.get(key);
            if (key === 'pantry') return names.get('food pantry');
            if (key === 'food pantry') return names.get('pantry');
        }
        function serviceDots(card) {
            const title = card.querySelector('h3');
            if (!title || !card.choices.length) return;
            const multiple = card.choices.length > 1;
            const dots = document.createElement(multiple ? 'button' : 'span');
            dots.type = 'button';
            dots.className = multiple ? 'scgc-info scgc-dots' : 'scgc-dots';
            dots.dataset.help = 'Services: ' + card.choices.map(i => choices[i].value).join(', ');
            dots.setAttribute('aria-label',dots.dataset.help);
            if (multiple) dots.setAttribute('aria-expanded','false');
            card.choices.forEach(index => {
                const dot = document.createElement('i');
                dot.setAttribute('aria-hidden','true');
                dot.style.setProperty('--pin',palette[index % palette.length]);
                paintSymbol(dot,choices[index].dataset.icon);
                dots.append(dot);
            });
            title.prepend(dots);
        }
        choices.forEach((input,index) => {
            names.set(normalize(input.value).trim(), index);
            const label = input.closest('label');
            label.style.setProperty('--pin',palette[index%palette.length]);
            if (input.dataset.icon) paintSymbol(label.querySelector('i'),input.dataset.icon);
        });

        // A weekly filter is independent of current time. Retain posted time exceptions on the card.
        function parseDays(text) {
            const days = new Set();
            for (const line of text.toLowerCase().split(/[\n;]/)) {
                if (/closed/.test(line)) continue;
                const rule = line.split(/\d{1,2}:\d\d/)[0];
                if (/daily|every day/.test(rule)) weekdays.forEach((_,i)=>days.add(i));
                if (/weekdays/.test(rule)) [1,2,3,4,5].forEach(i=>days.add(i));
                const words = [...rule.matchAll(/\b(sun|mon|tue|wed|thu|fri|sat)[a-z]*/g)];
                words.forEach((word,index) => {
                    const day = weekdays.indexOf(word[1]);
                    const previous = words[index-1];
                    if (previous && /^\s*(?:-|–|—|to|through)\s*$/.test(rule.slice(previous.index+previous[0].length,word.index))) {
                        for (let i=(weekdays.indexOf(previous[1])+1)%7; i!==day; i=(i+1)%7) days.add(i);
                    }
                    days.add(day);
                });
            }
            return days;
        }
        const weekday = iso => new Date(iso+'T12:00:00Z').getUTCDay();
        function matchesDay(card, day) {
            if (!card.dataset.date) return card.days.has(day);
            const span = (Date.parse(card.dataset.until)-Date.parse(card.dataset.date))/86400000;
            return (day-weekday(card.dataset.date)+7)%7 <= span;
        }
        cards.forEach(card => {
            card.days = parseDays(card.querySelector('.scgc-hours')?.innerText || '');
            const services = card.querySelector('.scgc-services');
            if (card.dataset.date) {
                const type = names.get(normalize(card.dataset.type).trim());
                card.choices = type === undefined ? [] : [type];
            } else {
                const raw = card.dataset.services || services?.innerText || services?.textContent || '';
                const labels = raw.split(/\r?\n/).flatMap(line =>
                    names.has(normalize(line).trim()) ? [line] : line.split(/[,;|]/));
                card.choices = [...new Set(labels.map(serviceIndex).filter(index => index !== undefined))];
                serviceDots(card);
            }
            card.groups = JSON.parse(card.dataset.groups || '{}');
            card.searchText = normalize(card.textContent + ' ' + card.dataset.address);
        });
        const filter = () => {
            const days = dayButtons.filter(button => button.checked).map(button => Number(button.dataset.day));
            const selected = choices.filter(input => input.checked).map(input => Number(input.dataset.choice));
            const terms = normalize(search.value).split(/\s+/).filter(Boolean);
            const postal = zip.value.trim();
            cards.forEach(card => {
                const match = selected.length ? card.choices.find(value => selected.includes(value)) : card.choices[0];
                const onDay = !days.length || days.some(day => matchesDay(card,day));
                const afterDate = !from?.value || card.dataset.until >= from.value;
                const inZip = !postal || (card.dataset.address.match(/\b\d{5}\b/g) || []).some(value => value.startsWith(postal));
                const inGroup = groups.every(select => !select.value ||
                    card.groups[select.dataset.group]?.includes(select.value));
                card.hidden = !inGroup || !onDay || !afterDate || !inZip || (selected.length > 0 && match === undefined) ||
                    !terms.every(term => card.searchText.includes(term));
                card.dataset.color = match === undefined ? (config.color || '#586779') : palette[match%palette.length];
                const shown = selected.length ? card.choices.filter(index=>selected.includes(index)) : card.choices;
                card.renderedIcons = shown.filter(index=>choices[index].dataset.icon).map(index=>({
                    index, image:choices[index].dataset.icon, color:palette[index%palette.length]
                }));
                if (card.dataset.date && card.renderedIcons.length) paintSymbol(card.querySelector('h3'),card.renderedIcons[0].image);
                card.style.setProperty('--pin',card.dataset.color);
            });
            const count = visible().length;
            noResults.hidden = count > 0 || !cards.length;
            resultCount.textContent = count + ' of ' + cards.length + (panel.dataset.view === 'agencies' ? ' agencies' : ' distributions');
            reset.hidden = !groups.some(select => select.value) && !selected.length && !postal && !search.value && !from?.value && !days.length && near.getAttribute('aria-pressed') !== 'true';
        };
        const mapbox = mapElement && config.mapbox && window.mapboxgl ? createMapboxFinder(mapElement, status, config.mapbox, palette) : null;
        const refresh = async () => {
            if (panel.hidden) return;
            filter();
            const matches = visible();
            if (!mapElement) return;
            if (!cards.length) {
                panel.classList.add('scgc-list-only');
                panel.querySelector('.scgc-map-column').hidden = true;
                return;
            }
            if (mapbox) {
                cards.forEach(card => {
                    const control = card.querySelector('.scgc-show-map');
                    if (control) control.hidden = !card.dataset.address;
                });
                return mapbox.render(matches);
            }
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
        });
        dayButtons.concat(choices).forEach(input => input.addEventListener('change', changeFilters));
        groups.forEach(select => select.addEventListener('change',changeFilters));
        zip.addEventListener('input',changeFilters);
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
        search.addEventListener('input', changeFilters);
        from?.addEventListener('change', changeFilters);
        reset.addEventListener('click', () => {
            groups.forEach(select => select.value = '');
            search.value = '';
            zip.value = '';
            dayButtons.concat(choices).forEach(input => {input.checked = false;});
            near.setAttribute('aria-pressed','false');
            mapbox?.nearby(null,cards);
            if (from) from.value = '';
            changeFilters();
            search.focus();
        });
        cards.forEach(card => {
            card.querySelector('.scgc-show-map')?.addEventListener('click', async () => {
                if (!mapbox) return;
                return mapbox.focus(card);
            });
        });
        return refresh;
    };
    // Map popups clone list content. Delegation lets both copies use the same tooltip.
    function installTypeHelp() {
        const tooltip = document.createElement('div');
        tooltip.className = 'scgc-type-tooltip';
        tooltip.setAttribute('role','tooltip');
        tooltip.id = 'scgc-help-' + Math.random().toString(36).slice(2);
        tooltip.hidden = true;
        let target;
        let pinned = false;
        let hideTimer;
        const trigger = node => node?.closest?.('.scgc-connect .scgc-info');
        function close() {
            clearTimeout(hideTimer);
            if (!target) return;
            target.setAttribute('aria-expanded','false');
            target.removeAttribute('aria-describedby');
            tooltip.hidden = true;
            tooltip.remove();
            target = null;
            pinned = false;
        }
        function show(button) {
            clearTimeout(hideTimer);
            if (button === target) return;
            close();
            target = button;
            tooltip.textContent = button.dataset.help;
            document.body.append(tooltip);
            tooltip.hidden = false;
            button.setAttribute('aria-expanded','true');
            button.setAttribute('aria-describedby',tooltip.id);
            const box = button.getBoundingClientRect();
            const maxLeft = document.documentElement.clientWidth - tooltip.offsetWidth - 10;
            const x = Math.min(maxLeft, Math.max(10, box.left + (box.width-tooltip.offsetWidth)/2));
            const below = box.bottom+9;
            const y = below+tooltip.offsetHeight <= window.innerHeight-8 ? below : box.top-tooltip.offsetHeight-9;
            tooltip.style.left = Math.max(8,x)+'px';
            tooltip.style.top = Math.max(8,y)+'px';
        }
        function leave() {
            if (!pinned) hideTimer = setTimeout(close,180);
        }
        document.addEventListener('pointerover',event => {
            if (event.pointerType !== 'mouse') return;
            const button = trigger(event.target);
            if (button) show(button);
            if (tooltip.contains(event.target)) clearTimeout(hideTimer);
        });
        document.addEventListener('pointerout',event => {
            if (event.pointerType === 'mouse' && (trigger(event.target) || tooltip.contains(event.target))) leave();
        });
        document.addEventListener('focusin',event => {
            const button = trigger(event.target);
            if (button) show(button);
            else if (target && !tooltip.contains(event.target)) close();
        });
        document.addEventListener('focusout',event => {
            if (target && event.target === target && !tooltip.contains(event.relatedTarget)) close();
        });
        document.addEventListener('click',event => {
            const button = trigger(event.target);
            if (!button) {
                if (target && !tooltip.contains(event.target)) close();
                return;
            }
            if (target === button && pinned) return close();
            show(button);
            pinned = true;
        });
        document.addEventListener('keydown',event => {
            if (event.key === 'Escape') close();
        });
        window.addEventListener('resize',close);
        document.addEventListener('scroll',event => {
            if (target && event.target !== tooltip) close();
        },true);
    }

    const init = () => {
        if (document.querySelector?.('.scgc-connect')) installTypeHelp();
        document.querySelectorAll('.scgc-connect').forEach(root => {
            const panels = [...root.querySelectorAll('.scgc-panel')];
            const refreshers = panels.map(panel => panel.dataset.view === 'market' ? initCalendar(panel) : initPanel(panel));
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

