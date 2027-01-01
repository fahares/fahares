<?php

namespace App\Support\PageLinks;

use App\Models\SourceItem;

/** An entry's title where the page prints it, and the words after it that name the author (step 14.972). */
class EntryHeading
{
    /** @return array{title: string, span: string, at: int, line: ?string}|null */
    public static function at(string $text, int $start, SourceItem $item): ?array
    {
        $entry = mb_substr($text, $start, 900);
        $words = preg_split('/\s+/u', trim((string) $item->title), -1, PREG_SPLIT_NO_EMPTY);
        // Monzavi's entry of several works of one title: «*ربع مجیب. ن. (یکی نیستند).»
        if (preg_match('/یکی نیست/u', mb_substr($entry, 0, 200))) {
            return null;
        }
        // after Monzavi's «*» or the entry's number, «233. »
        if (! $words || ! preg_match('/^[*\s\d۰-۹.ـ\-]{0,12}(' . implode('[\s()\[\]]+', array_map(fn ($w) => preg_quote($w, '/'), $words)) . '\)?)/u', $entry, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        [$span, $byte] = $m[1];
        $after = substr($entry, $byte + strlen($span));
        $title = preg_replace('/\s+/u', ' ', $span);
        // «اختیار معرفة الرجال (رجال کشی)», which the entry's title keeps without the brackets
        if (preg_match('/^([^()]{3,}?) ?\(([^()]{3,})\)$/u', $title, $b)) {
            $title = "{$b[1]} = {$b[2]}";
        }
        // «توبه = رسالۀ توبه»: the work's other names on the line
        $first = (string) strtok($after, "\n");
        if (preg_match('/^\s*=/u', $first) && mb_strlen($first) <= 150) {
            $title .= preg_replace('/\s*=\s*/u', ' = ', $first);
            $after = substr($after, strlen($first));
        }

        return mb_strlen($span) > 250 ? null : ['title' => trim($title), 'span' => $span, 'at' => $start + mb_strlen(substr($entry, 0, $byte)), 'line' => self::line($after)];
    }

    /** The author's words: «از: محمّد باقر بن …» of the Hadith catalogue, «از جلال الدین محمد دوانی ، نگارندۀ …», «تأثیر تبریزی،\nمیرزا محسن (1060-1128 ق)». */
    private static function line(string $after): ?string
    {
        if (preg_match('/^[^\n]{0,20}\n(?:\([^)\n]*\)[^\S\n]*\n)?[^\S\n]*از:[^\S\n]*([^\n]+)/u', $after, $m)) {
            return str_contains($m[1], 'ناشناخته') ? null : $m[1];
        }
        // the first sentence, to the author's years or the first stop
        $after = preg_replace('/\s+/u', ' ', ltrim($after, " .\n\r\t"));
        $line = preg_match('/^از ?(.{4,110}?)(?:[(،.«:؛]|$)/u', $after, $m) ? $m[1] : (preg_match('/^(.{4,110}?)(?:\(|\.|«|:|$)/u', $after, $m) ? $m[1] : null);

        return $line === null || preg_match('/^(?:ن|ناشناخته|گویا|ترجمۀ|شرح)(?![\p{L}])/u', trim($line)) ? null : $line;
    }
}
