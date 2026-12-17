<?php

namespace App\Support;

/**
 * A notice's text is plain text in which a few forms are read (step 14.577, step 14.694):
 * - [words](https://address) makes those words a link; only http and https addresses are read;
 * - **words** bold, __words__ italic, ~~words~~ struck through, `words` code (Telegram's own marks), each within
 *   one line, the words not starting or ending with a space.
 * The site and the Telegram channel draw them; mail, the browser's notice and the editor's count keep the words
 * alone. Anything else stays as it was written.
 */
final class AnnouncementText
{
    public const LINK = '/\[([^\[\]\n]+)\]\((https?:\/\/[^\s()<>"\']+)\)/u';

    /** mark => tag, in the order they are read */
    public const MARKS = [
        '`' => 'code',
        '**' => 'b',
        '__' => 'i',
        '~~' => 's',
    ];

    /** The text as HTML, every link given $attributes (e.g. ' target="_blank" rel="noopener"'). */
    public static function html(?string $text, string $attributes = ''): string
    {
        // The text is escaped first, so a label or address cannot carry markup of its own
        $escaped = htmlspecialchars(trim((string) $text), ENT_QUOTES | ENT_HTML401, 'UTF-8');

        // A link is set aside while the marks are read, so a mark inside its address is not touched
        $links = [];
        $escaped = preg_replace_callback(self::LINK, function (array $m) use (&$links, $attributes) {
            $links[] = '<a href="' . $m[2] . '"' . $attributes . '>' . self::marks($m[1]) . '</a>';

            return "\x01" . (count($links) - 1) . "\x02";
        }, $escaped);

        return preg_replace_callback('/\x01(\d+)\x02/', fn (array $m) => $links[(int) $m[1]], self::marks($escaped));
    }

    /** The text with each link's words alone and no marks. */
    public static function plain(?string $text): string
    {
        $text = preg_replace(self::LINK, '$1', trim((string) $text));
        foreach (array_keys(self::MARKS) as $mark) {
            $text = preg_replace(self::pattern($mark), '$1', $text);
        }

        return $text;
    }

    private static function marks(string $text): string
    {
        foreach (self::MARKS as $mark => $tag) {
            $text = preg_replace(self::pattern($mark), "<{$tag}>\$1</{$tag}>", $text);
        }

        return $text;
    }

    /** The words between a pair of the mark on one line, not starting or ending with a space */
    private static function pattern(string $mark): string
    {
        $m = preg_quote($mark, '/');

        return '/' . $m . '(?=\S)([^\n]*?\S)' . $m . '/u';
    }
}
