<?php

namespace App\Support;

/**
 * A notice's text is plain text in which one form is read: [words](https://address) makes those words a link.
 * The site and the Telegram channel draw it as a link; mail, the browser's notice and the editor's count keep
 * the words alone. Only http and https addresses are read; anything else stays as it was written.
 */
final class AnnouncementText
{
    public const LINK = '/\[([^\[\]\n]+)\]\((https?:\/\/[^\s()<>"\']+)\)/u';

    /** The text as HTML, every link given $attributes (e.g. ' target="_blank" rel="noopener"'). */
    public static function html(?string $text, string $attributes = ''): string
    {
        $escaped = htmlspecialchars(trim((string) $text), ENT_QUOTES | ENT_HTML401, 'UTF-8');

        // The text is escaped first, so a label or address cannot carry markup of its own
        return preg_replace_callback(self::LINK, fn (array $m) => '<a href="' . $m[2] . '"' . $attributes . '>' . $m[1] . '</a>', $escaped);
    }

    /** The text with each link's words alone. */
    public static function plain(?string $text): string
    {
        return preg_replace(self::LINK, '$1', trim((string) $text));
    }
}
