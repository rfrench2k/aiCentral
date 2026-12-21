<?php
/**
 * talk.php - Talk: a spoken conversation with Claude (owner 2026-12-11, plan https://claude.ai/artifact/RNpg9EzZgDAbBiDb4SwANB).
 * The app that owns the talk (Me: me/common/talk.php) records the person, keeps the words and plays the answer; AI
 * Central does the AI parts, each on this server and logged as its program's feature:
 *
 *   ai_talkReady($talk, $user, $program, $sayFeature, $sample, $sampleText, $onWait)   the talk can hear and speak: the
 *                                          graphics card is free and both services are loaded (at the start; ai_talkLoaded() says whether they still are)
 *   ai_talkOpen($user, $program, $feature, $system)   a Claude CLI session for the talk (local/talk_service.py holds it),
 *                                          with Talk's read-only data tool (local/talk_data.php); returns its id
 *   ai_talkHear($user, $program, $feature, $wav)      what was said (dictation's loaded Whisper)
 *   ai_talkTurn($talk, $user, $program, $feature, $text, $onEvent)   the answer as it is written: $onEvent(['type' =>
 *                                          'text', 'text'] | ['type' => 'tool', 'name', 'input'] | ['type' => 'done'] | ['type' => 'error', 'error'])
 *   ai_talkSay($user, $program, $feature, $sample, $sampleText, $text, $out)   one sentence spoken in a voice
 *   ai_talkStop($talk)  the answer being written ends now     ai_talkClose($talk)  the session ends
 *
 * The CLI runs under the same rules as every CLI call (ClaudeCliRunner.php): the subscription login only, never the
 * API, with no built-in tools (--tools "") and only the data tool, in its own folder and its own CLI config folder.
 * During a talk the voice model and Whisper share the graphics card (about 10 GB of 12, measured 2026-12-11): the
 * sentences go straight to the voice service, without ai_runLocalModel's "dictation gives way".
 */
require_once __DIR__ . '/ai_functions.php';
require_once __DIR__ . '/ClaudeCliRunner.php';

const AI_TALK_OPEN_WAIT = 20;      // seconds to wait for the talk service to start
const AI_TALK_CARD_WAIT = 300;     // seconds one request waits for the job on the graphics card to finish (IIS ends a request at 600); the app asks again
const AI_TALK_LOAD_WAIT = 60;      // seconds a talk waits for hearing to load, and then for the voice

/** A request to the talk service; $onLine: stream the answer line by line (a turn). Throws when it fails. */
function ai_talkCall(array $req, ?callable $onLine = null, int $timeout = 60): array {
    $curl = curl_init('http://127.0.0.1:' . AI_TALK_PORT . '/');
    $buf = '';
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($req, JSON_UNESCAPED_SLASHES), CURLOPT_TIMEOUT => $timeout,
                              CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => $onLine === null]);
    if ($onLine) {
        curl_setopt($curl, CURLOPT_WRITEFUNCTION, function ($c, string $chunk) use (&$buf, $onLine) {
            $buf .= $chunk;
            while (($i = strpos($buf, "\n")) !== false) {
                $line = substr($buf, 0, $i);
                $buf = substr($buf, $i + 1);
                if (trim($line) !== '' && is_array($ev = json_decode($line, true))) $onLine($ev);
            }
            return strlen($chunk);
        });
    }
    $body = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $err = curl_error($curl);
    curl_close($curl);
    if ($onLine) {
        if ($code !== 200 && $err !== '') throw new RuntimeException("Talk service: $err");
        return [];
    }
    $out = json_decode((string) $body, true);
    if ($code !== 200 || !is_array($out)) throw new RuntimeException('Talk service: ' . ($out['error'] ?? ($err ?: "HTTP $code")));
    return $out;
}

/** The talk service answering, started (its task) when it is not. Throws when it does not start in time. */
function ai_talkService(): void {
    if (ai_portListening(AI_TALK_PORT)) return;
    exec('schtasks /run /tn ' . escapeshellarg(AI_TALK_TASK) . ' 2>&1');
    for ($i = 0; $i < AI_TALK_OPEN_WAIT * 4; $i++) {
        usleep(250000);
        if (ai_portListening(AI_TALK_PORT)) return;
    }
    throw new RuntimeException('The talk service did not start');
}

/** Whether both services a talk needs are loaded. */
function ai_talkLoaded(): bool {
    return ai_portListening(AI_LOCAL_SERVICE_PORTS['local_dictation']) && ai_portListening(AI_LOCAL_SERVICE_PORTS['local_tts']);
}

/** Talk $talk is open: background work waits for it (ai_talkIsOpen) for AI_TALK_HOLD_SECONDS from now, and its voice stays loaded as long. $renewOnly: not when it has ended meanwhile. */
function ai_talkHold(string $talk, bool $renewOnly = false): void {
    if (AI_GPU_JOBS_DIR === '') return;
    if (!is_dir(AI_GPU_JOBS_DIR)) @mkdir(AI_GPU_JOBS_DIR, 0775, true);
    $marker = AI_GPU_JOBS_DIR . "/$talk.talk";
    clearstatcache();
    if ($renewOnly && !is_file($marker)) return;
    @touch($marker);
    $voice = AI_LOCAL_SERVICE_PORTS['local_tts'];
    if (!ai_portListening($voice)) return;
    $curl = curl_init("http://127.0.0.1:$voice/");
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"keep": true}', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    curl_exec($curl);       // its unused time counts from now (local_service.py serve)
    curl_close($curl);
}

/**
 * Talk $talk can hear and speak: the job on the graphics card has finished (background work starts no new one:
 * ai_talkHold), and the voice service and dictation are loaded together. All of a talk's waiting is here, before it
 * starts (and again only when they have gone, after a long quiet). Both are used once when either was loaded, as the first use after that is slow.
 * One after the other loads quicker than both at once (measured 2026-12-21: hearing 28 s, the voice 16 s).
 * $sample, $sampleText: the talk's voice (as ai_talkSay). $onWait(?int $left, bool $busy) is called about every second of waiting
 * ($left: about how many seconds of loading are still to come (0: the last step is taking longer than last time), from the last time each step ran (AI_TALK_LOAD_TIMES); null
 * until each has run once. $busy: still waiting for another job on the card, which takes an unknown time, before that); it may throw to
 * give up. False when the card is still busy after AI_TALK_CARD_WAIT (ask again: the talk keeps its hold, so no new
 * background job gets in). Throws when a service does not load.
 */
function ai_talkReady(string $talk, string $userId, string $programId, string $sayFeature, string $sample, string $sampleText, callable $onWait): bool {
    $took = is_file(AI_TALK_LOAD_TIMES) ? (@parse_ini_file(AI_TALK_LOAD_TIMES) ?: []) : [];     // each step's seconds, the last time it ran
    $toLoad = function (): array {
        $down = array_merge(ai_portListening(AI_LOCAL_SERVICE_PORTS['local_dictation']) ? [] : ['hear'], ai_portListening(AI_LOCAL_SERVICE_PORTS['local_tts']) ? [] : ['voice']);
        return $down ? [...$down, 'warm'] : [];
    };
    $steps = $toLoad();         // again once the card is free: it can change meanwhile
    $step = null;
    $stepStart = 0.0;
    $left = function (bool $busy) use (&$step, &$stepStart, &$steps, $took): ?int {        // seconds of loading still to come (0: the last step is taking longer than last time); null: not known
        if (!$steps) return null;
        $at = $step === null ? 0 : array_search($step, $steps, true);
        if ($at === false) return null;
        $sum = 0.0;
        foreach (array_slice($steps, $at) as $s) {
            if (!isset($took[$s])) return null;
            $sum += (float) $took[$s];
        }
        if (!$busy && $step !== null) $sum -= min(microtime(true) - $stepStart, (float) $took[$step]);     // a step running long counts as done, not the ones after it
        return (int) ceil($sum);
    };
    $begin = function (?string $s) use (&$step, &$stepStart, &$took) {        // step $s starts (null: the last one has ended); the one before is measured
        if ($step !== null) $took[$step] = round(microtime(true) - $stepStart, 1);
        [$step, $stepStart] = [$s, microtime(true)];
    };
    $wait = function (float $end, callable $ready, bool $busy) use ($onWait, $left): bool {
        for (; !$ready(); sleep(1)) {
            $onWait($left($busy), $busy);
            if (microtime(true) > $end) return false;
        }
        return true;
    };
    ai_talkHold($talk);
    $cardEnd = microtime(true) + AI_TALK_CARD_WAIT;       // for the card and what else is loading on it together
    if (!$wait($cardEnd, fn() => !ai_gpuJobRunning(true), true)) return false;
    foreach (['local_sfx', 'local_feel'] as $other) {
        if (!$wait($cardEnd, fn() => ai_localService($other) !== 'starting', true)) return false;
        if (ai_portListening(AI_LOCAL_SERVICE_PORTS[$other])) ai_localServiceStop([$other]);
    }
    ai_ollamaUnload();
    $steps = $toLoad();
    if (!ai_talkLoaded()) {
        if (!ai_portListening(AI_LOCAL_SERVICE_PORTS['local_dictation'])) $begin('hear');
        if (!ai_dictationLoad(AI_TALK_LOAD_WAIT, fn() => $onWait($left(false), false))) throw new RuntimeException('Hearing did not load in time. Try again.');
        $voice = AI_LOCAL_SERVICE_PORTS['local_tts'];
        if (!ai_portListening($voice)) {
            $begin('voice');
            ai_localService('local_tts', true, true);
            if (!$wait(microtime(true) + AI_TALK_LOAD_WAIT, fn() => ai_portListening($voice), false)) throw new RuntimeException('The voice did not load in time. Try again.');
        }
        $begin('warm');
        $onWait($left(false), false);
        $out = AI_TALK_DIR . "\\talk-$talk-ready.mp3";
        ai_talkSay($userId, $programId, $sayFeature, $sample, $sampleText, 'Let me check.', $out);
        @unlink($out);
        $onWait($left(false), false);
        if (ai_dictationLocal($sample, 'en', '', 10) === null) throw new RuntimeException('Hearing is not working. Try again.');       // last: the voice's loading slows its next use
        $begin(null);
        $lines = '';
        foreach ($took as $k => $v) $lines .= "$k = $v\n";
        @file_put_contents(AI_TALK_LOAD_TIMES, $lines, LOCK_EX);
    }
    ai_talkHold($talk, true);       // the quiet counts from when it is ready
    return true;
}

/** A Claude CLI session for one talk, open from now (ai_talkHold); $system: the talk's instructions (who is talking, how to speak). Returns its id. Nothing is left of one that fails. */
function ai_talkOpen(string $userId, string $programId, string $featureCode, string $system): string {
    if (!aiCentral_claudeCliCanRunHere()) throw new RuntimeException('The Claude CLI cannot run here (no subscription login)');
    $problem = aiCentral_claudeCliSubscriptionProblem();
    if ($problem !== null) throw new RuntimeException("Claude CLI not run (subscription only): $problem");
    $model = ai_getFeatureModelInfo($userId, $programId, $featureCode);
    if (empty($model['success'])) throw new RuntimeException($model['error'] ?? 'No model for Talk');
    if (!is_dir(AI_TALK_DIR)) mkdir(AI_TALK_DIR, 0775, true);
    $id = bin2hex(random_bytes(8));
    $promptFile = AI_TALK_DIR . "\\talk-$id-system.txt";
    $mcpFile = AI_TALK_DIR . "\\talk-$id-mcp.json";
    file_put_contents($promptFile, $system);
    file_put_contents($mcpFile, json_encode(['mcpServers' => ['data' => ['command' => AI_TALK_PHP, 'args' => [realpath(__DIR__ . '/../local/talk_data.php')]]]], JSON_UNESCAPED_SLASHES));
    $cmd = aiCentral_claudeCliCommand(['-p', '--input-format', 'stream-json', '--output-format', 'stream-json', '--verbose', '--include-partial-messages',
                                       '--model', $model['model'], '--tools', '', '--strict-mcp-config', '--mcp-config', $mcpFile,
                                       '--allowed-tools', 'mcp__data', '--system-prompt-file', $promptFile]);
    $env = aiCentral_claudeCliEnv();
    ai_talkHold($id);
    if (!aiCentral_claudeCliOwnLogin()) $env['CLAUDE_CONFIG_DIR'] = AI_TALK_DIR . '\\cli-config';     // its own: never shares one with other CLI calls (they would collide)
    try {
        ai_talkService();
        return (string) ai_talkCall(['do' => 'open', 'talk' => $id, 'cmd' => $cmd, 'env' => (object) $env, 'cwd' => AI_TALK_DIR])['talk'];
    } catch (Throwable $e) {
        ai_talkClose($id);
        throw $e;
    }
}

/**
 * The answer to $text in talk $talk, as it is written ($onEvent per event, see the top). The turn is logged as the
 * feature's usage (its tokens; the subscription, so no cost).
 */
function ai_talkTurn(string $talk, string $userId, string $programId, string $featureCode, string $text, callable $onEvent): void {
    $start = microtime(true);
    $done = null;
    ai_talkCall(['do' => 'turn', 'talk' => $talk, 'text' => $text], function (array $ev) use ($onEvent, &$done) {
        if (in_array($ev['type'] ?? '', ['done', 'error'], true)) $done = $ev;
        $onEvent($ev);
    }, 330);
    ai_talkHold($talk, true);
    $info = ai_getFeatureModelInfo($userId, $programId, $featureCode);
    $model = !empty($info['success']) ? ai_getModelByCodeAndProvider($info['model'], 'claude_cli') : null;
    $u = $done['usage'] ?? [];
    ai_logUsageRow($userId, $programId, $featureCode, $model, (int) ($u['input_tokens'] ?? 0) + (int) ($u['cache_read_input_tokens'] ?? 0) + (int) ($u['cache_creation_input_tokens'] ?? 0),
                   (int) ($u['output_tokens'] ?? 0), ['type' => 'talk'], 0, 0, (int) round((microtime(true) - $start) * 1000),
                   ($done['type'] ?? 'error') === 'done' ? 'success' : 'error', $done['error'] ?? ($done ? null : 'No answer'));
    if ($done === null) $onEvent(['type' => 'error', 'error' => 'No answer']);
}

/** The answer being written in talk $talk ends now (the person started talking). */
function ai_talkStop(string $talk): void {
    if (ai_portListening(AI_TALK_PORT)) ai_talkCall(['do' => 'stop', 'talk' => $talk]);
}

/** Talk $talk's session ends (its CLI process and its files). A talk service that does not answer closes it itself later (TALK_IDLE_MINUTES). */
function ai_talkClose(string $talk): void {
    if (AI_GPU_JOBS_DIR !== '') @unlink(AI_GPU_JOBS_DIR . "/$talk.talk");        // background work goes on
    try {
        if (ai_portListening(AI_TALK_PORT)) ai_talkCall(['do' => 'close', 'talk' => $talk]);
    } catch (RuntimeException $e) {
        aiCentral_logMessage("Talk $talk did not close: " . $e->getMessage(), 'ERROR');
    }
    foreach (glob(AI_TALK_DIR . "\\talk-$talk-*") ?: [] as $f) @unlink($f);
}

/** What was said in $wav (16 kHz mono wav), on dictation's loaded Whisper (loaded before: ai_talkReady, or ai_dictationLoad). */
function ai_talkHear(string $userId, string $programId, string $featureCode, string $wav): string {
    $start = microtime(true);
    $seconds = max(0, (filesize($wav) - 44) / 32000);
    $r = ai_dictationLocal($wav, 'en', '', $seconds);
    $model = ai_getModelByCodeAndProvider('large-v3', 'local_whisper');
    $ms = (int) round((microtime(true) - $start) * 1000);
    if ($r === null) {
        ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription', 'seconds' => $seconds], 0, $ms, 'error', 'Dictation is not loaded');
        throw new RuntimeException('Could not hear that: speech to text is not ready');
    }
    ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription', 'seconds' => $r['seconds'] ?? $seconds], 0, $ms, 'success', null);
    return trim((string) $r['text']);
}

/**
 * $text spoken in the voice of $sample (a 24 kHz wav) whose words are $sampleText, written to $out (.wav or .mp3):
 * straight to the voice service (loaded by ai_talkReady). Returns the speech's length in seconds.
 */
function ai_talkSay(string $userId, string $programId, string $featureCode, string $sample, string $sampleText, string $text, string $out): float {
    $start = microtime(true);
    $model = ai_getModelByCodeAndProvider('Qwen3-TTS-12Hz-1.7B-Base', 'local_tts');
    $port = AI_LOCAL_SERVICE_PORTS['local_tts'];
    $curl = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                              CURLOPT_POSTFIELDS => json_encode(['ref_audio' => $sample, 'ref_text' => $sampleText, 'text' => $text, 'audio_out' => $out,
                                                                 'language' => 'English', 'model' => $model['model_code'] ?? 'Qwen3-TTS-12Hz-1.7B-Base'])]);
    $body = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $r = json_decode((string) $body, true);
    $ms = (int) round((microtime(true) - $start) * 1000);
    if ($code !== 200 || !is_file($out)) {
        ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'local_tts', 'chars' => mb_strlen($text)], 0, $ms, 'error', $r['error'] ?? "HTTP $code");
        throw new RuntimeException('Could not say that: ' . ($r['error'] ?? 'the voice is not ready'));
    }
    ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'local_tts', 'chars' => mb_strlen($text), 'seconds' => $r['seconds'] ?? null], 0, $ms, 'success', null);
    return (float) ($r['seconds'] ?? 0);
}

/** The app Talk names for a data tool source (mysql:health => Health): AI_TALK_DATA_MAP's words before the colon. */
function ai_talkAppName(string $source): string {
    $about = AI_TALK_DATA_MAP[$source] ?? '';
    return $about !== '' ? trim(explode(':', $about, 2)[0]) : ucfirst((string) substr(strrchr(':' . $source, ':'), 1));
}
