/**
 * textFormat.js - written text (an AI answer, notes) shown formatted, safely: everything is escaped first, then only
 * paragraphs, "- " / "1. " lists (also right under a line), "# " headings and **bold** become HTML. One shared copy:
 * Memories (Mem.format / Mem.markdown: Ask, meeting notes) and the chat kit (/ai/chatbot/chatKit.js) use it; any site can load it.
 */
const TextFormat = {
    esc(s) { return String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]); },
    /** **bold** in text that is already escaped. */
    bold(s) { return s.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>'); },
    /** Text as HTML (escaped first): paragraphs, "- " and "1. " lists (also right under a line), **bold**. */
    format(text) {
        const item = /^\s*([-*•]|\d+\.)\s+/;
        let html = '', para = [], list = null;
        const flushPara = () => { if (para.length) html += `<p>${TextFormat.bold(para.join('<br>'))}</p>`; para = []; };
        const flushList = () => { if (list) html += `<${list.tag}>${list.items.map(i => `<li>${TextFormat.bold(i)}</li>`).join('')}</${list.tag}>`; list = null; };
        for (const line of TextFormat.esc(text || '').split('\n')) {
            if (item.test(line)) {
                flushPara();
                const tag = /^\s*\d+\./.test(line) ? 'ol' : 'ul';
                if (!list || list.tag !== tag) { flushList(); list = { tag, items: [] }; }
                list.items.push(line.replace(item, ''));
            } else if (line.trim() === '') { flushPara(); flushList(); }
            else { flushList(); para.push(line); }
        }
        flushPara(); flushList();
        return html;
    },
    /** Markdown notes as HTML: "# " headings (escaped, **bold**) and between them format(); nothing else is HTML. */
    markdown(text) {
        let html = '', block = [];
        const flush = () => { if (block.length) html += TextFormat.format(block.join('\n')); block = []; };
        for (const line of String(text || '').split('\n')) {
            const h = /^\s{0,3}(#{1,6})\s+(.*?)[\s#]*$/.exec(line);
            if (!h) { block.push(line); continue; }
            flush();
            html += `<div class="md-h">${TextFormat.bold(TextFormat.esc(h[2]))}</div>`;
        }
        flush();
        return html;
    },
};
