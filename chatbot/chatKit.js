/**
 * Chat kit (browser side): one chat window any page can use, in the layout it needs, streaming the answer as it is
 * written. Pair it with /ai/includes/chatKit.php on the server. Works on every site (every site links /ai):
 *
 *   <link rel="stylesheet" href="/ai/chatbot/chatKit.css">
 *   <?= textFormatTags() ?> (/ai/common/textFormat.php: marked, DOMPurify, textFormat.css and .js)   (optional: answers shown formatted: bold, lists, tables, code)
 *   <script src="/ai/chatbot/chatKit.js"></script>
 *   const chat = ChatKit.create({ endpoint: '/myapp/api.php?action=ask', layout: 'side', title: 'Ask me' });
 *   chat.ask('Hello');
 *
 * Layouts: 'side' (a panel on the right; the whole screen on a phone), 'popup' (a window in the middle, over the page),
 * 'floating' (a small window in the corner, opened by a round button), 'inline' (inside `mount`, part of the page).
 * Each app gives it its own look by setting the --ck-* colors and fonts (chatKit.css) on its page.
 *
 * The endpoint gets a POST with JSON { q, history: [{q, a}, ...], ...body() } and answers with text/event-stream:
 *   delta {t}     the next piece of the answer          replace {t}  the whole answer at once (instead of what came)
 *   status {t}    what it is doing (shown while waiting) limit        the day's questions are used up
 *   done {...}    finished (the data goes to onDone)     error {message}
 * Anything else goes to onEvent(event, data, bubble), so an app can add its own (cards, sources).
 */
(function () {
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const plain = t => `<p>${esc(t).replace(/\n+/g, '</p><p>')}</p>`;
    const SEND = '<svg viewBox="0 0 16 16" width="17" height="17" aria-hidden="true"><path fill="currentColor" d="M8 1.5a.75.75 0 0 1 .53.22l5 5a.75.75 0 1 1-1.06 1.06L8.75 4.06v9.69a.75.75 0 0 1-1.5 0V4.06L3.53 7.78a.75.75 0 0 1-1.06-1.06l5-5A.75.75 0 0 1 8 1.5z"/></svg>';
    const CHAT = '<svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><path fill="currentColor" d="M2.68 11.9a1 1 0 0 1 .1.66l-.47 1.95 2.06-.5a1 1 0 0 1 .62.06A6.9 6.9 0 0 0 8 14.5c3.6 0 6.5-2.66 6.5-5.75S11.6 3 8 3 1.5 5.66 1.5 8.75c0 1.17.42 2.27 1.18 3.15zM.9 15.6l.8-3.27A6.2 6.2 0 0 1 0 8.75C0 4.8 3.58 1.5 8 1.5s8 3.3 8 7.25S12.42 16 8 16a8.3 8.3 0 0 1-3.3-.67L1.5 16.1a.5.5 0 0 1-.6-.5z"/></svg>';

    /**
     * A chat. Options:
     *   endpoint     where questions go (required)            headers   extra request headers ({ 'X-My-App': '1' })
     *   body()       extra fields for each request            layout    'side' | 'popup' | 'floating' | 'inline'
     *   mount        the element an 'inline' chat goes in     title     the header text
     *   placeholder  the input's hint                         actions   HTML for buttons in the header (beside the close)
     *   launcher     { label } a button that opens the chat again once it has messages ('floating': always shown)
     *   format(t)    answer text to HTML (default TextFormat.format when loaded, else plain paragraphs)
     *   fallback     the text shown when no answer comes      limitHtml HTML shown when the day's questions are used up
     *   historyTurns how many earlier questions and answers go with each one (default 6)
     *   onDone(data, bubble), onEvent(event, data, bubble), onOpen(), onClose()
 * Returns { ask(text), open(), close(), thread(key), setTitle(t), setPlaceholder(t), isOpen(), busy(), messages(), el, input }.
     */
    function create(o) {
        const layout = o.layout || 'side';
        const fmt = o.format || (typeof TextFormat !== 'undefined' ? t => TextFormat.format(t) : plain);
        const threads = {}; let key = 'main', busy = false, limited = false;
        const list = () => (threads[key] = threads[key] || []);

        const win = document.createElement(layout === 'inline' ? 'section' : 'aside');
        win.className = 'ck ck-' + layout;
        win.setAttribute('aria-label', o.title || 'Chat');
        win.innerHTML = `<div class="ck-head"><b class="ck-title"></b>${o.actions || ''}${layout === 'inline' ? '' : '<button type="button" class="ck-x" aria-label="Close" title="Close">×</button>'}</div>
            <div class="ck-body" aria-live="polite"></div>
            <div class="ck-in"><textarea rows="1" aria-label="Your question"></textarea><button type="button" class="ck-go" aria-label="Send">${SEND}</button></div>`;
        const $ = s => win.querySelector(s), body = $('.ck-body'), input = $('textarea');
        let shell = win;
        if (layout === 'popup') { shell = document.createElement('div'); shell.className = 'ck-overlay'; shell.appendChild(win); shell.addEventListener('click', e => { if (e.target === shell) close(); }); }
        if (layout === 'inline') (o.mount || document.body).appendChild(win); else { shell.hidden = true; document.body.appendChild(shell); }
        let launch = null;
        if (layout !== 'inline' && (o.launcher || layout === 'floating')) {
            launch = document.createElement('button');
            launch.type = 'button'; launch.className = 'ck-launch' + (layout === 'floating' ? ' ck-launch-round' : '');
            launch.innerHTML = CHAT + (o.launcher && o.launcher.label ? `<span>${esc(o.launcher.label)}</span>` : '');
            launch.setAttribute('aria-label', (o.launcher && o.launcher.label) || o.title || 'Chat');
            launch.hidden = layout !== 'floating';
            launch.addEventListener('click', () => { open(); input.focus(); });
            document.body.appendChild(launch);
        }
        const setTitle = t => { $('.ck-title').textContent = t || ''; win.setAttribute('aria-label', t || 'Chat'); };
        setTitle(o.title); input.placeholder = o.placeholder || '';

        const isOpen = () => layout === 'inline' || !shell.hidden;
        function open() {
            if (layout === 'inline') return;
            shell.hidden = false; if (launch) launch.hidden = true;
            document.body.classList.add('ck-open', 'ck-' + layout + '-open');
            if (o.onOpen) o.onOpen();
        }
        function close() {
            if (layout === 'inline') return;
            shell.hidden = true;
            document.body.classList.remove('ck-open', 'ck-' + layout + '-open');
            if (launch) launch.hidden = layout !== 'floating' && !list().length;
            if (o.onClose) o.onClose();
        }
        if ($('.ck-x')) $('.ck-x').addEventListener('click', close);
        document.addEventListener('keydown', e => { if (e.key === 'Escape' && layout === 'popup' && isOpen()) close(); });

        const bubble = (who, html) => { const d = document.createElement('div'); d.className = 'ck-msg ck-' + who; d.innerHTML = html; body.appendChild(d); body.scrollTop = body.scrollHeight; return d; };
        const echo = plain;   // the whole question, as written
        function draw() { body.innerHTML = ''; list().forEach(c => { bubble('me', echo(c.q)); bubble('bot', fmt(c.a)); }); }
        /** Switch to another conversation (each keeps its own questions and answers), drawn again. */
        function thread(k) { key = k; draw(); if (!list().length) close(); else if (launch && !isOpen()) launch.hidden = false; }

        async function ask(text) {
            const q = String(text || '').trim();
            if (!q || busy) return false;
            open();
            if (limited) { bubble('bot', o.limitHtml || ''); return false; }
            busy = true; input.value = ''; input.style.height = '';
            bubble('me', echo(q));
            const box = bubble('bot', '<div class="ck-typing"><i></i><i></i><i></i></div>');
            const show = t => { box.innerHTML = fmt(t); body.scrollTop = body.scrollHeight; };
            const hist = list().slice(-(o.historyTurns || 6));
            let a = '', end = null, doneData = null;
            try {
                const r = await fetch(o.endpoint, { method: 'POST', credentials: 'same-origin', headers: Object.assign({ 'Content-Type': 'application/json' }, o.headers || {}),
                                                    body: JSON.stringify(Object.assign({ q, history: hist }, o.body ? o.body() : {})) });
                if (!r.ok || !r.body) throw new Error('No answer');
                const reader = r.body.getReader(), dec = new TextDecoder();
                let buf = '';
                for (;;) {
                    const { value, done } = await reader.read();
                    if (done) break;
                    buf += dec.decode(value, { stream: true });
                    let cut;
                    while ((cut = buf.indexOf('\n\n')) >= 0) {
                        const chunk = buf.slice(0, cut); buf = buf.slice(cut + 2);
                        const ev = /^event: ([\w-]+)/m.exec(chunk)?.[1], data = /^data: (.*)$/m.exec(chunk)?.[1];
                        if (!ev || data === undefined) continue;
                        const d = JSON.parse(data);
                        if (ev === 'delta') { a += d.t; show(a); }
                        else if (ev === 'replace') { a = d.t; show(a); }
                        else if (ev === 'status') { if (!a) box.innerHTML = `<div class="ck-status"><div class="ck-typing"><i></i><i></i><i></i></div><span>${esc(d.t)}</span></div>`; }
                        else if (ev === 'done' || ev === 'limit' || ev === 'error') { end = ev; doneData = d; }
                        else if (o.onEvent) o.onEvent(ev, d, box);
                    }
                }
            } catch (e) { end = 'error'; }
            busy = false;
            if (end === 'limit') { limited = true; box.innerHTML = o.limitHtml || ''; return false; }
            if (end !== 'done' || !a) { a = o.fallback || 'Sorry, there is no answer right now. Please try again.'; show(a); }
            list().push({ q, a });
            if (end === 'done' && o.onDone) o.onDone(doneData, box);
            if (isOpen()) input.focus();
            return true;
        }

        const send = () => ask(input.value);
        $('.ck-go').addEventListener('click', send);
        input.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); send(); } });
        input.addEventListener('input', () => { input.style.height = 'auto'; input.style.height = Math.min(input.scrollHeight, 160) + 'px'; input.style.overflowY = input.scrollHeight > 160 ? 'auto' : 'hidden'; });

        return { ask, open, close, thread, setTitle, isOpen, busy: () => busy, el: win, input, setPlaceholder: t => { input.placeholder = t || ''; }, messages: () => list().slice() };
    }
    window.ChatKit = { create };
})();
