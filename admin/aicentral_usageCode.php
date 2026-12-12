<?php
/**
 * AI Central Admin - Usage Analysis Backend
 *
 * Every number follows the page's filters (usageWhere). Cost is always kept apart: billed (API providers), Claude CLI
 * (the subscription: what it would have cost, not billed) and local (this server, free); see aiCentral_costSplitSql().
 */

/** What the Breakdown can group by: the SQL key. */
const USAGE_GROUPS = [
    'program'  => "ul.program_id",
    'feature'  => "CONCAT(ul.program_id, '|', ul.feature_code)",
    'model'    => "ul.model_id",
    'provider' => "ul.provider_id",
    'user'     => "ul.user_id",
    'day'      => "DATE(ul.request_timestamp)",
];
/** How many get their own colour in a Breakdown chart; the rest are added up as "All others". */
const USAGE_CHART_SERIES = 7;

require_once $_SERVER['DOCUMENT_ROOT'] . '/auth/includes/auth_functions.php';

require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/aPRIV_DB_AI.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/common_ai.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/common/usageFilter.php';

// SECURITY: Require ADMIN-level authentication for admin functions
$user = auth_getAuthenticatedUser('AI');
if (!$user || !in_array($user['user_level'], ['ADMIN', 'SUPERADMIN'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Admin access required']);
    exit;
}

$action = $_REQUEST['action'] ?? '';

aiCentral_logMessage("Usage Analysis API: action=$action", 'INFO');

// Handle CSV export separately (needs different headers)
if ($action === 'exportCSV') {
    exportCSV();
    exit;
}

// JSON response for all other actions
header('Content-Type: application/json');

try {
    switch ($action) {
        case 'getFilters':
            getFilters();
            break;

        case 'getSummary':
            getSummary();
            break;

        case 'getBreakdown':
            getBreakdown();
            break;

        case 'getUsageData':
            getUsageData();
            break;

        case 'getUsageDetail':
            getUsageDetail();
            break;

        case 'getOutliersData':
            getOutliersData();
            break;

        case 'getTrendsData':
            getTrendsData();
            break;

        default:
            echo json_encode(['success' => false, 'error' => 'Invalid action']);
    }
} catch (Throwable $e) {
    aiCentral_logMessage("Usage Analysis API error: " . $e->getMessage(), 'ERROR');
    echo json_encode(['success' => false, 'error' => 'Internal error']);
}

/**
 * User's name through the auth system's own functions; the user_id when there is none
 */
function aiUsage_userName($userId) {
    static $names = null;
    if ($names === null) {
        $names = [];
        foreach (auth_getAllUsers(auth_countUsers(), 0) as $u) {
            if ($u['user_id'] !== null && $u['user_id'] !== '') {
                $names[$u['user_id']] = $u['user_name'];
            }
        }
    }
    return $names[$userId] ?? $userId;
}

/** The rows of a query. */
function usageRows($sql) {
    return ai_getDBConnection()->query($sql)->fetch_all(MYSQLI_ASSOC);
}

/**
 * The page's filters as " WHERE ..." on ai_usage_log ul.
 * @param string|null $status 'success' or 'failed' instead of the Status chosen on the page
 */
function usageWhere($status = null) {
    $conn = ai_getDBConnection();
    $text = fn($value) => "'" . $conn->real_escape_string($value) . "'";

    $sql = ' WHERE ' . usageFilter_sql('ul');
    foreach (['user' => 'ul.user_id', 'feature' => USAGE_GROUPS['feature'], 'status' => 'ul.status'] as $name => $column) {
        $value = (string)($name === 'status' && $status !== null ? $status : ($_REQUEST[$name] ?? ''));
        if ($value !== '') $sql .= " AND $column = " . $text($value);
    }
    if ((int)($_REQUEST['model'] ?? 0)) $sql .= ' AND ul.model_id = ' . (int)$_REQUEST['model'];
    foreach (['cost' => 'ul.total_cost_usd', 'tokens' => 'ul.total_tokens'] as $name => $column) {       // "0.01-0.10"
        $ends = explode('-', (string)($_REQUEST[$name] ?? ''));
        if (count($ends) === 2) $sql .= " AND $column BETWEEN " . (float)$ends[0] . ' AND ' . (float)$ends[1];
    }
    return $sql;
}

/** Names for what the log holds as codes: usageNames('program')['HEALTH'] = ['name' => 'Health', 'sub' => '']. */
function usageNames($group) {
    static $names = [];
    if (!isset($names[$group])) {
        $sql = [
            'program'  => "SELECT program_id AS id, program_name AS name, '' AS sub FROM programs",
            'feature'  => "SELECT CONCAT(f.program_id, '|', f.feature_code) AS id, f.feature_name AS name, p.program_name AS sub
                             FROM ai_features f LEFT JOIN programs p ON p.program_id = f.program_id",
            'model'    => "SELECT m.model_id AS id, m.model_display_name AS name, p.provider_name AS sub
                             FROM ai_models m JOIN ai_providers p ON p.provider_id = m.provider_id",
            'provider' => "SELECT provider_id AS id, provider_name AS name, '' AS sub FROM ai_providers",
        ][$group] ?? null;
        $names[$group] = $sql ? array_column(usageRows($sql), null, 'id') : [];
    }
    return $names[$group];
}

/** One group's name and the small line under it. */
function usageName($group, $key) {
    if ($group === 'user') return ['name' => aiUsage_userName($key), 'sub' => ''];
    $known = usageNames($group)[$key] ?? null;
    if ($known && (string)$known['name'] !== '') return ['name' => $known['name'], 'sub' => (string)$known['sub']];
    if ($group === 'feature') {
        [$program, $feature] = explode('|', $key, 2);
        return ['name' => $feature, 'sub' => usageName('program', $program)['name']];
    }
    return ['name' => (string)$key, 'sub' => ''];
}

/** A call's codes as names, for the lists of calls. */
function usageNamed($row) {
    $row['user_name'] = aiUsage_userName($row['user_id']);
    $row['program_name'] = usageName('program', $row['program_id'])['name'];
    $row['feature_name'] = usageName('feature', $row['program_id'] . '|' . $row['feature_code'])['name'];
    return $row;
}

/**
 * The filters' choices: the shared ones (common/usageFilter.php), and the users, models and features
 */
function getFilters() {
    $users = array_map(fn($row) => ['id' => $row['user_id'], 'name' => (string)aiUsage_userName($row['user_id'])],
        usageRows("SELECT DISTINCT user_id FROM ai_usage_log"));
    usort($users, fn($x, $y) => strcasecmp($x['name'], $y['name']));

    $models = usageRows("SELECT m.model_id AS id, m.model_display_name AS name, m.provider_id FROM ai_models m
                          WHERE EXISTS (SELECT 1 FROM ai_usage_log ul WHERE ul.model_id = m.model_id) ORDER BY m.model_display_name");
    $features = array_map(fn($row) => ['id' => $row['program_id'] . '|' . $row['feature_code'], 'program_id' => $row['program_id']] + usageName('feature', $row['program_id'] . '|' . $row['feature_code']),
        usageRows("SELECT DISTINCT program_id, feature_code FROM ai_usage_log"));
    usort($features, fn($x, $y) => strcasecmp($x['name'], $y['name']));

    echo json_encode(['success' => true, 'users' => $users, 'models' => $models, 'features' => $features] + usageFilter_choices(true));
}

/** The SQL sums every total and Breakdown row is made of. */
function usageSumsSql() {
    return "COUNT(*) AS requests, " . aiCentral_costSplitSql('ul') . ",
            SUM(CASE WHEN ul.provider_id IN (SELECT provider_id FROM ai_providers WHERE is_local = 1) THEN ul.response_time_ms ELSE 0 END) AS local_ms,
            SUM(ul.input_tokens) AS input_tokens, SUM(ul.output_tokens) AS output_tokens,
            SUM(COALESCE(ul.cache_read_tokens, 0) + COALESCE(ul.cache_write_tokens, 0)) AS cache_tokens,
            AVG(ul.response_time_ms) AS avg_ms, COUNT(DISTINCT ul.user_id) AS users, MAX(ul.request_timestamp) AS last_at";
}

/** A row of usageSumsSql() with its numbers as numbers, and its failed calls. */
function usageSums($row, $failed) {
    foreach (['requests', 'api_cost', 'cli_cost', 'api_requests', 'cli_requests', 'local_requests', 'local_ms', 'input_tokens', 'output_tokens', 'cache_tokens', 'avg_ms', 'users'] as $name) {
        $row[$name] = (float)($row[$name] ?? 0);
    }
    $row['last_at'] = $row['last_at'] ?? null;
    $row['failed'] = (int)$failed;
    return $row;
}

/**
 * The totals for everything the filters leave in. Failed calls are counted whatever Status is chosen.
 */
function getSummary() {
    $row = usageRows("SELECT " . usageSumsSql() . " FROM ai_usage_log ul" . usageWhere())[0];
    $failed = usageRows("SELECT COUNT(*) AS n FROM ai_usage_log ul" . usageWhere('failed'))[0]['n'];
    echo json_encode(['success' => true, 'summary' => usageSums($row, $failed)]);
}

/**
 * The Breakdown: one row per app, feature, model, provider, user or day (group), and the chosen measure over time,
 * the biggest ones apart and the rest together.
 */
function getBreakdown() {
    $group = isset(USAGE_GROUPS[$_REQUEST['group'] ?? '']) ? $_REQUEST['group'] : 'program';
    $key = USAGE_GROUPS[$group];
    $isCli = "ul.provider_id IN (SELECT provider_id FROM ai_providers WHERE provider_code = 'claude_cli')";
    $isLocal = "ul.provider_id IN (SELECT provider_id FROM ai_providers WHERE is_local = 1)";
    $measures = [       // the row's own field, and the SQL for the chart
        'billed'   => ['api_cost', "SUM(CASE WHEN $isCli OR $isLocal THEN 0 ELSE ul.total_cost_usd END)"],
        'cli'      => ['cli_cost', "SUM(CASE WHEN $isCli THEN ul.total_cost_usd ELSE 0 END)"],
        'requests' => ['requests', 'COUNT(*)'],
        'tokens'   => ['tokens', 'SUM(ul.total_tokens)'],
        'time'     => ['local_ms', "SUM(CASE WHEN $isLocal THEN ul.response_time_ms ELSE 0 END)"],
    ];
    $measure = isset($measures[$_REQUEST['measure'] ?? '']) ? $_REQUEST['measure'] : 'billed';
    [$field, $measureSql] = $measures[$measure];

    $failed = array_column(usageRows("SELECT $key AS k, COUNT(*) AS n FROM ai_usage_log ul" . usageWhere('failed') . " GROUP BY k"), 'n', 'k');
    $found = array_column(usageRows("SELECT $key AS k, " . usageSumsSql() . " FROM ai_usage_log ul" . usageWhere() . " GROUP BY k"), null, 'k');
    $rows = [];
    foreach ($found + array_map(fn($n) => [], $failed) as $k => $row) {
        $rows[] = ['key' => (string)$k] + usageName($group, $k) + usageSums($row, $failed[$k] ?? 0);
    }
    $value = fn($row) => $field === 'tokens' ? $row['input_tokens'] + $row['output_tokens'] : $row[$field];
    usort($rows, $group === 'day'
        ? fn($x, $y) => strcmp($y['key'], $x['key'])
        : fn($x, $y) => [$value($y), $y['api_cost'], $y['cli_cost'], $y['requests']] <=> [$value($x), $x['api_cost'], $x['cli_cost'], $x['requests']]);

    // over time: days are one series, everything else the biggest apart
    $range = usageFilter_range();
    $steps = usageFilter_steps($range['start'], $range['end'], $range['step']);
    $at = array_flip($steps);
    $series = [];
    $top = [];
    if ($group !== 'day') {
        foreach (array_filter($rows, fn($row) => $value($row) > 0) as $row) {
            if (count($top) < USAGE_CHART_SERIES) {
                $top[$row['key']] = true;
                $series[$row['key']] = ['key' => $row['key'], 'name' => $row['name'], 'values' => array_fill(0, count($steps), 0)];
            }
        }
    }
    $sql = "SELECT " . usageFilter_stepSql('ul.request_timestamp', $range['step']) . " AS step_at, " . ($group === 'day' ? "''" : $key) . " AS k, $measureSql AS v
              FROM ai_usage_log ul" . usageWhere() . " GROUP BY step_at, k";
    foreach (usageRows($sql) as $row) {
        $i = $at[substr($row['step_at'], 0, 19)] ?? null;
        if ($i === null || (float)$row['v'] == 0) continue;
        $k = isset($top[$row['k']]) ? $row['k'] : '';
        $series[$k] ??= ['key' => '', 'name' => $group === 'day' ? '' : 'All others', 'values' => array_fill(0, count($steps), 0)];
        $series[$k]['values'][$i] += (float)$row['v'];
    }

    echo json_encode(['success' => true, 'group' => $group, 'measure' => $measure, 'rows' => $rows,
        'chart' => ['step' => $range['step'], 'steps' => $steps, 'series' => array_values($series)]]);
}

/**
 * The calls themselves, newest first, a page at a time
 */
function getUsageData() {
    $page = max(1, (int)($_REQUEST['page'] ?? 1));
    $pageSize = max(1, (int)($_REQUEST['pageSize'] ?? 50));
    $total = usageRows("SELECT COUNT(*) AS total FROM ai_usage_log ul" . usageWhere())[0]['total'];
    $records = usageRows("SELECT ul.usage_id, ul.user_id, ul.program_id, ul.feature_code, ul.request_timestamp, ul.total_tokens,
                                 ul.cache_read_tokens, ul.cache_write_tokens, ul.tool_call_count, ul.total_cost_usd, ul.response_time_ms,
                                 ul.status, p.provider_name, p.provider_code = 'claude_cli' AS is_cli, p.is_local, m.model_display_name
                            FROM ai_usage_log ul
                            JOIN ai_providers p ON ul.provider_id = p.provider_id
                            JOIN ai_models m ON ul.model_id = m.model_id" . usageWhere() . "
                           ORDER BY ul.request_timestamp DESC, ul.usage_id DESC
                           LIMIT $pageSize OFFSET " . ($page - 1) * $pageSize);
    echo json_encode(['success' => true, 'totalRecords' => (int)$total, 'records' => array_map('usageNamed', $records)]);
}

/**
 * Get detailed usage information
 */
function getUsageDetail() {
    $conn = ai_getDBConnection();

    $usageId = $_REQUEST['usageId'] ?? 0;

    $sql = "SELECT
                ul.*,
                p.provider_name,
                p.provider_code = 'claude_cli' AS is_cli,
                m.model_display_name,
                ul.complete_ai_response
            FROM ai_usage_log ul
            JOIN ai_providers p ON ul.provider_id = p.provider_id
            JOIN ai_models m ON ul.model_id = m.model_id
            WHERE ul.usage_id = ?";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $usageId);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($row = $result->fetch_assoc()) {
        echo json_encode(['success' => true, 'record' => usageNamed($row)]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Record not found']);
    }
}

/**
 * Every call the filters leave in, as a CSV file
 */
function exportCSV() {
    $result = ai_getDBConnection()->query("SELECT
                ul.usage_id, ul.request_timestamp, ul.user_id, ul.program_id, ul.feature_code, p.provider_name, m.model_display_name,
                ul.input_tokens, ul.output_tokens, ul.total_tokens, ul.input_cost_usd, ul.output_cost_usd, ul.total_cost_usd,
                CASE WHEN p.provider_code = 'claude_cli' THEN 'Claude CLI, not billed' WHEN p.is_local = 1 THEN 'Local, free' ELSE 'Billed' END,
                ul.response_time_ms, ul.status, ul.key_type
            FROM ai_usage_log ul
            JOIN ai_providers p ON ul.provider_id = p.provider_id
            JOIN ai_models m ON ul.model_id = m.model_id" . usageWhere() . "
            ORDER BY ul.request_timestamp DESC", MYSQLI_USE_RESULT);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="ai_usage_export_' . date('Y-m-d_His') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Usage ID', 'Timestamp', 'User ID', 'Program', 'Feature', 'Provider', 'Model', 'Input Tokens', 'Output Tokens', 'Total Tokens',
        'Input Cost', 'Output Cost', 'Total Cost', 'Billed', 'Response Time (ms)', 'Status', 'Key Type'], ',', '"', '');
    while ($row = $result->fetch_row()) {
        fputcsv($output, $row, ',', '"', '');
    }
    fclose($output);
}

/**
 * The users with the highest averages (3 calls or more), and the single biggest calls
 */
function getOutliersData() {
    $where = usageWhere();
    $users = fn($column) => array_map(fn($row) => ['user_name' => aiUsage_userName($row['user_id'])] + $row,
        usageRows("SELECT ul.user_id, AVG($column) AS average, COUNT(*) AS total_requests FROM ai_usage_log ul $where AND $column IS NOT NULL
                    GROUP BY ul.user_id HAVING COUNT(*) >= 3 ORDER BY average DESC LIMIT 10"));
    $calls = fn($column, $and = '') => array_map('usageNamed',
        usageRows("SELECT ul.usage_id, ul.user_id, ul.program_id, ul.feature_code, $column AS value
                     FROM ai_usage_log ul JOIN ai_providers p ON p.provider_id = ul.provider_id $where AND $column IS NOT NULL $and
                    ORDER BY $column DESC LIMIT 10"));
    echo json_encode(['success' => true, 'data' => [
        'highTokenUsers' => $users('ul.total_tokens'),
        'highCostUsers' => $users('ul.total_cost_usd'),
        'slowUsers' => $users('ul.response_time_ms'),
        'highTokenRequests' => $calls('ul.total_tokens'),
        'expensiveRequests' => $calls('ul.total_cost_usd', "AND ul.total_cost_usd > 0 AND p.provider_code <> 'claude_cli'"),
        'expensiveCliRequests' => $calls('ul.total_cost_usd', "AND ul.total_cost_usd > 0 AND p.provider_code = 'claude_cli'"),
        'slowRequests' => $calls('ul.response_time_ms')
    ]]);
}

/**
 * The averages per call over time (null where there were no calls), and the number of calls
 */
function getTrendsData() {
    $range = usageFilter_range();
    $steps = usageFilter_steps($range['start'], $range['end'], $range['step']);
    $found = [];
    foreach (usageRows("SELECT " . usageFilter_stepSql('ul.request_timestamp', $range['step']) . " AS step_at, COUNT(*) AS requests, AVG(ul.total_tokens) AS tokens,
                               AVG(ul.response_time_ms) AS response, " . aiCentral_costSplitSql('ul') . "
                          FROM ai_usage_log ul" . usageWhere() . " GROUP BY step_at") as $row) {
        $row['billed'] = $row['api_requests'] > 0 ? $row['api_cost'] / $row['api_requests'] : null;
        $row['cli'] = $row['cli_requests'] > 0 ? $row['cli_cost'] / $row['cli_requests'] : null;
        $found[substr($row['step_at'], 0, 19)] = $row;
    }
    $line = fn($name, $none = null) => array_map(fn($s) => isset($found[$s][$name]) ? (float)$found[$s][$name] : $none, $steps);
    echo json_encode(['success' => true, 'data' => ['step' => $range['step'], 'steps' => $steps, 'tokens' => $line('tokens'),
        'billed' => $line('billed'), 'cli' => $line('cli'), 'response' => $line('response'), 'requests' => $line('requests', 0)]]);
}
