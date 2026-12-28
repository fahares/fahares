<?php

namespace App\Sources\Extractors;

use App\Console\Commands\MatchCatalogEditionCommand as Format;

/** What the readers of the Razavi and Sepahsalar catalogues share: a volume as lines, read once, and the treatises of a collected volume. */
abstract class LinedCatalogueExtractor implements EntryTextExtractor
{
    protected const DASH = '[-ـ–—ــ]';

    protected const SCRIPTS = '(?:شکسته|نسخ|نستعلیق|تعلیق|ثلث|رقاع|دیوانی|سیاق|کوفی|مغربی|محقق|ریحان|تحریری|رقعی?)';

    /** @var array<string, array> */
    private static array $read = [];

    /** @return array<int, list<array>> the volume's copies by number */
    abstract protected static function copies(array $lines): array;

    /** @return array{lines: list<array>, copies: array<int, list<array>>} */
    protected static function volume(array $pages): array
    {
        // one volume at a time; the same array again is known by its address, so a run over thousands of entries stays quick
        if ((self::$read[static::class]['pages'] ?? null) !== $pages) {
            self::$read[static::class] = ['pages' => $pages, 'volume' => self::readVolume($pages)];
        }

        return self::$read[static::class]['volume'];
    }

    private static function readVolume(array $pages): array
    {
        $lines = [];
        foreach ($pages as $page => $text) {
            foreach (preg_split('/\R/u', (string) $text) as $line) {
                if (($line = trim($line)) === '---') {
                    break; // the page's footnotes
                }
                if ($line !== '') {
                    $digits = preg_replace(['/\s*\[؟\]|[¹²³⁰-⁹]+/u', '/[\x{200c}\x{200d}]+/u', '/^(\d{1,3})\s*_/u'], ['', ' ', '$1-'], Format::digits($line));
                    $lines[] = ['page' => (int) $page, 'text' => $line, 'digits' => trim($digits)];
                }
            }
        }

        return ['lines' => $lines, 'copies' => static::copies($lines)];
    }

    /** The shelfmark as its number, its treatise and what stands beside it: «170/11 صدر», «ض 12801», «1-11452/18». */
    protected static function shelfmark(string $shelfmark): ?array
    {
        $digits = Format::digits($shelfmark);
        $digits = preg_replace('/^\D*\d{1,2}\s*[-\/]\s*(?=\d{4})/u', '', $digits);
        if (! preg_match('/(\d+)(?:\s*\/\s*(\d+))?/', $digits, $m)) {
            return null;
        }

        return ['number' => (int) $m[1], 'part' => isset($m[2]) ? (int) $m[2] : null, 'mark' => preg_match('/صدر|مشیر|ض/u', $digits, $k) ? $k[0] : null];
    }

    /** How many of the work's title words a text has. */
    protected static function score(array $hints, string $text): int
    {
        $words = array_unique(array_filter(array_map([self::class, 'letters'], preg_split('/[^\p{L}]+/u', (string) value($hints['title'] ?? null))), fn ($w) => mb_strlen($w) > 2));
        $text = self::letters($text);

        return count(array_filter($words, fn ($w) => str_contains($text, $w)));
    }

    /**
     * The treatise of a number among the lines of a collected volume, down to the next number: from, to. The words of the
     * title tell a treatise from the chapters another one counts; several in one line are taken with their line.
     */
    protected static function treatise(array $lines, int $from, int $to, int $part, array $hints): ?array
    {
        $places = $inline = [];
        for ($i = $from; $i < $to; $i++) {
            if (preg_match('/^[(«]?\s*(\d{1,3})\s*(?:' . self::DASH . '+|[.)])\s*(?=[\p{L}«(])/u', $lines[$i]['digits'], $m) && (int) $m[1] === $part) {
                $places[] = $i;
            } elseif (preg_match('/(?<![\d\/×:])' . $part . '\s*' . self::DASH . '+\s*\p{L}/u', $lines[$i]['digits'])) {
                $inline[] = $i;
            }
        }
        $places = $places ?: $inline;
        if (! $places) {
            return null;
        }
        $score = fn ($i) => self::score($hints, $lines[$i]['digits']);
        usort($places, fn ($a, $b) => $score($b) <=> $score($a) ?: $a <=> $b);
        for ($end = $places[0] + 1; $end < $to; $end++) {
            if (preg_match('/^[(«]?\s*(\d{1,3})\s*(?:' . self::DASH . '+|[.)])\s*(?=[\p{L}«(])/u', $lines[$end]['digits'], $m) && (int) $m[1] > $part && (int) $m[1] <= $part + 3) {
                break;
            }
        }

        return [$places[0], $end];
    }

    protected static function join(array $lines, array $ids): ?string
    {
        return implode("\n", array_map(fn ($i) => $lines[$i]['text'], $ids)) ?: null;
    }

    protected static function letters(string $text): string
    {
        return preg_replace(['/[\s\x{200c}ـ]+|\p{M}/u', '/^ال/u'], '', strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
    }
}
