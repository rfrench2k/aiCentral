<?php
/**
 * AI Central — Local-only site configuration template.
 *
 * Copy this file to aPRIV_LOCAL.php and fill in values for your environment.
 * aPRIV_LOCAL.php is gitignored — your actual values stay local.
 *
 * This file holds local definitions that vary by deployment but do not
 * warrant an environment variable (e.g. IP whitelists).
 */

// IPs (in addition to 127.0.0.1, localhost, ::1) allowed to call the
// AI Central API endpoints. Add any servers that integrate with /ai/api/*.
define('AICORE_API_EXTRA_CALLERS', []);

// Local speech to text (provider local_whisper): the Python that has faster-whisper installed, and the folder the
// whisper models are kept in (downloaded there on first use). Leave empty when the provider is not used.
define('AICORE_WHISPER_PYTHON', '');
define('AICORE_WHISPER_MODELS_DIR', '');
define('AICORE_GPU_JOBS_DIR', '');         // a folder every account that runs local models can write: markers of jobs running (dictation gives way meanwhile)
define('AICORE_DICTATION_TEST_KEY', '');   // (optional) the private link to the dictation test page: /tools/dictation.php?k=<this>; empty = owner login only
define('AICORE_DICTATION_TEST_USER', '');  // the user whose usage the private link's tries count as
define('AICORE_TTS_PYTHON', '');          // the Python with qwen-tts (voice cloning, provider local_tts); its model in <local models folder>/qwen3-tts
define('AICORE_SONG_PYTHON', '');         // the Python with ACE-Step (songs, provider local_song); its models in <local models folder>/ace-step
define('AICORE_VIDEO_PYTHON', '');        // the Python with LTX-2 (video with sound, provider local_video); its models in <local models folder>/ltx
define('AICORE_BIG_MODELS_DIR', '');       // (optional) a second models folder for big models; default: the local models folder
define('AICORE_CLEAN_PYTHON', '');         // the Python with ClearerVoice (speech made clear, provider local_clean); its models in <big models folder>/clearervoice
define('AICORE_SFX_PYTHON', '');           // the Woosh folder's Python (sound effects, provider local_sfx); its code and models in <big models folder>/woosh
define('AICORE_FEEL_PYTHON', '');          // IndexTTS's .venv Python inside its code folder (voice with feeling, provider local_feel); its model in <local models folder>/indextts-2.5
define('AICORE_SWAP_PYTHON', '');          // Seed-VC's .venv Python inside its code folder (singing in another voice, provider local_swap); caches in <local models folder>/seed-vc/hf
define('AICORE_STEMS_PYTHON', '');         // the Python with demucs (music and singing apart, provider local_stems); its models in <local models folder>/demucs
define('AICORE_PICTURE_PYTHON', '');       // the Python with spandrel, diffusers, mediapipe, onnxruntime (providers local_photo_fix, local_video_fix, local_picture, local_talking); their models in <big models folder>/photo-restore, video-restore, flux.2-klein-4b, ditto

// Talk's data tool (local/talk_data.php): its read-only login on MySQL and PostgreSQL, made by local/talk_grants.php
define('AICORE_TALK_DB_USER', 'talk_ro');
define('AICORE_TALK_DB_PASS', '');
