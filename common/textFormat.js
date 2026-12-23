/**
 * textFormat.js - written text (an AI answer, notes) shown formatted, safely, the standard way: marked turns Markdown into HTML
 * (headings, lists, tables, code blocks, quotes, bold, italic, struck, `code`, links) and DOMPurify removes anything that could
 * run. HTML written in the text is shown as text, never used as HTML; a picture shows only its words. A web link opens in a
 * new tab; a link to anything but http(s) (a file on disk, a page name) shows only its words. One shared copy: Memories (Mem.format / Mem.markdown: Ask, meeting notes),
 * Meet, Me's History and the chat kit (/ai/chatbot/chatKit.js) use it. A page loads it with textFormatTags()
 * (/ai/common/textFormat.php): marked, DOMPurify, this file and textFormat.css (how code blocks, tables and quotes look).
 */
const TextFormat = (() => {
    const esc = s => String(s ?? '').replace(/\u0000/g, '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const plain = text => esc(text).split(/\n{2,}/).map(p => p.trim() ? '<p>' + p.replace(/\n/g, '<br>') + '</p>' : '').join('');
    if (typeof marked === 'undefined' || typeof DOMPurify === 'undefined') {     // the libraries did not load: the text as plain paragraphs
        return { esc, bold: esc, markdown: plain, format: plain };
    }
    const md = new marked.Marked({ gfm: true, breaks: true });           // breaks: a line break in the text is a line break on screen
    md.use({ renderer: {
        html: (html, block) => /^<br\s*\/?>$/i.test(html.trim()) ? '<br>'                  // <br> (ChatGPT's line break in a table cell)
            : block ? plain(html.trim()) : esc(html),   // other HTML in the text is shown as written
        image: (href, title, text) => text,                                // a picture's words only (marked escaped them): nothing is fetched
        code: (code, info, escaped) => `<pre class="md-pre">${escaped ? code : esc(code)}</pre>`,
        blockquote: quote => `<blockquote class="md-q">${quote}</blockquote>`,
        heading: text => `<div class="md-h">${text}</div>`,
        table: (header, body) => `<table class="md-t"><thead>${header}</thead><tbody>${body}</tbody></table>`,
        link: (href, title, text) => /^https?:\/\//i.test(href || '') ? false : text,   // a web link as marked makes it; any other link: its words
    } });
    const clean = html => {                                                // safe HTML; every link opens in a new tab
        const box = document.createElement('div');
        box.append(DOMPurify.sanitize(html, { RETURN_DOM_FRAGMENT: true }));
        box.querySelectorAll('a[href]').forEach(a => { a.target = '_blank'; a.rel = 'noopener'; });
        return box.innerHTML;
    };
    const markdown = text => clean(md.parse(String(text ?? '')));
    return {
        esc,
        /** One line's **bold**, *italic*, ~~struck~~, `code` and links (plain text in, not escaped). */
        bold: s => clean(md.parseInline(String(s ?? ''))),
        /** Markdown as HTML. */
        markdown,
        /** The same as markdown (the name older callers use). */
        format: markdown,
    };
})();
