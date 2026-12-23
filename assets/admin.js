(() => {
    'use strict';
    document.addEventListener('DOMContentLoaded', () => {
        const app = document.querySelector('.scgc-admin');
        if (!app) return;
        app.querySelectorAll('[data-confirm]').forEach(button => {
            button.addEventListener('click', event => {
                if (!window.confirm(button.dataset.confirm)) event.preventDefault();
            });
        });
        const select = app.querySelector('#scgc-location');
        const locationSearch = app.querySelector('#scga-location-search');
        const refreshLocations = app.querySelector('#scga-refresh-locations');
        const locationStatus = app.querySelector('#scga-location-status');
        if (select && locationSearch && refreshLocations && window.SCGA_LOCATIONS) {
            const normalize = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
            let options = Array.from(select.options).filter(option => option.value).map(option => ({id: option.value, label: option.textContent}));
            const apply = () => {
                const current = select.value;
                const query = normalize(locationSearch.value);
                const shown = options.filter(option => String(option.id) === current || normalize(option.label).includes(query));
                select.replaceChildren(new Option('Choose a saved location', ''));
                shown.forEach(option => select.add(new Option(option.label, String(option.id))));
                select.value = current;
                locationStatus.textContent = shown.length + ' location(s) available.';
            };
            locationSearch.addEventListener('input', apply);
            refreshLocations.addEventListener('click', async () => {
                refreshLocations.disabled = true;
                locationStatus.textContent = 'Refreshing locations…';
                try {
                    const body = new URLSearchParams({action:'scgc_workspace_locations', nonce:window.SCGA_LOCATIONS.nonce});
                    const response = await fetch(window.SCGA_LOCATIONS.url, {method:'POST', credentials:'same-origin', body});
                    const result = await response.json();
                    if (!response.ok || !result.success || !Array.isArray(result.data)) throw new Error();
                    const current = select.value;
                    const selected = options.find(option => String(option.id) === current);
                    options = result.data;
                    if (current && selected && !options.some(option => String(option.id) === current)) options.push({id:current,label:selected.label+' (unavailable)'});
                    apply();
                } catch { locationStatus.textContent = 'Could not refresh locations. Try again.'; }
                finally {refreshLocations.disabled = false;}
            });
        }
        app.querySelectorAll('.scga-copy').forEach(button => {
            button.addEventListener('click', async () => {
                try {
                    await navigator.clipboard.writeText(button.dataset.copy);
                    button.textContent = 'Copied';
                    window.setTimeout(() => {button.textContent = 'Copy';}, 1500);
                } catch {
                    const code = button.parentElement.querySelector('code');
                    const range = document.createRange();
                    range.selectNodeContents(code);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(range);
                    button.textContent = 'Select and copy';
                }
            });
        });
    }, {once: true});
})();
