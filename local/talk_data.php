<?php
/**
 * talk_data.php - Talk's data tool: an MCP server over stdio (one JSON-RPC message per line) that the Claude CLI of a
 * talk starts (includes/talk.php gives it in --mcp-config). It reads every app's data with Talk's read-only login
 * (local/talk_grants.php: no passwords, keys or tokens, no changes), so Claude goes straight to the right table
 * instead of hunting. Every database and schema the login can read is a source, found live (owner 2026-12-21: "every
 * database"); the map (AI_TALK_DATA_MAP, includes/config.php) only says what each one holds. Tables and columns are read live.
 *
 * Tools: apps (the map), tables (one database's tables), columns (one table's columns), query (one SELECT).
 * Changing data (owner 2026-12-11): read-only to start; later a separate tool may be added that changes things only
 * through each app's own code, never through this login.
 *
 *   php talk_data.php        (started by the CLI; never by hand)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/config.php';      // its login (aPRIV_LOCAL.php, password from Windows settings) and the map of what each database holds (AI_TALK_DATA_MAP)
require_once __DIR__ . '/../../me/mcp/McpServer.php';

const TALK_DATA_ROWS = 200;            // a query answers at most this many rows
const TALK_DATA_CHARS = 30000;         // and at most this much text (the rest is cut, saying so)


/** Talk's login on MySQL, or on one PostgreSQL database. The login may hold only a few connections, so one PostgreSQL
 *  database is open at a time (opening another closes the last). */
function talkConn(string $kind, string $pgDb = AI_TALK_PG_MAIN): PDO {
    static $my = null, $pg = [null, null];
    $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    if ($kind === 'mysql') {
        if (!$my) {
            $my = new PDO('mysql:host=' . AI_TALK_DB_HOST . ';port=' . AI_TALK_MYSQL_PORT . ';charset=utf8mb4', AICORE_TALK_DB_USER, AICORE_TALK_DB_PASS, $opt);
            $my->exec('SET SESSION max_execution_time = ' . AI_TALK_DATA_SECONDS * 1000);      // MySQL keeps the server's own (Pacific) time
        }
        return $my;
    }
    if ($pg[0] !== $pgDb) {
        $pg = [null, null];
        $db = new PDO('pgsql:host=' . AI_TALK_DB_HOST . ';port=' . AI_TALK_PG_PORT . ';dbname=' . $pgDb, AICORE_TALK_DB_USER, AICORE_TALK_DB_PASS, $opt);
        $db->exec("SET TIME ZONE 'America/Los_Angeles'");      // its time limit is the login's own (talk_grants.php)
        $pg = [$pgDb, $db];
    }
    return $pg[1];
}

/** Every source the login can read (source => what it holds, from AI_TALK_DATA_MAP, '' when not described yet), found once
 *  per talk, and the PostgreSQL databases that could not be opened then, with why (apps says so). */
function talkSources(): array {
    static $found = null;
    if ($found !== null) return $found;
    $out = $missed = [];
    foreach (talkConn('mysql')->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) as $d) {
        if (!in_array($d, AI_TALK_MYSQL_SYSTEM, true)) $out["mysql:$d"] = '';
    }
    $readable = "SELECT DISTINCT n.nspname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                  WHERE c.relkind IN ('r','v','m','p') AND n.nspname NOT LIKE 'pg\\_%' AND n.nspname <> 'information_schema'
                    AND has_schema_privilege(n.oid, 'USAGE') AND has_any_column_privilege(c.oid, 'SELECT') ORDER BY 1";
    $dbs = talkConn('pg')->query("SELECT datname FROM pg_database WHERE NOT datistemplate AND datallowconn AND has_database_privilege(datname, 'CONNECT') ORDER BY datname <> '" . AI_TALK_PG_MAIN . "', 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($dbs as $d) {
        try { $schemas = talkConn('pg', $d)->query($readable)->fetchAll(PDO::FETCH_COLUMN); } catch (PDOException $e) { $missed[] = "$d (" . $e->getMessage() . ")"; continue; }
        foreach ($schemas as $s) $out['pg:' . ($d === AI_TALK_PG_MAIN ? '' : "$d.") . $s] = '';
    }
    foreach ($out as $k => $_) $out[$k] = AI_TALK_DATA_MAP[$k] ?? '';
    return $found = [$out, $missed];
}

/** The connection for a source (mysql:<database>, pg:<schema> or pg:<database>.<schema>), set to that database or schema. */
function talkDb(string $source): array {
    if (!array_key_exists($source, talkSources()[0])) throw new InvalidArgumentException("Unknown source \"$source\": use one apps lists");
    [$kind, $name] = explode(':', $source, 2);
    if ($kind === 'mysql') {
        $db = talkConn('mysql');
        $db->exec('USE `' . str_replace('`', '', $name) . '`');
        return [$db, $kind, $name];
    }
    [$pgDb, $schema] = str_contains($name, '.') ? explode('.', $name, 2) : [AI_TALK_PG_MAIN, $name];
    $db = talkConn('pg', $pgDb);
    $db->exec('SET search_path = "' . str_replace('"', '', $schema) . '", public');
    return [$db, $kind, $schema];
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
    'apps' => ['name' => 'apps', 'description' => 'Every database: each source (mysql:<database>, pg:<schema> or pg:<database>.<schema>) and what it holds (blank: look at its tables). Start here.',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        'run' => function () {
            [$sources, $missed] = talkSources();
            return implode("\n", array_map(fn($k, $v) => "$k\t$v", array_keys($sources), $sources))
                . ($missed ? "\n(PostgreSQL databases that could not be opened just now: " . implode(", ", $missed) . ")" : "");
        }],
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
                    WHERE a.attrelid = to_regclass(quote_ident(?) || '.' || quote_ident(?)) AND a.attnum > 0 AND NOT a.attisdropped
                      AND has_column_privilege(a.attrelid, a.attnum, 'SELECT') ORDER BY a.attnum";
            $st = $db->prepare($sql);
            $st->execute([$name, (string) ($a['table'] ?? '')]);
            return talkTable($st->fetchAll());
        }],
    'query' => ['name' => 'query', 'description' => 'Run one read-only SELECT (or WITH) on a source, in its own SQL (MySQL for mysql:, PostgreSQL for pg:). At most '
            . TALK_DATA_ROWS . ' rows and ' . AI_TALK_DATA_SECONDS . ' seconds: aggregate and filter in SQL. Name the columns, each with its own name (SELECT * fails on tables with hidden columns). Dates are Pacific time.',
        'inputSchema' => ['type' => 'object', 'properties' => ['source' => $str('A source from apps'), 'sql' => $str('One SELECT or WITH statement')], 'required' => ['source', 'sql']],
        'run' => function (array $a) {
            $sql = trim((string) ($a['sql'] ?? ''), " \t\n\r;");
            if (!preg_match('/^(select|with)\b/i', $sql) || str_contains($sql, ';')) throw new InvalidArgumentException('Only one SELECT or WITH statement');
            [$db] = talkDb((string) ($a['source'] ?? ''));
            try {
                $st = $db->query("SELECT * FROM (\n" . $sql . "\n) AS talk_q LIMIT " . (TALK_DATA_ROWS + 1));      // the server sends only what is shown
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
