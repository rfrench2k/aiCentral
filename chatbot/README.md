# Chat kit

The shared parts of every chat, so an app writes only what is its own: its data, who may see what, its rules and its look. It works on every site (each site links `/ai`). Used by: Meet.

## The standard way

1. **Prepare** (a daily job, or when the data changes): cut the app's text into pieces with `chatKit_chunk()`, give each a meaning fingerprint with `chatKit_embed()`, and store them in the app's **own** table (pgvector `embedding` column plus a generated `tsvector` column for words). The kit never stores an app's data.
2. **Search** each question with `chatKit_hybrid()`: the pieces nearest in meaning plus the pieces that share its words, merged by rank (reciprocal rank fusion). The app runs the two queries on its own table, so its privacy rules (who may see what) stay in the app. `chatKit_fill()` keeps the best pieces that fit a budget, and `chatKit_facts()` turns them into one block for the prompt.
3. **Answer** with one streamed reply: `chatKit_sseStart()` plus `chatKit_stream()`. A reply that starts with `[[` (such as `[[handoff]]`) is an instruction to the app and is never shown. `chatKit_history()` turns the earlier questions and answers into the model's history; `chatKit_json()` handles a follow-up JSON call, such as a check.

## Server: `/ai/includes/chatKit.php`

```
require_once $_SERVER['DOCUMENT_ROOT'] . '/ai/includes/chatKit.php';
$send = chatKit_sseStart();
$r = chatKit_stream(['user_id' => $u, 'program_id' => 'MYAPP', 'feature_code' => 'my_answer', 'prompt' => $q,
                     'options' => ['system' => $system, 'history' => chatKit_history($in['history'], 6)]],
                    fn($type, $t) => $send($type, ['t' => $t]));
$send('done', ['answer' => $r['text']]);
```

The endpoint needs no output buffering (IIS: `responseBufferLimit="0"` for that file in web.config).

## Browser: `/ai/chatbot/chatKit.js` + `chatKit.css`

```
<link rel="stylesheet" href="/ai/chatbot/chatKit.css">
<?= textFormatTags() ?> (from /ai/common/textFormat.php: marked, DOMPurify, textFormat.css and textFormat.js)   (answers shown formatted: bold, lists, tables, code)
<script src="/ai/chatbot/chatKit.js"></script>
const chat = ChatKit.create({ endpoint: '/myapp/api.php?action=ask', layout: 'side', title: 'Ask me' });
chat.ask('Hello');
```

- **Layouts:** `side` (a panel on the right; the page can make room with `body.ck-side-open`), `popup` (a window in the middle), `floating` (a round button in the corner opens a small window), `inline` (inside the page, in `mount`). On a phone, side, popup and floating take the whole screen.
- **Its look:** set `--ck-accent-app`, `--ck-surface-app`, `--ck-bg-app`, `--ck-fg-app`, `--ck-muted-app`, `--ck-line-app`, `--ck-edge-app`, `--ck-font-app`, `--ck-title-font-app`, `--ck-width-app` (and `--ck-height-app` for inline) on the page.
- **Options:** `headers`, `body()` (extra request fields), `placeholder`, `actions` (header buttons), `launcher: {label}` (a button that opens it again), `format(t)`, `fallback`, `limitHtml`, `historyTurns`, `onDone(data, bubble)`, `onEvent(event, data, bubble)` (an app's own events, such as cards or sources), `onOpen()`, `onClose()`.
- **Several conversations:** `chat.thread(key)` switches between them (Meet keeps one per side).
- **Events the endpoint sends:** `delta {t}`, `replace {t}`, `status {t}`, `limit`, `done {...}`, `error {message}`, plus any of the app's own.

---

# Universal Chatbot (older, not used by any app yet)

A reusable chatbot component for any app integrating with AI Central. All AI calls go through `ai_makeRequest()`, so usage is logged, costs tracked, tier/quota rules enforced, and user-supplied API keys honored automatically.

## Files

- `aicentral_chatbotCode.php` — backend API
- `aicentral_chatbotHTML.php` — HTML component to include in your page
- `aicentral_chatbot.js` — frontend JavaScript
- `aicentral_chatbot.css` — styles (sidebar and floating layouts)

## Backend API

`POST /ai/chatbot/aicentral_chatbotCode.php` with an `action` field. Authentication is session-based via the central `/auth/` module; the user id and program id come from the session, not from request parameters.

Actions:

- `getConversations` — list the user's conversations
- `createConversation` — start a new conversation
- `getMessages` — load conversation history
- `sendMessage` — send a message and get the AI response
- `renameConversation` — change a conversation title
- `deleteConversation` — archive a conversation

A `sendMessage` response includes the AI reply, the new `message_id`, token usage, and per-call cost.

## Integration

Register a chat type for your program:

```sql
INSERT INTO chat_types (
    program_id, chat_type_code, chat_type_name,
    system_prompt, default_provider, default_model,
    chatbot_style, max_history_messages
) VALUES (
    'MYAPP', 'general_assistant', 'General Assistant',
    'You are a helpful assistant.',
    'claude', 'claude-sonnet-4-5-20250929',
    'sidebar', 20
);
```

Include the component on the page:

```php
<?php include $_SERVER['DOCUMENT_ROOT'] . '/ai/chatbot/aicentral_chatbotHTML.php'; ?>
```

Initialize it:

```javascript
aiCentral_initChatbot({
    programId: 'MYAPP',
    chatTypeCode: 'general_assistant',
    userId: userId,
    style: 'sidebar',
    pageContext: 'My Page',
    pageData: { item_id: 123 }
});
```

`pageContext` and `pageData` are passed to the model as part of the system prompt so the assistant knows what the user is looking at.

## Database

Conversations and messages live in the `aicore` database:

- `chat_types` — chat type definitions per program (system prompt, default model, style)
- `chat_conversations` — one row per conversation
- `chat_messages` — one row per message, linked to `ai_usage_log` for cost/usage

See `schema.sql` at the repo root for the full table definitions.
