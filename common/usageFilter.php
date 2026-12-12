<?php
/**
 * AI Central - the usage filter: the time, the apps, the providers and the kinds (API, CLI, Local), the same on the dashboard and Usage Analysis.
 * The page draws it with usageFilter_html() and common/usageFilter.js; the back end turns what was sent into SQL here.
 *
 * Sent: period (a USAGE_PERIODS or USAGE_CALENDAR_PERIODS code), date_from + date_to (period = custom),
 *       hide_apps ("MEET,HEALTH"), hide_providers ("3,9"), hide_kinds ("cli,local").
 */

/** Time back from now: label, how far back (number + SQL unit) and the charts' step (quarter = 15 minutes). */
const USAGE_PERIODS = [
    '6h' => ['label' => '6 hours',  'n' => 6,  'unit' => 'HOUR',  'step' => 'quarter'],
    '1d' => ['label' => '1 day',    'n' => 1,  'unit' => 'DAY',   'step' => 'hour'],
    '2d' => ['label' => '2 days',   'n' => 2,  'unit' => 'DAY',   'step' => 'hour'],
    '7d' => ['label' => '7 days',   'n' => 7,  'unit' => 'DAY',   'step' => 'day'],
    '2w' => ['label' => '2 weeks',  'n' => 14, 'unit' => 'DAY',   'step' => 'day'],
    '1m' => ['label' => '1 month',  'n' => 1,  'unit' => 'MONTH', 'step' => 'day'],
    '2m' => ['label' => '2 months', 'n' => 2,  'unit' => 'MONTH', 'step' => 'day'],
    '3m' => ['label' => '3 months', 'n' => 3,  'unit' => 'MONTH', 'step' => 'day'],
    '1y' => ['label' => '1 year',   'n' => 1,  'unit' => 'YEAR',  'step' => 'week'],
];
const USAGE_PERIOD_DEFAULT = '1m';

/** The kinds of provider, as aiCentral_costSplitSql() splits the cost: the code, its name and what it is. */
const USAGE_KINDS = [
    'api'   => ['label' => 'API',   'about' => 'Providers that charge for each request'],
    'cli'   => ['label' => 'CLI',   'about' => 'Claude CLI, on the subscription, not billed'],
    'local' => ['label' => 'Local', 'about' => 'Models on this server, free'],
];
/** SQL for a provider's kind (ai_providers). */
const USAGE_KIND_SQL = "CASE WHEN provider_code = 'claude_cli' THEN 'cli' WHEN is_local = 1 THEN 'local' ELSE 'api' END";

/** Calendar times (Usage Analysis): first day and the day after the last one, as strtotime() reads them. */
const USAGE_CALENDAR_PERIODS = [
    'today'     => ['label' => 'Today',        'from' => 'today',                         'to' => 'tomorrow',                      'step' => 'hour'],
    'yesterday' => ['label' => 'Yesterday',    'from' => 'yesterday',                     'to' => 'today',                         'step' => 'hour'],
    'thismonth' => ['label' => 'This calendar month', 'from' => 'first day of this month 00:00', 'to' => 'tomorrow',                      'step' => 'day'],
    'lastmonth' => ['label' => 'Last calendar month', 'from' => 'first day of last month 00:00', 'to' => 'first day of this month 00:00', 'step' => 'day'],
    'custom'    => ['label' => 'Custom dates'],
];

/**
 * The time chosen, as SQL moments.
 * @param bool $previous The same length of time just before it, for a comparison (USAGE_PERIODS only)
 * @return array ['start' => SQL, 'end' => SQL (not included), 'step' => quarter|hour|day|week]
 */
function usageFilter_range($previous = false) {
    $code = $_REQUEST['period'] ?? '';
    if (isset(USAGE_CALENDAR_PERIODS[$code])) {
        $p = USAGE_CALENDAR_PERIODS[$code];
        if ($code === 'custom') {
            $from = DateTime::createFromFormat('!Y-m-d', $_REQUEST['date_from'] ?? '');
            $to = DateTime::createFromFormat('!Y-m-d', $_REQUEST['date_to'] ?? '');
            if ($from && $to) {
                if ($from > $to) [$from, $to] = [$to, $from];
                $days = $from->diff($to)->days + 1;
                $to->modify('+1 day');
                return ['start' => $from->format("'Y-m-d 00:00:00'"), 'end' => $to->format("'Y-m-d 00:00:00'"),
                        'step' => $days <= 2 ? 'hour' : ($days <= 100 ? 'day' : 'week')];
            }
        } else {
            return ['start' => date("'Y-m-d 00:00:00'", strtotime($p['from'])), 'end' => date("'Y-m-d 00:00:00'", strtotime($p['to'])), 'step' => $p['step']];
        }
    }
    $p = USAGE_PERIODS[$code] ?? USAGE_PERIODS[USAGE_PERIOD_DEFAULT];
    $ago = fn($times) => 'DATE_SUB(NOW(), INTERVAL ' . ($p['n'] * $times) . ' ' . $p['unit'] . ')';
    return $previous
        ? ['start' => $ago(2), 'end' => $ago(1), 'step' => $p['step']]
        : ['start' => $ago(1), 'end' => 'NOW() + INTERVAL 1 SECOND', 'step' => $p['step']];
}

/** SQL " AND <column> NOT IN (...)" for the providers filtered out, or ''. */
function usageFilter_providersSql($column) {
    $ids = array_filter(array_map('intval', explode(',', (string)($_REQUEST['hide_providers'] ?? ''))));
    return $ids ? " AND $column NOT IN (" . implode(',', $ids) . ')' : '';
}

/** SQL " AND <column> NOT IN (...)" for the providers of the kinds filtered out, or ''. */
function usageFilter_kindsSql($column) {
    $kinds = array_intersect(array_keys(USAGE_KINDS), explode(',', (string)($_REQUEST['hide_kinds'] ?? '')));
    return $kinds ? " AND $column NOT IN (SELECT provider_id FROM ai_providers WHERE " . USAGE_KIND_SQL . " IN ('" . implode("','", $kinds) . "'))" : '';
}

/** SQL " AND <column> NOT IN (...)" for the apps filtered out, or ''. */
function usageFilter_appsSql($column) {
    $conn = ai_getDBConnection();
    $ids = array_filter(explode(',', (string)($_REQUEST['hide_apps'] ?? '')), 'strlen');
    return $ids ? " AND $column NOT IN ('" . implode("','", array_map([$conn, 'real_escape_string'], $ids)) . "')" : '';
}

/**
 * The filter as SQL conditions on ai_usage_log: the time chosen, and the apps, providers and kinds left in.
 * @param string $alias Table alias of ai_usage_log in the query ('' for none)
 * @param bool $previous The same length of time just before it
 */
function usageFilter_sql($alias = '', $previous = false) {
    $a = $alias !== '' ? $alias . '.' : '';
    $range = usageFilter_range($previous);
    return "{$a}request_timestamp >= {$range['start']} AND {$a}request_timestamp < {$range['end']}"
        . usageFilter_appsSql("{$a}program_id") . usageFilter_providersSql("{$a}provider_id") . usageFilter_kindsSql("{$a}provider_id");
}

/** SQL for the start of the chart step a moment falls in. */
function usageFilter_stepSql($ts, $step) {
    return [
        'quarter' => "DATE_FORMAT($ts, '%Y-%m-%d %H:00:00') + INTERVAL FLOOR(MINUTE($ts) / 15) * 15 MINUTE",
        'hour'    => "DATE_FORMAT($ts, '%Y-%m-%d %H:00:00')",
        'day'     => "DATE_FORMAT($ts, '%Y-%m-%d 00:00:00')",
        'week'    => "DATE_FORMAT($ts - INTERVAL WEEKDAY($ts) DAY, '%Y-%m-%d 00:00:00')",
    ][$step];
}

/** Every chart step between two SQL moments, none after now: ['2026-12-09 15:00:00', ...]. */
function usageFilter_steps($start, $end, $step) {
    $conn = ai_getDBConnection();
    $ends = $conn->query("SELECT " . usageFilter_stepSql("CAST($start AS DATETIME)", $step) . " AS first,
                                 " . usageFilter_stepSql("LEAST(CAST($end AS DATETIME) - INTERVAL 1 SECOND, NOW())", $step) . " AS last")->fetch_assoc();
    $utc = new DateTimeZone('UTC');      // the database's clock; UTC here only so no hour is skipped or doubled
    $at = new DateTime(substr($ends['first'], 0, 19), $utc);
    $last = new DateTime(substr($ends['last'], 0, 19), $utc);
    $by = ['quarter' => '+15 minutes', 'hour' => '+1 hour', 'day' => '+1 day', 'week' => '+1 week'][$step];
    $steps = [];
    for (; $at <= $last; $at->modify($by)) {
        $steps[] = $at->format('Y-m-d H:i:s');
    }
    return $steps;
}

/**
 * The filter's choices for the page: the times, the apps and the providers that have had a request (local = on this server)
 * @param bool $calendar With the calendar times (today, last month, custom dates)
 */
function usageFilter_choices($calendar = false) {
    $conn = ai_getDBConnection();
    $result = $conn->query("SELECT p.provider_id, p.provider_name, p.is_local, " . USAGE_KIND_SQL . " AS kind FROM ai_providers p
                             WHERE EXISTS (SELECT 1 FROM ai_usage_log ul WHERE ul.provider_id = p.provider_id)
                             ORDER BY p.is_local, p.provider_name");
    $providers = [];
    while ($row = $result->fetch_assoc()) {
        $providers[] = ['id' => (int)$row['provider_id'], 'name' => $row['provider_name'], 'local' => (bool)$row['is_local'], 'kind' => $row['kind']];
    }
    $result = $conn->query("SELECT pr.program_id, pr.program_name FROM programs pr
                             WHERE EXISTS (SELECT 1 FROM ai_usage_log ul WHERE ul.program_id = pr.program_id)
                             ORDER BY pr.program_name");
    $apps = [];
    while ($row = $result->fetch_assoc()) {
        $apps[] = ['id' => $row['program_id'], 'name' => $row['program_name'] ?: $row['program_id']];
    }
    $periods = [];
    foreach (USAGE_PERIODS as $code => $p) {
        $periods[] = ['code' => $code, 'label' => $p['label'], 'name' => 'Last ' . preg_replace('/^1 /', '', $p['label'])];
    }
    foreach ($calendar ? USAGE_CALENDAR_PERIODS : [] as $code => $p) {
        $periods[] = ['code' => $code, 'label' => lcfirst($p['label']), 'name' => $p['label']];
    }
    return ['periods' => $periods, 'apps' => $apps, 'providers' => $providers];
}

/** The time, apps, providers and kinds controls (common/usageFilter.js fills them); $more = the page's own controls after them. */
function usageFilter_html($more = '') {
    $list = fn($key, $words) => '
        <div class="dropdown">
            <button type="button" class="btn btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" id="aicentral-filter-' . $key . '-button">All ' . $words . '</button>
            <div class="dropdown-menu p-3 overflow-auto" style="max-height: 70vh; width: 310px;" id="aicentral-filter-' . $key . '"></div>
        </div>';
    $kinds = '';
    foreach (USAGE_KINDS as $code => $kind) {
        $kinds .= '
            <div class="form-check mb-0" title="' . $kind['about'] . '">
                <input class="form-check-input" type="checkbox" id="aicentral-filter-kind-' . $code . '" value="' . $code . '" checked>
                <label class="form-check-label" for="aicentral-filter-kind-' . $code . '">' . $kind['label'] . '</label>
            </div>';
    }
    return '
        <select class="form-select w-auto" id="aicentral-filter-period" aria-label="Time"></select>
        <div class="align-items-center gap-2" style="display: none;" id="aicentral-filter-dates">
            <input type="date" class="form-control w-auto" id="aicentral-filter-date-from" aria-label="From">
            <span>to</span>
            <input type="date" class="form-control w-auto" id="aicentral-filter-date-to" aria-label="To">
        </div>' . $list('apps', 'apps') . $list('providers', 'providers') . $more . '
        <button type="button" class="btn btn-light rounded-circle d-none" id="aicentral-filter-clear" aria-label="Clear the filters" title="Clear the filters"><i class="bi bi-x-lg"></i></button>
        <div class="d-flex align-items-center gap-3" id="aicentral-filter-kinds" role="group" aria-label="API, CLI or Local">' . $kinds . '
        </div>
        <script src="/ai/common/usageFilter.js?v=' . @filemtime(__DIR__ . '/usageFilter.js') . '"></script>';
}
