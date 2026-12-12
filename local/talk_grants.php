<?php
/**
 * talk_grants.php - the read-only database login of Talk's data tool (talk_data.php; owner 2026-12-11: "every app's
 * data, read-only, except passwords and keys"). One login name on both database servers (AICORE_TALK_DB_USER /
 * AICORE_TALK_DB_PASS in common/aPRIV_LOCAL.php), made here with the servers' admin logins:
 *   MySQL 9.5 (port 3307, DBTOOLS_DB_USER)      every app database except TALK_SKIP_DATABASES
 *   PostgreSQL skserver (BACKUP_PG_USER)        every schema
 * It may only read (SELECT). Never readable: the databases in TALK_SKIP_DATABASES (sign-in, the password vault), the
 * tables in TALK_SKIP_TABLES (sign-in sessions) and every column TALK_SECRET_COLUMN matches (passwords, keys, tokens,
 * their hashes and encryption parts): a table with such a column gets every OTHER column. A table added later is
 * readable once this runs again (it says what it granted). Safe to run again: it starts from no rights each time.
 *
 *   C:\PHP\php.exe talk_grants.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../common/aPRIV_LOCAL.php';

const TALK_MYSQL_PORT = 3307;
const TALK_SKIP_DATABASES = ['auth_db', 'securesites', 'mysql', 'sys', 'performance_schema', 'information_schema'];
const TALK_SKIP_TABLES = ['auth_sessions'];
const TALK_SECRET_COLUMN = '/^(password|password_hash|pass_hash|user_password|password_encrypted|password_hint|password_nonce|smtp_password|request_password|db_password'
    . '|secret_hash|pairing_secret|api_key|access_token|refresh_token|token|token_hash|key_hash|code_hash|access_hash|refresh_hash|reset_token|verification_token'
    . '|sync_token|device_token|plex_token|share_token|share_full_token|share_public_token|share_safe_token|encrypted_api_key|encrypted_password'
    . '|encrypted_master_key|encryption_iv|key_salt|master_key_nonce|cert_enc|cert_iv)$/i';

$user = AICORE_TALK_DB_USER;
$pass = AICORE_TALK_DB_PASS;
if (!preg_match('/^[a-z_]+$/', $user) || strlen($pass) < 20) exit("AICORE_TALK_DB_USER / AICORE_TALK_DB_PASS are not set in common/aPRIV_LOCAL.php\n");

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
$my = new PDO('mysql:host=127.0.0.1;port=' . TALK_MYSQL_PORT, getenv('DBTOOLS_DB_USER'), getenv('DBTOOLS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = fn(string $s) => '`' . str_replace('`', '``', $s) . '`';
$my->exec("CREATE USER IF NOT EXISTS '$user'@'localhost' IDENTIFIED BY " . $my->quote($pass) . ' WITH MAX_USER_CONNECTIONS 4');
$my->exec("ALTER USER '$user'@'localhost' IDENTIFIED BY " . $my->quote($pass) . ' WITH MAX_USER_CONNECTIONS 4');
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

// ---- PostgreSQL ----
$pg = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=skserver', getenv('BACKUP_PG_USER'), getenv('BACKUP_PG_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$qq = fn(string $s) => '"' . str_replace('"', '""', $s) . '"';
if (!$pg->query("SELECT 1 FROM pg_roles WHERE rolname = " . $pg->quote($user))->fetchColumn()) $pg->exec("CREATE ROLE $user LOGIN");
$pg->exec("ALTER ROLE $user LOGIN PASSWORD " . $pg->quote($pass) . ' CONNECTION LIMIT 4');
$pg->exec("ALTER ROLE $user BYPASSRLS");      // Me's and Contacts' tables keep each person's rows apart (row rules for their own app logins): Talk reads past them (whose rows: talk.php's instructions; who may talk: TALK_LOGINS)
$pg->exec("ALTER ROLE $user SET default_transaction_read_only = on");
$pg->exec("ALTER ROLE $user SET statement_timeout = '20s'");
$pg->exec("GRANT CONNECT ON DATABASE skserver TO $user");
$whole = $cut = 0;
foreach ($pg->query("SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN) as $schema) {
    $pg->exec("REVOKE ALL ON ALL TABLES IN SCHEMA {$qq($schema)} FROM $user");
    $pg->exec("GRANT USAGE ON SCHEMA {$qq($schema)} TO $user");
    $st = $pg->prepare("SELECT c.relname AS t, a.attname AS c FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                         JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
                        WHERE n.nspname = ? AND c.relkind IN ('r','v','m','p') ORDER BY c.relname, a.attnum");
    $st->execute([$schema]);
    foreach (talkReadable($st->fetchAll(PDO::FETCH_ASSOC)) as $t => $cols) {
        $pg->exec('GRANT SELECT' . ($cols ? ' (' . implode(',', array_map($qq, $cols)) . ')' : '') . " ON {$qq($schema)}.{$qq($t)} TO $user");
        $cols ? $cut++ : $whole++;
    }
}
echo "PostgreSQL: $whole tables readable whole, $cut without their secret columns\n";
