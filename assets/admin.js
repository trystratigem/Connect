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


document.querySelector('#scga-file')?.addEventListener('change', async event => {
    const file = event.target.files[0];
    if (!file) return;
    const message = document.querySelector('#file-feedback');
    try {
        if (file.size > 200000) throw new Error('Split the CSV into files under 200 KB.');
        const csv = await file.text();
        document.querySelector('#scgc-csv').value = csv;
        document.querySelector('[name="scgc_preview_hash"]')?.remove();
        message.textContent = 'Loaded ' + file.name + '. Preview these rows before importing.';
    } catch (error) {
        message.textContent = error.message;
    }
});

document.querySelector('#add-hours')?.addEventListener('click', () => {
    const open = document.querySelector('#opens');
    const close = document.querySelector('#closes');
    close.setCustomValidity(close.value > open.value && open.value ? '' : 'Choose a closing time after opening.');
    if (!close.reportValidity()) return;
    const hours = document.querySelector('#scgc-hours');
    const day = document.querySelector('#weekday');
    hours.value = [hours.value.trim(), day.value + ' ' + open.value + '–' + close.value].filter(Boolean).join('\n');
    day.selectedIndex = (day.selectedIndex + 1) % day.length;
});

const longer = document.querySelector('#long-event');
if (longer) {
    const until = document.querySelector('#scgc-until');
    const sync = () => {
        until.closest('label').hidden = !longer.checked;
        until.required = longer.checked;
        if (longer.checked && !until.value) until.value = document.querySelector('#scgc-date').value;
    };
    longer.addEventListener('change', sync);
    sync();
}
