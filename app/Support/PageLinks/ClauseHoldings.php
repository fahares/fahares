<?php

namespace App\Support\PageLinks;

/**
 * The copies a bibliography names in running prose, a clause each (step 14.528): Ahl al-Bayt fi al-Maktaba al-Arabiyya's
 * «نسخة كتبت سنة ٨٤٩ ، في مكتبة آية الله السيّد المرعشي العامة في قم ، رقم ٤٦٣٨ ، ذكرت في فهرسها ١٢ / ٢٠٦». A clause
 * runs from «نسخة/مخطوطة/وأخرى» to the next; in it, a library the config names (its pattern => the form the
 * HoldingResolver knows it by), the copy's number after «رقم/برقم», and its catalogue's volume and page after
 * «فهرسها». A clause that names two libraries, or none the config knows, gives nothing; so does one without a number.
 * The words linked are the number: the catalogue's numbers keep their link to the catalogue (step 14.525).
 *
 * The patterns are in the reader's spelling, as BibliographyLinks reads (ی، ک، ه for ة، ا for آ/أ/إ, no harakat).
 */
class ClauseHoldings
{
    /**
     * @param  array{clause: string, patterns: array<string, string>, other?: string}  $config
     * @return list<array{offset: int, span: string, form: string, volume: ?int, page: ?int, shelfmark: ?string}>
     */
    public static function in(string $text, array $config): array
    {
        // the text as the patterns read it, a character for a character, and where each stands in the text
        $chars = mb_str_split($text);
        $plain = '';
        $at = [];
        foreach ($chars as $i => $c) {
            $c = strtr($c, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => ' ']);
            if ($c === 'ـ' || preg_match('/^[\x{064B}-\x{0652}]$/u', $c)) {
                continue;
            }
            $plain .= $c;
            $at[] = $i;
        }
        $at[] = count($chars);
        $char = fn (int $byte) => mb_strlen(substr($plain, 0, $byte));

        preg_match_all('/' . $config['clause'] . '/u', $plain, $starts, PREG_OFFSET_CAPTURE);
        $bounds = array_map(fn ($s) => $s[1], $starts[0]);
        $found = [];
        foreach ($bounds as $n => $from) {
            $clause = substr($plain, $from, ($bounds[$n + 1] ?? strlen($plain)) - $from);
            // the libraries the clause names: one the config knows, and none other
            $named = [];
            foreach ($config['patterns'] as $pattern => $form) {
                if (preg_match('/' . $pattern . '/u', $clause, $l, PREG_OFFSET_CAPTURE)) {
                    $named[$form] = $l[0][1];
                }
            }
            $others = isset($config['other']) ? preg_match_all('/' . $config['other'] . '/u', $clause) : 0;
            if (count($named) !== 1 || $others > 1) {
                continue;
            }
            $form = array_key_first($named);
            $after = substr($clause, $named[$form]);
            $d = '[0-9٠-٩۰-۹]';
            $number = preg_match("/(?<![\\p{L}\\p{M}])(?:برقم|رقمها|رقم)\\s*({$d}{1,6}(?:\\s*\\/\\s*{$d}{1,4})?)(?!{$d})/u", $after, $num, PREG_OFFSET_CAPTURE) ? $num[1] : null;
            $catalogue = preg_match("/فهرسه(?:ا|ما)\\s*:?\\s*({$d}{1,3})\\s*\\/\\s*({$d}{1,5})(?!{$d})/u", $after, $cat, PREG_OFFSET_CAPTURE) ? $cat : null;
            // the copy's number is the words linked; the catalogue's numbers keep their own link (step 14.525), and
            // only help find the copy
            if (! $number) {
                continue;
            }
            [$spanByte, $spanText] = [$from + $named[$form] + $number[1], $number[0]];
            $start = $at[$char($spanByte)];
            $end = $at[$char($spanByte) + mb_strlen($spanText) - 1] + 1;
            $found[] = [
                'offset' => $start,
                'span' => implode('', array_slice($chars, $start, $end - $start)),
                'form' => $form,
                'volume' => $catalogue ? (int) Holdings::ascii($catalogue[1][0]) : null,
                'page' => $catalogue ? (int) Holdings::ascii($catalogue[2][0]) : null,
                'shelfmark' => $number ? Holdings::ascii(preg_replace('/\s+/u', '', $number[0])) : null,
            ];
        }

        return $found;
    }
}
