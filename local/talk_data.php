<?php
/**
 * talk_data.php - Talk's data tool: an MCP server over stdio (one JSON-RPC message per line) that the Claude CLI of a
 * talk starts (includes/talk.php gives it in --mcp-config). It reads every app's data with Talk's read-only login
 * (local/talk_grants.php: no passwords, keys or tokens, no changes), so Claude goes straight to the right table
 * instead of hunting. The map (AI_TALK_DATA_MAP, includes/config.php) says what each database holds; tables and columns are read live.
 *
 * Tools: apps (the map), tables (one database's tables), columns (one table's columns), query (one SELECT).
 * Changing data (owner 2026-12-11): read-only to start; later a separate tool may be added that changes things only
 * through each app's own code, never through this login.
 *
 *   php talk_data.php        (started by the CLI; never by hand)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/config.php';      // its login (aPRIV_LOCAL.php) and the map of what each database holds (AI_TALK_DATA_MAP)
require_once __DIR__ . '/../../me/mcp/McpServer.php';

const TALK_DATA_ROWS = 200;            // a query answers at most this many rows
const TALK_DATA_CHARS = 30000;         // and at most this much text (the rest is cut, saying so)
const TALK_DATA_SECONDS = 15;          // a query running longer is stopped


/** The connection for a source (mysql:<database> or pg:<schema>), opened once. */
function talkDb(string $source): array {
    static $dbs = [];
    if (!isset(AI_TALK_DATA_MAP[$source])) throw new InvalidArgumentException("Unknown source \"$source\": use one apps lists");
    [$kind, $name] = explode(':', $source, 2);
    if (!isset($dbs[$kind])) {
        $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $dbs[$kind] = $kind === 'mysql'
            ? new PDO('mysql:host=127.0.0.1;port=3307;charset=utf8mb4', AICORE_TALK_DB_USER, AICORE_TALK_DB_PASS, $opt)
            : new PDO('pgsql:host=127.0.0.1;port=5432;dbname=skserver', AICORE_TALK_DB_USER, AICORE_TALK_DB_PASS, $opt);
        if ($kind === 'mysql') $dbs[$kind]->exec('SET SESSION max_execution_time = ' . TALK_DATA_SECONDS * 1000);      // MySQL keeps the server's own (Pacific) time
        else $dbs[$kind]->exec("SET statement_timeout = '" . TALK_DATA_SECONDS . "s'; SET TIME ZONE 'America/Los_Angeles'");
    }
    $db = $dbs[$kind];
    if ($kind === 'mysql') $db->exec('USE `' . str_replace('`', '', $name) . '`');
    else $db->exec('SET search_path = "' . str_replace('"', '', $name) . '", public');
    return [$db, $kind, $name];
}

/** Rows as a tab-separated table, cut at TALK_DATA_ROWS / TALK_DATA_CHARS (saying so). */
function talkTable(array $rows, bool $more = false): string {
    if (!$rows) return '(no rows)';
    $out = implode("\t", array_keys($rows[0])) . "\n";
    foreach ($rows as $i => $r) {
        $line = implode("\t", array_map(fn($v) => $v === null ? '' : str_replace(["\t", "\n", "\r"], ' ', (string) $v), $r)) . "\n";
        if (strlen($out) + strlen($line) > TALK_DATA_CHARS) return $out . '(cut: ' . (count($rows) - $i) . ' more rows; ask for fewer columns or rows)';
        $out .= $line;
    }
    return $out . ($more ? '(more rows than ' . TALK_DATA_ROWS . ': add a LIMIT, a filter or an aggregate)' : '');
}

$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$tools = [
    'apps' => ['name' => 'apps', 'description' => 'Every app\'s data: each source (mysql:<database> or pg:<schema>) and what it holds. Start here.',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        'run' => fn() => implode("\n", array_map(fn($k, $v) => "$k\t$v", array_keys(AI_TALK_DATA_MAP), AI_TALK_DATA_MAP))],
    'tables' => ['name' => 'tables', 'description' => 'The tables of one source with their approximate row counts and comments.',
        'inputSchema' => ['type' => 'object', 'properties' => ['source' => $str('A source from apps, e.g. mysql:health')], 'required' => ['source']],
        'run' => function (array $a) {
            [$db, $kind, $name] = talkDb((string) ($a['source'] ?? ''));
            $sql = $kind === 'mysql'
                ? 'SELECT table_name AS name, table_rows AS approx_rows, table_comment AS about FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name'
                : "SELECT c.relname AS name, GREATEST(c.reltuples, 0)::bigint AS approx_rows, obj_description(c.oid) AS about FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                    WHERE n.nspname = ? AND c.relkind IN ('r','v','m','p') AND has_any_column_privilege(c.oid, 'SELECT') ORDER BY 1";
            $st = $db->prepare($sql);
            $st->execute([$name]);
            return talkTable($st->fetchAll());
        }],
    'columns' => ['name' => 'columns', 'description' => 'The columns you can read in one table (name, type, comment). Columns holding passwords, keys or tokens are not readable and not listed.',
        'inputSchema' => ['type' => 'object', 'properties' => ['source' => $str('A source from apps'), 'table' => $str('A table from tables')], 'required' => ['source', 'table']],
        'run' => function (array $a) {
            [$db, $kind, $name] = talkDb((string) ($a['source'] ?? ''));
            $sql = $kind === 'mysql'
                ? 'SELECT column_name AS name, column_type AS type, column_comment AS about FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position'
                : "SELECT a.attname AS name, format_type(a.atttypid, a.atttypmod) AS type, col_description(a.attrelid, a.attnum) AS about FROM pg_attribute a
                    WHERE a.attrelid = (quote_ident(?) || '.' || quote_ident(?))::regclass AND a.attnum > 0 AND NOT a.attisdropped
                      AND has_column_privilege(a.attrelid, a.attnum, 'SELECT') ORDER BY a.attnum";
            $st = $db->prepare($sql);
            $st->execute([$name, (string) ($a['table'] ?? '')]);
            return talkTable($st->fetchAll());
        }],
    'query' => ['name' => 'query', 'description' => 'Run one read-only SELECT (or WITH) on a source, in its own SQL (MySQL for mysql:, PostgreSQL for pg:). At most '
            . TALK_DATA_ROWS . ' rows and ' . TALK_DATA_SECONDS . ' seconds: aggregate and filter in SQL. Name the columns (SELECT * fails on tables with hidden columns). Dates are Pacific time.',
        'inputSchema' => ['type' => 'object', 'properties' => ['source' => $str('A source from apps'), 'sql' => $str('One SELECT or WITH statement')], 'required' => ['source', 'sql']],
        'run' => function (array $a) {
            $sql = trim((string) ($a['sql'] ?? ''), " \t\n\r;");
            if (!preg_match('/^(select|with)\b/i', $sql) || str_contains($sql, ';')) throw new InvalidArgumentException('Only one SELECT or WITH statement');
            [$db] = talkDb((string) ($a['source'] ?? ''));
            try {
                $st = $db->query($sql);
                $rows = [];
                while (count($rows) <= TALK_DATA_ROWS && ($r = $st->fetch())) $rows[] = $r;
            } catch (PDOException $e) {
                throw new InvalidArgumentException('SQL error: ' . preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d* ?/', '', $e->getMessage()));
            }
            $more = count($rows) > TALK_DATA_ROWS;
            return talkTable(array_slice($rows, 0, TALK_DATA_ROWS), $more);
        }],
];

$server = new McpServer('talk-data', '1.0', $tools, 'Read-only access to every app\'s data. apps first, then tables and columns, then query.');
while (($line = fgets(STDIN)) !== false) {
    if (trim($line) === '') continue;
    $out = $server->answer($line);
    if ($out !== null) {
        fwrite(STDOUT, json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        fflush(STDOUT);
    }
}
