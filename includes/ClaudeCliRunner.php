<?php
/**
 * AI Central System - Claude Code CLI runner (the ONE place that starts `claude`)
 *
 * Every claude_cli call in AI Central (ClaudeCliProcessor, AIDeepInsights) goes
 * through aiCentral_claudeCliRun(). Rules it enforces:
 *
 *   1. The CLI runs ONLY on the owner's Claude subscription login (Max plan),
 *      NEVER the Anthropic API. Every API-key / API-routing variable is removed
 *      from the subprocess environment, and before running, `claude auth status`
 *      (free) must report authMethod "claude.ai" (or "oauth_token", the setup-token
 *      subscription token). If it doesn't, nothing runs.
 *   2. Every caller runs the CLI directly, no waiting. Every caller uses the
 *      subscription token from `claude setup-token` (AICORE_CLAUDE_OAUTH_TOKEN,
 *      a year long) when it is set, ahead of a browser login (which runs out
 *      within weeks). Scheduled tasks running as the owner keep the CLI config
 *      folder in his Windows profile; callers without it (IIS web requests) get
 *      their own (AICORE_CLI_WEB_CONFIG_DIR). Only when neither a login nor the
 *      token is there is the job queued
 *      in aicore.claude_cli_jobs for the "AI Central - CLI Runner" task.
 *
 * Environment:
 *   AICORE_CLAUDE_OAUTH_TOKEN  The owner's subscription token (claude setup-token)
 *                              used by every caller whenever it is set.
 *   AICORE_CLAUDE_CLI_PATH     (optional) Path to the `claude` executable. Default:
 *                              the npm global claude.exe, else 'claude'.
 */

require_once __DIR__ . '/../common/common_ai.php';
require_once __DIR__ . '/../common/aPRIV_DB_AI.php';

// Variables that make the CLI (or anything it starts) use the API instead of
// the subscription login. Removed from every CLI subprocess.
const AICORE_CLI_BLOCKED_ENV = [
    'ANTHROPIC_API_KEY', 'ANTHROPIC_AUTH_TOKEN', 'ANTHROPIC_BASE_URL',
    'CLAUDE_CODE_USE_BEDROCK', 'CLAUDE_CODE_USE_VERTEX', 'CLAUDE_CODE_USE_FOUNDRY',
    'AICORE_ANTHROPIC_API_KEY', 'AICORE_OPENAI_API_KEY', 'AICORE_GEMINI_API_KEY',
    'AICORE_GROK_API_KEY', 'AICORE_KIMI_API_KEY',
];

// The CLI's own config folder for callers without the owner's profile (IIS): it must be writable by them.
const AICORE_CLI_WEB_CONFIG_DIR = 'C:\\ProgramData\\AICentral\\claude-web';

/** Path to claude.exe (skips the .cmd/.ps1 wrappers, which hang under IIS). */
function aiCentral_claudeCliPath(): string {
    $cliPath = getenv('AICORE_CLAUDE_CLI_PATH') ?: 'claude';
    if (DIRECTORY_SEPARATOR === '\\'
        && ($cliPath === 'claude' || preg_match('/\\\\claude(\\.cmd|\\.ps1)?$/i', $cliPath))) {
        $candidate = 'C:\\npm-global\\node_modules\\@anthropic-ai\\claude-code\\bin\\claude.exe';
        if (is_file($candidate)) {
            $cliPath = $candidate;
        }
    }
    return $cliPath;
}

/** True when this process runs as a user whose own profile holds the Claude login. */
function aiCentral_claudeCliOwnLogin(): bool {
    $profile = getenv('USERPROFILE') ?: getenv('HOME');
    return $profile !== false && $profile !== ''
        && is_readable($profile . DIRECTORY_SEPARATOR . '.claude' . DIRECTORY_SEPARATOR . '.credentials.json');
}

/** The owner's subscription token (claude setup-token), or null when it is not set. */
function aiCentral_claudeCliToken(): ?string {
    $token = trim((string)getenv('AICORE_CLAUDE_OAUTH_TOKEN'));
    return $token !== '' ? $token : null;
}

/** True when this process can run the CLI itself: its own login, or the subscription token. */
function aiCentral_claudeCliCanRunHere(): bool {
    return aiCentral_claudeCliOwnLogin() || aiCentral_claudeCliToken() !== null;
}

/**
 * This process's environment with every API-related variable removed. A caller
 * with the subscription token set gets it (it beats a browser login), and one without its own login also gets
 * its own config folder.
 */
function aiCentral_claudeCliEnv(): array {
    $env = getenv();
    foreach (array_keys($env) as $k) {
        if (in_array(strtoupper($k), AICORE_CLI_BLOCKED_ENV, true) || strtoupper($k) === 'AICORE_CLAUDE_OAUTH_TOKEN') {
            unset($env[$k]);
        }
    }
    // The subscription token lasts a year and is meant for jobs that run on their own, so it is used whenever it is
    // set, also by a process with its own login (a browser login runs out within weeks and has to be redone by hand).
    if (aiCentral_claudeCliToken() !== null) {
        $env['CLAUDE_CODE_OAUTH_TOKEN'] = aiCentral_claudeCliToken();
        if (!aiCentral_claudeCliOwnLogin()) {
            if (!is_dir(AICORE_CLI_WEB_CONFIG_DIR)) {
                @mkdir(AICORE_CLI_WEB_CONFIG_DIR, 0755, true);
            }
            $env['CLAUDE_CONFIG_DIR'] = AICORE_CLI_WEB_CONFIG_DIR;
        }
    }
    return $env;
}

/**
 * The command line for the CLI and its arguments, safe whatever an argument holds
 * (a JSON schema with & | < > % " ...). On Windows proc_open runs it through
 * cmd.exe (a CLI started by IIS without cmd.exe gets a broken token and hangs), so
 * each argument is quoted for the program and then every cmd.exe special
 * character is escaped with ^, so cmd.exe passes the line on unchanged (the
 * method of Node's cross-spawn).
 *
 * @param string[] $cliArgs everything after the executable, one item per argument
 */
function aiCentral_claudeCliCommand(array $cliArgs): string {
    if (DIRECTORY_SEPARATOR !== '\\') {
        return implode(' ', array_map('escapeshellarg', array_merge([aiCentral_claudeCliPath()], $cliArgs)));
    }
    $meta = '/([()\][%!^"`<>&|;, *?])/';
    $parts = [preg_replace($meta, '^$1', aiCentral_claudeCliPath())];
    foreach ($cliArgs as $arg) {
        $arg = preg_replace('/(\\\\*)"/', '$1$1\\\\"', (string)$arg);   // a quote: double the backslashes before it, escape it
        $arg = preg_replace('/(\\\\+)$/', '$1$1', $arg);                // trailing backslashes: doubled (before the closing quote)
        $parts[] = preg_replace($meta, '^$1', '"' . $arg . '"');
    }
    return implode(' ', $parts);
}

/**
 * Free check that the CLI will use the subscription login. Cached for 10 minutes
 * per process. Returns null when OK, or the reason it is not safe to run.
 */
function aiCentral_claudeCliSubscriptionProblem(): ?string {
    static $checkedAt = 0, $problem = null;
    if ($checkedAt > time() - 600) {
        return $problem;
    }
    $out = [];
    $proc = proc_open(aiCentral_claudeCliCommand(['auth', 'status']),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, aiCentral_claudeCliEnv());
    if (!is_resource($proc)) {
        return 'could not run claude auth status';
    }
    fclose($pipes[0]);
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    $status = json_decode((string)$json, true);
    if (!is_array($status)) {
        $problem = 'claude auth status returned no JSON';
    } elseif (empty($status['loggedIn'])) {
        $problem = 'Claude CLI is not logged in';
    } elseif (!in_array($status['authMethod'] ?? '', ['claude.ai', 'oauth_token'], true)     // oauth_token = claude setup-token (subscription)
              || ($status['apiProvider'] ?? 'firstParty') !== 'firstParty') {
        $problem = 'Claude CLI login is "' . ($status['authMethod'] ?? '?') . '", not the claude.ai subscription';
    } else {
        $problem = null;
    }
    $checkedAt = time();
    if ($problem !== null) {
        aiCentral_logMessage("Claude CLI refused: $problem", 'ERROR');
    }
    return $problem;
}

/**
 * Run the Claude CLI with the given arguments (everything after the executable,
 * one list item per argument, quoted by aiCentral_claudeCliCommand: callers
 * never quote or escape anything) and the prompt on stdin.
 *
 * @param string[] $cliArgs e.g. ['--print', '--model', 'claude-opus-5-6', '--json-schema', '{...}']
 * @return array ['stdout' => string, 'stderr' => string, 'exit_code' => int, 'error' => string|null]
 */
/**
 * Only the tools a call needs (owner 2026-12-07): the CLI otherwise sends the descriptions of all its built-in tools
 * (and any claude.ai connectors) with every call, about 27,000 tokens a meal estimate or camera read never uses.
 * --allowed-tools only says which may run; --tools decides which exist. So the tools that exist are the ones the call
 * allows (none when it allows none), and no MCP servers come along (--strict-mcp-config with no --mcp-config).
 */
function aiCentral_claudeCliOnlyNeededTools(array $cliArgs): array {
    if (!in_array('--print', $cliArgs, true) || in_array('--tools', $cliArgs, true)) return $cliArgs;   // only real calls, and never twice
    $i = array_search('--allowed-tools', $cliArgs, true);
    $tools = $i !== false && isset($cliArgs[$i + 1]) ? (string)$cliArgs[$i + 1] : '';
    array_push($cliArgs, '--tools', $tools, '--strict-mcp-config');
    return $cliArgs;
}

/**
 * @param string|null $systemPrompt the caller's system prompt (owner 2026-12-07): written to a file next to the prompt
 *   file, by the process that runs the CLI (so the queued web path works too). A call with no tools gets it INSTEAD of
 *   Claude Code's own system prompt (--system-prompt-file: a plain question needs none of the agent's instructions);
 *   a call with tools gets it added to Claude Code's (--append-system-prompt-file).
 */
function aiCentral_claudeCliRun(array $cliArgs, string $promptText, string $caller = '', int $timeout = 540, ?string $systemPrompt = null): array {
    if (!aiCentral_claudeCliCanRunHere()) {
        return aiCentral_claudeCliQueueAndWait($cliArgs, $promptText, $caller, $timeout, $systemPrompt);
    }

    $problem = aiCentral_claudeCliSubscriptionProblem();
    if ($problem !== null) {
        return ['stdout' => '', 'stderr' => '', 'exit_code' => -1, 'error' => "Claude CLI not run (subscription only): $problem"];
    }
    $cliArgs = aiCentral_claudeCliOnlyNeededTools($cliArgs);

    // Prompt file + a cross-process lock in a system-wide temp dir: concurrent
    // claude CLI runs on the same CLI config folder silently produce empty output,
    // so they are serialized, one lock per config folder (the owner's own profile,
    // or the web one): a long run as the owner never holds up web requests.
    $tempDir = DIRECTORY_SEPARATOR === '\\' ? 'C:\\Windows\\Temp\\aicore_claude_cli'
        : rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR . '/') . DIRECTORY_SEPARATOR . 'aicore_claude_cli';
    if (!is_dir($tempDir)) {
        @mkdir($tempDir, 0755, true);
    }
    $stamp = time() . '_' . bin2hex(random_bytes(4));
    $promptFile = $tempDir . DIRECTORY_SEPARATOR . 'prompt_' . $stamp . '.txt';
    file_put_contents($promptFile, $promptText);
    $systemFile = null;
    if ($systemPrompt !== null && $systemPrompt !== '') {
        $systemFile = $tempDir . DIRECTORY_SEPARATOR . 'system_' . $stamp . '.txt';
        file_put_contents($systemFile, $systemPrompt);
        $t = array_search('--tools', $cliArgs, true);
        $noTools = $t !== false && ($cliArgs[$t + 1] ?? '') === '';
        array_push($cliArgs, $noTools ? '--system-prompt-file' : '--append-system-prompt-file', $systemFile);
    }

    $lockHandle = fopen($tempDir . DIRECTORY_SEPARATOR . (aiCentral_claudeCliOwnLogin() ? 'claude_cli_own.lock' : 'claude_cli.lock'), 'c');
    if ($lockHandle === false) {
        @unlink($promptFile);
        if ($systemFile) @unlink($systemFile);
        return ['stdout' => '', 'stderr' => '', 'exit_code' => -1, 'error' => 'Could not open CLI lock file'];
    }
    $deadline = time() + $timeout;
    $locked = false;
    while (time() < $deadline) {
        if (flock($lockHandle, LOCK_EX | LOCK_NB)) { $locked = true; break; }
        usleep(500000);
    }
    if (!$locked) {
        fclose($lockHandle);
        @unlink($promptFile);
        if ($systemFile) @unlink($systemFile);
        return ['stdout' => '', 'stderr' => '', 'exit_code' => -1, 'error' => "Timed out ({$timeout}s) waiting for Claude CLI lock"];
    }

    $stdout = '';
    $stderr = '';
    $exitCode = -1;
    try {
        // stdin is the prompt file opened directly. The environment has no API variables.
        // Run in AI Central's own temp folder: no project's instruction files (CLAUDE.md) or memory ride along.
        $proc = proc_open(aiCentral_claudeCliCommand($cliArgs),
            [0 => ['file', $promptFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, $tempDir, aiCentral_claudeCliEnv());
        if (!is_resource($proc)) {
            throw new Exception('proc_open failed');
        }
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
    } catch (Throwable $e) {
        return ['stdout' => '', 'stderr' => '', 'exit_code' => -1, 'error' => 'Claude CLI launch failed: ' . $e->getMessage()];
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
        @unlink($promptFile);
        if ($systemFile) @unlink($systemFile);
        $cutoff = time() - 3600;
        foreach (array_merge(glob($tempDir . DIRECTORY_SEPARATOR . 'prompt_*') ?: [], glob($tempDir . DIRECTORY_SEPARATOR . 'system_*') ?: []) as $f) {
            if (is_file($f) && filemtime($f) < $cutoff) @unlink($f);
        }
    }

    return ['stdout' => $stdout, 'stderr' => $stderr, 'exit_code' => $exitCode, 'error' => null];
}

/** Queue the job for the CLI Runner task (runs as the owner) and wait for it. */
function aiCentral_claudeCliQueueAndWait(array $cliArgs, string $promptText, string $caller, int $timeout, ?string $systemPrompt = null): array {
    $conn = ai_getDBConnection();
    if (!$conn) {
        return ['stdout' => '', 'stderr' => '', 'exit_code' => -1, 'error' => 'Claude CLI queue: no aicore connection'];
    }
    $argsJson = json_encode(array_values($cliArgs), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);   // the argument list, as JSON
    $stmt = $conn->prepare("INSERT INTO claude_cli_jobs (caller, cli_args, prompt, system_prompt) VALUES (?, ?, ?, ?)");
    $stmt->bind_param('ssss', $caller, $argsJson, $promptText, $systemPrompt);
    $stmt->execute();
    $jobId = (int)$conn->insert_id;
    $stmt->close();
    aiCentral_logMessage("Claude CLI job $jobId queued for the CLI Runner ($caller)", 'DEBUG');

    $deadline = time() + $timeout;
    while (time() < $deadline) {
        usleep(500000);
        $res = $conn->query("SELECT status, stdout, stderr, exit_code, error FROM claude_cli_jobs WHERE job_id = $jobId");
        $row = $res ? $res->fetch_assoc() : null;
        if ($row && ($row['status'] === 'done' || $row['status'] === 'error')) {
            // The result was handed back: don't keep the prompt/answer around.
            $conn->query("UPDATE claude_cli_jobs SET prompt = '', system_prompt = NULL, stdout = NULL, stderr = NULL WHERE job_id = $jobId");
            return [
                'stdout'    => (string)$row['stdout'],
                'stderr'    => (string)$row['stderr'],
                'exit_code' => (int)$row['exit_code'],
                'error'     => $row['status'] === 'error' ? ($row['error'] ?: 'Claude CLI Runner error') : null,
            ];
        }
    }
    $conn->query("UPDATE claude_cli_jobs SET status = 'error', error = 'caller gave up waiting', prompt = '', system_prompt = NULL WHERE job_id = $jobId AND status = 'pending'");
    return ['stdout' => '', 'stderr' => '', 'exit_code' => -1,
            'error' => "Claude CLI Runner did not finish job $jobId within {$timeout}s (is the \"AI Central - CLI Runner\" task running?)"];
}
