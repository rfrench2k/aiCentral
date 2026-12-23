<?php
/**
 * talk_grants.php - the read-only database login of Talk's data tool (talk_data.php; owner 2026-12-11: "every app's
 * data, read-only, except passwords and keys"). One login name on both database servers (AICORE_TALK_DB_USER in
 * common/aPRIV_LOCAL.php; its password is the Windows setting AICORE_TALK_DB_PASS), made here with the servers' admin logins:
 *   MySQL 9.5 (AI_TALK_MYSQL_PORT, DBTOOLS_DB_USER)    every app database except TALK_SKIP_DATABASES
 *   PostgreSQL (BACKUP_PG_USER)                 every schema of every database except TALK_SKIP_PG_DATABASES
 * It may only read (SELECT). Never readable: the databases in TALK_SKIP_DATABASES (sign-in, the password vault), the
 * tables in TALK_SKIP_TABLES (sign-in sessions) and every column TALK_SECRET_COLUMN matches (passwords, keys, tokens,
 * their hashes and encryption parts): a table with such a column gets every OTHER column. A table added later is
 * readable once this runs again (it says what it granted). Safe to run again: it starts from no rights each time.
 *
 *   C:\PHP\php.exe talk_grants.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/config.php';      // the login (aPRIV_LOCAL.php, password from Windows settings) and the servers (AI_TALK_DB_HOST, ports, AI_TALK_PG_MAIN)

const TALK_SKIP_DATABASES = ['auth_db', 'securesites', ...AI_TALK_MYSQL_SYSTEM];      // sign-in, the password vault, the server's own
const TALK_CONNECTIONS = 4;                         // the login's connections at once, on each server
const TALK_SKIP_PG_DATABASES = ['postgres'];       // the server's own, no app data
const TALK_SKIP_TABLES = ['auth_sessions'];
// A secret column, by the kind of name (password_enc, oauth_secret, webhook_key, share_token...), plus the few hash and
// encryption parts whose names say nothing of the kind. Token counts (input_tokens) stay readable.
const TALK_SECRET_COLUMN = '/password|passwd|secret|(api|webhook|private|access|auth)_?key|_enc$|^encrypted_|_encrypted$|^ha1$|(^|_)token(_hash)?$'
    . '|^(pass|key|code|access|refresh|launch)_hash$|^(encryption_iv|key_salt|master_key_nonce|cert_iv)$/i';

$user = AICORE_TALK_DB_USER;
$pass = AICORE_TALK_DB_PASS;
if (!preg_match('/^[a-z_]+$/', $user) || strlen($pass) < 20) exit("AICORE_TALK_DB_USER / AICORE_TALK_DB_PASS are missing or invalid (the password is the Windows setting AICORE_TALK_DB_PASS; open a new console after it changes)\n");

/** [table => readable columns or null = the whole table] for one database's or schema's column list rows (t, c). */
function talkReadable(array $rows): array {
    $cols = [];
    foreach ($rows as $r) $cols[$r['t']][] = $r['c'];
    $out = [];
    foreach ($cols as $t => $cs) {
        if (in_array(strtolower($t), TALK_SKIP_TABLES, true)) continue;
        $ok = array_values(array_filter($cs, fn($c) => !preg_match(TALK_SECRET_COLUMN, $c)));
        if ($ok) $out[$t] = count($ok) === count($cs) ? null : $ok;
    }
    return $out;
}

// ---- MySQL ----
$my = new PDO('mysql:host=' . AI_TALK_DB_HOST . ';port=' . AI_TALK_MYSQL_PORT, getenv('DBTOOLS_DB_USER'), getenv('DBTOOLS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = fn(string $s) => '`' . str_replace('`', '``', $s) . '`';
$my->exec("CREATE USER IF NOT EXISTS '$user'@'localhost' IDENTIFIED BY " . $my->quote($pass) . ' WITH MAX_USER_CONNECTIONS ' . TALK_CONNECTIONS);
$my->exec("ALTER USER '$user'@'localhost' IDENTIFIED BY " . $my->quote($pass) . ' WITH MAX_USER_CONNECTIONS ' . TALK_CONNECTIONS);
$my->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$user'@'localhost'");
$skip = implode(',', array_map([$my, 'quote'], TALK_SKIP_DATABASES));
$whole = $cut = 0;
foreach ($my->query("SELECT schema_name FROM information_schema.schemata WHERE schema_name NOT IN ($skip) ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $db) {
    $st = $my->prepare('SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = ? ORDER BY table_name, ordinal_position');
    $st->execute([$db]);
    foreach (talkReadable($st->fetchAll(PDO::FETCH_ASSOC)) as $t => $cols) {
        $my->exec('GRANT SELECT' . ($cols ? ' (' . implode(',', array_map($q, $cols)) . ')' : '') . " ON {$q($db)}.{$q($t)} TO '$user'@'localhost'");
        $cols ? $cut++ : $whole++;
    }
}
echo "MySQL: $whole tables readable whole, $cut without their secret columns\n";

// ---- PostgreSQL: the login (one for the whole server), then every database ----
$pgOpen = fn(string $db) => new PDO('pgsql:host=' . AI_TALK_DB_HOST . ';port=' . AI_TALK_PG_PORT . ';dbname=' . $db, getenv('BACKUP_PG_USER'), getenv('BACKUP_PG_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pg = $pgOpen(AI_TALK_PG_MAIN);
$qq = fn(string $s) => '"' . str_replace('"', '""', $s) . '"';
if (!$pg->query("SELECT 1 FROM pg_roles WHERE rolname = " . $pg->quote($user))->fetchColumn()) $pg->exec("CREATE ROLE $user LOGIN");
$pg->exec("ALTER ROLE $user LOGIN PASSWORD " . $pg->quote($pass) . ' CONNECTION LIMIT ' . TALK_CONNECTIONS);
$pg->exec("ALTER ROLE $user BYPASSRLS");      // Me's and Contacts' tables keep each person's rows apart (row rules for their own app logins): Talk reads past them (whose rows: talk.php's instructions; who may talk: TALK_LOGINS)
$pg->exec("ALTER ROLE $user SET default_transaction_read_only = on");
$pg->exec("ALTER ROLE $user SET statement_timeout = '" . AI_TALK_DATA_SECONDS . "s'");
$skipPg = implode(',', array_map([$pg, 'quote'], TALK_SKIP_PG_DATABASES));
foreach ($pg->query("SELECT datname FROM pg_database WHERE NOT datistemplate AND datallowconn AND datname NOT IN ($skipPg) ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $dbName) {
    $db = $dbName === AI_TALK_PG_MAIN ? $pg : $pgOpen($dbName);
    $db->exec("GRANT CONNECT ON DATABASE {$qq($dbName)} TO $user");
    $whole = $cut = 0;
    foreach ($db->query("SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $schema) {
        $db->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qq($schema)} FROM $user");
        $db->exec("GRANT USAGE ON SCHEMA {$qq($schema)} TO $user");
        $st = $db->prepare("SELECT c.relname AS t, a.attname AS c FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                             JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
                            WHERE n.nspname = ? AND c.relkind IN ('r','v','m','p') ORDER BY c.relname, a.attnum");
        $st->execute([$schema]);
        foreach (talkReadable($st->fetchAll(PDO::FETCH_ASSOC)) as $t => $cols) {
            $db->exec('GRANT SELECT' . ($cols ? ' (' . implode(',', array_map($qq, $cols)) . ')' : '') . " ON {$qq($schema)}.{$qq($t)} TO $user");
            $cols ? $cut++ : $whole++;
        }
    }
    echo "PostgreSQL $dbName: $whole tables readable whole, $cut without their secret columns\n";
}
