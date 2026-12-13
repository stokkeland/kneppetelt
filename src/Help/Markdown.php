<?php

declare(strict_types=1);

namespace Kneppetelt\Help;

/**
 * A small, safe Markdown renderer for the help pages in docs/help/.
 *
 * Supports headings, paragraphs, bullet and numbered lists (nested by
 * indentation), fenced code blocks, block quotes (notes), tables, horizontal
 * rules, and inline **bold**, *italic*, `code` and [links](target).
 * Images may only come from docs/help/img: ![description](img/name.svg).
 *
 * All text is HTML-escaped first, and raw HTML is never passed through. Links
 * may point to another help page (`sharing.md`, `sharing.md#limits`), an
 * anchor on the same page, or an https:// or mailto: address; anything else
 * is shown as plain text.
 */
final class Markdown
{
    /**
     * @param \Closure(string): string $pageUrl maps a help page name to its URL
     * @param \Closure(string): string|null $imageUrl maps an image file name (from docs/help/img) to its URL
     */
    public function __construct(private readonly \Closure $pageUrl, private readonly ?\Closure $imageUrl = null)
    {
    }

    public function render(string $markdown): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $html = '';
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];

            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Fenced code block.
            if (preg_match('/^\s*```/', $line) === 1) {
                $code = [];
                $i++;
                while ($i < $count && preg_match('/^\s*```/', $lines[$i]) !== 1) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++;
                $html .= '<pre><code>' . self::e(implode("\n", $code)) . "</code></pre>\n";
                continue;
            }

            // Heading.
            if (preg_match('/^(#{1,4})\s+(.+?)\s*#*$/', $line, $m) === 1) {
                $level = max(2, strlen($m[1]));
                $html .= sprintf("<h%d id=\"%s\">%s</h%d>\n", $level, self::slug($m[2]), $this->inline($m[2]), $level);
                $i++;
                continue;
            }

            // Horizontal rule.
            if (preg_match('/^\s*(-{3,}|\*{3,})\s*$/', $line) === 1) {
                $html .= "<hr>\n";
                $i++;
                continue;
            }

            // Block quote: shown as a note.
            if (str_starts_with(ltrim($line), '>')) {
                $quote = [];
                while ($i < $count && str_starts_with(ltrim($lines[$i]), '>')) {
                    $quote[] = preg_replace('/^\s*>\s?/', '', $lines[$i]);
                    $i++;
                }
                $html .= '<div class="help-note">' . $this->render(implode("\n", $quote)) . "</div>\n";
                continue;
            }

            // Table: a header row, then a |---| separator row.
            if (str_contains($line, '|') && $i + 1 < $count && preg_match('/^\s*\|?\s*:?-{3,}/', $lines[$i + 1]) === 1) {
                $html .= $this->table($lines, $i);
                continue;
            }

            // List.
            if (preg_match('/^(\s*)([-*]|\d+\.)\s+/', $line) === 1) {
                $html .= $this->list($lines, $i, self::indent($line));
                continue;
            }

            // Paragraph: until a blank line or another block starts.
            $text = [];
            while ($i < $count && trim($lines[$i]) !== '' && !self::startsBlock($lines[$i])) {
                $text[] = trim($lines[$i]);
                $i++;
            }
            $html .= '<p>' . $this->inline(implode(' ', $text)) . "</p>\n";
        }

        return $html;
    }

    /** @param list<string> $lines */
    private function list(array $lines, int &$i, int $indent): string
    {
        $count = count($lines);
        $ordered = preg_match('/^\s*\d+\./', $lines[$i]) === 1;
        $html = $ordered ? "<ol>\n" : "<ul>\n";
        $item = null;

        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '') {
                // A blank line ends the list unless the next line continues it.
                $next = $lines[$i + 1] ?? '';
                if (preg_match('/^(\s*)([-*]|\d+\.)\s+/', $next) === 1 && self::indent($next) >= $indent) {
                    $i++;
                    continue;
                }
                break;
            }
            $lineIndent = self::indent($line);
            if (preg_match('/^\s*([-*]|\d+\.)\s+(.*)$/', $line, $m) === 1) {
                if ($lineIndent > $indent && $item !== null) {
                    $item .= $this->list($lines, $i, $lineIndent);
                    continue;
                }
                if ($lineIndent < $indent || (preg_match('/^\d+\./', $m[1]) === 1) !== $ordered) {
                    // Back out of a nested list, or a bullet list turning into a numbered one.
                    break;
                }
                if ($item !== null) {
                    $html .= '<li>' . $item . "</li>\n";
                }
                $item = $this->inline($m[2]);
                $i++;
                continue;
            }
            if ($lineIndent > $indent && $item !== null) {
                // A wrapped line of the current item.
                $item .= ' ' . $this->inline(trim($line));
                $i++;
                continue;
            }
            break;
        }
        if ($item !== null) {
            $html .= '<li>' . $item . "</li>\n";
        }

        return $html . ($ordered ? "</ol>\n" : "</ul>\n");
    }

    /** @param list<string> $lines */
    private function table(array $lines, int &$i): string
    {
        $cells = static fn (string $row): array => array_map('trim', explode('|', trim(trim($row), '|')));
        $html = "<div class=\"table-wrap\"><table class=\"table\">\n<thead><tr>";
        foreach ($cells($lines[$i]) as $cell) {
            $html .= '<th>' . $this->inline($cell) . '</th>';
        }
        $html .= "</tr></thead>\n<tbody>\n";
        $i += 2;
        while ($i < count($lines) && str_contains($lines[$i], '|') && trim($lines[$i]) !== '') {
            $html .= '<tr>';
            foreach ($cells($lines[$i]) as $cell) {
                $html .= '<td>' . $this->inline($cell) . '</td>';
            }
            $html .= "</tr>\n";
            $i++;
        }

        return $html . "</tbody>\n</table></div>\n";
    }

    private function inline(string $text): string
    {
        // Code spans first, so their contents are not formatted.
        $codes = [];
        $text = (string) preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$codes): string {
            $codes[] = '<code>' . self::e($m[1]) . '</code>';

            return "\x00" . (count($codes) - 1) . "\x00";
        }, $text);

        $links = [];
        // Images first: ![description](img/name.svg), only from docs/help/img.
        $text = (string) preg_replace_callback('/!\[([^\]]*)\]\(img\/([a-z0-9-]+\.svg)\)/', function (array $m) use (&$links): string {
            $links[] = $this->imageUrl === null
                ? self::e($m[1])
                : '<img class="help-figure" src="' . self::e(($this->imageUrl)($m[2])) . '" alt="' . self::e($m[1]) . '">';

            return "\x01" . (count($links) - 1) . "\x01";
        }, $text);
        $text = (string) preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', function (array $m) use (&$links): string {
            $href = $this->href($m[2]);
            $label = $this->emphasis(self::e($m[1]));
            $links[] = $href === null
                ? $label
                : '<a href="' . self::e($href) . '"'
                    . (str_starts_with($href, 'https://') ? ' rel="noopener" target="_blank"' : '') . '>' . $label . '</a>';

            return "\x01" . (count($links) - 1) . "\x01";
        }, $text);

        $html = $this->emphasis(self::e($text));
        $html = (string) preg_replace_callback('/\x01(\d+)\x01/', static fn (array $m): string => $links[(int) $m[1]], $html);

        return (string) preg_replace_callback('/\x00(\d+)\x00/', static fn (array $m): string => $codes[(int) $m[1]], $html);
    }

    private function emphasis(string $escaped): string
    {
        $escaped = (string) preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $escaped);

        return (string) preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/', '<em>$1</em>', $escaped);
    }

    /** The URL for a Markdown link target, or null when it is not allowed. */
    private function href(string $target): ?string
    {
        if (str_starts_with($target, '#')) {
            return '#' . self::slug(substr($target, 1));
        }
        if (preg_match('#^(https://|mailto:)#i', $target) === 1) {
            return $target;
        }
        if (preg_match('/^([a-z0-9-]+)\.md(?:#([A-Za-z0-9_-]+))?$/', $target, $m) === 1) {
            return ($this->pageUrl)($m[1]) . (isset($m[2]) ? '#' . self::slug($m[2]) : '');
        }

        return null;
    }

    private static function startsBlock(string $line): bool
    {
        return preg_match('/^(\s*```|#{1,4}\s|\s*>|\s*([-*]|\d+\.)\s+|\s*(-{3,}|\*{3,})\s*$)/', $line) === 1;
    }

    private static function indent(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    public static function slug(string $text): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', strip_tags($text)), '-'));

        return $slug === '' ? 'section' : $slug;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
