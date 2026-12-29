<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/**
 * The catalogues of the Center for the Great Islamic Encyclopaedia, of its manuscripts and of its photographs: works by
 * title, «خواص الاشیاء فارسی، طبیعی», with the title in Latin letters on the next line. Below the account of the work
 * stand its copies, «(۲)۲۷۴، شکسته نستعلیق …» for treatise 2 of volume 274, each closed by its accession «شم ۶۶۵۰۰».
 */
class DairatCatalogueExtractor extends LinedCatalogueExtractor
{
    /** «(۲)۲۷۴،», «۷۰۴(۲)،», «(۱ و ۲) ۶۴،», «(۲۱۴)،», «(۶)۵۳۴/۱،», «۳۹۶ نستعلیق». */
    private const COPY = '/^(?:[(\[]\s*(?<before>\d{1,3}(?:\s*(?:و|تا|[-ـ–،])\s*\d{1,3})*)\s*[)\]]\s*)?(?<number>\d{1,4})(?:\s*\/\s*(?<one>1))?\s*(?:[(\[]\s*(?<after>\d{1,3})\s*[)\]]\s*)?(?:[،,.]|(?=' . self::SCRIPTS . '))|^\(\s*(?<alone>\d{1,4})\s*\)\s*،/u';

    private const ACCESSION = '/شم(?:اره|[ـهۀةث])?\s*[:.]?\s*\d{4,}/u';

    /** The title in Latin letters. */
    private const LATIN = '/^[^\p{Arabic}\d]*\p{Latin}[^\p{Arabic}]*$/u';

    private const LANGUAGE = '(?:فارسی|عربی|ترکی|اردو|کردی|گجراتی|فرانسه|انگلیسی|پهلوی|عبری|چغتایی)';

    private const LANGUAGES = self::LANGUAGE . '(?:\s*(?:و|،)\s*' . self::LANGUAGE . ')*';

    public function extract(array $pages, string $shelfmark, int $page, array $hints = []): ?array
    {
        [$number, $part] = self::shelfmark($shelfmark);
        if (! isset($pages[$page]) || $number === null) {
            return null;
        }
        ['lines' => $lines, 'copies' => $copies] = self::volume($pages);
        // «492-عکسی» is a number of the photographs, which have a catalogue of their own
        if (preg_match('/عک|عك/u', $shelfmark) && ! isset($copies['photographs'])) {
            return null;
        }
        $here = array_filter($copies[$number] ?? [], fn ($c) => $page >= $c['first'] && $page <= $c['last']);
        $score = fn ($c) => self::score($hints, self::join($lines, range($c['from'], min($c['from'] + 1, $c['to']))));
        $words = count(array_filter(preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null)), fn ($w) => mb_strlen($w) > 2));
        // Fankha has «۱۰۷۰/۱۰۰» for the tenth treatise of volume 1070
        foreach ([$part, $part && $part % 100 === 0 ? intdiv($part, 10) : $part] as $sought) {
            $found = array_filter($here, fn ($c) => $c['part'] === $sought);
            if ($found) {
                break;
            }
        }
        // the volume told as one, with its treatises named in its account; or a number the other has no treatise of
        $found = $found ?: array_filter($here, fn ($c) => $part === null ? $score($c) > 0
            : $c['part'] === null && $words && self::score($hints, self::join($lines, range($c['from'], $c['end']))) >= $words * 0.75);
        if (! $found) {
            return null;
        }
        $rank = fn ($c) => [(int) (($hints['shelfmark_page'] ?? null) === $lines[$c['at']]['page']), $score($c)];
        usort($found, fn ($a, $b) => $rank($b) <=> $rank($a) ?: $a['at'] <=> $b['at']);
        $copy = $found[0];

        return [
            'entry_text' => self::join($lines, range($copy['from'], $copy['to'])),
            'copy_text' => self::join($lines, range($copy['at'], $copy['end'])),
            'page_start' => $copy['first'],
            'page_end' => $copy['last'] > $copy['first'] ? $copy['last'] : null,
            'shelfmark_page' => $lines[$copy['at']]['page'],
            'entry_number' => null,
        ];
    }

    /** «۵۳۴/۸», «۱/۵۳۴/۸» for the first volume of 534, and «۱/ ۱۹۷۲» the other way round. @return array{0: ?int, 1: ?int} */
    protected static function shelfmark(string $shelfmark): array
    {
        $digits = Format::digits($shelfmark);
        if (preg_match('/^\s*(\d{1,2})\s*\/\s*(\d{4})(?!\d)/u', $digits, $m)) {
            return [(int) $m[2], (int) $m[1]];
        }

        return preg_match('/^\s*(?:1\s*\/\s*(?=\d+\s*\/))?(\d+)(?:\s*\/\s*(\d+))?/u', $digits, $m) ? [(int) $m[1], isset($m[2]) ? (int) $m[2] : null] : [null, null];
    }

    protected static function copies(array $lines): array
    {
        // where each work begins
        $titles = [];
        foreach ($lines as $i => $line) {
            if ($i > 0 && preg_match(self::LATIN, $line['digits'])) {
                $head = $i - 1;
                if ($head > 0 && preg_match('/^' . self::LANGUAGES . '(?:\s*[،ـ-].{0,40})?$/u', $lines[$head]['digits'])) {
                    $head--;
                }
                if (! preg_match(self::LATIN, $lines[$head]['digits'])) {
                    $titles[$head] = true;
                }
            } elseif (preg_match('/^(?!اصل نسخه|از\s|در\s|به\s)\p{L}[^:.]{3,90}\s' . self::LANGUAGE . '\s*،\s*[\p{L}\s‌ـ-]{2,30}$/u', $line['digits'])) {
                $titles[$i] = true;
            }
        }
        $copies = count(array_filter($lines, fn ($l) => preg_match('/فتو\W*$|\(عکس\)/u', $l['digits']))) > 1 ? ['photographs' => []] : [];
        $work = $open = null;
        $close = function (int $end) use (&$copies, &$open, $lines) {
            if ($open) {
                $open['end'] = $end;
                $open['first'] = $lines[$open['from']]['page'];
                $open['last'] = $lines[$end]['page'];
                foreach ($open['numbers'] as [$number, $part]) {
                    $copies[$number][] = ['part' => $part] + $open;
                }
            }
            $open = null;
        };
        foreach ($lines as $i => $line) {
            if (isset($titles[$i])) {
                $close($i - 1);
                $work = ['from' => $i, 'to' => null];
            } elseif ($work && preg_match(self::COPY, $line['digits'], $m) && self::copy($lines, $i)) {
                $close($i - 1);
                $work['to'] ??= $i - 1;
                $number = (int) (($m['alone'] ?? '') ?: $m['number']);
                preg_match_all('/\d+/', ($m['before'] ?? '') ?: ($m['after'] ?? ''), $parts);
                $parts = array_map('intval', $parts[0]);
                if (count($parts) === 1 && $parts[0] > 99 && $number < 100) {
                    [$number, $parts] = [$parts[0], [$number]]; // «(۱۵۰)۱۰»
                }
                $open = $work + ['at' => $i, 'numbers' => array_map(fn ($part) => [$number, $part], $parts ?: (empty($m['one']) ? [null] : [null, 1]))];
            }
        }
        $open && $close(self::finish($lines, $open['at'] + 1) - 1);

        return $copies;
    }

    /** The line heads a copy: it names a script or a print, or the copy's accession follows. */
    private static function copy(array $lines, int $i): bool
    {
        if (preg_match('/' . self::SCRIPTS . '|چاپ|عکس|فتو|خط\s/u', mb_substr($lines[$i]['digits'], 0, 120))) {
            return true;
        }
        for ($k = $i; $k < min(count($lines), $i + 6); $k++) {
            if (preg_match(self::ACCESSION, $lines[$k]['digits'])) {
                return true;
            }
        }

        return false;
    }
}
