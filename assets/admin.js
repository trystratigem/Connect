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
        const feedback = app.querySelector('#scga-location-status');
        const refresh = app.querySelector('#scga-refresh-locations');
        if (select && refresh && window.SCGA_LOCATIONS) {
            const picker = searchable(select, 'Start typing a site name or street address', feedback);
            refresh.addEventListener('click', async () => {
                refresh.disabled = true;
                feedback.textContent = 'Refreshing locations…';
                try {
                    const body = new URLSearchParams({action:'scgc_workspace_locations', nonce:window.SCGA_LOCATIONS.nonce});
                    const response = await fetch(window.SCGA_LOCATIONS.url, {method:'POST', credentials:'same-origin', body});
                    const result = await response.json();
                    if (!response.ok || !result.success || !Array.isArray(result.data)) throw new Error();
                    const previous = select.selectedOptions[0];
                    const current = select.value;
                    select.replaceChildren(new Option('Choose a saved location', ''));
                    result.data.forEach(site => select.add(new Option(site.label, String(site.id))));
                    if (current && !Array.from(select.options).some(item => item.value === current)) select.add(previous);
                    select.value = current;
                    picker.sync();
                    feedback.textContent = 'List refreshed. Select a location.';
                } catch {
                    feedback.textContent = 'Could not refresh locations. Try again.';
                } finally { refresh.disabled = false; }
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
    document.querySelector('[name="scgc_preview_hash"]')?.remove();
    document.querySelector('[name="scgc_confirm"]')?.remove();
    document.querySelector('#scgc-csv').value = '';
    try {
        if (file.size > 200000) throw new Error('Split the CSV into files under 200 KB.');
        const csv = await file.text();
        if (event.target.files[0] !== file) return;
        document.querySelector('[name="scgc_confirm"]')?.closest('p')?.remove();
        document.querySelector('#scgc-csv').value = csv;
        document.querySelector('[name="scgc_preview_hash"]')?.remove();
        message.textContent = 'Loaded ' + file.name + '. Preview these rows before importing.';
    } catch (error) {
        message.textContent = error.message;
    }
});

document.querySelectorAll('.scga-weekly').forEach(editor => {
    const list = editor.querySelector('.scga-shifts');
    const template = editor.querySelector('template');
    let index = list.children.length;
    function validate() {
        const ranges = new Map();
        list.querySelectorAll('.scga-shift').forEach(row => {
            const days = [...row.querySelectorAll('input:checked')];
            const open = row.querySelector('[data-clock=start]');
            const close = row.querySelector('[data-clock=end]');
            open.required = close.required = days.length > 0;
            close.setCustomValidity('');
            if (!days.length || !open.value || !close.value) return;
            if (open.value >= close.value) {
                close.setCustomValidity('Closing time must be after opening time.');
                return;
            }
            for (const day of days) {
                const previous = ranges.get(day.value) || [];
                if (previous.some(([from,to])=>open.value<to && close.value>from)) {
                    close.setCustomValidity('Hours overlap on '+day.value+'. Choose another time.');
                }
                previous.push([open.value,close.value]);
                ranges.set(day.value,previous);
            }
        });
    }
    editor.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('.scga-shift');
        if (button.hasAttribute('data-add-shift')) {
            const copy = template.content.cloneNode(true);
            copy.querySelectorAll('[name]').forEach(input=>input.name=input.name.replace('__row__',String(index)));
            index++;
            list.append(copy);
            list.lastElementChild.querySelector('input').focus();
        } else if (button.hasAttribute('data-remove-shift')) {
            row.remove();
            editor.querySelector('[data-add-shift]').focus();
        } else if (button.dataset.days) {
            row.querySelectorAll('input[type=checkbox]').forEach((input,i)=>{
                input.checked = button.dataset.days==='all' || (button.dataset.days==='weekdays' && i<5);
            });
        }
        validate();
    });
    editor.addEventListener('input',validate);
    validate();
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

// Only the stored ID is submitted. Editing the label clears the previous selection.
function searchable(select, placeholder, message) {
    const input = document.createElement('input');
    input.type = 'search';
    input.placeholder = placeholder;
    input.setAttribute('aria-label','Distribution location');
    const label = select.closest('label');
    label.htmlFor = 'scga-site-query';
    input.id = label.htmlFor;
    select.hidden = true;
    select.before(input);
    const normalize = value => value.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
    const sync = () => {
        input.value = select.value ? select.selectedOptions[0].textContent : '';
        input.setCustomValidity('');
    };
    sync();
    const render = () => {
        const terms = normalize(input.value).trim().split(/\s+/);
        const items = Array.from(select.options).filter(option => option.value && (select.value || terms.every(word => normalize(option.textContent).includes(word))));
        message.textContent = items.length ? '' : 'No saved sites match. Add a new location below.';
        return items.map(option => ({title: option.textContent, value: option.value}));
    };
    input.addEventListener('input', () => {
        select.value = '';
        input.setCustomValidity(input.value ? 'Choose a saved site from the suggestions.' : '');
    });
    input.addEventListener('focus', () => { if (select.value) input.select(); });
    suggestionList(input,render,item => {
        select.value = item.value;
        sync();
        message.textContent = '';
    });
    return {sync};
}

function suggestionList(input, find, choose, delay = 0) {
    const list = document.createElement('div');
    list.id = input.id + '-choices';
    list.className = 'scga-suggestions';
    list.hidden = true;
    list.setAttribute('role','listbox');
    input.after(list);
    input.setAttribute('role','combobox');
    input.setAttribute('aria-controls',list.id);
    input.setAttribute('aria-autocomplete','list');
    input.autocomplete = 'off';
    let active = -1;
    let items = [];
    let revision = 0;
    let timer;
    function close() {
        revision++;
        clearTimeout(timer);
        active = -1;
        list.hidden = true;
        input.setAttribute('aria-expanded','false');
        input.removeAttribute('aria-activedescendant');
    }
    function pick(index) {
        choose(items[index]);
        close();
    }
    function show() {
        close();
        const current = revision;
        timer = setTimeout(async () => {
            const matches = await find();
            if (current !== revision) return;
            items = matches.slice(0,60);
            list.replaceChildren();
            items.forEach((item,index) => {
                const row = document.createElement('div');
                row.textContent = item.title;
                row.id = list.id + '-' + index;
                row.setAttribute('role','option');
                row.addEventListener('mousedown', event => event.preventDefault());
                row.addEventListener('click', () => pick(index));
                list.append(row);
            });
            list.hidden = !items.length;
            input.setAttribute('aria-expanded', String(items.length > 0));
        }, delay);
    }
    close();
    input.addEventListener('focus',show);
    input.addEventListener('click',show);
    input.addEventListener('input',show);
    input.addEventListener('blur',close);
    input.addEventListener('keydown',event => {
        if (event.key === 'Escape') { close(); return; }
        if (list.hidden) return;
        if (event.key === 'Enter') {
            event.preventDefault();
            if (active >= 0 || items.length === 1) pick(Math.max(0,active));
            return;
        }
        if (!['ArrowDown','ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        active = event.key === 'ArrowDown' ? (active + 1) % items.length : (active <= 0 ? items.length-1 : active-1);
        Array.from(list.children).forEach((row,i) => row.setAttribute('aria-selected', String(i === active)));
        const option = list.children[active];
        input.setAttribute('aria-activedescendant',option.id);
        option.scrollIntoView({block:'nearest'});
    });
}

const street = document.querySelector('#scgc-address');
if (street && window.SCGA_ADDRESS) {
    const feedback = document.querySelector('#scga-address-status');
    const addresses = window.SCGA_ADDRESS.saved || [];
    street.addEventListener('input', () => { feedback.textContent = ''; });
    suggestionList(street, () => {
        const query = street.value.trim().toLowerCase();
        if (query.length < 3) return [];
        return addresses.filter(value => value.toLowerCase().includes(query)).map(title => ({title}));
    },item => {
        street.value = item.title;
        street.dispatchEvent(new Event('change',{bubbles:true}));
        feedback.textContent = 'Address filled. Check the street number and unit before saving.';
    });
}

document.querySelectorAll('[data-options]').forEach(section => {
    const template = section.querySelector('template');
    let next = section.querySelectorAll('.scga-option-row').length;
    section.querySelector('[data-add]').addEventListener('click', () => {
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[name]').forEach(field => field.name = field.name.replace('__row__',next));
        next++;
        template.before(row);
        row.querySelectorAll('[data-symbol]').forEach(previewSymbol);
        row.querySelector('input').focus();
    });
    section.addEventListener('click', event => {
        const remove = event.target.closest('[data-remove]');
        if (remove) remove.closest('.scga-option-row').remove();
    });
});
const typeSelect = document.querySelector('#scgc-type');
if (typeSelect) {
    const update = () => {
        document.querySelector('#scga-type-description').textContent = typeSelect.selectedOptions[0]?.dataset.description || '';
    };
    typeSelect.addEventListener('change', update);
    update();
}
const publishForm = document.querySelector('#scga-publish');
if (publishForm) {
    const all = publishForm.querySelector('#scga-all');
    const rows = Array.from(publishForm.elements).filter(field => field.name === 'records[]');
    const submit = publishForm.querySelector('button[type="submit"]');
    const update = () => {
        const count = rows.filter(row => row.checked).length;
        submit.disabled = !count;
        submit.textContent = count ? 'Publish selected (' + count + ')' : 'Publish selected';
        all.checked = count > 0 && count === rows.length;
        all.indeterminate = count > 0 && count < rows.length;
    };
    all.addEventListener('change', () => {
        rows.forEach(row => row.checked = all.checked);
        update();
    });
    rows.forEach(row => row.addEventListener('change',update));
    update();
}

const editForm = document.querySelector('.scga-editor');
editForm?.addEventListener('submit',event => {
    if (event.submitter?.value === 'draft' && editForm.querySelector('[name="record_status"]').value === 'publish' &&
        !window.confirm('Remove this record from the public finder and save it as a draft?')) event.preventDefault();
});

// Inactive panels stay in the same WordPress form, so edits survive tab changes.
document.querySelectorAll('.scga-settings').forEach(form => {
    const tabs = form.querySelector('.scga-pref-tabs');
    if (!tabs) return;
    const buttons = Array.from(tabs.querySelectorAll('[role="tab"]'));
    const panels = Array.from(form.querySelectorAll('[role="tabpanel"]'));
    function show(button) {
        buttons.forEach(item => {
            item.tabIndex = item === button ? 0 : -1;
            item.setAttribute('aria-selected',String(item === button));
        });
        const id = button.getAttribute('aria-controls');
        panels.forEach(panel => { panel.hidden = panel.id !== id; });
        const referrer = form.elements.namedItem('_wp_http_referer');
        if (referrer) referrer.value = referrer.value.split('#')[0] + '#' + id;
    }
    function restore() {
        const tab = buttons.find(button => '#' + button.getAttribute('aria-controls') === location.hash);
        show(tab || buttons[0]);
    }
    function select(button) {
        show(button);
        const anchor = '#' + button.getAttribute('aria-controls');
        history.replaceState(history.state,'',anchor);
    }
    tabs.hidden = false;
    restore();
    window.addEventListener('hashchange',restore);
    buttons.forEach((button,index) => {
        button.addEventListener('click',() => select(button));
        button.addEventListener('keydown',event => {
            const position = {
                ArrowRight: (index+1)%buttons.length,
                ArrowLeft: (index+buttons.length-1)%buttons.length,
                Home: 0,
                End: buttons.length-1
            }[event.key];
            if (!Number.isInteger(position)) return;
            event.preventDefault();
            select(buttons[position]);
            buttons[position].focus();
        });
    });
});

document.addEventListener('input', event => {
    if (!event.target.matches('[data-stop-search]')) return;
    const schedule = event.target.closest('.scga-market');
    const query = event.target.value.toLocaleLowerCase().trim();
    let count = 0;
    schedule.querySelectorAll('.scga-stop-day').forEach(day => {
        let matches = 0;
        day.querySelectorAll('[data-stop-row]').forEach(row => {
            row.hidden = !row.cells[0].textContent.toLocaleLowerCase().includes(query);
            if (!row.hidden) matches++;
        });
        day.hidden = !matches;
        day.querySelector('.scga-filters form')?.toggleAttribute('hidden', Boolean(query));
        count += matches;
    });
    schedule.querySelector('[data-stop-empty]').hidden = count !== 0;
});

document.querySelectorAll('[data-public-toggle]').forEach(toggle=>{
    const field = toggle.closest('.scga-address-description').querySelector('[data-public-field]');
    const sync = () => { field.hidden = !toggle.checked; };
    sync();
    toggle.addEventListener('change',()=>{
        sync();
        if (toggle.checked) field.querySelector('input').focus();
    });
});

// Each settings row owns its image, including rows added from a template.
function previewSymbol(row) {
    const select = row.querySelector('[data-symbol-select]');
    const upload = row.querySelector('[data-symbol-upload]');
    const preview = row.querySelector('.scga-symbol-preview');
    const custom = select.value === 'svg';
    upload.hidden = !custom;
    const input = upload.querySelector('input');
    input.disabled = !custom;
    const file = input.files[0];
    const saved = select.selectedOptions[0].dataset.image;
    if (preview.dataset.local) {
        URL.revokeObjectURL(preview.dataset.local);
        delete preview.dataset.local;
    }
    input.setCustomValidity('');
    let image = saved ? 'data:image/svg+xml;base64,' + saved : '';
    if (custom && file) {
        if (file.size > 32768 || !/\.svg$/i.test(file.name)) {
            input.setCustomValidity('Choose an SVG up to 32 KB.');
            input.reportValidity();
        } else {
            preview.dataset.local = URL.createObjectURL(file);
            image = preview.dataset.local;
        }
    }
    preview.hidden = custom && !image;
    preview.style.mask = image ? 'url("'+image+'") center/contain no-repeat' : '';
    preview.style.webkitMask = preview.style.mask;
    preview.style.borderRadius = image ? '0' : '50%';
}
document.querySelectorAll('[data-symbol]').forEach(previewSymbol);
document.addEventListener('change',event=>{
    const row = event.target.closest('[data-symbol]');
    if (row) previewSymbol(row);
});
