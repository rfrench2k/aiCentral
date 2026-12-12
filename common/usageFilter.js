/**
 * AI Central - the usage filter: the time, the apps, the providers and the kinds (API, CLI, Local), the same on the dashboard and Usage Analysis
 * (controls and SQL: common/usageFilter.php). Remembered in this browser, per page.
 *
 *   const filter = aiCentral_usageFilter({ storageKey, defaultPeriod, onChange });
 *   filter.start(choices);      // usageFilter_choices() from the page's back end
 *   filter.params()             // what to send with every request
 *   filter.set({ period, hideApps, ... })   filter.only('apps', 'HEALTH')   filter.periodLabel()
 *
 * An element with data-kind="cli" shows only while that kind is ticked. fixedKind() gives the one kind a part of the page
 * is about ('' = the person's choice).
 * The page's own filters take part in the round × through extra: { isSet(), clear() }.
 */
function aiCentral_usageFilter({ storageKey, defaultPeriod, onChange, fixedKind = () => '', extra = { isSet: () => false, clear: () => {} } }) {
    // the tick lists: their filter, and the word on their button
    const LISTS = { apps: { hide: 'hideApps', words: 'apps' }, providers: { hide: 'hideProviders', words: 'providers' } };
    const el = id => document.getElementById('aicentral-filter-' + id);
    const blank = () => ({ period: defaultPeriod, dateFrom: '', dateTo: '', hideApps: [], hideProviders: [], hideKinds: [] });
    let values = blank();
    let choices = { periods: [], apps: [], providers: [] };
    const escape = text => { const div = document.createElement('div'); div.textContent = text; return div.innerHTML.replace(/"/g, '&quot;'); };
    const day = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
    const kindBoxes = () => [...el('kinds').querySelectorAll('input')];
    const kindShown = kind => fixedKind() ? kind === fixedKind() : !values.hideKinds.includes(kind);
    const ofKind = key => choices[key].filter(x => !x.kind || kindShown(x.kind));      // the providers of the kinds ticked; every app
    const period = () => choices.periods.find(p => p.code === values.period);

    /** Draws one tick list (apps or providers): All, each one, and the models on this server under Local models */
    function renderList(key) {
        const { hide, words } = LISTS[key];
        const shown = x => !values[hide].includes(x.id);
        const all = ofKind(key), local = all.filter(x => x.local), box = el(key);
        const tick = (n, data, name, on, cls = '') => `<div class="form-check ${cls}"><input class="form-check-input" type="checkbox" id="aicentral-${key}-${n}" ${data}${on ? ' checked' : ''}>
            <label class="form-check-label" for="aicentral-${key}-${n}">${escape(name)}</label></div>`;
        const one = x => tick(all.indexOf(x), `data-id="${escape(String(x.id))}"`, x.name, shown(x));
        const focused = box.contains(document.activeElement) ? document.activeElement.id : '', scrolled = box.scrollTop;
        box.innerHTML = tick('all', 'data-group="all"', 'All ' + words, all.every(shown), 'fw-bold')
            + all.filter(x => !x.local).map(x => one(x)).join('')
            + (local.length ? '<hr class="my-2">' + tick('local', 'data-group="local"', 'Local models', local.every(shown), 'fw-bold') + local.map(x => tick(all.indexOf(x), `data-id="${x.id}"`, x.name.replace(/^Local (.)/, (m, first) => first.toUpperCase()), shown(x), 'ms-3')).join('') : '');
        [['all', all], ['local', local]].forEach(([n, list]) => {
            const box = document.getElementById(`aicentral-${key}-${n}`);
            if (box) box.indeterminate = list.some(shown) && !list.every(shown);
        });
        if (focused) document.getElementById(focused).focus();      // the list is drawn again: it stays where the person was
        box.scrollTop = scrolled;
        const left = all.filter(shown);
        el(key + '-button').textContent = left.length === all.length ? 'All ' + words
            : left.length === 1 ? left[0].name : `${left.length} of ${all.length} ${words}`;
    }

    /** Shows the filter as it is set, and the time chosen in every section title that has an .aicentral-period-label */
    function render() {
        el('period').innerHTML = choices.periods.map(p =>
            `<option value="${p.code}"${p.code === values.period ? ' selected' : ''}>${escape(p.name)}</option>`).join('');
        el('dates').style.display = values.period === 'custom' ? 'flex' : 'none';
        el('date-from').value = values.dateFrom;
        el('date-to').value = values.dateTo;
        Object.keys(LISTS).forEach(renderList);
        kindBoxes().forEach(box => {
            box.checked = kindShown(box.value);
            box.disabled = !!fixedKind();
        });
        document.querySelectorAll('[data-kind]').forEach(part => part.classList.toggle('d-none', !kindShown(part.dataset.kind)));
        el('clear').classList.toggle('d-none', values.period === defaultPeriod && !values.hideApps.length && !values.hideProviders.length && !values.hideKinds.length && !extra.isSet());
        document.querySelectorAll('.aicentral-period-label').forEach(label => { label.textContent = api.periodLabel(); });
    }

    /** Takes over saved or given values, leaving out anything that is no longer a choice */
    function take(given) {
        values = { ...blank(), ...given };
        if (!period()) values.period = defaultPeriod;
        for (const [key, list] of Object.entries(LISTS)) {
            values[list.hide] = (values[list.hide] || []).filter(id => choices[key].some(x => x.id === id));
        }
        if (values.period === 'custom' && !(values.dateFrom && values.dateTo)) {     // custom starts as the last 7 days
            const now = new Date();
            values.dateTo = values.dateTo || day(now);
            values.dateFrom = values.dateFrom || day(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6));
        }
    }

    const api = {
        start(given) {
            choices = given;
            let saved = {};
            try { saved = JSON.parse(localStorage.getItem(storageKey)) || {}; } catch (e) { /* none saved */ }
            take(saved);
            render();

            el('period').addEventListener('change', e => api.set({ period: e.target.value }));
            [['date-from', 'dateFrom'], ['date-to', 'dateTo']].forEach(([id, key]) =>
                el(id).addEventListener('change', e => { if (e.target.value) api.set({ [key]: e.target.value }); }));
            el('kinds').addEventListener('change', () => api.set({ hideKinds: kindBoxes().filter(box => !box.checked).map(box => box.value) }));
            for (const [key, list] of Object.entries(LISTS)) {
                el(key).addEventListener('change', e => {
                    const { group, id } = e.target.dataset;
                    const ids = ofKind(key).filter(x => group === 'all' || (group === 'local' && x.local) || String(x.id) === id).map(x => x.id);
                    const others = values[list.hide].filter(x => !ids.includes(x));
                    api.set({ [list.hide]: e.target.checked ? others : [...others, ...ids] });
                });
            }
            el('clear').addEventListener('click', () => { extra.clear(); api.set(blank()); });
        },
        /** Changes the filter, remembers it and tells the page (quiet: the page loads by itself) */
        set(change, quiet = false) {
            take({ ...values, ...change });
            try { localStorage.setItem(storageKey, JSON.stringify(values)); } catch (e) { /* not remembered */ }
            render();
            if (!quiet) onChange();
        },
        /** The change that leaves only one app or provider in, for set() */
        only: (key, id) => ({ [LISTS[key].hide]: choices[key].filter(x => String(x.id) !== String(id)).map(x => x.id) }),
        values: () => JSON.parse(JSON.stringify(values)),
        shown: key => ofKind(key).filter(x => !values[LISTS[key].hide].includes(x.id)),
        params: () => ({
            period: values.period,
            date_from: values.period === 'custom' ? values.dateFrom : '',
            date_to: values.period === 'custom' ? values.dateTo : '',
            hide_apps: values.hideApps.join(','),
            hide_providers: values.hideProviders.join(','),
            hide_kinds: kindBoxes().map(box => box.value).filter(kind => !kindShown(kind)).join(',')
        }),
        periodLabel() {
            if (values.period !== 'custom') return period() ? period().label : '';
            const show = d => new Date(d + 'T00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
            return values.dateFrom === values.dateTo ? show(values.dateFrom) : show(values.dateFrom) + ' to ' + show(values.dateTo);
        },
        render
    };
    return api;
}

/** A chart step's label: "3:15 PM", "Dec 9, 3 PM", "Dec 9" or "Week of Dec 7" */
function aiCentral_chartLabel(dateStr, step) {
    const date = new Date(dateStr.replace(' ', 'T'));
    if (step === 'quarter') return date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    const day = date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    if (step === 'hour') return day + ', ' + date.toLocaleTimeString('en-US', { hour: 'numeric' });
    return step === 'week' ? 'Week of ' + day : day;
}
