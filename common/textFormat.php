<?php
/**
 * textFormat.php - the tags a page needs to show written text formatted with TextFormat (/ai/common/textFormat.js): the two
 * standard libraries it stands on (marked: Markdown to HTML; DOMPurify: removes anything that could run), pinned to one
 * version, then textFormat.css and textFormat.js (each with its file time, so a change reaches the browser).
 */

const TEXTFORMAT_LIBS = [   // address => its integrity hash (the browser refuses a file that was changed)
    'https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js' => 'sha384-/TQbtLCAerC3jgaim+N78RZSDYV7ryeoBCVqTuzRrFec2akfBkHS7ACQ3PQhvMVi',
    'https://cdn.jsdelivr.net/npm/dompurify@3.1.6/dist/purify.min.js' => 'sha384-+VfUPEb0PdtChMwmBcBmykRMDd+v6D/oFmB3rZM/puCMDYcIvF968OimRh4KQY9a',
];

function textFormatTags(): string {
    $v = fn(string $file) => '/ai/common/' . $file . '?v=' . (@filemtime(__DIR__ . '/' . $file) ?: 0);
    return implode("\n", array_merge(
        array_map(fn($src, $hash) => '<script src="' . $src . '" integrity="' . $hash . '" crossorigin="anonymous"></script>', array_keys(TEXTFORMAT_LIBS), TEXTFORMAT_LIBS),
        ['<link rel="stylesheet" href="' . $v('textFormat.css') . '">', '<script src="' . $v('textFormat.js') . '"></script>']
    )) . "\n";
}
