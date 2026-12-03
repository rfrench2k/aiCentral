<?php
/**
 * AI Central System - Configuration
 * Reads secrets from environment variables.
 * Set the AICORE_* variables in your host environment.
 */

// Encryption key for user API keys (AES-256) - from environment
define('AI_ENCRYPTION_KEY', getenv('AICORE_ENCRYPTION_KEY') ?: '');

// System settings
define('AI_DEFAULT_TEMPERATURE', 1.0);
define('AI_DEFAULT_MAX_TOKENS', 4096);
define('AI_REQUEST_TIMEOUT', 180); // seconds - increased for long portfolio analyses
define('AI_DEBUG_MODE', false); // Set to true to enable verbose logging

// Quota enforcement settings
define('QUOTA_GRACE_PERCENT', 10); // Allow 10% overage
define('QUOTA_HARD_STOP_PERCENT', 120); // Block at 120%

// Live (realtime) voice calls: ai_makeRealtimeSession / ai_reportRealtimeUsage
define('AI_REALTIME_URL', 'https://api.openai.com/v1/realtime/calls'); // where the page connects (WebRTC) with the minted key
define('AI_REALTIME_KEY_SECONDS', 120);     // default life of a minted key (it must be used within this; the call then runs on)
define('AI_REALTIME_MAX_MINUTES', 60);      // longest call (OpenAI's own limit); a caller may ask for less
define('AI_REALTIME_SESSION_COST_MAX', 5.0); // one call's cost is never taken above this (USD)

// Cache settings (future enhancement)
define('CACHE_ENABLED', false);
define('CACHE_TTL', 3600); // 1 hour

// API Security settings - from environment
define('AI_API_SECRET', getenv('AICORE_API_SECRET') ?: '');

// Build allowed-callers whitelist. Loopback is always allowed; extra IPs
// come from common/aPRIV_LOCAL.php (gitignored, per-deployment).
$allowedCallers = ['127.0.0.1', 'localhost', '::1'];
$privLocalFile = __DIR__ . '/../common/aPRIV_LOCAL.php';
if (file_exists($privLocalFile)) {
    require_once $privLocalFile;
    if (defined('AICORE_API_EXTRA_CALLERS') && is_array(AICORE_API_EXTRA_CALLERS)) {
        $allowedCallers = array_merge($allowedCallers, AICORE_API_EXTRA_CALLERS);
    }
}
define('ALLOWED_API_CALLERS', json_encode($allowedCallers));

// Local speech to text (provider local_whisper; ai_makeTranscriptionRequest): the script AI Central runs, and the
// Python that has faster-whisper and the folder its models are kept in, which vary by deployment
// (AICORE_WHISPER_PYTHON / AICORE_WHISPER_MODELS_DIR in common/aPRIV_LOCAL.php).
define('AI_WHISPER_SCRIPT', __DIR__ . '/../local/whisper_transcribe.py');
define('AI_WHISPER_PYTHON', defined('AICORE_WHISPER_PYTHON') ? AICORE_WHISPER_PYTHON : '');
define('AI_WHISPER_MODELS_DIR', defined('AICORE_WHISPER_MODELS_DIR') ? AICORE_WHISPER_MODELS_DIR : '');

// Local models on this server (ai_runLocalModel): provider => [its script, its models folder, its Python]. They run
// with AI_WHISPER_PYTHON (the Python with the graphics-card packages) unless they name their own; the other folders
// sit next to whisper's (AICORE_LOCAL_MODELS_DIR in common/aPRIV_LOCAL.php when they are elsewhere). Voice cloning
// has its own Python (AICORE_TTS_PYTHON): qwen-tts needs packages the whisper Python does not have.
define('AI_LOCAL_MODELS_DIR', defined('AICORE_LOCAL_MODELS_DIR') ? AICORE_LOCAL_MODELS_DIR : (AI_WHISPER_MODELS_DIR !== '' ? dirname(AI_WHISPER_MODELS_DIR) : ''));
define('AI_TTS_PYTHON', defined('AICORE_TTS_PYTHON') ? AICORE_TTS_PYTHON : '');
define('AI_SONG_PYTHON', defined('AICORE_SONG_PYTHON') ? AICORE_SONG_PYTHON : '');     // ACE-Step's own Python (songs)
define('AI_VIDEO_PYTHON', defined('AICORE_VIDEO_PYTHON') ? AICORE_VIDEO_PYTHON : '');   // LTX's own Python (video with sound)
define('AI_BIG_MODELS_DIR', defined('AICORE_BIG_MODELS_DIR') && AICORE_BIG_MODELS_DIR !== '' ? AICORE_BIG_MODELS_DIR : AI_LOCAL_MODELS_DIR);   // big models' folder (another drive)
define('AI_CLEAN_PYTHON', defined('AICORE_CLEAN_PYTHON') ? AICORE_CLEAN_PYTHON : '');   // ClearerVoice's own Python (speech made clear)
define('AI_SFX_PYTHON', defined('AICORE_SFX_PYTHON') ? AICORE_SFX_PYTHON : '');         // Woosh's own Python (sound effects)
define('AI_STEMS_PYTHON', defined('AICORE_STEMS_PYTHON') ? AICORE_STEMS_PYTHON : '');   // a Python with demucs (music and singing apart)
define('AI_FEEL_PYTHON', defined('AICORE_FEEL_PYTHON') ? AICORE_FEEL_PYTHON : '');      // IndexTTS's own Python (voice with feeling)
define('AI_SWAP_PYTHON', defined('AICORE_SWAP_PYTHON') ? AICORE_SWAP_PYTHON : '');      // Seed-VC's own Python (singing in another voice)
define('AI_PICTURE_PYTHON', defined('AICORE_PICTURE_PYTHON') ? AICORE_PICTURE_PYTHON : '');   // the picture tools' Python (spandrel, diffusers, mediapipe): photo / video restore, pictures, talking photos
define('AI_LOCAL_MODELS', [
    'local_tts'     => [__DIR__ . '/../local/voice_clone.py', AI_LOCAL_MODELS_DIR . '/qwen3-tts', AI_TTS_PYTHON],   // text spoken in the voice of a short recording
    'local_song'    => [__DIR__ . '/../local/song_make.py', AI_LOCAL_MODELS_DIR . '/ace-step', AI_SONG_PYTHON],     // a song from a description or lyrics (ACE-Step)
    'local_video'   => [__DIR__ . '/../local/video_make.py', AI_LOCAL_MODELS_DIR . '/ltx', AI_VIDEO_PYTHON],       // a short video with its sound (LTX-2.5)
    'local_whisper' => [AI_WHISPER_SCRIPT, AI_WHISPER_MODELS_DIR],                                         // speech to text, every word timed
    'local_voice'   => [__DIR__ . '/../local/voice_prints.py', AI_LOCAL_MODELS_DIR . '/ecapa'],             // voice prints
    'local_face'    => [__DIR__ . '/../local/face_scan.py', AI_LOCAL_MODELS_DIR . '/insightface'],          // faces and face prints
    'local_matte'   => [__DIR__ . '/../local/person_matte.py', AI_LOCAL_MODELS_DIR . '/rvm'],               // person cut-out of a video (a grey video: white = the person)
    'local_clean'   => [__DIR__ . '/../local/sound_clean.py', AI_BIG_MODELS_DIR . '/clearervoice', AI_CLEAN_PYTHON],   // speech made clear: noise, hum and room sound out (ClearerVoice)
    'local_sfx'     => [__DIR__ . '/../local/sound_make.py', AI_BIG_MODELS_DIR . '/woosh', AI_SFX_PYTHON],           // a sound effect from words or to match a video (Woosh)
    'local_stems'   => [__DIR__ . '/../local/stem_split.py', AI_LOCAL_MODELS_DIR . '/demucs', AI_STEMS_PYTHON],      // a song's music and singing apart (demucs)
    'local_feel'    => [__DIR__ . '/../local/voice_feel.py', AI_LOCAL_MODELS_DIR, AI_FEEL_PYTHON],                 // text spoken in a copied voice with a feeling, speed and length (IndexTTS-2.5, <local>/indextts-2.5)
    'local_swap'    => [__DIR__ . '/../local/voice_swap.py', AI_LOCAL_MODELS_DIR . '/seed-vc', AI_SWAP_PYTHON],     // a song's singing in another voice (Seed-VC, after local_stems' split)
    'local_photo_fix' => [__DIR__ . '/../local/photo_fix.py', AI_BIG_MODELS_DIR, AI_PICTURE_PYTHON],        // an old photo restored (models in <big>/photo-restore)
    'local_video_fix' => [__DIR__ . '/../local/video_fix.py', AI_BIG_MODELS_DIR, AI_PICTURE_PYTHON],        // an old home video restored (<big>/video-restore)
    'local_picture'   => [__DIR__ . '/../local/picture_make.py', AI_BIG_MODELS_DIR, AI_PICTURE_PYTHON],     // a picture from words, or changed by words (<big>/flux.2-klein-4b)
    'local_talking'   => [__DIR__ . '/../local/talking_photo.py', AI_BIG_MODELS_DIR, AI_PICTURE_PYTHON],    // a photo of a face speaking a sound clip (<big>/ditto)
    'local_dictation' => [__DIR__ . '/../local/dictation_service.py', AI_WHISPER_MODELS_DIR],              // dictation: local_whisper's model kept loaded (api/dictation.php)
]);
// Local models that run as an on-demand service (ai_localService): started when a page is about to use them, ending
// by themselves when unused, so nothing holds the graphics card or memory between uses.
define('AI_LOCAL_SERVICES', ['local_tts', 'local_feel', 'local_sfx']);     // voice cloner, feeling voice, sound effects (ai/local/local_service.py: their ports, which give way to which)
// Their ports on this computer (the same as local_service.py PORTS): a page sees which are loaded without starting Python.
define('AI_LOCAL_SERVICE_PORTS', ['local_tts' => 8765, 'local_feel' => 8766, 'local_sfx' => 8767, 'local_dictation' => 8768]);
// Dictation (api/dictation.php) stays loaded but gives way to any other use of the graphics card. A local model job
// leaves a marker file here while it runs (ai_gpuJobBegin), so dictation goes to Groq meanwhile.
define('AI_GPU_JOBS_DIR', defined('AICORE_GPU_JOBS_DIR') ? AICORE_GPU_JOBS_DIR : '');
// Dictation through AI Central (api/dictation.php) is its own program, apart from the desktop app's own Groq use:
// its client keys, its two features and its usage.
define('AI_DICTATION_PROGRAM', 'FREEFLOWLOCAL');
define('AI_DICTATION_LOCAL_FEATURE', 'dictation_local');   // on this server (local_whisper)
define('AI_DICTATION_GROQ_FEATURE', 'dictation_groq');     // while the graphics card is taken (Groq, AI Central's key)

?>
