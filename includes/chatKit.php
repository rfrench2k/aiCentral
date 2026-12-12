<?php
/**
 * Chat kit (server side): the shared parts of every chat, so an app writes only what is its own (its data, who may see
 * what, its rules and its look). Include it from any app on any site (every site links /ai):
 *
 *   require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/includes/chatKit.php';
 *
 * The standard way: the app prepares its text in pieces with meaning fingerprints (chatKit_chunk, chatKit_embed), a
 * question finds its pieces by meaning and by words merged by rank (chatKit_hybrid), and one answer streams to the
 * browser as it is written (chatKit_sseStart + chatKit_stream), drawn by /ai/chatbot/chatKit.js. Everything goes through AI Central.
 * The pieces live in the app's own tables; the kit never stores an app's data.
 */
require_once __DIR__ . '/ai_functions.php';

/**
 * Start a streamed reply (text/event-stream). Returns $send(event, data) that writes one event at once.
 * The page's endpoint needs no output buffering (IIS: responseBufferLimit="0" for that file in web.config).
 */
function chatKit_sseStart(): callable {
    set_time_limit(0);
    while (ob_get_level() > 0) ob_end_flush();
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    echo ':' . str_repeat(' ', 2048) . "\n\n";   // past any first-packet buffering
    flush();
    return function (string $event, array $data = []) { echo "event: $event\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n"; flush(); };
}

/**
 * One answer, streamed as it is written: $emit('delta', piece) for each new piece. A reply that starts with "[[" is an
 * instruction to the app (such as [[handoff]]), so it is held back, never shown; the app reads it from the result.
 * $req = an ai_makeRequest request (user_id, program_id, feature_code, prompt, options: system, history, ...).
 * Returns ['text' => the whole reply, trimmed, 'marker' => true when it was a [[...]] reply, 'sent' => true when any
 * of it was shown]. Throws RuntimeException when AI Central fails.
 */
function chatKit_stream(array $req, callable $emit): array {
    $all = ''; $sent = 0; $marker = null;
    $req['options'] = ($req['options'] ?? []) + [];
    $req['options']['on_text'] = function (string $t) use (&$all, &$sent, &$marker, $emit) {
        $all .= $t;
        $head = ltrim($all);
        if ($marker === null) {
            if ($head === '' || (strlen($head) < 2 && $head[0] === '[')) return;
            $marker = str_starts_with($head, '[[');
        }
        if ($marker) return;
        $emit('delta', substr($all, $sent)); $sent = strlen($all);
    };
    $r = ai_makeRequest($req);
    if (empty($r['success'])) throw new RuntimeException('AI Central: ' . ($r['error'] ?? 'no answer'));
    $text = trim($all !== '' ? $all : (string) ($r['response'] ?? ''));
    $isMarker = $marker || str_starts_with($text, '[[');
    if (!$isMarker && $text !== '' && $sent < strlen($all)) { $emit('delta', substr($all, $sent)); $sent = strlen($all); }
    return ['text' => $text, 'marker' => $isMarker, 'sent' => $sent > 0];
}

/** One AI Central request answered as JSON (json_schema); the decoded answer, or a RuntimeException. */
function chatKit_json(array $req): array {
    $r = ai_makeRequest($req);
    if (empty($r['success'])) throw new RuntimeException('AI Central: ' . ($r['error'] ?? 'no answer'));
    $j = json_decode(preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim((string) $r['response'])), true);
    if (!is_array($j)) throw new RuntimeException('AI Central: the answer was not readable');
    return $j;
}

/**
 * Earlier turns for ai_makeRequest's history, from [['q' => question, 'a' => answer], ...]: the last $turns pairs that
 * have both. ('q'/'a' is what chatKit.js sends.)
 */
function chatKit_history(array $pairs, int $turns): array {
    $out = [];
    foreach (array_slice(array_values(array_filter($pairs, fn($h) => is_array($h) && trim((string) ($h['q'] ?? '')) !== '' && trim((string) ($h['a'] ?? '')) !== '')), -$turns) as $h) {
        $out[] = ['role' => 'user', 'content' => (string) $h['q']];
        $out[] = ['role' => 'assistant', 'content' => (string) $h['a']];
    }
    return $out;
}

/**
 * Lines into pieces of about $size characters under one title, added to $parts as ['title', 'body' => "- line\n- line"]
 * plus whatever $extra holds. Empty lines are skipped; a line is never split.
 */
function chatKit_chunk(array &$parts, string $title, array $lines, int $size, array $extra = []): void {
    $buf = []; $len = 0;
    $flush = function () use (&$buf, &$len, &$parts, $title, $extra) { if ($buf) $parts[] = ['title' => $title, 'body' => '- ' . implode("\n- ", $buf)] + $extra; $buf = []; $len = 0; };
    foreach ($lines as $l) {
        $l = trim((string) $l); if ($l === '') continue;
        if ($buf && $len + strlen($l) > $size) $flush();
        $buf[] = $l; $len += strlen($l) + 3;
    }
    $flush();
}

/**
 * Meaning fingerprints of texts through AI Central, as pgvector literals ("[0.1,...]") in the same order; [] when it
 * fails (the pieces are still found by their words). $ai = ['user_id', 'program_id', 'feature_code'] (the app's embed
 * feature). $prefix: what the embedding model wants before each text, such as 'search_document: ' / 'search_query: '
 * for nomic-embed-text.
 */
function chatKit_embed(array $ai, array $texts, string $prefix = ''): array {
    if (!$texts) return [];
    $r = ai_generateEmbedding($ai + ['input' => array_map(fn($t) => $prefix . $t, array_values($texts))]);
    if (empty($r['success'])) { error_log('Chat kit embed (' . ($ai['program_id'] ?? '') . '): ' . ($r['error'] ?? 'no answer')); return []; }
    return array_map(fn($e) => '[' . implode(',', $e) . ']', $r['embeddings'] ?? []);
}

/** A question's search words for PostgreSQL to_tsquery ("word | word"): 3+ letters, without the $skip words; '' when none. */
function chatKit_words(string $question, array $skip = [], int $max = 60): string {
    $skip = array_map('strtolower', $skip);
    $w = array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', strtolower($question)), fn($w) => strlen($w) >= 3 && !in_array($w, $skip, true))));
    return implode(' | ', array_slice($w, 0, $max));
}

/**
 * The standard search: the pieces nearest in meaning and the pieces that share the question's words, merged by rank
 * (reciprocal rank fusion, k = 60). The app runs both queries on its own tables:
 *   $nearest(string $vectorLiteral): ids, nearest first   (ORDER BY embedding <=> ?::vector LIMIT n)
 *   $byWords(string $tsquery): ids, best first           (WHERE words @@ to_tsquery(...) ORDER BY ts_rank DESC LIMIT n)
 * Returns the ids, best first.
 */
function chatKit_hybrid(array $ai, string $question, callable $nearest, callable $byWords, array $skipWords = [], string $queryPrefix = ''): array {
    $score = [];
    $add = function (array $ids) use (&$score) { foreach (array_values($ids) as $rank => $id) $score[$id] = ($score[$id] ?? 0) + 1 / (60 + $rank); };
    if ($vec = chatKit_embed($ai, [$question], $queryPrefix)[0] ?? null) $add($nearest($vec));
    if (($q = chatKit_words($question, $skipWords)) !== '') $add($byWords($q));
    arsort($score);
    return array_keys($score);
}

/**
 * The best pieces that fit a budget of characters: $rows = [id => ['title', 'body', ...]], $ids best first. Pieces that
 * do not fit are skipped (a smaller one later may still fit).
 */
function chatKit_fill(array $rows, array $ids, int $budget): array {
    $out = []; $len = 0;
    foreach ($ids as $id) {
        $r = $rows[$id] ?? null; if (!$r) continue;
        $l = strlen((string) $r['body']) + strlen((string) $r['title']) + 6;
        if ($len + $l > $budget) continue;
        $out[] = $r; $len += $l;
    }
    return $out;
}

/** Pieces as one block of text for a prompt: "## title" then the bodies under it, pieces with the same title together. */
function chatKit_facts(array $pieces): string {
    $by = [];
    foreach ($pieces as $p) $by[$p['title']][] = $p['body'];
    return implode("\n\n", array_map(fn($t, $b) => "## $t\n" . implode("\n", $b), array_keys($by), $by));
}
