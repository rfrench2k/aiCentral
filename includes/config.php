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
    'local_detect'  => [__DIR__ . '/../local/object_detect.py', AI_LOCAL_MODELS_DIR . '/detect', AI_PICTURE_PYTHON],   // people, dogs and cats in a video or picture (YOLO11, Ultralytics)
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
// Small local models that share the graphics card (owner 2026-12-07): they need little of it, so they run beside
// dictation instead of taking the card from it (no ai_gpuJobBegin for them). The camera spotter runs about once a minute.
define('AI_GPU_SHARED', ['local_detect']);      // people and dogs in camera clips (YOLO11 medium, well under 1 GB)
define('AI_LOCAL_SERVICES', ['local_tts', 'local_feel', 'local_sfx']);     // voice cloner, feeling voice, sound effects (ai/local/local_service.py: their ports, which give way to which)
// Their ports on this computer (the same as local_service.py PORTS): a page sees which are loaded without starting Python.
define('AI_LOCAL_SERVICE_PORTS', ['local_tts' => 8765, 'local_feel' => 8766, 'local_sfx' => 8767, 'local_dictation' => 8768]);
// Talk (includes/talk.php, owner 2026-12-11): spoken conversations with Claude in the Me phone app. Its service holds one Claude CLI
// session per talk (local/talk_service.py: no model, nothing on the graphics card); the CLI runs in its own folder with its own
// CLI config, so it never picks up a project's instructions and never shares a config folder with other CLI calls.
define('AI_TALK_PORT', 8769);                                // the same as local_service.py PORTS["talk"]
define('AI_TALK_TASK', 'AI Central - Talk service');       // the scheduled task that starts it (as SYSTEM, on demand); also TASKS in ai/local/local_service.py
define('AI_TALK_DIR', 'C:\ProgramData\AICentral\talk');  // its working folder (and cli-config: its CLI login folder)
define('AI_TALK_LOAD_TIMES', AI_TALK_DIR . '\\load-seconds.ini');  // how long each step of Talk's getting ready took the last time (hear, voice, warm)
define('AI_TALK_HOLD_SECONDS', 600);                     // background work (Memories' videos and pictures) waits for a talk until this long after the last thing said
define('AI_TALK_PHP', 'C:\PHP\php.exe');                  // runs the data tool (local/talk_data.php)
define('AI_TALK_DB_HOST', '127.0.0.1');                    // the database servers the data tool reads (and local/talk_grants.php sets up)
define('AI_TALK_MYSQL_PORT', 3307);                         // MySQL 9.5
define('AI_TALK_PG_PORT', 5432);                            // PostgreSQL
define('AI_TALK_PG_MAIN', 'skserver');                      // its schemas are pg:<schema>; another PostgreSQL database's are pg:<database>.<schema>
define('AI_TALK_MYSQL_SYSTEM', ['information_schema', 'performance_schema', 'mysql', 'sys']);      // the MySQL server's own databases, never sources
define('AI_TALK_DATA_SECONDS', 15);                       // a data tool query running longer is stopped
// Talk's data tool (local/talk_data.php): what each database holds, and the app Talk names when it looked there (before the colon). It only describes:
// Talk reads every database its login can (found live), described here or not. mysql: = MySQL 9.5 (MySQL SQL); pg:<schema> = PostgreSQL database
// skserver, one schema each; pg:<database>.<schema> = another PostgreSQL database (PostgreSQL SQL).
define('AI_TALK_DATA_MAP', [
    'mysql:health'          => 'Health: Fitbit (activity daily/hourly, sleep, heart, floors, weight), Oura, iFit workouts, meals and foods, labs and the medical timeline, wellness goals',
    'mysql:invest'          => 'Invest: brokerage accounts (Fidelity, Wells Fargo), positions, transactions, prices, returns against benchmarks, money put in, crypto',
    'mysql:home'            => 'Our House: thermostat, locks, cameras and who was seen, pool and spa, sprinklers, home rules, utility bills and meter reads, energy',
    'mysql:movies'          => 'EntertainMe: movies, TV shows and episodes, what was watched and rated, games, books, podcasts, concerts, lists',
    'mysql:music'           => 'Music: the music library, songs, albums, ratings, play history, Auto-DJ, DJ events and requests',
    'mysql:cards'           => 'Cards: the trading card collection and its values',
    'mysql:collect'         => 'Collect: the other collections and their items',
    'mysql:prodsales'       => 'Sales: Amazon and eBay selling, inventory, orders, settlements, profit, LEGO sets and prices',
    'mysql:personalhistory' => 'Personal history: decades of texts, calls and email, by person',
    'mysql:stories'         => 'Story Vault: stories',
    'mysql:chat'            => 'Chats: chat conversations',
    'mysql:learning'        => 'Learning: certification study, flashcards, practice exams, results',
    'mysql:menu'            => 'Menu: the household menu, recipes, meal plans, shopping',
    'mysql:fantasy'         => 'Fantasy football: leagues, teams, players',
    'mysql:lahman'          => 'Baseball statistics (the Lahman database)',
    'mysql:djweb'           => 'Sonic F/X: the DJ business (clients, events, staff)',
    'mysql:assistant'       => 'Assistant (Vesper): the agent team, its runs and drafts',
    'mysql:aicore'          => 'AI Central: AI models, features and the usage log (cost, tokens)',
    'mysql:agentcore'       => 'AgentCore: agent sessions',
    'mysql:skagents'        => 'Agents: agent features',
    'mysql:appinv'          => 'App Inventory: the apps',
    'mysql:tools'           => 'Tools: guidelines, backups, server tools',
    'mysql:images'          => 'Images for posts',
    'mysql:unraveled_req'   => 'Unraveled: requirements',
    'pg:me'                 => 'Me: tasks (task), projects and their items, entries sorted, About Me (am_* tables: work history, skills, projects, places, job search), posts, Stories, talks',
    'pg:memories'           => 'Memories: every entry said or typed (mem_input), photos, home videos and their moments, people (mem_person), faces, voices, life questions',
    'pg:contacts'           => 'Contacts: people, their texts, calls, email and chats, keeping in touch, events',
    'pg:people'             => 'People: the one list of people and how to reach them',
    'pg:emailhelp'          => 'Email Help: the mailboxes, mail sorted by rules',
    'pg:replyradar'         => 'Reply Radar: mail waiting for a reply',
    'pg:ideas'              => 'Business ideas',
    'pg:interview'          => 'Interviews: sessions, questions and answers',
    'pg:meet'               => 'Meet: the portfolio site and its meetings',
    'pg:studio'             => 'Studio: voices, clips said, songs, video edits',
    'pg:assistant'          => 'Assistant (Vesper) on PostgreSQL: agents, runs, research',
    'pg:transcript'         => 'Transcripts of recordings',
    'pg:search'             => 'The search index',
    'pg:public'             => 'Shared tables',
    'pg:fantasy'            => 'Fantasy football (current): leagues, teams and managers, drafts, weekly lineups and player stats, matchups, transactions',
    'pg:me_old'             => 'Me, old copy: early posts and drafts',
    'mysql:me'              => 'Me, old copy (frozen since Me moved to PostgreSQL, 2026-10-27): About Me, job applications, campaigns, posts, topics',
    'mysql:home_dns'        => 'Home network: DNS lookups by the devices at home',
    'pg:me_email.public'    => 'Email Help, old copy: mail accounts, messages, sorting rules and runs',
    'pg:musicbrainz.musicbrainz' => 'MusicBrainz: the public music encyclopedia (artists, releases, recordings, labels)',
    'pg:twitterHelp.public' => 'Twitter helper: saved tweets and sessions',
    'pg:youcandothatnow.public' => 'You Can Do That Now (podcast): guides, steps, ideas, topics, pages',
]);
// Dictation (api/dictation.php) stays loaded but gives way to any other use of the graphics card. A local model job
// leaves a marker file here while it runs (ai_gpuJobBegin), so dictation goes to Groq meanwhile.
define('AI_GPU_JOBS_DIR', defined('AICORE_GPU_JOBS_DIR') ? AICORE_GPU_JOBS_DIR : '');
// Dictation through AI Central (api/dictation.php) is its own program, apart from the desktop app's own Groq use:
// its client keys, its two features and its usage.
define('AI_DICTATION_PROGRAM', 'FREEFLOWLOCAL');
define('AI_DICTATION_LOCAL_FEATURE', 'dictation_local');   // on this server (local_whisper)
define('AI_DICTATION_GROQ_FEATURE', 'dictation_groq');     // while the graphics card is taken (Groq, AI Central's key)

?>
