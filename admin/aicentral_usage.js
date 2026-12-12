/**
 * AI Central Admin - Usage Analysis
 * Frontend JavaScript
 */

const AIUSAGE_URL = '/ai/admin/aicentral_usageCode.php';
const AIUSAGE_EXTRA = { feature: '', model: '', user: '', status: 'success', cost: '', tokens: '' };     // this page's own filters, as they start
// chart colours, in their fixed order; the last is "All others"
const AIUSAGE_COLORS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#6a4ce2'];
const AIUSAGE_OTHERS = '#a9b0b7';

// what the Breakdown can show and split by
const AIUSAGE_MEASURES = {
    billed: { name: 'Billed cost', format: v => aiUsage_money(v) },
    cli: { name: 'Claude CLI, not billed', format: v => aiUsage_money(v) },
    requests: { name: 'Requests', format: v => aiUsage_formatNumber(v) },
    tokens: { name: 'Tokens', format: v => aiUsage_short(v) },
    time: { name: 'Time worked', format: v => aiUsage_duration(v) }
};
const AIUSAGE_GROUPS = { program: 'App', feature: 'Feature', model: 'Model', provider: 'Provider', user: 'User', day: 'Day' };

let aiUsage_data = {
    charts: {},
    colors: {},             // a thing keeps its colour while the page is open
    currentPage: 1,
    pageSize: 50,
    totalRecords: 0,
    choices: { users: [], models: [], features: [] },
    extra: { ...AIUSAGE_EXTRA }
};
let aiUsage_filter = null;  // the time, apps and providers (common/usageFilter.js)

// the two Breakdowns (everything, and the models on this server); next = where a tap on a row goes
const aiUsage_explorers = {
    breakdown: {
        tab: 'breakdown', box: 'explorer-all', isLocal: false, measure: 'billed', group: 'program',
        measures: ['billed', 'cli', 'requests', 'tokens'],
        groups: ['program', 'feature', 'model', 'provider', 'user', 'day'],
        next: { program: 'feature', feature: 'model', model: 'details', provider: 'model', user: 'program', day: 'program' }
    },
    local: {
        tab: 'local', box: 'explorer-local', isLocal: true, measure: 'time', group: 'model',
        measures: ['time', 'requests'],
        groups: ['model', 'program', 'feature', 'day'],
        next: { model: 'feature', program: 'feature', feature: 'details', day: 'model' }
    }
};

document.addEventListener('DOMContentLoaded', aiUsage_init);

/**
 * Initialize the page: filters as they were left, the tab in the address (?tab=breakdown&by=feature), then its data
 */
async function aiUsage_init() {
    try {
        const saved = JSON.parse(localStorage.getItem('aiUsage_filters')) || {};
        Object.keys(AIUSAGE_EXTRA).forEach(key => { if (key in saved) aiUsage_data.extra[key] = saved[key]; });
    } catch (e) { /* none saved */ }

    aiUsage_filter = aiCentral_usageFilter({
        storageKey: 'aiUsage_periodFilters',
        defaultPeriod: '7d',
        fixedKind: () => aiUsage_tab() === 'local' ? 'local' : '',
        onChange: () => aiUsage_changed(),
        extra: {
            isSet: () => Object.keys(AIUSAGE_EXTRA).some(key => aiUsage_data.extra[key] !== AIUSAGE_EXTRA[key]),
            clear: () => { aiUsage_data.extra = { ...AIUSAGE_EXTRA }; }
        }
    });
    const choices = await fetch(AIUSAGE_URL, { method: 'POST', body: new URLSearchParams({ action: 'getFilters' }) })
        .then(response => response.json()).catch(() => ({}));
    if (!choices.success) {
        showAlert('Could not load the page. Try again.', 'Usage Analysis', 'error');
        return;
    }
    aiUsage_data.choices = choices;
    aiUsage_filter.start(choices);

    Object.keys(AIUSAGE_EXTRA).forEach(key => document.getElementById('filter-' + key).addEventListener('change', e => {
        aiUsage_data.extra[key] = e.target.value;
        aiUsage_changed();
    }));
    document.querySelectorAll('.usage-info').forEach(button =>
        button.addEventListener('click', () => showAlert(button.dataset.info, button.dataset.title)));
    document.querySelectorAll('[data-open]').forEach(tile => tile.addEventListener('click', () => {
        const [tab, measure] = tile.dataset.open.split(':');
        if (tab === 'local-details') aiUsage_go('details', aiUsage_onlyLocal);
        else aiUsage_go(tab, () => { if (measure) aiUsage_explorers.breakdown.measure = measure; });
    }));
    Object.values(aiUsage_explorers).forEach(aiUsage_startExplorer);
    document.getElementById('outliers-tab-pane').addEventListener('click', e => {
        const user = e.target.closest('[data-user]');
        if (user) aiUsage_go('details', () => { aiUsage_data.extra.user = user.dataset.user; });
    });

    // where the person was: this page in the browser's history (Back, Refresh), or else the last visit
    const before = history.state && history.state.usage;
    let view = before;
    if (!view) try { view = JSON.parse(localStorage.getItem('aiUsage_view')); } catch (e) { /* none saved */ }
    aiUsage_takeView(view || {});
    if (before) {
        aiUsage_data.extra = { ...AIUSAGE_EXTRA, ...before.extra };
        aiUsage_filter.set(before.filter, true);
    }

    // a tab in the address comes first; the old By Feature, By User... tabs are the Breakdown split that way
    const address = new URLSearchParams(location.search);
    let tab = address.get('tab') || (view && view.tab) || 'overview', by = address.get('by');
    if (tab.startsWith('by-')) {
        by = tab.slice(3);
        tab = 'breakdown';
    }
    if (!document.getElementById(tab + '-tab')) tab = 'overview';
    if (aiUsage_explorers[tab] && aiUsage_explorers[tab].groups.includes(by)) aiUsage_explorers[tab].group = by;
    aiUsage_showTab(tab);

    document.querySelectorAll('#usage-tabs button').forEach(button => button.addEventListener('click', () => {
        const tab = button.id.replace(/-tab$/, '');
        if (tab === aiUsage_tab()) return;
        aiUsage_remember();
        aiUsage_showTab(tab);
        aiUsage_remember(true);
        aiUsage_loadData();
    }));
    window.addEventListener('popstate', e => { if (e.state && e.state.usage) aiUsage_restore(e.state.usage); });
    aiUsage_remember();
    aiUsage_loadData();
}

/** The open tab: overview, breakdown, local, trends, outliers or details */
function aiUsage_tab() {
    return document.querySelector('#usage-tabs .nav-link.active').id.replace(/-tab$/, '');
}

/** Opens a tab (the caller loads it) */
function aiUsage_showTab(tab) {
    document.querySelectorAll('#usage-tabs button').forEach(button => {
        const on = button.id === tab + '-tab';
        button.classList.toggle('active', on);
        button.setAttribute('aria-selected', on);
        document.getElementById(button.getAttribute('aria-controls')).classList.toggle('active', on);
    });
}

/** What the Breakdowns show and the page of requests, as they were left */
function aiUsage_takeView({ explorers = {}, page = 1 }) {
    Object.entries(aiUsage_explorers).forEach(([key, explorer]) => {
        const { measure, group } = explorers[key] || {};
        if (explorer.measures.includes(measure)) explorer.measure = measure;
        if (explorer.groups.includes(group)) explorer.group = group;
    });
    aiUsage_data.currentPage = page;
}

/**
 * Remembers where the person is: the tab in the address, everything in the browser's history (Back returns to it), and
 * the tab, the Breakdowns and the page in this browser for the next visit (the filters are saved as they change)
 */
function aiUsage_remember(isNew = false) {
    const tab = aiUsage_tab(), explorer = aiUsage_explorers[tab], url = new URL(location.href);
    url.search = '';
    if (tab !== 'overview') url.searchParams.set('tab', tab);
    if (explorer) url.searchParams.set('by', explorer.group);
    const view = {
        tab,
        page: aiUsage_data.currentPage,
        explorers: Object.fromEntries(Object.entries(aiUsage_explorers).map(([key, x]) => [key, { measure: x.measure, group: x.group }]))
    };
    history[isNew ? 'pushState' : 'replaceState']({ usage: { ...view, filter: aiUsage_filter.values(), extra: { ...aiUsage_data.extra } } }, '', url);
    try { localStorage.setItem('aiUsage_view', JSON.stringify(view)); } catch (e) { /* not remembered */ }
}

/** Back (or Forward): everything as it was */
function aiUsage_restore(state) {
    aiUsage_data.extra = { ...state.extra };
    aiUsage_takeView(state);
    aiUsage_showTab(state.tab);
    aiUsage_filter.set(state.filter, true);
    aiUsage_remember();
    aiUsage_loadData();
}

/** Goes somewhere from a number: changes the filters and opens the tab; Back returns */
function aiUsage_go(tab, change = () => {}) {
    aiUsage_remember();
    change();
    aiUsage_showTab(tab);
    aiUsage_changed(true);
    window.scrollTo({ top: 0 });
}

/** A filter changed: remember it and load the open tab again */
function aiUsage_changed(isNew = false) {
    aiUsage_data.currentPage = 1;
    aiUsage_renderExtra();
    aiUsage_remember(isNew);
    aiUsage_loadData();
}

/** Leaves in only the models on this server */
function aiUsage_onlyLocal() {
    aiUsage_filter.set({ hideKinds: ['api', 'cli'] }, true);
}

/**
 * This page's own filters as they are set: only the features of the apps left in and the models of the providers left in
 */
function aiUsage_renderExtra() {
    const extra = aiUsage_data.extra, choices = aiUsage_data.choices;
    const apps = aiUsage_filter.shown('apps').map(a => a.id), providers = aiUsage_filter.shown('providers').map(p => p.id);
    const fill = (key, all, list, name) => {
        if (!list.some(x => String(x.id) === String(extra[key])) && !(key === 'model' && aiUsage_tab() === 'local')) extra[key] = '';
        document.getElementById('filter-' + key).innerHTML = `<option value="">${all}</option>`
            + list.map(x => `<option value="${aiUsage_escapeHtml(String(x.id))}">${aiUsage_escapeHtml(name(x))}</option>`).join('');
    };
    fill('feature', 'All features', choices.features.filter(f => apps.includes(f.program_id)), f => apps.length === 1 ? f.name : `${f.name} (${f.sub})`);
    const sameName = m => choices.models.filter(x => x.name === m.name).length > 1;
    const provider = m => (choices.providers.find(p => p.id === Number(m.provider_id)) || { name: '' }).name;
    fill('model', 'All models', choices.models.filter(m => providers.includes(Number(m.provider_id))), m => sameName(m) ? `${m.name} (${provider(m)})` : m.name);
    fill('user', 'All users', choices.users, u => u.name);
    Object.keys(AIUSAGE_EXTRA).forEach(key => {
        const select = document.getElementById('filter-' + key);
        select.value = aiUsage_extra()[key];
        select.classList.toggle('usage-set', select.value !== '');       // a phone gives a chosen name the whole line
    });
    const more = ['user', 'status', 'cost', 'tokens'].filter(key => extra[key] !== AIUSAGE_EXTRA[key]).length;
    document.getElementById('filter-more-button').textContent = more ? `More (${more} set)` : 'More';

    aiUsage_filter.render();
    try { localStorage.setItem('aiUsage_filters', JSON.stringify(extra)); } catch (e) { /* not remembered */ }
}

/** This page's own filters as they apply: on Local models, a model that is not local waits for the other tabs */
function aiUsage_extra() {
    const extra = { ...aiUsage_data.extra };
    const model = aiUsage_data.choices.models.find(m => String(m.id) === String(extra.model));
    if (aiUsage_tab() === 'local' && model && !aiUsage_data.choices.providers.some(p => p.local && p.id === Number(model.provider_id))) extra.model = '';
    return extra;
}

/** What every request sends: all the filters */
function aiUsage_params() {
    return { ...aiUsage_filter.params(), ...aiUsage_extra() };
}

/**
 * Asks the back end, with the filters. An answer that comes back after they changed is dropped (null), so a slow older
 * one never replaces the newer.
 */
async function aiUsage_post(action, more = {}) {
    const sent = JSON.stringify(aiUsage_params());
    try {
        const response = await fetch(AIUSAGE_URL, { method: 'POST', body: new URLSearchParams({ action, ...aiUsage_params(), ...more }) });
        const data = await response.json();
        if (sent !== JSON.stringify(aiUsage_params())) return null;
        if (data.success) return data;
        throw new Error(data.error);
    } catch (error) {
        console.error('Usage Analysis, ' + action + ':', error);
        showNotification('Could not load part of the page. Try Refresh.', 'error');
        return null;
    }
}

/**
 * Load the open tab
 */
async function aiUsage_loadData() {
    const turn = aiUsage_data.turn = (aiUsage_data.turn || 0) + 1;
    const tab = aiUsage_tab();
    aiUsage_renderExtra();
    document.getElementById(tab + '-tab-pane').classList.add('usage-loading');
    await {
        overview: aiUsage_loadOverview,
        breakdown: () => aiUsage_loadExplorer(aiUsage_explorers.breakdown),
        local: aiUsage_loadLocal,
        trends: aiUsage_loadTrends,
        outliers: aiUsage_loadOutliers,
        details: aiUsage_loadUsageTable
    }[tab]();
    if (turn === aiUsage_data.turn) document.querySelectorAll('.usage-loading').forEach(pane => pane.classList.remove('usage-loading'));
}

/** A tile's number and the small line under it */
function aiUsage_tile(id, value, note = '') {
    document.getElementById(id).textContent = value;
    document.getElementById(id + '-note').textContent = note;
}

/** "3 users", "1 user" */
function aiUsage_count(number, one, many = one + 's') {
    return `${aiUsage_formatNumber(number)} ${Number(number) === 1 ? one : many}`;
}

/** "$0.02 a request, 12 requests" */
function aiUsage_each(cost, requests) {
    return requests ? `${aiUsage_money(cost / requests)} a request, ${aiUsage_count(requests, 'request')}` : '';
}

/** "1.2M in, 34K out, 5.6M cached" */
function aiUsage_tokenParts(r) {
    return `${aiUsage_short(r.input_tokens)} in, ${aiUsage_short(r.output_tokens)} out` + (r.cache_tokens ? `, ${aiUsage_short(r.cache_tokens)} cached` : '');
}

/**
 * Overview: the totals, and the charts (each a Breakdown)
 */
async function aiUsage_loadOverview() {
    const [summary, apps, days, providers, programs, users] = await Promise.all([
        aiUsage_post('getSummary'),
        aiUsage_post('getBreakdown', { group: 'program', measure: 'billed' }),
        aiUsage_post('getBreakdown', { group: 'day', measure: 'requests' }),
        aiUsage_post('getBreakdown', { group: 'provider', measure: 'billed' }),
        aiUsage_post('getBreakdown', { group: 'program', measure: 'requests' }),
        aiUsage_post('getBreakdown', { group: 'user', measure: 'requests' })
    ]);
    if (summary) {
        const s = summary.summary;
        aiUsage_tile('summary-billed', aiUsage_money(s.api_cost), aiUsage_each(s.api_cost, s.api_requests));
        aiUsage_tile('summary-cli', aiUsage_money(s.cli_cost), aiUsage_each(s.cli_cost, s.cli_requests));
        aiUsage_tile('summary-local', aiUsage_duration(s.local_ms), `worked, ${aiUsage_count(s.local_requests, 'request')}`);
        aiUsage_tile('summary-requests', aiUsage_formatNumber(s.requests),
            [s.users ? aiUsage_count(s.users, 'user') : '', s.failed ? `${aiUsage_formatNumber(s.failed)} failed` : ''].filter(Boolean).join(', '));
        aiUsage_tile('summary-tokens', aiUsage_short(s.input_tokens + s.output_tokens), aiUsage_tokenParts(s));
        aiUsage_tile('summary-response', s.avg_ms ? aiUsage_formatResponseTime(s.avg_ms) : '');
    }
    if (apps) aiUsage_stackChart('chart-cost-overtime', apps);
    if (days) aiUsage_stackChart('chart-usage-overtime', days);
    if (providers) aiUsage_rankChart('chart-cost-provider', providers, providers.rows.filter(r => r.api_cost > 0), 'api_cost');
    if (programs) aiUsage_rankChart('chart-top-programs', programs, programs.rows.slice(0, 10), 'requests');
    if (users) aiUsage_rankChart('chart-top-users', users, users.rows.slice(0, 10), 'requests');
}

/** Draws a chart in place of the one before */
function aiUsage_chart(id, config) {
    if (aiUsage_data.charts[id]) aiUsage_data.charts[id].destroy();
    config.options = { responsive: true, maintainAspectRatio: false, animation: false, ...config.options };
    aiUsage_data.charts[id] = new Chart(document.getElementById(id), config);
}

/** A thing's colour: the same one while the page is open, different from the others in its chart */
function aiUsage_color(group, key, taken) {
    if (key === '') return group === 'day' ? AIUSAGE_COLORS[0] : AIUSAGE_OTHERS;
    const colors = aiUsage_data.colors[group] = aiUsage_data.colors[group] || {};
    if (!colors[key] || taken.includes(colors[key])) {
        const free = AIUSAGE_COLORS.filter(c => !taken.includes(c));
        colors[key] = free.find(c => !Object.values(colors).includes(c)) || free[0];
    }
    return colors[key];
}

/** A Breakdown over time: stacked bars, the biggest apart */
function aiUsage_stackChart(id, { group, measure, chart }) {
    const format = AIUSAGE_MEASURES[measure].format, taken = [];
    // time: the scale goes up in whole steps of minutes or hours
    const highest = Math.max(0, ...chart.steps.map((s, i) => chart.series.reduce((sum, x) => sum + x.values[i], 0)));
    const timeStep = measure === 'time' ? [1, 5, 10, 15, 30, 60, 120, 300, 600, 1440, 3000, 6000].map(minutes => minutes * 60000).find(step => highest / step <= 6) : undefined;
    aiUsage_chart(id, {
        type: 'bar',
        data: {
            labels: chart.steps.map(s => aiCentral_chartLabel(s, chart.step)),
            datasets: chart.series.map(s => {
                const color = aiUsage_color(group, s.key, taken);
                taken.push(color);
                return { label: s.name || AIUSAGE_MEASURES[measure].name, data: s.values, backgroundColor: color, borderColor: '#fff', borderWidth: { top: 1 }, maxBarThickness: 36 };
            })
        },
        options: {
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: chart.series.length > 1, position: 'bottom', labels: { boxWidth: 12 } },
                tooltip: {
                    filter: item => item.parsed.y > 0,
                    callbacks: {
                        label: c => ` ${c.dataset.label}: ${format(c.parsed.y)}`,
                        footer: items => items.length > 1 ? 'Total: ' + format(items.reduce((sum, i) => sum + i.parsed.y, 0)) : ''
                    }
                }
            },
            scales: {
                x: { stacked: true, grid: { display: false } },
                y: { stacked: true, beginAtZero: true, ticks: { callback: aiUsage_tick(format), maxTicksLimit: 8, stepSize: timeStep } }
            }
        }
    });
}

/** The biggest ones as bars, one under the other; a tap opens that one in the Breakdown */
function aiUsage_rankChart(id, { group, measure }, rows, field) {
    const format = AIUSAGE_MEASURES[measure].format;
    document.getElementById(id).closest('.usage-section').style.display = rows.length ? '' : 'none';
    // long names take two or three lines, and the chart is tall enough for them
    const labels = rows.map(r => r.name.match(/.{1,18}(?=\s|$)|\S+/g).map(line => line.trim()));
    const lines = Math.max(1, ...labels.map(l => l.length));
    document.getElementById(id).parentElement.style.height = Math.max(280, rows.length * (lines * 15 + 4) + 40) + 'px';
    aiUsage_chart(id, {
        type: 'bar',
        data: { labels, datasets: [{ data: rows.map(r => r[field]), backgroundColor: AIUSAGE_COLORS[0], borderRadius: 4, maxBarThickness: 18 }] },
        options: {
            indexAxis: 'y',
            interaction: { mode: 'y', intersect: false },
            onClick: (e, items) => { if (items.length) aiUsage_drill(aiUsage_explorers.breakdown, group, rows[items[0].index].key, measure); },
            onHover: (e, items) => { e.native.target.style.cursor = items.length ? 'pointer' : ''; },
            plugins: { legend: { display: false }, tooltip: { callbacks: { title: items => items.length ? rows[items[0].dataIndex].name : '', label: c => ' ' + format(c.parsed.x) } } },
            scales: {
                x: { beginAtZero: true, ticks: { callback: aiUsage_tick(format), maxTicksLimit: 5 } },
                y: { grid: { display: false }, ticks: { autoSkip: false } }
            }
        }
    });
}

/** A chart's scale: money gets enough decimals that no two steps read the same */
function aiUsage_tick(format) {
    return (v, i, ticks) => {
        if (format !== aiUsage_money || ticks.length < 2) return format(v);
        const step = Math.abs(ticks[1].value - ticks[0].value);
        const decimals = [2, 3, 4, 5, 6].find(d => Math.abs(step * 10 ** d - Math.round(step * 10 ** d)) < 1e-6) || 6;
        return '$' + v.toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
    };
}

/** A line chart: lines = [{ name, values, color }]; no value = a gap */
function aiUsage_lineChart(id, { steps, step }, lines, format) {
    aiUsage_chart(id, {
        type: 'line',
        data: {
            labels: steps.map(s => aiCentral_chartLabel(s, step)),
            datasets: lines.map(l => ({
                label: l.name, data: l.values, borderColor: l.color, backgroundColor: l.color, borderWidth: 2,
                pointRadius: steps.length > 40 ? 0 : 4, pointHoverRadius: 5
            }))
        },
        options: {
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: { display: lines.length > 1, position: 'bottom', labels: { boxWidth: 12 } },
                tooltip: { callbacks: { label: c => ` ${c.dataset.label}: ${format(c.parsed.y)}` } }
            },
            scales: {
                x: { grid: { display: false }, ticks: { maxTicksLimit: 10 } },
                y: { beginAtZero: true, ticks: { callback: aiUsage_tick(format), maxTicksLimit: 6 } }
            }
        }
    });
}

/** A Breakdown's controls, chart and table */
function aiUsage_startExplorer(explorer) {
    const box = document.getElementById(explorer.box);
    const select = (what, label, options) => `<label class="d-flex align-items-center gap-2"><span>${label}</span>
        <select class="form-select w-auto" data-pick="${what}">${options.map(([value, name]) => `<option value="${value}">${name}</option>`).join('')}</select></label>`;
    box.innerHTML = `
        <div class="d-flex flex-wrap gap-3 mb-3">
            ${select('measure', 'Show', explorer.measures.map(m => [m, AIUSAGE_MEASURES[m].name]))}
            ${select('group', 'by', explorer.groups.map(g => [g, AIUSAGE_GROUPS[g]]))}
        </div>
        <div class="usage-chart mb-4" style="height: 300px;"><canvas id="${explorer.box}-chart"></canvas></div>
        <table class="table table-hover mb-0 usage-table"><thead class="table-light"></thead><tbody></tbody><tfoot></tfoot></table>`;
    box.addEventListener('change', e => {
        explorer[e.target.dataset.pick] = e.target.value;
        aiUsage_remember();
        aiUsage_loadData();
    });
    box.querySelector('tbody').addEventListener('click', e => {
        const row = e.target.closest('tr');
        if (row) aiUsage_drill(explorer, explorer.group, row.dataset.key, null, e.target.closest('[data-calls]') ? 'details' : undefined);
    });
}

/** Leaves in only one app, feature, model, provider, user or day, and goes to the next step (or straight to its requests) */
function aiUsage_drill(explorer, group, key, measure = null, to = explorer.next[group]) {
    aiUsage_go(to === 'details' ? 'details' : explorer.tab, () => {
        if (to === 'details' && explorer.isLocal) aiUsage_onlyLocal();
        if (group === 'program') aiUsage_filter.set(aiUsage_filter.only('apps', key), true);
        else if (group === 'provider') aiUsage_filter.set(aiUsage_filter.only('providers', key), true);
        else if (group === 'day') aiUsage_filter.set({ period: 'custom', dateFrom: key, dateTo: key }, true);
        else aiUsage_data.extra[group] = key;
        if (to !== 'details') explorer.group = to;
        if (measure) explorer.measure = measure;
    });
}

/**
 * Load a Breakdown. Returns its totals.
 */
async function aiUsage_loadExplorer(explorer) {
    const box = document.getElementById(explorer.box), { group, measure } = explorer;
    box.querySelector('[data-pick=measure]').value = measure;
    box.querySelector('[data-pick=group]').value = group;
    const data = await aiUsage_post('getBreakdown', { group, measure });
    if (!data || group !== explorer.group || measure !== explorer.measure) return null;
    aiUsage_stackChart(explorer.box + '-chart', data);

    // the columns: label, value, small line under it (calls = the value opens the requests)
    const response = r => r.avg_ms ? aiUsage_formatResponseTime(r.avg_ms) : '';
    const requests = {
        label: 'Requests', calls: true, value: r => aiUsage_formatNumber(r.requests),
        small: r => [group !== 'user' && r.users ? aiUsage_count(r.users, 'user') : '', r.failed ? `<span class="text-danger">${aiUsage_formatNumber(r.failed)} failed</span>` : ''].filter(Boolean).join(', ')
    };
    const columns = explorer.isLocal ? [
        { label: 'Time worked', value: r => aiUsage_duration(r.local_ms) },
        requests,
        { label: 'Average per request', value: response }
    ] : [
        { label: 'Billed', value: r => r.api_requests ? aiUsage_money(r.api_cost) : '', small: r => aiUsage_each(r.api_cost, r.api_requests) },
        { label: 'Claude CLI, not billed', value: r => r.cli_requests ? aiUsage_money(r.cli_cost) : '', small: r => aiUsage_each(r.cli_cost, r.cli_requests) },
        { label: 'Local, free', value: r => r.local_requests ? aiUsage_duration(r.local_ms) : '', small: r => r.local_requests ? aiUsage_count(r.local_requests, 'request') : '' },
        requests,
        { label: 'Tokens', more: true, value: r => r.input_tokens + r.output_tokens ? aiUsage_short(r.input_tokens + r.output_tokens) : '',
            small: r => r.input_tokens + r.output_tokens ? `${aiUsage_tokenParts(r)}, ${aiUsage_short((r.input_tokens + r.output_tokens) / r.requests)} a request` : '' },
        { label: 'Average response', more: true, value: response }
    ];
    if (group !== 'day') columns.push({ label: 'Last used', more: true, value: r => r.last_at ? `<span class="text-nowrap">${aiUsage_formatDateTime(r.last_at)}</span>` : '' });

    const small = (text, keep) => text ? `<small${keep ? ' class="usage-keep"' : ''}>${text}</small>` : '';
    const cells = (r, isTotal) => columns.map(c => {
        const value = c.value(r);
        const shown = c.calls && !isTotal ? `<button type="button" class="btn btn-sm btn-outline-secondary py-0" data-calls title="See these requests">${value}</button>` : value;
        return `<td class="text-end${value ? '' : ' usage-none'}${c.more ? ' usage-more' : ''}" data-label="${c.label}">${shown}${small(c.small ? c.small(r) : '', c.calls)}</td>`;
    }).join('');
    const name = r => group === 'day'
        ? `<span class="text-nowrap">${new Date(r.key + 'T00:00').toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}</span>`
        : aiUsage_escapeHtml(r.name);

    box.querySelector('thead').innerHTML = `<tr><th>${AIUSAGE_GROUPS[group]}</th>${columns.map(c => `<th class="text-end">${c.label}</th>`).join('')}</tr>`;
    box.querySelector('tbody').innerHTML = data.rows.map(r => `
        <tr data-key="${aiUsage_escapeHtml(r.key)}">
            <td class="usage-name"><button type="button" class="usage-row-button">${name(r)} <i class="bi bi-chevron-right"></i></button>${small(group === 'day' ? '' : aiUsage_escapeHtml(r.sub))}</td>
            ${cells(r)}
        </tr>`).join('');

    const sum = {};
    ['requests', 'failed', 'api_cost', 'cli_cost', 'api_requests', 'cli_requests', 'local_requests', 'local_ms', 'input_tokens', 'output_tokens', 'cache_tokens']
        .forEach(key => { sum[key] = data.rows.reduce((total, r) => total + r[key], 0); });
    sum.last_at = data.rows.map(r => r.last_at || '').sort().pop();
    sum.avg_ms = sum.requests ? data.rows.reduce((total, r) => total + r.avg_ms * r.requests, 0) / sum.requests : 0;
    box.querySelector('tfoot').innerHTML = data.rows.length ? `<tr><td class="usage-name">Total</td>${cells(sum, true)}</tr>` : '';
    return sum;
}

/**
 * Local models: AI Central's own requests to the models on this server
 */
async function aiUsage_loadLocal() {
    const [sum, all] = await Promise.all([
        aiUsage_loadExplorer(aiUsage_explorers.local),
        aiUsage_post('getSummary', { hide_kinds: '' })
    ]);
    if (sum) {
        aiUsage_tile('local-time', aiUsage_duration(sum.local_ms));
        aiUsage_tile('local-requests', aiUsage_formatNumber(sum.requests), sum.failed ? `${aiUsage_formatNumber(sum.failed)} failed` : '');
        aiUsage_tile('local-average', sum.requests ? aiUsage_formatResponseTime(sum.avg_ms) : '');
        if (all && all.summary.requests) aiUsage_tile('local-share', Math.round(sum.requests * 100 / all.summary.requests) + '%', `of ${aiUsage_count(all.summary.requests, 'request')}`);
        else aiUsage_tile('local-share', '');
    }
}

/**
 * Trends: the averages per request, and how many there were
 */
async function aiUsage_loadTrends() {
    const result = await aiUsage_post('getTrendsData');
    if (!result) return;
    const d = result.data, blue = AIUSAGE_COLORS[0];
    const cost = (id, values) => {
        document.getElementById(id).closest('.usage-section').style.display = values.some(v => v !== null) ? '' : 'none';
        aiUsage_lineChart(id, d, [{ name: 'Average cost', values, color: blue }], aiUsage_money);
    };
    cost('chart-trend-cost', d.billed);
    cost('chart-trend-cli', d.cli);
    aiUsage_lineChart('chart-trend-tokens', d, [{ name: 'Average tokens', values: d.tokens, color: blue }], aiUsage_short);
    aiUsage_lineChart('chart-trend-response', d, [{ name: 'Average response', values: d.response.map(v => v === null ? null : v / 1000), color: blue }], v => +Number(v).toFixed(1) + 's');
    aiUsage_stackChart('chart-trend-volume', { group: 'day', measure: 'requests', chart: { step: d.step, steps: d.steps, series: [{ key: '', name: '', values: d.requests }] } });
}

/**
 * Outliers: the users with the highest averages, and the biggest single requests
 */
async function aiUsage_loadOutliers() {
    const result = await aiUsage_post('getOutliersData');
    if (!result) return;
    const d = result.data, text = aiUsage_escapeHtml, tokens = v => aiUsage_formatNumber(Math.round(v));
    const table = (id, head, rows) => {
        const box = document.getElementById(id);
        box.innerHTML = `<table class="table table-sm table-hover mb-0"><thead class="table-light"><tr>${head.map((h, i) => `<th${i ? ' class="text-end"' : ''}>${h}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table>`;
        box.closest('.usage-section').style.display = rows.length ? '' : 'none';
    };
    const users = (id, list, label, format) => table(id, ['User', label, 'Requests'], list.map(r =>
        `<tr><td>${text(r.user_name)}</td><td class="text-end fw-bold">${format(r.average)}</td><td class="text-end"><button type="button" class="btn btn-sm btn-outline-secondary py-0" data-user="${text(r.user_id)}" title="See these requests">${aiUsage_formatNumber(r.total_requests)}</button></td></tr>`));
    const calls = (id, list, label, format) => table(id, ['Feature', label], list.map(r => `
        <tr class="usage-call" onclick="aiUsage_showDetail(${Number(r.usage_id)})">
            <td><button type="button" class="usage-row-button">${text(r.feature_name)} <i class="bi bi-chevron-right"></i></button><small>${text(r.program_name)}, ${text(r.user_name)}</small></td>
            <td class="text-end fw-bold">${format(r.value)}</td>
        </tr>`));
    users('outliers-high-tokens-users', d.highTokenUsers, 'Average tokens', tokens);
    users('outliers-high-cost-users', d.highCostUsers, 'Average cost', aiUsage_money);
    users('outliers-slow-users', d.slowUsers, 'Average response', aiUsage_formatResponseTime);
    calls('outliers-high-token-requests', d.highTokenRequests, 'Tokens', tokens);
    calls('outliers-expensive-requests', d.expensiveRequests, 'Cost', aiUsage_money);
    calls('outliers-expensive-cli', d.expensiveCliRequests, 'Not billed', aiUsage_money);
    calls('outliers-slow-requests', d.slowRequests, 'Response time', aiUsage_formatResponseTime);
}

/**
 * Usage Details: the requests themselves
 */
async function aiUsage_loadUsageTable() {
    const page = aiUsage_data.currentPage;
    const data = await aiUsage_post('getUsageData', { page, pageSize: aiUsage_data.pageSize });
    if (!data || page !== aiUsage_data.currentPage) return;
    if (page > 1 && !data.records.length) return aiUsage_goToPage(1);      // fewer requests now than when it was left
    aiUsage_data.totalRecords = data.totalRecords;
    document.getElementById('usage-count').textContent = aiUsage_count(data.totalRecords, 'request');
    const text = aiUsage_escapeHtml, number = aiUsage_formatNumber;
    const cell = (label, html, cls = '') => `<td class="${cls}${html ? '' : ' usage-none'}" data-label="${label}">${html}</td>`;
    document.getElementById('usage-table-body').innerHTML = data.records.map(r => {
        const id = Number(r.usage_id), hasCache = Number(r.cache_read_tokens) || Number(r.cache_write_tokens);
        const tokens = Number(r.total_tokens) || hasCache
            ? number(r.total_tokens) + (hasCache ? `<small>cache: ${number(r.cache_read_tokens)} read, ${number(r.cache_write_tokens)} written</small>` : '') : '';
        const amount = parseFloat(r.total_cost_usd);
        const cost = Number(r.is_local) ? 'Free' : (amount > 0 && amount < 0.0001 ? aiUsage_money(amount) : '$' + amount.toFixed(4)) + (Number(r.is_cli) ? '<small class="usage-keep">not billed</small>' : '');
        return `
            <tr onclick="aiUsage_showDetail(${id})">
                <td class="usage-name">${text(r.feature_name)}<small>${text(r.program_name)}</small></td>
                ${cell('Time', aiUsage_formatDateTime(r.request_timestamp), 'text-nowrap')}
                ${cell('Model', `${text(r.model_display_name)}<small>${text(r.provider_name)}</small>`, 'usage-more')}
                ${cell('User', text(r.user_name), 'usage-more')}
                ${cell('Tokens', tokens, 'text-end usage-more')}
                ${cell('Tools', Number(r.tool_call_count) ? number(r.tool_call_count) : '', 'text-end usage-more')}
                ${cell('Cost', cost, 'text-end')}
                ${cell('Response', r.response_time_ms ? aiUsage_formatResponseTime(r.response_time_ms) : '', 'text-end usage-more')}
                ${cell('Status', r.status === 'success' ? '<span class="badge bg-success">Success</span>' : '<span class="badge bg-danger">Failed</span>', r.status === 'success' ? 'usage-more' : '')}
                <td data-label="Actions"><div class="btn-group">
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="event.stopPropagation(); aiUsage_showDetail(${id})" title="View this request" aria-label="View this request"><i class="bi bi-eye"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="event.stopPropagation(); aiUsage_compareModels(${id})" title="Run this prompt on other models" aria-label="Run this prompt on other models"><i class="bi bi-shuffle"></i></button>
                </div></td>
            </tr>`;
    }).join('');
    aiUsage_renderPagination();
}

/**
 * Render pagination
 */
function aiUsage_renderPagination() {
    const totalPages = Math.ceil(aiUsage_data.totalRecords / aiUsage_data.pageSize);
    const currentPage = aiUsage_data.currentPage;
    const pagination = document.getElementById('pagination');

    if (totalPages <= 1) {
        pagination.innerHTML = '';
        return;
    }

    let html = '';

    // Previous button
    html += `
        <li class="page-item ${currentPage === 1 ? 'disabled' : ''}">
            <a class="page-link" href="#" onclick="aiUsage_goToPage(${currentPage - 1}); return false;">
                <i class="bi bi-chevron-left"></i>
            </a>
        </li>
    `;

    // Page numbers
    const startPage = Math.max(1, currentPage - 2);
    const endPage = Math.min(totalPages, currentPage + 2);

    if (startPage > 1) {
        html += `<li class="page-item"><a class="page-link" href="#" onclick="aiUsage_goToPage(1); return false;">1</a></li>`;
        if (startPage > 2) {
            html += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
        }
    }

    for (let i = startPage; i <= endPage; i++) {
        html += `
            <li class="page-item ${i === currentPage ? 'active' : ''}">
                <a class="page-link" href="#" onclick="aiUsage_goToPage(${i}); return false;">${i}</a>
            </li>
        `;
    }

    if (endPage < totalPages) {
        if (endPage < totalPages - 1) {
            html += `<li class="page-item disabled"><span class="page-link">...</span></li>`;
        }
        html += `<li class="page-item"><a class="page-link" href="#" onclick="aiUsage_goToPage(${totalPages}); return false;">${totalPages}</a></li>`;
    }

    // Next button
    html += `
        <li class="page-item ${currentPage === totalPages ? 'disabled' : ''}">
            <a class="page-link" href="#" onclick="aiUsage_goToPage(${currentPage + 1}); return false;">
                <i class="bi bi-chevron-right"></i>
            </a>
        </li>
    `;

    pagination.innerHTML = html;
}

/**
 * Go to specific page
 */
function aiUsage_goToPage(page) {
    aiUsage_data.currentPage = page;
    aiUsage_remember();
    aiUsage_loadUsageTable();
    document.getElementById('usage-tabs').scrollIntoView();
}

/**
 * Show detail modal
 */
async function aiUsage_showDetail(usageId) {
    try {
        const response = await fetch('/ai/admin/aicentral_usageCode.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({ action: 'getUsageDetail', usageId: usageId })
        });

        const data = await response.json();
        if (data.success) {
            const record = data.record;

            // Populate modal fields
            document.getElementById('detail-usage-id').textContent = record.usage_id;
            document.getElementById('detail-timestamp').textContent = aiUsage_formatDateTime(record.request_timestamp);
            document.getElementById('detail-user').textContent = record.user_name;
            document.getElementById('detail-program').textContent = record.program_name;
            document.getElementById('detail-feature').textContent = record.feature_name;
            document.getElementById('detail-page-url').textContent = record.page_url || 'N/A';
            document.getElementById('detail-provider').textContent = record.provider_name;
            document.getElementById('detail-model').textContent = record.model_display_name;
            document.getElementById('detail-input-tokens').textContent = aiUsage_formatNumber(record.input_tokens);
            document.getElementById('detail-output-tokens').textContent = aiUsage_formatNumber(record.output_tokens);
            document.getElementById('detail-total-tokens').textContent = aiUsage_formatNumber(record.total_tokens);
            document.getElementById('detail-cache-tokens').textContent = `${aiUsage_formatNumber(record.cache_read_tokens)} read, ${aiUsage_formatNumber(record.cache_write_tokens)} written`;
            document.getElementById('detail-response-time').textContent = record.response_time_ms ? aiUsage_formatResponseTime(record.response_time_ms) : 'N/A';
            document.getElementById('detail-input-cost').textContent = '$' + parseFloat(record.input_cost_usd).toFixed(6);
            document.getElementById('detail-output-cost').textContent = '$' + parseFloat(record.output_cost_usd).toFixed(6);

            // Tool call information
            const toolCallCount = record.tool_call_count || 0;
            const toolCallCost = parseFloat(record.tool_call_cost_usd || 0);

            if (toolCallCount > 0) {
                // Parse tool_calls_json to show breakdown
                let toolDetails = '';
                try {
                    if (record.tool_calls_json) {
                        const toolCalls = JSON.parse(record.tool_calls_json);
                        const toolBreakdown = toolCalls.map(tc => `${tc.type}: ${tc.count}`).join(', ');
                        toolDetails = `<span class="badge bg-info">${toolCallCount}</span> <span class="small text-muted">(${toolBreakdown})</span>`;
                    } else {
                        toolDetails = `<span class="badge bg-info">${toolCallCount}</span>`;
                    }
                } catch (e) {
                    toolDetails = `<span class="badge bg-info">${toolCallCount}</span>`;
                }
                document.getElementById('detail-tool-calls').innerHTML = toolDetails;
                document.getElementById('detail-tool-cost').textContent = '$' + toolCallCost.toFixed(6);
            } else {
                document.getElementById('detail-tool-calls').innerHTML = '<span class="text-muted">None</span>';
                document.getElementById('detail-tool-cost').textContent = '$0.000000';
            }

            document.getElementById('detail-total-cost').textContent = '$' + parseFloat(record.total_cost_usd).toFixed(6) + (Number(record.is_cli) ? ' (Claude CLI, not billed)' : '');

            const statusBadge = record.status === 'success'
                ? '<span class="badge bg-success">Success</span>'
                : '<span class="badge bg-danger">Failed</span>';
            document.getElementById('detail-status').innerHTML = statusBadge;

            document.getElementById('detail-key-type').textContent = record.key_type;
            document.getElementById('detail-run-id').textContent = record.run_id || 'N/A';
            document.getElementById('detail-prompt-to-ai').textContent = record.prompt_to_ai || 'No raw API request data';
            document.getElementById('detail-complete-response').textContent = record.complete_ai_response || 'No raw API response data';
            document.getElementById('detail-prompt').textContent = record.prompt_text || 'No prompt data';
            document.getElementById('detail-response').textContent = record.response_text || 'No response data';

            // Error section
            if (record.status === 'failed' && record.error_message) {
                document.getElementById('detail-error-section').style.display = 'block';
                document.getElementById('detail-error-message').textContent = record.error_message;
            } else {
                document.getElementById('detail-error-section').style.display = 'none';
            }

            // Metadata section
            if (record.request_metadata) {
                document.getElementById('detail-metadata-section').style.display = 'block';
                document.getElementById('detail-metadata').textContent = JSON.stringify(JSON.parse(record.request_metadata), null, 2);
            } else {
                document.getElementById('detail-metadata-section').style.display = 'none';
            }

            // Only what this request has. The CLI gives one total, so its input and output cost are not known apart
            const isCli = Number(record.is_cli) === 1;
            const has = {
                'detail-page-url': record.page_url, 'detail-run-id': record.run_id, 'detail-response-time': record.response_time_ms,
                'detail-cache-tokens': Number(record.cache_read_tokens) || Number(record.cache_write_tokens),
                'detail-input-cost': !isCli, 'detail-output-cost': !isCli,
                'detail-tool-calls': Number(toolCallCount), 'detail-tool-cost': toolCallCost
            };
            Object.entries(has).forEach(([id, shown]) => { document.getElementById(id).closest('tr').style.display = shown ? '' : 'none'; });
            const texts = { 'detail-prompt-to-ai': record.prompt_to_ai, 'detail-complete-response': record.complete_ai_response, 'detail-prompt': record.prompt_text, 'detail-response': record.response_text };
            Object.entries(texts).forEach(([id, shown]) => { document.getElementById(id).closest('.mb-3').style.display = shown ? '' : 'none'; });

            // Show modal
            const modal = new bootstrap.Modal(document.getElementById('detailModal'));
            modal.show();
        } else {
            showAlert(data.error || 'Failed to load usage details', 'Error', 'error');
        }
    } catch (error) {
        console.error('Error loading usage detail:', error);
        showAlert('Failed to load usage details', 'Error', 'error');
    }
}

/**
 * Export every request the filters leave in to CSV
 */
function aiUsage_exportData() {
    window.location.href = AIUSAGE_URL + '?' + new URLSearchParams({ action: 'exportCSV', ...aiUsage_params() });
}

/**
 * Copy text to clipboard
 */
function aiUsage_copyToClipboard(elementId) {
    const element = document.getElementById(elementId);
    const text = element.textContent;

    navigator.clipboard.writeText(text).then(() => {
        showAlert('Copied to clipboard!', 'Success', 'success');
    }).catch(err => {
        console.error('Failed to copy:', err);
        showAlert('Failed to copy to clipboard', 'Error', 'error');
    });
}

/** Money: cents, and four decimals under a cent */
function aiUsage_money(value) {
    const v = Number(value) || 0;
    if (v === 0 || v >= 0.01) return '$' + v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return v < 0.0001 ? 'under $0.0001' : '$' + v.toFixed(4);
}

/** A big number, short: 1,234 or 45.6K or 7.8M */
function aiUsage_short(value) {
    const v = Number(value) || 0;
    if (v < 10000) return Math.round(v).toLocaleString('en-US');
    return v < 1e6 ? +(v / 1e3).toFixed(1) + 'K' : +(v / 1e6).toFixed(1) + 'M';
}

/** A length of work: 43.2 hours, 12 min, 8 sec */
function aiUsage_duration(ms) {
    const seconds = (Number(ms) || 0) / 1000;
    if (seconds < 59.5) return Math.round(seconds) + ' sec';
    if (seconds < 3570) return Math.round(seconds / 60) + ' min';
    const hours = +(seconds / 3600).toFixed(1);
    return hours + (hours === 1 ? ' hour' : ' hours');
}

/**
 * Format number with commas
 */
function aiUsage_formatNumber(num) {
    if (!num) return '0';
    return parseInt(num).toLocaleString();
}

/**
 * Format date/time
 */
function aiUsage_formatDateTime(dateStr) {
    if (!dateStr) return 'N/A';
    const date = new Date(dateStr);
    return date.toLocaleString('en-US', {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    });
}

/**
 * Escape HTML
 */
function aiUsage_escapeHtml(text) {
    if (!text) return '';
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML.replace(/"/g, '&quot;');
}

/**
 * Format response time in human-readable format
 */
function aiUsage_formatResponseTime(ms) {
    if (!ms) return 'N/A';
    if (ms < 1000) {
        // Less than 1 second: show in milliseconds
        return Math.round(ms) + 'ms';
    } else if (ms < 60000) {
        // Less than 1 minute: show in seconds
        return (ms / 1000).toFixed(1) + 's';
    } else {
        // 1 minute or more: show as "Xm Ys"
        const minutes = Math.floor(ms / 60000);
        const seconds = Math.round((ms % 60000) / 1000);
        return seconds > 0 ? `${minutes}m ${seconds}s` : `${minutes}m`;
    }
}

/**
 * Open model comparison in new tab
 */
function aiUsage_compareModels(usageId) {
    const url = '/ai/admin/compare/index.php?usage_id=' + usageId;
    window.open(url, '_blank');
}
