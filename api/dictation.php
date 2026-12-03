<?php
/**
 * AI Central API - Dictation: speech to text on this server, OpenAI-compatible, for a desktop dictation app.
 *
 *   POST /ai/api/dictation/<client key>/audio/transcriptions     multipart: file, language, prompt (as OpenAI / Groq)
 *   GET  /ai/api/dictation/<client key>/models                   the models it answers for (an app's connection test)
 *
 * The app's server address is https://<server>/ai/api/dictation/<client key> (the root web.config rewrites these to
 * this file). The client key is in the address because the app sends its provider key as the Bearer; it is an
 * ai_client_keys key of AI_DICTATION_PROGRAM (admin/clientKeyCreate.php) and gives the user.
 * Where the words are made, and how it is logged: ai_dictationTranscribe. Answers {"text": ...}, or
 * {"error": {"message": ...}} with an HTTP error code.
 */

require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/includes/ai_functions.php';

header('Content-Type: application/json');

function dictationFail(string $msg, int $code): never {
    http_response_code($code);
    echo json_encode(['error' => ['message' => $msg]]);
    exit;
}

$owner = ai_clientKeyOwner('Bearer ' . (string)($_GET['key'] ?? ''));
if (!$owner || $owner['program_id'] !== AI_DICTATION_PROGRAM) dictationFail('Invalid key', 401);

if (($_GET['do'] ?? '') === 'models') {
    echo json_encode(['object' => 'list', 'data' => [['id' => 'whisper-large-v3', 'object' => 'model'], ['id' => 'large-v3', 'object' => 'model']]]);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') dictationFail('POST only', 405);

$file = $_FILES['file'] ?? null;
if (!$file || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) dictationFail('No recording (file)', 400);
$r = ai_dictationTranscribe($owner['user_id'], $file['tmp_name'], trim((string)($_POST['language'] ?? '')), trim((string)($_POST['prompt'] ?? '')));
if (!$r['success']) dictationFail($r['error'], 502);
echo json_encode(['text' => $r['text']]);
