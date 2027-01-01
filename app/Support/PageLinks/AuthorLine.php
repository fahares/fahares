<?php

namespace App\Support\PageLinks;

use App\Console\Commands\MatchCatalogEditionCommand;

/**
 * The author a bibliography prints for an entry, from the words after its title (step 14.982), by the book's style:
 *  - arabic: «للسيد محمد عباس بن علي اكبر الشوشتري …», «- لعز الدين على بن الحسين … المتوفى سنة 789», «تأليف: …», or the
 *    name alone («محمود بن رضا الورزقاني (ق 14 ه‍)»);
 *  - persian: «عبد الحسین آیتی یزدی (آواره)، یزد، 1357 ق، …», «تألیف هلاکو میرزای قاجار …»;
 *  - under: the heading the book is listed under (سرکیس, مؤلفین مشار).
 * With the year of his death where it is printed in figures.
 */
class AuthorLine
{
    /** What makes the book one on another's: the name after it is that other man's. */
    private const MADE_ON = 'شرح|حاشي[ةه]|حواش[يى]|ترجم[ةه]|تلخيص|ملخص|مختصر|منتخب|نقد|رد|تعليق[ةه]?|تعليقات|نظم|ذيل|تتم[ةه]|كتاب|انتخاب|الرد';

    private const STOP = '/\s*(?:،?\s*(?:المتوف|المولود|المتولد|المعاصر|المعروف ب|المذكور|أوله|اوله|طبع|ذكر|نقل|يوجد|رأيت|كتب|فرغ|ألف)|[.(\[«»:]|[0-9٠-٩۰-۹])/u';

    /** @return array{line: ?string, death: ?int} */
    public static function of(string $after, string $style, ?string $under = null): array
    {
        $after = mb_substr(preg_replace('/[\x{E020}-\x{E022}]|[\x{064B}-\x{065F}\x{0670}]/u', '', $after), 0, 420);
        if ($style === 'under') {
            // another's book that he translated, edited or commented on
            return preg_match('/(?<!\p{L})(?:ترجم|شرح|تصحیح|تصحيح|حاشی|باهتمام|باعتناء)/u', mb_substr($after, 0, 130)) || $under === null
                ? ['line' => null, 'death' => null] : ['line' => $under, 'death' => self::death($under)];
        }
        if ($style === 'persian') {
            $text = preg_replace(['/^[\s:.،)]+/u', '/\s+/u'], ['', ' '], $after);
            $line = preg_split('/[0-9۰-۹]|(?<!\p{L})(?:ترجم|بی‌تا|به اهتمام|باهتمام|بتصحیح|به تصحیح)/u', $text, 2)[0];
            $line = preg_replace('/^(?:تألیف|تالیف|از) /u', '', mb_substr($line, 0, 110));

            return ['line' => mb_strlen(trim($line)) >= 4 ? $line : null, 'death' => null];
        }

        // «[بالفارسية]», «فقه» and the like stand between the title and the line that names him
        if (preg_match('/^[^\n]{0,60}\n(?:[^\n]{0,60}\n){0,2}\s*(?:المؤلف|تأليف|كتبه)\s*:\s*([^\n]+)/u', $after, $m)) {
            return ['line' => str_contains($m[1], 'مجهول') ? null : preg_split('/[(\[]/u', $m[1])[0], 'death' => self::death($m[1])];
        }
        $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/^[\s)]*(?:\[[^\]\n]*\]\s*)?[\s\-]*/u', '', $after)));
        // the name alone: the line begins with it, up to his dates or a title of honour first
        if (preg_match('/^(?:(?:السيد|الشيخ|المولى|الأمير|الحاج|الميرزا|ميرزا|تأليف|تصنيف|هو|الامام|الإمام) )/u', $text)
            || preg_match('/^[^()\[\]:،.«»]{4,90}\([^()]*(?:ه|ق|\.\.\.)[^()]*\)/u', $text)) {
            $name = preg_split(self::STOP, preg_replace('/^(?:تأليف|تصنيف|هو) /u', '', $text), 2)[0];
            if (! preg_match('/^(?:في|فی|شرح|ل)/u', $name)) {
                return ['line' => mb_substr($name, 0, 130), 'death' => self::death(mb_substr($text, 0, 260))];
            }
        }
        // «في صناعة الأشعار للواعظ البهي المولى حسين …»: the first word with a «ل» of a man
        if (! preg_match('/(?:^|[\s،)])((?:ل(?!(?:كتاب|بعض|مؤلف|لمؤلف|م|ما|ه|ها|هم|هما|كن|يس|كل|ي|نا|أجل|أنه|أن|أول|ا|أهل)(?!\p{L}))|(?:تأليف|تصنيف|جمع)\s+)\p{L}+ .*)$/u', $text, $m, PREG_OFFSET_CAPTURE)) {
            return ['line' => null, 'death' => null];
        }
        $before = substr($text, 0, $m[1][1]);
        // «نقد فيه كتاب چهار آينه للمولى محب على» names the other book's author; not after a comma
        if (mb_strlen($before) > 200 || (str_contains($before, '.') && mb_strlen($before) > 80) || (preg_match('/(?<!\p{L})(?:ال)?(?:' . self::MADE_ON . ')(?!\p{L})/u', $before) && ! preg_match('/[،).]\s*$/u', $before))) {
            return ['line' => null, 'death' => null];
        }

        return ['line' => mb_substr(preg_split(self::STOP, $m[1][0], 2)[0], 0, 130), 'death' => self::death(mb_substr($m[1][0], 0, 230))];
    }

    /** The year he died, printed in figures: «المتوفى سنة 1281», «( 1116 )», «(648-726 ه‍)». */
    private static function death(string $text): ?int
    {
        $text = MatchCatalogEditionCommand::digits($text);
        // another man may be named further on: the first «died» only
        if (preg_match('/المتوف\S*([^.،]{0,45})/u', $text, $m)) {
            return preg_match('/(?<!\d)(\d{3,4})(?!\d)/', $m[1], $y) ? (int) $y[1] : null;
        }

        return preg_match('/\([^()]{0,12}[-–]\s*(\d{2,4})(?:\s*ه\S*)?\s*\)/u', $text, $y) || preg_match('/^[^()]{4,90}\((\d{3,4})\)/u', $text, $y) ? (int) $y[1] : null;
    }
}
