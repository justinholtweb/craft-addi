<?php

declare(strict_types=1);

namespace justinholtweb\addi\helpers;

/**
 * String surgery on finished HTML.
 *
 * Not a DOM parser, on purpose: loading a whole page into `DOMDocument` and serialising it back
 * rewrites markup the site never asked to change (self-closing tags, attribute quoting, entities,
 * anything HTML5 that libxml does not know). Addi only ever needs to find *one* element and count
 * closing tags inside it, which a careful scan does without touching a byte it does not insert.
 *
 * The selector language is deliberately tiny: `tag`, `#id`, `.class`, `tag.class`, `[attr]`.
 */
class HtmlSplicer
{
    /**
     * The inner range of the first element matching a selector, outside `<head>`.
     *
     * @return array{0: int, 1: int}|null [start of inner HTML, start of the closing tag]
     */
    public static function findContainer(string $html, string $selector): ?array
    {
        $pattern = self::openTagPattern($selector);

        if ($pattern === null) {
            return null;
        }

        $offset = 0;
        $headEnd = stripos($html, '</head>');

        if ($headEnd !== false) {
            $offset = $headEnd;
        }

        if (!preg_match($pattern, $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
            return null;
        }

        $tag = strtolower($match[1][0]);
        $innerStart = $match[0][1] + strlen($match[0][0]);
        $close = self::matchingClose($html, $tag, $innerStart);

        return $close === null ? null : [$innerStart, $close];
    }

    /**
     * A regex for the opening tag a selector names. Group 1 is the tag name.
     */
    public static function openTagPattern(string $selector): ?string
    {
        $selector = trim($selector);

        if (preg_match('/^([a-zA-Z][a-zA-Z0-9-]*)$/', $selector, $m)) {
            return '/<(' . preg_quote($m[1], '/') . ')(?=[\s>\/])[^>]*>/i';
        }

        if (preg_match('/^([a-zA-Z][a-zA-Z0-9-]*)?\.([a-zA-Z_][\w-]*)$/', $selector, $m)) {
            $tag = $m[1] !== '' ? preg_quote($m[1], '/') : '[a-zA-Z][a-zA-Z0-9-]*';

            return '/<(' . $tag . ')\s[^>]*(?<![\w-])class\s*=\s*(["\'])(?:[^"\']*\s)?' . preg_quote($m[2], '/') . '(?:\s[^"\']*)?\2[^>]*>/i';
        }

        if (preg_match('/^#([a-zA-Z_][\w-]*)$/', $selector, $m)) {
            return '/<([a-zA-Z][a-zA-Z0-9-]*)\s[^>]*(?<![\w-])id\s*=\s*(["\']?)' . preg_quote($m[1], '/') . '\2(?=[\s>\/])[^>]*>/i';
        }

        if (preg_match('/^\[([a-zA-Z_][\w-]*)\]$/', $selector, $m)) {
            return '/<([a-zA-Z][a-zA-Z0-9-]*)\s(?:[^>]*\s)?' . preg_quote($m[1], '/') . '(?=[\s=>\/])[^>]*>/i';
        }

        return null;
    }

    /**
     * The offset of the closing tag that matches an element opened just before `$from`, counting
     * nested elements of the same name. Skips raw-text elements, where a `</div>` inside a string
     * is not a tag.
     */
    public static function matchingClose(string $html, string $tag, int $from): ?int
    {
        $depth = 1;
        $pattern = '/<(\/?)(' . preg_quote($tag, '/') . '|script|style|template|textarea)(?=[\s>\/])[^>]*>/i';
        $offset = $from;

        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $name = strtolower($m[2][0]);
            $isClose = $m[1][0] === '/';
            $offset = $m[0][1] + strlen($m[0][0]);

            if ($name !== $tag) {
                if (!$isClose) {
                    // Jump to the end of the raw-text element.
                    $end = stripos($html, '</' . $name, $offset);

                    if ($end === false) {
                        return null;
                    }

                    $offset = $end + strlen($name) + 2;
                }

                continue;
            }

            if ($isClose) {
                $depth--;

                if ($depth === 0) {
                    return $m[0][1];
                }
            } elseif (!str_ends_with(rtrim($m[0][0], '>'), '/')) {
                $depth++;
            }
        }

        return null;
    }

    /**
     * Offsets just after each `</p>` in a range, skipping raw-text elements.
     *
     * @return int[]
     */
    public static function paragraphEnds(string $html, int $start, int $end): array
    {
        $ends = [];
        $offset = $start;
        $pattern = '/<(\/p|script|style|template|textarea)(?=[\s>\/])[^>]*>|<\/p>/i';

        while ($offset < $end && preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $position = $m[0][1];

            if ($position >= $end) {
                break;
            }

            $tag = strtolower($m[0][0]);
            $offset = $position + strlen($m[0][0]);

            if (str_starts_with($tag, '</p')) {
                $ends[] = $offset;
                continue;
            }

            $name = strtolower($m[1][0]);
            $close = stripos($html, '</' . $name, $offset);

            if ($close === false) {
                break;
            }

            $offset = $close + strlen($name) + 2;
        }

        return $ends;
    }

    public static function insertAt(string $html, int $offset, string $markup): string
    {
        return substr_replace($html, $markup, $offset, 0);
    }

    /** Immediately before the *last* `</body>`: an earlier one may sit in a code sample. */
    public static function beforeBodyEnd(string $html, string $markup): ?string
    {
        $position = strripos($html, '</body>');

        return $position === false ? null : substr_replace($html, $markup, $position, 0);
    }

    /** Immediately before the first `</head>`. */
    public static function beforeHeadEnd(string $html, string $markup): ?string
    {
        $position = stripos($html, '</head>');

        return $position === false ? null : substr_replace($html, $markup, $position, 0);
    }
}
