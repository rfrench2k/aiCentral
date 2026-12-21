<?php
/**
 * AI Central System - High-Level Functions
 * Main functions that applications call for AI functionality
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ai_db_functions.php';
require_once __DIR__ . '/AIProviderManager.php';
require_once __DIR__ . '/KeyManager.php';
require_once __DIR__ . '/../common/common_ai.php';
require_once __DIR__ . '/../common/aPRIV_API.php';
require_once dirname(__DIR__, 2) . '/common/procRun.php';

/**
 * Main function for making AI requests
 * This is what apps call
 *
 * @param array $params [
 *   'user_id' => string (required),
 *   'program_id' => string (required),
 *   'feature_code' => string (required),
 *   'prompt' => string (required),
 *   'options' => array (optional: max_tokens, temperature, system, images, run_id, metadata,
 *                json_schema: a JSON Schema array; on Claude models the response is then valid JSON matching it,
 *                history: earlier turns of a conversation, oldest first, as [['role' => 'user'|'assistant', 'content' => string], ...];
 *                         'prompt' is then the user's newest message,
 *                system: a string, or (Claude) a list of text blocks, some with 'cache_control' for prompt caching,
 *                cache: true (5-minute) or '1h' to prompt-cache the conversation (Claude),
 *                on_text: callable(string $text) — the reply is streamed and passed in pieces as it arrives,
 *                tools: the app's own tool definitions (Claude format: name, description, input_schema),
 *                tool_handler: callable(string $name, array $input): string|array — runs those tools; the request
 *                              continues with their results (one usage-log row per round),
 *                on_tool: callable(string $name, array $input) — told before each tool runs,
 *                max_tool_rounds: int (default 4),
 *                fallbacks: false to turn off the model's server-side fallback,
 *                sources: [['title' => ..., 'text' => ...], ...] passages the reply may quote; on Claude models the
 *                         result's 'segments' tie each part of the reply to the exact source text it came from.
 *                Model, max tokens, effort, thinking and fast mode come from the feature's tier settings.)
 * ]
 * @return array ['success' => bool, 'response' => string, 'model' => model_code used, 'usage' => array, 'cost' => array,
 *                'message_id' => string, 'stop_reason' => string, 'segments' => array, 'error' => string]
 */
function ai_makeRequest($params) {
    // Validate required parameters
    if (!isset($params['user_id']) || !isset($params['program_id']) || !isset($params['feature_code']) || !isset($params['prompt'])) {
        return ['success' => false, 'error' => 'Missing required parameters'];
    }

    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $prompt = $params['prompt'];
    $options = $params['options'] ?? [];

    aiCentral_logMessage("AI request from user: $userId, program: $programId, feature: $featureCode", 'INFO');

    try {
        // Get feature configuration
        $featureConfig = ai_getFeatureConfig($programId, $featureCode);
        if (!$featureConfig) {
            return ['success' => false, 'error' => 'Feature not found: ' . $featureCode];
        }

        // Check if program uses passthrough mode
        $programConfig = ai_getProgramConfig($programId);
        if ($programConfig && $programConfig['passthrough_mode']) {
            // Passthrough mode: skip user registration/tier checks, use program's tier
            return ai_makeRequestPassthrough($params, $featureConfig, $programConfig);
        }

        // Check user's feature preferences
        $userPref = ai_getUserFeaturePreference($userId, $programId, $featureCode);

        if ($userPref && $userPref['use_user_key'] && $userPref['user_key_id']) {
            // User wants to use their own key
            return ai_makeRequestWithUserKey($params, $userPref);
        } else {
            // Use system key
            return ai_makeRequestWithSystemKey($params, $featureConfig, $userPref);
        }

    } catch (Exception $e) {
        aiCentral_logMessage("AI request error: " . $e->getMessage(), 'ERROR');
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Ask a decision model (e.g. Jev, provider typesafe) typed questions about some facts: the feature's model answers
 * each one with probabilities. Same routing, tiers, keys, quota and usage log as ai_makeRequest; the feature's model
 * must be a decision model (processor JevProcessor).
 *
 * @param array $params user_id, program_id, feature_code,
 *   state: the facts (string, or array that is sent as JSON; refer to parts of it by path in the questions,
 *          e.g. "Is `people.p_12.texts.t_9` about the party?"),
 *   questions: {id: {type: choice|score|noul, instructions: string, criteria: ...}}; ask many in one call,
 *   options (optional): metadata, run_id
 * @return array ['success' => bool, 'answers' => {id: answer}, 'usage' => array, 'cost' => array, 'model' => string, 'error' => string]
 *   choice answer: choice, probabilities {option: p}, confidence; score: score, probabilities, legend, confidence;
 *   noul: noul (probability of yes)
 */
function ai_makeDecision($params) {
    if (empty($params['questions']) || !is_array($params['questions']) || !array_key_exists('state', $params)) {
        return ['success' => false, 'error' => 'Missing required parameters (state, questions)'];
    }
    $state = $params['state'];
    $options = $params['options'] ?? [];
    $options['state'] = $state;
    $options['questions'] = $params['questions'];
    $r = ai_makeRequest([
        'user_id' => $params['user_id'] ?? null,
        'program_id' => $params['program_id'] ?? null,
        'feature_code' => $params['feature_code'] ?? null,
        'prompt' => is_string($state) ? $state : json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'options' => $options,
    ]);
    if (empty($r['success'])) {
        return ['success' => false, 'answers' => [], 'error' => $r['error'] ?? 'Request failed'];
    }
    $answers = json_decode((string)$r['response'], true);
    if (!is_array($answers)) {
        return ['success' => false, 'answers' => [], 'error' => "The feature's model did not answer the questions (is it a decision model?)"];
    }
    return ['success' => true, 'answers' => $answers, 'usage' => $r['usage'] ?? null, 'cost' => $r['cost'] ?? null,
            'model' => $r['model'] ?? null, 'error' => null];
}

/**
 * Start an AI request that runs in the background: returns at once with its id; the "AI Central - CLI Runner" task
 * (running as the owner) picks it up within a second and runs it through ai_makeRequest (same feature, tiers, models,
 * usage log). For long work a page must not wait for, e.g. a search with web tools.
 *
 * @param array $params user_id, program_id, feature_code, prompt; options (optional): system, allowed_tools (list), effort, max_tokens
 * @return array ['success' => bool, 'request_id' => int, 'error' => string]
 */
function ai_startRequest($params) {
    foreach (['user_id', 'program_id', 'feature_code', 'prompt'] as $k) {
        if (!isset($params[$k]) || $params[$k] === '') return ['success' => false, 'error' => "Missing $k"];
    }
    if (!ai_getFeatureConfig($params['program_id'], $params['feature_code'])) {
        return ['success' => false, 'error' => 'Feature not found: ' . $params['feature_code']];
    }
    $conn = ai_getDBConnection();
    if (!$conn) return ['success' => false, 'error' => 'No AI Central database connection'];
    $o = $params['options'] ?? [];
    $userId = (string)$params['user_id'];
    $programId = (string)$params['program_id'];
    $featureCode = (string)$params['feature_code'];
    $prompt = (string)$params['prompt'];
    $system = isset($o['system']) ? (string)$o['system'] : null;
    $tools = !empty($o['allowed_tools']) ? implode(',', (array)$o['allowed_tools']) : null;
    $effort = isset($o['effort']) ? (string)$o['effort'] : null;
    $maxTokens = isset($o['max_tokens']) ? (int)$o['max_tokens'] : null;
    $stmt = $conn->prepare("INSERT INTO ai_background_requests (user_id, program_id, feature_code, prompt, system_prompt, allowed_tools, effort, max_tokens)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('sssssssi', $userId, $programId, $featureCode, $prompt, $system, $tools, $effort, $maxTokens);
    $ok = $stmt->execute();
    $id = (int)$conn->insert_id;
    $stmt->close();
    if (!$ok) return ['success' => false, 'error' => 'Could not start the request'];
    aiCentral_logMessage("Background request $id started ($programId/$featureCode for $userId)", 'INFO');
    return ['success' => true, 'request_id' => $id, 'error' => null];
}

/**
 * A background request's state: the given one, or else the newest for user + program + feature.
 * @return array|null ['request_id', 'status' (pending|running|done|error), 'response', 'error', 'created_at', 'started_at', 'finished_at']
 */
function ai_getBackgroundRequest($requestId = null, $userId = null, $programId = null, $featureCode = null) {
    $conn = ai_getDBConnection();
    if (!$conn) return null;
    $cols = 'request_id, status, response, error, created_at, started_at, finished_at';
    if ($requestId) {
        $id = (int)$requestId;
        $stmt = $conn->prepare("SELECT $cols FROM ai_background_requests WHERE request_id = ?");
        $stmt->bind_param('i', $id);
    } else {
        $u = (string)$userId;
        $p = (string)$programId;
        $f = (string)$featureCode;
        $stmt = $conn->prepare("SELECT $cols FROM ai_background_requests WHERE user_id = ? AND program_id = ? AND feature_code = ? ORDER BY request_id DESC LIMIT 1");
        $stmt->bind_param('sss', $u, $p, $f);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $row;
}

/** Runs one waiting background request (the CLI Runner task calls this). Returns false when none was waiting. */
function ai_runNextBackgroundRequest($conn) {
    $conn->begin_transaction();
    $res = $conn->query("SELECT * FROM ai_background_requests WHERE status = 'pending' ORDER BY request_id LIMIT 1 FOR UPDATE SKIP LOCKED");
    $row = $res ? $res->fetch_assoc() : null;
    if (!$row) {
        $conn->commit();
        return false;
    }
    $id = (int)$row['request_id'];
    $conn->query("UPDATE ai_background_requests SET status = 'running', started_at = NOW() WHERE request_id = $id");
    $conn->commit();
    aiCentral_logMessage("CLI Runner: background request $id ({$row['program_id']}/{$row['feature_code']})", 'INFO');
    $options = [];
    if ($row['system_prompt'] !== null) $options['system'] = $row['system_prompt'];
    if ($row['allowed_tools'] !== null) $options['allowed_tools'] = explode(',', $row['allowed_tools']);
    if ($row['effort'] !== null) $options['effort'] = $row['effort'];
    if ($row['max_tokens'] !== null) $options['max_tokens'] = (int)$row['max_tokens'];
    try {
        $r = ai_makeRequest(['user_id' => $row['user_id'], 'program_id' => $row['program_id'], 'feature_code' => $row['feature_code'],
                             'prompt' => $row['prompt'], 'options' => $options]);
    } catch (Throwable $e) {
        $r = ['success' => false, 'error' => $e->getMessage()];
    }
    $status = !empty($r['success']) ? 'done' : 'error';
    $response = (string)($r['response'] ?? '');
    $error = !empty($r['success']) ? null : substr((string)($r['error'] ?? 'Request failed'), 0, 500);
    $stmt = $conn->prepare("UPDATE ai_background_requests SET status = ?, response = ?, error = ?, prompt = '', finished_at = NOW() WHERE request_id = ?");
    $stmt->bind_param('sssi', $status, $response, $error, $id);
    $stmt->execute();
    $stmt->close();
    aiCentral_logMessage("CLI Runner: background request $id $status", $status === 'done' ? 'INFO' : 'ERROR');
    return true;
}

/**
 * Make request with user's own API key
 */
function ai_makeRequestWithUserKey($params, $userPref) {
    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $prompt = $params['prompt'];
    $options = $params['options'] ?? [];

    // Get user's key
    $userKey = ai_getUserApiKey($userPref['user_key_id']);
    if (!$userKey) {
        return ['success' => false, 'error' => 'User API key not found'];
    }

    // Decrypt key
    $keyManager = new KeyManager();
    $apiKey = $keyManager->decryptKey($userKey['encrypted_api_key'], $userKey['encryption_iv']);

    if (!$apiKey) {
        return ['success' => false, 'error' => 'Failed to decrypt API key'];
    }

    // Get provider
    $provider = ai_getProviderByCode($userPref['preferred_provider']);
    if (!$provider) {
        return ['success' => false, 'error' => 'Provider not found'];
    }

    // Get model
    $model = ai_getModelByCodeAndProvider($userPref['preferred_model'], $provider['provider_code']);
    if (!$model) {
        return ['success' => false, 'error' => 'Model not found'];
    }

    // The feature's settings for the user's tier: max output tokens, effort, thinking
    $featureConfig = ai_getFeatureConfig($programId, $featureCode);
    $tier = ai_getUserTier($userId, $programId);
    if ($featureConfig && $tier) {
        ai_applyTierSettings($options, ai_getFeatureTierRow($featureConfig['feature_id'], $tier['tier_id']), $model);
    }

    // Make request
    $manager = new AIProviderManager(
        $provider['provider_code'],
        $model['model_code'],
        $apiKey,
        $userId,
        $programId,
        $featureCode
    );

    $result = $manager->makeRequest($prompt, $options);

    // Update last used - use prepared statement for security
    $conn = ai_getDBConnection();
    $keyId = $userKey['key_id'];
    $stmt = $conn->prepare("UPDATE user_api_keys SET last_used_at = NOW() WHERE key_id = ?");
    $stmt->bind_param('i', $keyId);
    $stmt->execute();
    $stmt->close();

    return $result;
}

/**
 * The model a feature uses for a tier: the feature's default_model_<tier> (with the tier row's
 * provider), else its default_model. When the same model_code exists under several providers
 * (e.g. an API row and a CLI row), the provider decides which row is used.
 *
 * @return array ['model' => ai_models row] or ['error' => string]
 */
function ai_pickTierModel($featureConfig, $tier, $tierRow) {
    $tierCode = $tier['tier_code'];
    $modelProvider = $featureConfig['default_provider'] ?? null;
    $tierModelKey = "default_model_" . $tierCode;

    if (!empty($featureConfig[$tierModelKey])) {
        $modelCode = $featureConfig[$tierModelKey];
        if (!empty($tierRow['provider_code'])) $modelProvider = $tierRow['provider_code'];
        aiCentral_logMessage("Using tier-specific model for tier $tierCode: $modelCode", 'INFO');
    } elseif (!empty($featureConfig['default_model'])) {
        $modelCode = $featureConfig['default_model'];
        aiCentral_logMessage("No tier-specific model for tier $tierCode, using feature default: $modelCode", 'INFO');
    } else {
        return ['error' => "Feature '{$featureConfig['feature_code']}' is not configured with a model for tier '$tierCode'. Please contact administrator."];
    }

    $model = ai_getModelByCodeAndProvider($modelCode, $modelProvider);
    if (!$model) {
        return ['error' => "Model '$modelCode' not found in database. Please contact administrator."];
    }
    return ['model' => $model];
}

/**
 * What a feature will run on for this user (system key), so apps never keep their own model lists.
 *
 * @return array ['success' => bool, 'model' => model_code, 'model_name' => display name,
 *                'context_window' => int tokens, 'error' => string]
 */
function ai_getFeatureModelInfo($userId, $programId, $featureCode) {
    $featureConfig = ai_getFeatureConfig($programId, $featureCode);
    if (!$featureConfig) {
        return ['success' => false, 'error' => 'Feature not found: ' . $featureCode];
    }
    // Passthrough programs run on the program's tier, not the user's
    $programConfig = ai_getProgramConfig($programId);
    if ($programConfig && $programConfig['passthrough_mode']) {
        $result = aiCentral_executeQuery(ai_getDBConnection(), "SELECT * FROM ai_tiers WHERE tier_id = ?", [$programConfig['passthrough_tier_id']], 'i');
        $tier = $result ? $result->fetch_assoc() : null;
    } else {
        $tier = ai_getUserTier($userId, $programId);
    }
    if (!$tier) {
        return ['success' => false, 'error' => 'No tier assigned to user.'];
    }
    $picked = ai_pickTierModel($featureConfig, $tier, ai_getFeatureTierRow($featureConfig['feature_id'], $tier['tier_id']));
    if (!empty($picked['error'])) {
        return ['success' => false, 'error' => $picked['error']];
    }
    return [
        'success' => true,
        'model' => $picked['model']['model_code'],
        'model_name' => $picked['model']['model_display_name'],
        'context_window' => (int)$picked['model']['context_window']
    ];
}

/**
 * Make request with system API key
 */
function ai_makeRequestWithSystemKey($params, $featureConfig, $userPref) {
    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $prompt = $params['prompt'];
    $options = $params['options'] ?? [];

    // Check quota (only for system keys)
    $quotaCheck = ai_checkQuota($userId, $programId);
    if (!$quotaCheck['allowed']) {
        return ['success' => false, 'error' => $quotaCheck['message']];
    }

    // Get user's tier to select appropriate model
    $tier = ai_getUserTier($userId, $programId);
    if (!$tier) {
        return ['success' => false, 'error' => 'No tier assigned to user. Please contact administrator.'];
    }
    $tierCode = $tier['tier_code'];

    // Determine model based on tier + feature configuration ONLY
    // User preferences are IGNORED when using system keys
    $tierRow = ai_getFeatureTierRow($featureConfig['feature_id'], $tier['tier_id']);
    $picked = ai_pickTierModel($featureConfig, $tier, $tierRow);
    if (!empty($picked['error'])) {
        return ['success' => false, 'error' => $picked['error']];
    }
    $model = $picked['model'];
    $modelCode = $model['model_code'];

    // Get provider FROM THE MODEL - provider is determined by the model, not separately
    $provider = ai_getProviderById($model['provider_id']);
    if (!$provider) {
        return ['success' => false, 'error' => "Provider not found for model '$modelCode'. Please contact administrator."];
    }

    // Check if user's tier allows this model (tier already retrieved above)
    $allowedModels = ai_getModelsForTier($tier['tier_id']);
    $modelAllowed = false;
    foreach ($allowedModels as $allowedModel) {
        if ($allowedModel['model_id'] == $model['model_id']) {
            $modelAllowed = true;
            break;
        }
    }
    // A feature can have its own permission for a model its tier does not allow
    if (!$modelAllowed && ai_featureAllowsModel($featureConfig['feature_id'], $tier['tier_id'], $model['model_id'])) {
        $modelAllowed = true;
    }

    if (!$modelAllowed) {
        return ['success' => false, 'error' => 'Your tier does not allow access to this model. Please upgrade or use your own API key.'];
    }

    // Check and configure capabilities (tools) from feature+tier configuration
    $featureTierCaps = ai_getFeatureTierCapabilities($featureConfig['feature_id'], $tier['tier_id']);

    if (!empty($featureTierCaps)) {
        aiCentral_logMessage("Feature has capabilities configured for tier {$tier['tier_code']}: " . implode(', ', array_keys($featureTierCaps)), 'INFO');

        // Get model's supported capabilities
        $modelCaps = ai_getModelCapabilities($model['model_id']);

        // Build capability limits array
        $capabilityLimits = [];

        foreach ($featureTierCaps as $capCode => $capConfig) {
            // Check if model supports this capability
            if (!isset($modelCaps[$capCode]) || !$modelCaps[$capCode]['is_supported']) {
                aiCentral_logMessage("Capability $capCode not supported by model {$model['model_code']}, skipping", 'INFO');
                continue;
            }

            // Get the limit for this capability (from feature+tier config)
            $maxUses = $capConfig['max_uses'] ?? null;
            $capabilityLimits[$capCode] = $maxUses;

            aiCentral_logMessage("Capability $capCode enabled with limit: " . ($maxUses ?? 'unlimited'), 'INFO');
        }

        // Add capabilities to options
        if (!empty($capabilityLimits)) {
            $options['capabilities'] = $capabilityLimits;
        }
    } else {
        aiCentral_logMessage("No capabilities configured for feature {$featureConfig['feature_code']} on tier {$tier['tier_code']}", 'INFO');
    }

    // The feature's tier settings: max output tokens, effort, thinking
    ai_applyTierSettings($options, $tierRow, $model);


    // Get system API key (one list: ai_systemApiKey)
    $apiKey = ai_systemApiKey($provider['provider_code']);

    if (!$apiKey) {
        return ['success' => false, 'error' => "System API key not configured for provider '{$provider['provider_name']}'. Please contact administrator."];
    }

    // Make request
    $manager = new AIProviderManager(
        $provider['provider_code'],
        $model['model_code'],
        $apiKey,
        $userId,
        $programId,
        $featureCode
    );

    return $manager->makeRequest($prompt, $options);
}

/**
 * The system API key for a provider (keys come from aPRIV_API.php, which reads the AICORE_* environment variables).
 * Local providers need none and get a placeholder; '' = no key set.
 */
function ai_systemApiKey($providerCode) {
    switch ($providerCode) {
        case 'claude':     return ANTHROPIC_API_KEY;
        case 'openai':     return OPENAI_API_KEY;
        case 'kimi':       return KIMIK2_API_KEY;
        case 'grok':       return GROK_API_KEY;
        case 'gemini':     return GEMINI_API_KEY;
        case 'groq':       return GROQ_API_KEY;
        case 'typesafe':   return TYPESAFE_API_KEY;
        case 'ollama':     return 'ollama-no-key';   // Ollama doesn't require an API key
        case 'claude_cli': return 'cli-no-key';      // Claude Code CLI uses local OAuth credentials, not an API key
        default:           return '';
    }
}

/**
 * Make request in passthrough mode (no user registration required)
 * Uses the program's passthrough_tier_id for model selection.
 * Skips per-user quota checks and user feature preferences.
 */
function ai_makeRequestPassthrough($params, $featureConfig, $programConfig) {
    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $prompt = $params['prompt'];
    $options = $params['options'] ?? [];

    aiCentral_logMessage("Passthrough mode for program $programId, user $userId", 'INFO');

    if ($budgetError = ai_checkProgramBudget($programConfig)) {
        return ['success' => false, 'error' => $budgetError];
    }

    // Get tier from program config
    $tierId = $programConfig['passthrough_tier_id'];
    $conn = ai_getDBConnection();
    $sql = "SELECT * FROM ai_tiers WHERE tier_id = ?";
    $result = aiCentral_executeQuery($conn, $sql, [$tierId], 'i');
    $tier = $result ? $result->fetch_assoc() : null;

    if (!$tier) {
        return ['success' => false, 'error' => 'Passthrough tier not configured for program ' . $programId];
    }

    $tierCode = $tier['tier_code'];

    // Determine model based on tier + feature configuration
    $tierRow = ai_getFeatureTierRow($featureConfig['feature_id'], $tier['tier_id']);
    $modelProvider = $featureConfig['default_provider'] ?? null;
    $tierModelKey = "default_model_" . $tierCode;

    if (isset($featureConfig[$tierModelKey]) && !empty($featureConfig[$tierModelKey])) {
        $modelCode = $featureConfig[$tierModelKey];
        if (!empty($tierRow['provider_code'])) $modelProvider = $tierRow['provider_code'];
    } elseif (isset($featureConfig['default_model']) && !empty($featureConfig['default_model'])) {
        $modelCode = $featureConfig['default_model'];
    } else {
        return ['success' => false, 'error' => "Feature '$featureCode' has no model configured for tier '$tierCode'."];
    }

    // Get model. Use feature's default_provider for disambiguation when the
    // same model_code exists under multiple providers.
    $model = ai_getModelByCodeAndProvider($modelCode, $modelProvider);
    if (!$model) {
        return ['success' => false, 'error' => "Model '$modelCode' not found."];
    }

    // Get provider from the model
    $provider = ai_getProviderById($model['provider_id']);
    if (!$provider) {
        return ['success' => false, 'error' => "Provider not found for model '$modelCode'."];
    }

    // The feature's tier settings: max output tokens, effort, thinking
    ai_applyTierSettings($options, $tierRow, $model);


    // Get system API key (one list: ai_systemApiKey)
    $apiKey = ai_systemApiKey($provider['provider_code']);

    if (!$apiKey) {
        return ['success' => false, 'error' => "System API key not configured for provider '{$provider['provider_name']}'."];
    }

    // Make request
    $manager = new AIProviderManager(
        $provider['provider_code'],
        $model['model_code'],
        $apiKey,
        $userId,
        $programId,
        $featureCode
    );

    return $manager->makeRequest($prompt, $options);
}

/**
 * Dollars spent through AI Central this calendar month: by a program, or by one user in it.
 * API spend only; Claude CLI calls run on the subscription and don't count.
 * $featureCodes (optional): only these features of the program, e.g. its voice features.
 */
function ai_monthSpend($programId, $userId = null, $featureCodes = null) {
    $conn = ai_getDBConnection();
    $sql = "SELECT " . aiCentral_costSplitSql() . " FROM ai_usage_log
            WHERE program_id = ? AND request_timestamp >= DATE_FORMAT(CURDATE(), '%Y-%m-01')";
    $params = [$programId];
    $types = 's';
    if ($userId !== null) {
        $sql .= " AND user_id = ?";
        $params[] = $userId;
        $types .= 's';
    }
    $featureCodes = array_values(array_filter((array)$featureCodes, 'strlen'));
    if ($featureCodes) {
        $sql .= " AND feature_code IN (" . implode(',', array_fill(0, count($featureCodes), '?')) . ")";
        $params = array_merge($params, $featureCodes);
        $types .= str_repeat('s', count($featureCodes));
    }
    $result = aiCentral_executeQuery($conn, $sql, $params, $types);
    return $result ? (float)$result->fetch_assoc()['api_cost'] : 0.0;
}

/**
 * How long a feature's answers usually take, in seconds: the middle of its last $last successful calls (null = none
 * yet). For a page's "about N seconds" while it waits.
 */
function ai_typicalSeconds($programId, $featureCode, $last = 20) {
    $conn = ai_getDBConnection();
    $result = aiCentral_executeQuery($conn, "SELECT response_time_ms FROM ai_usage_log WHERE program_id = ? AND feature_code = ? AND status = 'success'
                                             AND response_time_ms > 0 ORDER BY usage_id DESC LIMIT " . max(1, (int)$last), [$programId, $featureCode], 'ss');
    if (!$result) return null;
    $ms = array_map('intval', array_column($result->fetch_all(MYSQLI_ASSOC), 'response_time_ms'));
    if (!$ms) return null;
    sort($ms);
    return (int)ceil($ms[intdiv(count($ms), 2)] / 1000);
}

/**
 * The program's monthly budget (programs.monthly_spend_limit_usd; NULL = none), for every request
 * paid with the system keys, passthrough included.
 *
 * @return string|null Error message when the budget is used up, else null
 */
function ai_checkProgramBudget($programConfig) {
    $limit = $programConfig['monthly_spend_limit_usd'] ?? null;
    if ($limit === null || $limit === '') {
        return null;
    }
    $spent = ai_monthSpend($programConfig['program_id']);
    if ($spent >= (float)$limit) {
        aiCentral_logMessage("Program {$programConfig['program_id']} reached its monthly AI budget: \$" . round($spent, 2) . " of \$$limit", 'WARNING');
        return 'The monthly AI budget for this app has been reached. Please try again next month or ask the administrator.';
    }
    return null;
}

/**
 * Check if user is within quota
 */
function ai_checkQuota($userId, $programId) {
    // The program's own monthly budget comes first: it applies on every tier
    $programConfig = ai_getProgramConfig($programId);
    if ($programConfig && ($budgetError = ai_checkProgramBudget($programConfig))) {
        return ['allowed' => false, 'message' => $budgetError];
    }

    // Get user's tier
    $tier = ai_getUserTier($userId, $programId);
    if (!$tier) {
        return ['allowed' => false, 'message' => 'No tier assigned'];
    }

    // If unlimited tier, allow
    if ($tier['tier_code'] === 'unlimited') {
        return ['allowed' => true];
    }

    $conn = ai_getDBConnection();

    // Check daily request limit
    if ($tier['daily_request_limit']) {
        $sql = "SELECT COUNT(*) as count FROM ai_usage_log
                WHERE user_id = ? AND program_id = ? AND DATE(request_timestamp) = CURDATE() AND status = 'success'";
        $result = aiCentral_executeQuery($conn, $sql, [$userId, $programId], 'ss');
        $row = $result->fetch_assoc();
        $dailyCount = $row['count'];

        $limit = $tier['daily_request_limit'];
        $graceLimit = $limit * (1 + QUOTA_GRACE_PERCENT / 100);
        $hardLimit = $limit * (QUOTA_HARD_STOP_PERCENT / 100);

        if ($dailyCount >= $hardLimit) {
            return ['allowed' => false, 'message' => 'Daily request limit exceeded. Please upgrade your tier or use your own API key.'];
        } elseif ($dailyCount >= $graceLimit) {
            aiCentral_logMessage("User $userId approaching daily limit: $dailyCount / $limit", 'WARNING');
        }
    }

    // Check monthly request limit
    if ($tier['monthly_request_limit']) {
        $sql = "SELECT COUNT(*) as count FROM ai_usage_log
                WHERE user_id = ? AND program_id = ? AND YEAR(request_timestamp) = YEAR(CURDATE()) AND MONTH(request_timestamp) = MONTH(CURDATE()) AND status = 'success'";
        $result = aiCentral_executeQuery($conn, $sql, [$userId, $programId], 'ss');
        $row = $result->fetch_assoc();
        $monthlyCount = $row['count'];

        $limit = $tier['monthly_request_limit'];
        $hardLimit = $limit * (QUOTA_HARD_STOP_PERCENT / 100);

        if ($monthlyCount >= $hardLimit) {
            return ['allowed' => false, 'message' => 'Monthly request limit exceeded. Please upgrade your tier or use your own API key.'];
        }
    }

    // Check monthly spend limit (this user, this program)
    if ($tier['monthly_spend_limit_usd'] !== null && $tier['monthly_spend_limit_usd'] !== '') {
        $limit = (float)$tier['monthly_spend_limit_usd'];
        $hardLimit = $limit * (QUOTA_HARD_STOP_PERCENT / 100);
        if (ai_monthSpend($programId, $userId) >= $hardLimit) {
            return ['allowed' => false, 'message' => 'Monthly AI spending limit reached. Please upgrade your tier or use your own API key.'];
        }
    }

    return ['allowed' => true];
}

/**
 * Get available models for user
 */
function ai_getAvailableModels($userId, $programId) {
    $tier = ai_getUserTier($userId, $programId);
    if (!$tier) {
        return [];
    }

    return ai_getModelsForTier($tier['tier_id']);
}

/**
 * Test if an API key works
 */
function ai_testKey($provider, $model, $apiKey) {
    $keyManager = new KeyManager();
    return $keyManager->testKey($provider, $model, $apiKey);
}

/**
 * Generate embeddings via AI Central
 *
 * Routes embedding requests through the configured provider (OpenAI or Ollama).
 * Both providers use OpenAI-compatible /v1/embeddings API format.
 *
 * @param array $params [
 *   'user_id' => string (required),
 *   'program_id' => string (required),
 *   'feature_code' => string (required),
 *   'input' => string|array (required - text or array of texts to embed),
 *   'options' => array (optional: dimensions, run_id, metadata)
 * ]
 * @return array ['success' => bool, 'embeddings' => array, 'model' => model_code used, 'usage' => array, 'cost' => array, 'error' => string|null]
 */
function ai_generateEmbedding($params) {
    if (!isset($params['user_id']) || !isset($params['program_id']) || !isset($params['feature_code']) || !isset($params['input'])) {
        return ['success' => false, 'error' => 'Missing required parameters (user_id, program_id, feature_code, input)'];
    }

    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $input = $params['input'];
    $options = $params['options'] ?? [];

    aiCentral_logMessage("Embedding request from user: $userId, program: $programId, feature: $featureCode", 'INFO');

    try {
        // Get feature configuration
        $featureConfig = ai_getFeatureConfig($programId, $featureCode);
        if (!$featureConfig) {
            return ['success' => false, 'error' => 'Feature not found: ' . $featureCode];
        }

        // Check if program uses passthrough mode
        $programConfig = ai_getProgramConfig($programId);
        $isPassthrough = $programConfig && $programConfig['passthrough_mode'];

        // Determine model
        $modelCode = null;

        if ($isPassthrough) {
            if ($budgetError = ai_checkProgramBudget($programConfig)) {
                return ['success' => false, 'error' => $budgetError];
            }
            // Passthrough: use program's tier for model selection
            $tierId = $programConfig['passthrough_tier_id'];
            $conn = ai_getDBConnection();
            $sql = "SELECT * FROM ai_tiers WHERE tier_id = ?";
            $result = aiCentral_executeQuery($conn, $sql, [$tierId], 'i');
            $tier = $result ? $result->fetch_assoc() : null;
            $tierCode = $tier ? $tier['tier_code'] : 'free';
        } else {
            // Normal: use user's tier
            $tier = ai_getUserTier($userId, $programId);
            if (!$tier) {
                return ['success' => false, 'error' => 'No tier assigned to user'];
            }
            $tierCode = $tier['tier_code'];

            // Check quota
            $quotaCheck = ai_checkQuota($userId, $programId);
            if (!$quotaCheck['allowed']) {
                return ['success' => false, 'error' => $quotaCheck['message']];
            }
        }

        // Resolve model from feature config + tier
        $tierRow = !empty($tier['tier_id']) ? ai_getFeatureTierRow($featureConfig['feature_id'], $tier['tier_id']) : null;
        $modelProvider = $featureConfig['default_provider'] ?? null;
        $tierModelKey = "default_model_" . $tierCode;
        if (isset($featureConfig[$tierModelKey]) && !empty($featureConfig[$tierModelKey])) {
            $modelCode = $featureConfig[$tierModelKey];
            if (!empty($tierRow['provider_code'])) $modelProvider = $tierRow['provider_code'];
        } elseif (isset($featureConfig['default_model']) && !empty($featureConfig['default_model'])) {
            $modelCode = $featureConfig['default_model'];
        } else {
            return ['success' => false, 'error' => "No embedding model configured for feature '$featureCode' tier '$tierCode'"];
        }

        // Get model details
        $model = ai_getModelByCodeAndProvider($modelCode, $modelProvider);
        if (!$model) {
            return ['success' => false, 'error' => "Model '$modelCode' not found"];
        }

        // Get provider
        $provider = ai_getProviderById($model['provider_id']);
        if (!$provider) {
            return ['success' => false, 'error' => "Provider not found for model '$modelCode'"];
        }

        // Get API key
        $apiKey = null;
        $providerCode = $provider['provider_code'];

        if ($providerCode === 'openai') {
            $apiKey = OPENAI_API_KEY;
        } elseif ($providerCode === 'ollama') {
            $apiKey = 'ollama'; // Ollama uses "ollama" as dummy key for OpenAI-compat endpoint
        }

        if (!$apiKey) {
            return ['success' => false, 'error' => "No API key configured for provider '$providerCode'"];
        }

        // Make embedding request via AIProviderManager
        $manager = new AIProviderManager(
            $providerCode,
            $modelCode,
            $apiKey,
            $userId,
            $programId,
            $featureCode
        );

        return $manager->makeEmbeddingRequest($input, $options);

    } catch (Exception $e) {
        aiCentral_logMessage("Embedding request error: " . $e->getMessage(), 'ERROR');
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Make an audio transcription request: the OpenAI or Groq transcription API, or local whisper on this server
 * (provider local_whisper: local/whisper_transcribe.py, free; see AI_WHISPER_* in config.php).
 *
 * Uses AI Central for API key management and usage logging, same as
 * ai_makeRequest() does for chat completions. The model is the feature's
 * default_model on its default_provider; its price is ai_models.input_cost_per_million, which for
 * audio models holds USD per 1,000 minutes of audio (0 for local whisper).
 *
 * @param array $params Required keys: user_id, program_id, feature_code, audio_file_path
 *                      Optional: audio_mime (default 'audio/webm'), audio_filename, language (default 'en'; null = detect),
 *                      timeout (seconds, default 30, OpenAI only; long recordings need more),
 *                      prompt (words likely heard, so names come out spelled right; API providers)
 * @return array ['success' => bool, 'text' => string, 'cost' => array, 'error' => string|null]
 */
function ai_makeTranscriptionRequest($params) {
    if (!isset($params['user_id']) || !isset($params['program_id']) || !isset($params['feature_code']) || !isset($params['audio_file_path'])) {
        return ['success' => false, 'error' => 'Missing required parameters (user_id, program_id, feature_code, audio_file_path)'];
    }

    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $audioFilePath = $params['audio_file_path'];
    $audioMime = $params['audio_mime'] ?? 'audio/webm';
    $audioFilename = $params['audio_filename'] ?? 'recording.webm';
    $language = array_key_exists('language', $params) ? $params['language'] : 'en';
    $timeout = (int)($params['timeout'] ?? 30);
    $model = null;

    aiCentral_logMessage("Transcription request from user: $userId, program: $programId, feature: $featureCode", 'INFO');

    $startTime = microtime(true);

    try {
        $setup = ai_audioFeatureSetup($userId, $programId, $featureCode, true);
        if (!empty($setup['error'])) {
            return ['success' => false, 'error' => $setup['error']];
        }
        $model = $setup['model'];
        $modelCode = $model['model_code'];
        $apiKey = $setup['api_key'];

        if ($setup['provider_code'] === 'local_whisper') {
            $local = ai_localWhisperTranscribe($audioFilePath, $modelCode, $language);
            $responseTime = (int)((microtime(true) - $startTime) * 1000);
            $audioSize = filesize($audioFilePath) ?: 0;
            ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription', 'audio_size_bytes' => $audioSize, 'seconds' => $local['seconds']], 0, $responseTime, 'success', null);
            aiCentral_logMessage("Transcription success ($modelCode, local): " . strlen($local['text']) . " chars, user: $userId", 'INFO');
            return ['success' => true, 'text' => $local['text'], 'cost' => ['total_cost' => 0], 'responseTime' => $responseTime, 'error' => null];
        }

        // whisper models take a single 'language'; newer transcription models take a 'languages' list
        $fields = [
            'file' => new CURLFile($audioFilePath, $audioMime, $audioFilename),
            'model' => $modelCode
        ];
        if (!empty($params['prompt'])) $fields['prompt'] = (string)$params['prompt'];     // words likely heard (their spelling)
        if (strpos($modelCode, 'whisper') === 0) {
            if ($language) $fields['language'] = $language;
            $fields['response_format'] = 'verbose_json';   // adds 'duration': the audio length, for usage and limits
        } elseif ($language) {
            $fields['languages[]'] = $language;
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $setup['api_base'] . '/audio/transcriptions',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $fields,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey
            ]
        ]);

        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        $responseTime = (int)((microtime(true) - $startTime) * 1000);

        if ($curlError) {
            aiCentral_logMessage("Transcription cURL error ($modelCode): $curlError", 'ERROR');
            ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription'], 0, $responseTime, 'failed', "cURL error: $curlError");
            return ['success' => false, 'error' => 'Network error. Please try again.'];
        }

        if ($httpCode !== 200) {
            $errorData = json_decode($response, true);
            $errorMsg = $errorData['error']['message'] ?? 'Unknown API error';
            aiCentral_logMessage("Transcription API error ($modelCode, $httpCode): $errorMsg", 'ERROR');
            ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription'], 0, $responseTime, 'failed', "API error ($httpCode): $errorMsg");
            return ['success' => false, 'error' => 'Transcription service unavailable.'];
        }

        $result = json_decode($response, true);
        $transcribedText = $result['text'] ?? '';

        // Cost per minute from the model's price. Use the audio length the API reports;
        // otherwise estimate it from the file size (~16KB/sec for webm/opus).
        $audioSize = filesize($audioFilePath) ?: 0;
        $seconds = (float)($result['usage']['seconds'] ?? $result['duration'] ?? 0);
        if ($seconds <= 0) $seconds = max(1, $audioSize / 16000);
        $costPerMinute = (float)$model['input_cost_per_million'] / 1000;
        $estimatedCost = round(($seconds / 60) * $costPerMinute, 6);

        // Log success to AI Central
        ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription', 'audio_size_bytes' => $audioSize, 'seconds' => $seconds], $estimatedCost, $responseTime, 'success', null);

        aiCentral_logMessage("Transcription success ($modelCode): " . strlen($transcribedText) . " chars, cost ~\$$estimatedCost, user: $userId", 'INFO');

        return [
            'success' => true,
            'text' => $transcribedText,
            'cost' => ['total_cost' => $estimatedCost],
            'responseTime' => $responseTime,
            'error' => null
        ];

    } catch (Exception $e) {
        $responseTime = (int)((microtime(true) - $startTime) * 1000);
        aiCentral_logMessage("Transcription exception: " . $e->getMessage(), 'ERROR');
        ai_logAudioUsage($userId, $programId, $featureCode, $model, ['type' => 'transcription'], 0, $responseTime, 'failed', $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * Text to speech via the OpenAI speech API, with AI Central's key and usage log.
 * The model is the feature's default_model; its input_cost_per_million is USD per 1M characters.
 *
 * @param array $params Required keys: user_id, program_id, feature_code, text
 *                      Optional: voice (default 'alloy'), format (mp3|opus|aac|flac|wav|pcm, default 'mp3'),
 *                      instructions (how to speak; gpt-4o-mini-tts and later), metadata
 * @return array ['success' => bool, 'audio' => binary string, 'mime' => string, 'cost' => array, 'error' => string|null]
 */
function ai_makeSpeechRequest($params) {
    if (!isset($params['user_id']) || !isset($params['program_id']) || !isset($params['feature_code']) || !isset($params['text'])) {
        return ['success' => false, 'error' => 'Missing required parameters (user_id, program_id, feature_code, text)'];
    }

    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $text = (string)$params['text'];
    $format = $params['format'] ?? 'mp3';
    $model = null;
    $details = array_merge((array)($params['metadata'] ?? []), ['type' => 'speech', 'characters' => mb_strlen($text)]);

    aiCentral_logMessage("Speech request from user: $userId, program: $programId, feature: $featureCode", 'INFO');
    $startTime = microtime(true);

    try {
        $setup = ai_audioFeatureSetup($userId, $programId, $featureCode);
        if (!empty($setup['error'])) {
            return ['success' => false, 'error' => $setup['error']];
        }
        $model = $setup['model'];

        $body = ['model' => $model['model_code'], 'input' => $text, 'voice' => $params['voice'] ?? 'alloy', 'response_format' => $format];
        if (!empty($params['instructions'])) {
            $body['instructions'] = $params['instructions'];
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.openai.com/v1/audio/speech',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $setup['api_key'],
                'Content-Type: application/json'
            ]
        ]);
        $audio = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $mime = curl_getinfo($curl, CURLINFO_CONTENT_TYPE) ?: 'audio/mpeg';
        $curlError = curl_error($curl);
        curl_close($curl);

        $responseTime = (int)((microtime(true) - $startTime) * 1000);

        if ($curlError || $httpCode !== 200) {
            $errorData = $curlError ? null : json_decode($audio, true);
            $errorMsg = $curlError ? "cURL error: $curlError" : "API error ($httpCode): " . ($errorData['error']['message'] ?? 'Unknown API error');
            aiCentral_logMessage("Speech {$model['model_code']}: $errorMsg", 'ERROR');
            ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, 0, $responseTime, 'failed', $errorMsg);
            return ['success' => false, 'error' => 'Speech service unavailable.'];
        }

        $cost = round($details['characters'] * (float)$model['input_cost_per_million'] / 1000000, 6);
        ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, $cost, $responseTime, 'success', null);

        return ['success' => true, 'audio' => $audio, 'mime' => $mime, 'cost' => ['total_cost' => $cost], 'responseTime' => $responseTime, 'error' => null];

    } catch (Exception $e) {
        $responseTime = (int)((microtime(true) - $startTime) * 1000);
        aiCentral_logMessage("Speech exception: " . $e->getMessage(), 'ERROR');
        ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, 0, $responseTime, 'failed', $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * The model and key an audio feature (transcription, speech) runs on, after the quota check.
 * The model is the feature's default_model on its default_provider: OpenAI, or local_whisper (no key) when
 * $localOk (transcription only).
 *
 * @return array ['model' => ai_models row, 'provider_code' => string, 'api_key' => string|null] or ['error' => string]
 */
function ai_audioFeatureSetup($userId, $programId, $featureCode, $localOk = false) {
    $featureConfig = ai_getFeatureConfig($programId, $featureCode);
    if (!$featureConfig) {
        return ['error' => 'Feature not found: ' . $featureCode];
    }
    if (empty($featureConfig['default_model'])) {
        return ['error' => "Feature '$featureCode' has no audio model configured."];
    }
    $model = ai_getModelByCodeAndProvider($featureConfig['default_model'], $featureConfig['default_provider'] ?? null);
    if (!$model) {
        return ['error' => "Model '{$featureConfig['default_model']}' not found in database."];
    }

    $provider = ai_getProviderById($model['provider_id']);
    $providerCode = $provider['provider_code'] ?? '';
    if (isset(AI_LOCAL_MODELS[$providerCode]) && $localOk) {
        $apiKey = null;     // runs on this server
    } elseif ($providerCode === 'openai' || ($providerCode === 'groq' && $localOk)) {   // Groq: transcription only
        $apiKey = ai_systemApiKey($providerCode);
        if (empty($apiKey)) {
            return ['error' => ($provider['provider_name'] ?? $providerCode) . ' API key not configured'];
        }
    } else {
        return ['error' => "Audio is not available on provider '$providerCode'."];
    }

    // Check quota (normal mode) or the program's budget (passthrough)
    $programConfig = ai_getProgramConfig($programId);
    if (!$programConfig || !$programConfig['passthrough_mode']) {
        $quotaCheck = ai_checkQuota($userId, $programId);
        if (!$quotaCheck['allowed']) {
            return ['error' => $quotaCheck['message']];
        }
    } elseif ($budgetError = ai_checkProgramBudget($programConfig)) {
        return ['error' => $budgetError];
    }
    return ['model' => $model, 'provider_code' => $providerCode, 'api_key' => $apiKey, 'api_base' => ai_providerApiBase($provider)];
}

/**
 * The OpenAI-compatible base of a provider ("https://api.openai.com/v1"): its api_endpoint without a trailing
 * /chat/completions. Audio calls add /audio/transcriptions or /audio/speech.
 */
function ai_providerApiBase($provider) {
    $endpoint = rtrim((string)($provider['api_endpoint'] ?? ''), '/');
    return preg_replace('#/chat/completions$#', '', $endpoint);
}

/**
 * Run one of this server's local models for a feature (its provider is one of AI_LOCAL_MODELS: local_tts = text spoken in a copied voice, local_whisper = speech
 * to text with every word timed, local_voice = voice prints, local_face = faces and face prints). Same features, tiers
 * and usage log as every request; free. For long work the caller can watch a progress file (0-100).
 *
 * @param array $params user_id, program_id, feature_code, input (the file: audio, video or picture), options (the
 *   model's own, see its script in /ai/local), progress_file (optional), timeout (seconds: the job and everything it
 *   started are ended after this; none = no limit), background (true: it waits while a talk is open, ai_talkIsOpen)
 * @return array ['success' => bool, 'result' => the model's answer (array), 'seconds' => media length, 'model' => code, 'error' => string]
 */
function ai_runLocalModel($params) {
    foreach (['user_id', 'program_id', 'feature_code', 'input'] as $k) {
        if (empty($params[$k])) return ['success' => false, 'error' => "Missing $k"];
    }
    $start = microtime(true);
    $setup = ai_audioFeatureSetup($params['user_id'], $params['program_id'], $params['feature_code'], true);
    if (!empty($setup['error'])) return ['success' => false, 'error' => $setup['error']];
    $model = $setup['model'];
    $provider = $setup['provider_code'];
    if (!isset(AI_LOCAL_MODELS[$provider])) return ['success' => false, 'error' => "Feature '{$params['feature_code']}' is not a local model"];
    [$script, $modelsDir] = AI_LOCAL_MODELS[$provider];
    $python = AI_LOCAL_MODELS[$provider][2] ?? AI_WHISPER_PYTHON;      // a model with its own Python names it
    if ($python === '' || $modelsDir === '') return ['success' => false, 'error' => "Local model $provider is not configured (its Python, models folder)"];
    if (!is_file($params['input'])) return ['success' => false, 'error' => 'The input file is missing'];
    $optFile = tempnam(sys_get_temp_dir(), 'ail');
    $outFile = tempnam(sys_get_temp_dir(), 'ail');
    file_put_contents($optFile, json_encode((object)($params['options'] ?? []), JSON_UNESCAPED_SLASHES));
    // dictation gives the graphics card to this job, unless it is a small model that shares the card (AI_GPU_SHARED)
    $gpuJob = in_array($provider, AI_GPU_SHARED, true) ? '' : ai_gpuJobBegin(!empty($params['background']));
    $start = microtime(true);       // the time logged is the job's, not its wait for a talk
    try {
        $cmd = [$python, $script, $params['input'], $outFile, '--model', $model['model_code'], '--models-dir', $modelsDir, '--options', $optFile];
        if (!empty($params['progress_file'])) array_push($cmd, '--progress', $params['progress_file']);
        $run = procRun($cmd, isset($params['timeout']) ? (int)$params['timeout'] : null);
        $ms = (int)round((microtime(true) - $start) * 1000);
        $lines = fn($text) => array_values(array_filter(array_map('trim', preg_split('/\R/', (string)$text)), 'strlen'));
        $output = $lines($run['out']);
        $info = json_decode((string)end($output), true) ?: [];
        $result = json_decode((string)file_get_contents($outFile), true);
        if ($run['code'] !== 0 || !is_array($result)) {
            $error = match (true) {
                !$run['started'] => 'Local model could not start',
                $run['timed_out'] => "Local model stopped: it took more than {$params['timeout']} s",
                default => "Local model failed (exit {$run['code']}): " . implode(' ', array_slice(array_merge($output, $lines($run['err'])), -3)),
            };
            ai_logAudioUsage($params['user_id'], $params['program_id'], $params['feature_code'], $model, ['type' => $provider, 'input' => basename($params['input'])], 0, $ms, 'error', $error);
            return ['success' => false, 'error' => $error];
        }
        ai_logAudioUsage($params['user_id'], $params['program_id'], $params['feature_code'], $model,
                         ['type' => $provider, 'input' => basename($params['input']), 'seconds' => $info['seconds'] ?? null, 'count' => $info['count'] ?? null], 0, $ms, 'success', null);
        return ['success' => true, 'result' => $result, 'seconds' => (float)($info['seconds'] ?? 0), 'model' => $model['model_code'], 'error' => null];
    } finally {
        ai_gpuJobEnd($gpuJob);
        @unlink($optFile);
        @unlink($outFile);
    }
}

/** Whether something answers on this computer's $port (a local service is loaded). */
function ai_portListening(int $port): bool {
    $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.05);     // a loaded service answers in under 0.02 s; Windows takes 2 s to give up on a closed port
    if (!$s) return false;
    fclose($s);
    return true;
}

/** Ends the dictation service now (after the recording it is on), so something else can have the graphics card. */
function ai_dictationStop(): void {
    ai_localServiceStop(['local_dictation']);
}

/**
 * The graphics card is in use from now until ai_gpuJobEnd: a marker file in AI_GPU_JOBS_DIR, kept locked while this
 * process lives (Windows lets go of the lock when a process dies, so a job that crashed never counts). Returns the marker.
 * $besideDictation: a job dictation need not give way to (an Ollama model); only a talk waits for it.
 */
function ai_gpuClaim(bool $besideDictation = false): string {
    if (AI_GPU_JOBS_DIR === '') return '';
    if (!is_dir(AI_GPU_JOBS_DIR)) @mkdir(AI_GPU_JOBS_DIR, 0775, true);
    $marker = AI_GPU_JOBS_DIR . '/' . bin2hex(random_bytes(8)) . ($besideDictation ? '.beside' : '.job');
    if (!$file = @fopen($marker, 'x')) return '';
    flock($file, LOCK_EX);
    $GLOBALS['aiGpuClaims'][$marker] = $file;      // held open: closing it would let the lock go
    return $marker;
}

/**
 * ai_gpuClaim for background work, or null while a talk is open. It claims first and then looks, and a talk says it is
 * open first and then looks for claims (ai_talkReady), so the two never both think the card is free.
 */
function ai_gpuClaimBackground(bool $besideDictation = false): ?string {
    $marker = ai_gpuClaim($besideDictation);
    if (!ai_talkIsOpen()) return $marker;
    ai_gpuJobEnd($marker);
    return null;
}

/** A local model job starts: it claims the graphics card ($background: once no talk is open) and dictation gives way to it. Returns its marker. */
function ai_gpuJobBegin(bool $background = false): string {
    if ($background) while (($marker = ai_gpuClaimBackground()) === null) sleep(3);
    else $marker = ai_gpuClaim();
    ai_dictationStop();
    return $marker;
}

/** The words from the dictation service (local/dictation_service.py), or null when it is not loaded or did not answer. */
function ai_dictationLocal(string $audio, string $language, string $prompt, float $seconds): ?array {
    $port = AI_LOCAL_SERVICE_PORTS['local_dictation'];
    if (!ai_portListening($port)) return null;
    $curl = curl_init("http://127.0.0.1:$port/");
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                              CURLOPT_POSTFIELDS => json_encode(['audio' => $audio, 'language' => $language, 'prompt' => $prompt]),
                              CURLOPT_TIMEOUT => 60 + (int)($seconds / 5)]);
    $body = curl_exec($curl);
    $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    $out = $code === 200 ? json_decode((string)$body, true) : null;
    return is_array($out) && isset($out['text']) ? $out : null;
}

/** Starts the dictation service in the background (it loads in a few seconds; the caller does not wait). */
function ai_dictationStartService(): void {
    ai_localServiceStart('local_dictation');
}

/** Dictation loaded: started when it is off and waited for, up to $seconds. $onWait() is called about every second meanwhile. False when it did not load in time. */
function ai_dictationLoad(int $seconds, ?callable $onWait = null): bool {
    $port = AI_LOCAL_SERVICE_PORTS['local_dictation'];
    if (ai_portListening($port)) return true;
    ai_dictationStartService();
    for ($end = microtime(true) + $seconds; !ai_portListening($port); sleep(1)) {
        if ($onWait) $onWait();
        if (microtime(true) > $end) return false;
    }
    return true;
}

/**
 * Dictation (program AI_DICTATION_PROGRAM): a recording's words. On the dictation service when it is loaded (free);
 * else Groq (AI_DICTATION_GROQ_FEATURE, AI Central's key), and when nothing else has the graphics card (ai_gpuTaken)
 * the service is started meanwhile, so the next recordings are made here. Logged where it really ran.
 * $groqOnly: straight to Groq (a side-by-side test).
 * @return array ['success' => bool, 'text' => string, 'where' => 'local'|'groq', 'error' => string|null]
 */
function ai_dictationTranscribe(string $userId, string $audio, string $language, string $prompt, bool $groqOnly = false): array {
    $seconds = max(0, (filesize($audio) - 44) / 32000);      // a 16 kHz mono 16-bit wav; only for the wait
    $start = microtime(true);
    $local = $groqOnly ? null : ai_dictationLocal($audio, $language, $prompt, $seconds);
    if ($local !== null) {
        ai_logAudioUsage($userId, AI_DICTATION_PROGRAM, AI_DICTATION_LOCAL_FEATURE, ai_getModelByCodeAndProvider('large-v3', 'local_whisper'),
                         ['type' => 'transcription', 'seconds' => $local['seconds'] ?? null], 0, (int)round((microtime(true) - $start) * 1000), 'success', null);
        return ['success' => true, 'text' => (string)$local['text'], 'where' => 'local', 'error' => null];
    }
    if (!$groqOnly && !ai_gpuTaken()) ai_dictationStartService();      // the card is free: load it for the next recordings
    $r = ai_makeTranscriptionRequest(['user_id' => $userId, 'program_id' => AI_DICTATION_PROGRAM, 'feature_code' => AI_DICTATION_GROQ_FEATURE,
                                      'audio_file_path' => $audio, 'audio_mime' => 'audio/wav', 'audio_filename' => 'audio.wav',
                                      'language' => $language !== '' ? $language : null, 'prompt' => $prompt, 'timeout' => 30 + (int)($seconds / 10)]);
    return empty($r['success']) ? ['success' => false, 'text' => '', 'where' => 'groq', 'error' => $r['error'] ?? 'Transcription failed']
                                : ['success' => true, 'text' => trim((string)$r['text']), 'where' => 'groq', 'error' => null];
}

/** A job on the graphics card ended: its marker goes. */
function ai_gpuJobEnd(string $marker): void {
    if (!isset($GLOBALS['aiGpuClaims'][$marker])) return;
    fclose($GLOBALS['aiGpuClaims'][$marker]);
    unset($GLOBALS['aiGpuClaims'][$marker]);
    @unlink($marker);
}

/**
 * Whether something other than dictation has the graphics card: another local service is loaded, or a local model
 * job is running (ai_gpuJobRunning).
 */
function ai_gpuTaken(): bool {
    foreach (AI_LOCAL_SERVICE_PORTS as $provider => $port) {
        if ($provider !== 'local_dictation' && ai_portListening($port)) return true;
    }
    return ai_gpuJobRunning();
}

/** Whether a job is on the graphics card (a marker of ai_gpuClaim still locked; one its process left behind is removed). $all: also the ones that run beside dictation. */
function ai_gpuJobRunning(bool $all = false): bool {
    $running = false;
    foreach (AI_GPU_JOBS_DIR !== '' ? (glob(AI_GPU_JOBS_DIR . ($all ? '/*.{job,beside}' : '/*.job'), GLOB_BRACE) ?: []) : [] as $marker) {
        if (!$file = @fopen($marker, 'r')) continue;      // it just ended
        $left = flock($file, LOCK_SH | LOCK_NB) && fstat($file)['mtime'] < time() - 5;      // a new one is locked a moment after it is made
        fclose($file);
        if ($left) @unlink($marker);
        else $running = true;
    }
    return $running;
}

/**
 * Whether a talk is open (ai/includes/talk.php): background work waits for it, as the graphics card does not hold both
 * (owner 2026-12-21). Its marker <talk>.talk in AI_GPU_JOBS_DIR counts until AI_TALK_HOLD_SECONDS after it was last
 * touched (ai_talkHold); older ones are removed.
 */
function ai_talkIsOpen(): bool {
    clearstatcache();
    $open = false;
    foreach (AI_GPU_JOBS_DIR !== '' ? (glob(AI_GPU_JOBS_DIR . '/*.talk') ?: []) : [] as $marker) {
        if ((int)@filemtime($marker) > time() - AI_TALK_HOLD_SECONDS) $open = true;
        else @unlink($marker);
    }
    return $open;
}

/** Takes every Ollama model off the graphics card (each after the request it is on); the next request loads its model again. */
function ai_ollamaUnload(): void {
    require_once __DIR__ . '/processors/OllamaProcessor.php';
    $chat = (new OllamaProcessor())->getEndpoint('');
    $call = function (string $url, ?array $body = null): array {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        if ($body) curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($body)]);
        $out = json_decode((string)curl_exec($curl), true);
        curl_close($curl);
        return is_array($out) ? $out : [];
    };
    foreach ($call(dirname($chat) . '/ps')['models'] ?? [] as $m) $call($chat, ['model' => $m['name'], 'messages' => [], 'keep_alive' => 0]);
}

/** Whether a local model's files are on this server (its folder <models folder>/<model code>), e.g. before offering it. */
function ai_localModelInstalled(string $provider, string $modelCode): bool {
    if (!isset(AI_LOCAL_MODELS[$provider]) || AI_LOCAL_MODELS[$provider][1] === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $modelCode)) return false;
    return is_dir(AI_LOCAL_MODELS[$provider][1] . '/' . $modelCode);
}

/**
 * A local model that runs as an on-demand service (AI_LOCAL_SERVICES: the voice cloner, the feeling voice, sound effects): is it ready, and
 * start it ($start: a page about to use it, e.g. Say it as it opens). It ends by itself when unused (its script says
 * how long), so nothing holds the graphics card or memory between uses. The model's own script answers (--state / --start).
 * $keepDictation (the voice cloner only): starting it leaves dictation loaded beside it, as a talk needs both.
 * @return string 'ready', 'starting' or 'off' ('off' too when the provider has no service or is not configured)
 */
function ai_localService(string $provider, bool $start = false, bool $keepDictation = false): string {
    if (!in_array($provider, AI_LOCAL_SERVICES, true) || !isset(AI_LOCAL_MODELS[$provider])) return 'off';
    if (ai_portListening(AI_LOCAL_SERVICE_PORTS[$provider])) return 'ready';
    if ($start) return ai_localServiceStart($provider, $keepDictation) ? 'starting' : 'off';
    return ai_localServiceRun($provider, '--state') === 'starting' ? 'starting' : 'off';
}

/** The command of local service $provider's own script with $option (--state, --start, --stop); '' when it is not set up here. */
function ai_localServiceCommand(string $provider, string $option): string {
    [$script, $modelsDir] = AI_LOCAL_MODELS[$provider];
    $python = AI_LOCAL_MODELS[$provider][2] ?? AI_WHISPER_PYTHON;
    return $python === '' || $modelsDir === '' ? '' : escapeshellarg($python) . ' ' . escapeshellarg($script) . " $option --models-dir " . escapeshellarg($modelsDir);
}

/** Runs it and waits: the state it answers. */
function ai_localServiceRun(string $provider, string $option): string {
    $command = ai_localServiceCommand($provider, $option);
    if ($command === '') return 'off';
    exec($command . ' 2>&1', $out);
    return trim((string) end($out));
}

/** Starts local service $provider without waiting: what gives way to it may first have to finish loading. False when it is not set up here. */
function ai_localServiceStart(string $provider, bool $keepDictation = false): bool {
    $command = ai_localServiceCommand($provider, '--start' . ($keepDictation ? ' --keep-dictation' : ''));
    if ($command === '') return false;
    pclose(popen('start "" /B ' . $command . ' >NUL 2>&1', 'r'));
    return true;
}

/**
 * Ends the on-demand services now (each after the request it is on), so a heavy job can have the whole graphics card;
 * the next page or request that needs one starts it again. $providers: [] = all of AI_LOCAL_SERVICES.
 */
function ai_localServiceStop(array $providers = []): void {
    foreach ($providers ?: AI_LOCAL_SERVICES as $provider) {
        if (!isset(AI_LOCAL_SERVICE_PORTS[$provider], AI_LOCAL_MODELS[$provider])) continue;
        $state = ai_localServiceRun($provider, '--stop');
        if ($state !== 'off') aiCentral_logMessage("The service $provider did not stop: $state", 'ERROR');
    }
}

/**
 * Speech to text on this server (provider local_whisper): runs AI_WHISPER_SCRIPT with AI_WHISPER_PYTHON on the
 * audio file, with the model $modelCode from AI_WHISPER_MODELS_DIR; $language null = detected.
 * @return array ['text' => string, 'seconds' => float]; throws RuntimeException when it fails
 */
function ai_localWhisperTranscribe($audioFilePath, $modelCode, $language) {
    if (AI_WHISPER_PYTHON === '' || AI_WHISPER_MODELS_DIR === '') {
        throw new RuntimeException('Local whisper is not configured (AICORE_WHISPER_PYTHON, AICORE_WHISPER_MODELS_DIR)');
    }
    if (!is_file($audioFilePath)) {
        throw new RuntimeException('The audio file is missing');
    }
    $outFile = tempnam(sys_get_temp_dir(), 'aiw');
    if ($outFile === false) {
        throw new RuntimeException('Could not make a work file');
    }
    $gpuJob = ai_gpuJobBegin();     // dictation gives the graphics card to this job
    try {
        $cmd = escapeshellarg(AI_WHISPER_PYTHON) . ' ' . escapeshellarg(AI_WHISPER_SCRIPT) . ' ' . escapeshellarg($audioFilePath) . ' ' . escapeshellarg($outFile)
             . ' --model ' . escapeshellarg($modelCode) . ' --models-dir ' . escapeshellarg(AI_WHISPER_MODELS_DIR)
             . ($language ? ' --language ' . escapeshellarg($language) : '');
        exec($cmd . ' 2>&1', $output, $exitCode);
        if ($exitCode !== 0) {
            throw new RuntimeException("Local whisper failed (exit $exitCode): " . implode(' ', array_slice($output, -3)));
        }
        $info = json_decode((string)end($output), true);
        return ['text' => trim((string)file_get_contents($outFile)), 'seconds' => (float)($info['seconds'] ?? 0)];
    } finally {
        ai_gpuJobEnd($gpuJob);
        @unlink($outFile);
    }
}

/**
 * Log an audio request (transcription or speech) to ai_usage_log (ai_logUsageRow with no tokens).
 * $model is the ai_models row used (null when the request failed before a model was chosen);
 * $details goes to request_metadata (type, audio size, seconds, characters, ...).
 * @return int|null The new usage_id, or null when nothing was logged
 */
function ai_logAudioUsage($userId, $programId, $featureCode, $model, array $details, $cost, $responseTime, $status, $error) {
    return ai_logUsageRow($userId, $programId, $featureCode, $model, 0, 0, $details, $cost, 0, $responseTime, $status, $error);
}

/**
 * One row of ai_usage_log without prompt or response text (audio requests, and calls an outside client reports through
 * api/reportUsage.php). Simplified version of AIProviderManager::logUsage. key_type 'system'.
 * @return int|null The new usage_id, or null when nothing was logged
 */
function ai_logUsageRow($userId, $programId, $featureCode, $model, $inputTokens, $outputTokens, array $details, $inputCost, $outputCost, $responseTime, $status, $error) {
    if (!$model) {
        aiCentral_logMessage("AI request $status before a model was chosen: $error", 'ERROR');
        return null;
    }
    $conn = ai_getDBConnection();
    if (!$conn) return null;
    $usageId = null;

    try {
        $sql = "INSERT INTO ai_usage_log (
            user_id, program_id, feature_code, provider_id, model_id,
            key_type, input_tokens, output_tokens, thinking_tokens,
            input_cost_usd, output_cost_usd, thinking_cost_usd,
            response_time_ms, status, error_message, request_metadata
        ) VALUES (?, ?, ?, ?, ?,
            'system', ?, ?, 0,
            ?, ?, 0,
            ?, ?, ?, ?)";

        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $providerId = $model['provider_id'] ?? null;
            $modelId = $model['model_id'] ?? null;
            $inTok = (int)$inputTokens;
            $outTok = (int)$outputTokens;
            $inCost = (float)$inputCost;
            $outCost = (float)$outputCost;
            $ms = (int)$responseTime;
            $metadata = json_encode($details);
            $stmt->bind_param('sssiiiiddisss',
                $userId, $programId, $featureCode,
                $providerId, $modelId,
                $inTok, $outTok,
                $inCost, $outCost,
                $ms, $status, $error, $metadata
            );
            $stmt->execute();
            $usageId = $stmt->insert_id ?: null;
            $stmt->close();
        }
    } catch (Exception $e) {
        aiCentral_logMessage("Failed to log usage: " . $e->getMessage(), 'ERROR');
    }
    return $usageId;
}

/* ---------- Live (realtime) voice calls ----------
 *
 * How a caller uses them (the page never sees the OpenAI key):
 *   1. Server: $s = ai_makeRealtimeSession(['user_id' => ..., 'program_id' => ..., 'feature_code' => <a feature whose
 *      default_model is a realtime model>, 'instructions' => ..., 'voice' => ..., 'tools' => [...], ...]);
 *      Hand the page $s['key'], $s['url'], $s['model'], $s['prices'], $s['transcribe_per_min'], $s['max_minutes'],
 *      $s['usage_id'] (never anything else from AI Central).
 *   2. Page: connect over WebRTC to $s['url'] with the key (Authorization: Bearer <key>) within $s['expires_at'];
 *      add up the token counts from each response.done event (usage.input_token_details / output_token_details)
 *      per price part (audio_in, audio_cached, audio_out, text_in, text_cached, text_out) and the person's
 *      speaking seconds; the prices are for a running cost display only.
 *   3. Server, every so often and at the end: ai_reportRealtimeUsage(['user_id' => ..., 'program_id' => ...,
 *      'usage_id' => ..., 'counts' => [...], 'speech_seconds' => ..., 'call_seconds' => ...]).
 *      AI Central works out the cost itself from its own prices; it lands in ai_usage_log, so quotas,
 *      budgets and ai_monthSpend count it.
 */

/**
 * The prices of a model that is billed in several parts (realtime: audio in, cached audio in, audio out, text ...).
 * @return array [part_code => ['price' => USD per 1M tokens, 'is_output' => bool, 'is_cached' => bool]]
 */
function ai_getModelPriceParts($modelId) {
    $conn = ai_getDBConnection();
    $result = aiCentral_executeQuery($conn,
        "SELECT pp.part_code, pp.price_per_million, pp.is_output, pp.is_cached
           FROM ai_model_price_part pp
           LEFT JOIN admin_lookups l ON l.LOOKUP_NAME = 'ai_price_part' AND l.LOOKUP_VALUE = pp.part_code
          WHERE pp.model_id = ?
          ORDER BY l.LOOKUP_ORDER, pp.part_code", [$modelId], 'i');
    $parts = [];
    while ($result && ($row = $result->fetch_assoc())) {
        $parts[$row['part_code']] = ['price' => (float)$row['price_per_million'], 'is_output' => (bool)$row['is_output'], 'is_cached' => (bool)$row['is_cached']];
    }
    return $parts;
}

/**
 * Start a live voice call: mints a short-lived OpenAI realtime key with the session the caller describes,
 * after the feature's quota/budget check, and opens its ai_usage_log row (cost 0 until the page reports).
 *
 * @param array $params Required: user_id, program_id, feature_code (its default_model is the realtime model)
 *   Optional: instructions (string), voice, tools (realtime function tools), tool_choice,
 *             turn_detection (array, e.g. ['type' => 'semantic_vad', 'eagerness' => 'low']),
 *             noise_reduction ('near_field' | 'far_field' or an array), output_modalities (default ['audio']),
 *             transcription_feature (a feature of the program whose default_model transcribes what the person says)
 *               or transcription_model (a model code); transcription_language (default 'en'; null = detect),
 *             truncation (array), key_seconds (life of the key, default AI_REALTIME_KEY_SECONDS),
 *             max_minutes (longest call, at most AI_REALTIME_MAX_MINUTES), metadata (kept with the usage row)
 * @return array ['success' => true, 'key', 'expires_at', 'url', 'model', 'prices' => [part_code => USD per 1M],
 *                'transcribe_per_min', 'max_minutes', 'usage_id'] or ['success' => false, 'error' => string]
 */
function ai_makeRealtimeSession($params) {
    if (!isset($params['user_id']) || !isset($params['program_id']) || !isset($params['feature_code'])) {
        return ['success' => false, 'error' => 'Missing required parameters (user_id, program_id, feature_code)'];
    }
    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $featureCode = $params['feature_code'];
    $model = null;
    $details = ['type' => 'realtime'];

    aiCentral_logMessage("Realtime session request from user: $userId, program: $programId, feature: $featureCode", 'INFO');
    $startTime = microtime(true);

    try {
        $setup = ai_audioFeatureSetup($userId, $programId, $featureCode);
        if (!empty($setup['error'])) {
            return ['success' => false, 'error' => $setup['error']];
        }
        $model = $setup['model'];
        $parts = ai_getModelPriceParts($model['model_id']);
        if (!$parts) {
            return ['success' => false, 'error' => "Model '{$model['model_code']}' has no prices in ai_model_price_part."];
        }

        // What transcribes the person's words (optional): a feature's model, or a model code
        $transcribe = null;
        if (!empty($params['transcription_feature'])) {
            $tf = ai_getFeatureConfig($programId, $params['transcription_feature']);
            if (!$tf || empty($tf['default_model'])) {
                return ['success' => false, 'error' => 'Transcription feature not found or has no model: ' . $params['transcription_feature']];
            }
            $transcribe = ai_getModelByCodeAndProvider($tf['default_model'], $tf['default_provider'] ?? null);
        } elseif (!empty($params['transcription_model'])) {
            $transcribe = ai_getModelByCodeAndProvider($params['transcription_model'], 'openai');
        }
        if ((!empty($params['transcription_feature']) || !empty($params['transcription_model'])) && !$transcribe) {
            return ['success' => false, 'error' => 'Transcription model not found in database.'];
        }

        $keySeconds = (int)($params['key_seconds'] ?? AI_REALTIME_KEY_SECONDS);
        $keySeconds = max(10, min(7200, $keySeconds));
        $maxMinutes = (int)($params['max_minutes'] ?? AI_REALTIME_MAX_MINUTES);
        $maxMinutes = max(1, min(AI_REALTIME_MAX_MINUTES, $maxMinutes));

        $session = ['type' => 'realtime', 'model' => $model['model_code'], 'output_modalities' => $params['output_modalities'] ?? ['audio']];
        if (!empty($params['instructions'])) $session['instructions'] = (string)$params['instructions'];
        $audioIn = [];
        if ($transcribe) {
            $language = array_key_exists('transcription_language', $params) ? $params['transcription_language'] : 'en';
            $audioIn['transcription'] = ['model' => $transcribe['model_code']];
            if ($language) $audioIn['transcription']['language'] = $language;
        }
        if (!empty($params['turn_detection'])) $audioIn['turn_detection'] = $params['turn_detection'];
        if (!empty($params['noise_reduction'])) {
            $audioIn['noise_reduction'] = is_array($params['noise_reduction']) ? $params['noise_reduction'] : ['type' => $params['noise_reduction']];
        }
        if ($audioIn) $session['audio']['input'] = $audioIn;
        if (!empty($params['voice'])) $session['audio']['output'] = ['voice' => $params['voice']];
        if (!empty($params['tools'])) $session['tools'] = array_values($params['tools']);
        if (!empty($params['tool_choice'])) $session['tool_choice'] = $params['tool_choice'];
        if (!empty($params['truncation'])) $session['truncation'] = $params['truncation'];

        $body = ['expires_after' => ['anchor' => 'created_at', 'seconds' => $keySeconds], 'session' => $session];

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => 'https://api.openai.com/v1/realtime/client_secrets',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $setup['api_key'],
                'Content-Type: application/json'
            ]
        ]);
        $response = curl_exec($curl);
        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        $responseTime = (int)((microtime(true) - $startTime) * 1000);

        $result = $curlError ? null : json_decode((string)$response, true);
        if ($curlError || $httpCode !== 200 || empty($result['value'])) {
            $errorMsg = $curlError ? "cURL error: $curlError" : "API error ($httpCode): " . ($result['error']['message'] ?? 'no key in the answer');
            aiCentral_logMessage("Realtime session {$model['model_code']}: $errorMsg", 'ERROR');
            ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, 0, $responseTime, 'failed', $errorMsg);
            return ['success' => false, 'error' => 'Live voice is unavailable right now.'];
        }

        $transcribePerMin = $transcribe ? (float)$transcribe['input_cost_per_million'] / 1000 : 0.0;
        $details = array_merge((array)($params['metadata'] ?? []), [
            'type' => 'realtime',
            'transcription_model_id' => $transcribe ? (int)$transcribe['model_id'] : null,
            'max_minutes' => $maxMinutes,
            'counts' => array_fill_keys(array_keys($parts), 0),
            'speech_seconds' => 0,
            'call_seconds' => 0
        ]);
        // The call's own row; ai_reportRealtimeUsage fills in its cost
        $usageId = ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, 0, 0, 'success', null);
        if (!$usageId) {
            return ['success' => false, 'error' => 'Could not open the usage record for the call.'];
        }

        return [
            'success' => true,
            'key' => $result['value'],
            'expires_at' => $result['expires_at'] ?? null,
            'url' => AI_REALTIME_URL,
            'model' => $model['model_code'],
            'prices' => array_map(fn($p) => $p['price'], $parts),
            'transcribe_per_min' => $transcribePerMin,
            'max_minutes' => $maxMinutes,
            'usage_id' => $usageId,
            'error' => null
        ];
    } catch (Exception $e) {
        $responseTime = (int)((microtime(true) - $startTime) * 1000);
        aiCentral_logMessage("Realtime session exception: " . $e->getMessage(), 'ERROR');
        ai_logAudioUsage($userId, $programId, $featureCode, $model, $details, 0, $responseTime, 'failed', $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

/**
 * A live call's totals so far (during the call and at its end), as the page counts them. AI Central works out the
 * cost from its own prices (any cost the page sends is ignored); counts and seconds only ever go up; one call's
 * cost is capped at AI_REALTIME_SESSION_COST_MAX and its speaking time at its max minutes.
 *
 * @param array $params Required: user_id, program_id, usage_id (from ai_makeRealtimeSession)
 *   Optional: counts ([part_code => tokens], e.g. audio_in, audio_cached, audio_out, text_in, text_cached, text_out),
 *             speech_seconds (the person's speaking time, for the transcription), call_seconds (length of the call)
 * @return array ['success' => true, 'cost' => ['input_cost', 'output_cost', 'total_cost'], 'capped' => bool]
 *               or ['success' => false, 'error' => string]
 */
function ai_reportRealtimeUsage($params) {
    if (!isset($params['user_id']) || !isset($params['program_id']) || empty($params['usage_id'])) {
        return ['success' => false, 'error' => 'Missing required parameters (user_id, program_id, usage_id)'];
    }
    $userId = $params['user_id'];
    $programId = $params['program_id'];
    $usageId = (int)$params['usage_id'];
    $conn = ai_getDBConnection();

    $result = aiCentral_executeQuery($conn,
        "SELECT usage_id, model_id, input_cost_usd, output_cost_usd, request_metadata FROM ai_usage_log
          WHERE usage_id = ? AND user_id = ? AND program_id = ? AND status = 'success'", [$usageId, $userId, $programId], 'iss');
    $row = $result ? $result->fetch_assoc() : null;
    $meta = $row ? json_decode((string)$row['request_metadata'], true) : null;
    if (!$row || ($meta['type'] ?? '') !== 'realtime') {
        return ['success' => false, 'error' => 'Live call not found'];
    }

    $parts = ai_getModelPriceParts($row['model_id']);
    $maxSeconds = (int)($meta['max_minutes'] ?? AI_REALTIME_MAX_MINUTES) * 60;
    $sent = (array)($params['counts'] ?? []);

    // Counts and seconds only ever go up
    $counts = [];
    $inputTokens = 0;
    $outputTokens = 0;
    $cachedTokens = 0;
    $inputCost = 0.0;
    $outputCost = 0.0;
    foreach ($parts as $code => $p) {
        $n = max((int)($meta['counts'][$code] ?? 0), max(0, min(200000000, (int)($sent[$code] ?? 0))));   // keeps the token sums inside an INT
        $counts[$code] = $n;
        $cost = $n * $p['price'] / 1000000;
        if ($p['is_output']) {
            $outputTokens += $n;
            $outputCost += $cost;
        } else {
            $inputTokens += $n;
            $inputCost += $cost;
            if ($p['is_cached']) $cachedTokens += $n;
        }
    }
    $speechSeconds = max((float)($meta['speech_seconds'] ?? 0), min($maxSeconds, max(0, (float)($params['speech_seconds'] ?? 0))));
    $callSeconds = max((int)($meta['call_seconds'] ?? 0), min($maxSeconds, max(0, (int)($params['call_seconds'] ?? 0))));

    // Transcription of what the person said, at the transcription model's price per minute
    if (!empty($meta['transcription_model_id'])) {
        $tr = aiCentral_executeQuery($conn, "SELECT input_cost_per_million FROM ai_models WHERE model_id = ?", [(int)$meta['transcription_model_id']], 'i');
        $trRow = $tr ? $tr->fetch_assoc() : null;
        if ($trRow) $inputCost += ($speechSeconds / 60) * (float)$trRow['input_cost_per_million'] / 1000;
    }

    // Never above the cap for one call, never below what was already kept
    $capped = false;
    $total = $inputCost + $outputCost;
    if ($total > AI_REALTIME_SESSION_COST_MAX) {
        $scale = AI_REALTIME_SESSION_COST_MAX / $total;
        $inputCost *= $scale;
        $outputCost *= $scale;
        $capped = true;
        aiCentral_logMessage("Realtime call $usageId reported \$" . round($total, 4) . "; kept at the cap \$" . AI_REALTIME_SESSION_COST_MAX, 'WARNING');
    }
    $inputCost = round($inputCost, 6);
    $outputCost = round($outputCost, 6);
    if ($inputCost + $outputCost < (float)$row['input_cost_usd'] + (float)$row['output_cost_usd']) {
        $inputCost = (float)$row['input_cost_usd'];
        $outputCost = (float)$row['output_cost_usd'];
    }

    $meta['counts'] = $counts;
    $meta['speech_seconds'] = round($speechSeconds, 1);
    $meta['call_seconds'] = $callSeconds;
    if ($capped) $meta['capped'] = true;
    $metadata = json_encode($meta);
    $responseTime = $callSeconds * 1000;

    $stmt = $conn->prepare("UPDATE ai_usage_log SET input_tokens = ?, output_tokens = ?, cache_read_tokens = ?,
                                   input_cost_usd = ?, output_cost_usd = ?, response_time_ms = ?, request_metadata = ?
                             WHERE usage_id = ?");
    if (!$stmt) {
        return ['success' => false, 'error' => 'Could not save the call usage'];
    }
    $stmt->bind_param('iiiddisi', $inputTokens, $outputTokens, $cachedTokens, $inputCost, $outputCost, $responseTime, $metadata, $usageId);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        return ['success' => false, 'error' => 'Could not save the call usage'];
    }

    $totalCost = round($inputCost + $outputCost, 6);
    return ['success' => true, 'cost' => ['input_cost' => $inputCost, 'output_cost' => $outputCost, 'total_cost' => $totalCost], 'capped' => $capped, 'error' => null];
}


?>
