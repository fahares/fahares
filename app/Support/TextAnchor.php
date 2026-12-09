<?php

namespace App\Support;

use App\Models\SourceItem;
use App\Models\SourcePage;
use App\Models\SourceVolume;
use Illuminate\Database\Eloquent\Model;

/**
 * A piece of a source's text, held by its words rather than by its place (step 14.570, backlog item 118): the quote,
 * with up to 32 letters before and after it. Text is compared in a folded form that keeps only letters and digits:
 * «ي/ى» as «ی», «ك» as «ک», «أ إ آ ٱ» as «ا», «ة ۀ» as «ه», Persian and Arabic digits as Latin, and marks,
 * tatweel, spaces, ZWNJ and punctuation dropped. So a page shown with Persian digits and links still finds a quote
 * taken from it, and a re-imported text keeps it while its words stay. The page's script
 * (`resources/js/text-anchor.js`) folds the same way; keep the two alike.
 */
class TextAnchor
{
    public const QUOTE_MAX = 1000;

    public const CONTEXT = 32;

    private const MAP = [
        'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ۀ' => 'ه',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public static function fold(?string $text): string
    {
        $text = strtr(mb_strtolower((string) $text), self::MAP);

        return (string) preg_replace('/[^\p{L}\p{N}]|\x{0640}|\p{Lm}/u', '', $text);
    }

    /** Whether the folded quote is in the text. */
    public static function found(string $quote, ?string $text): bool
    {
        $needle = self::fold($quote);

        return $needle !== '' && str_contains(self::fold($text), $needle);
    }

    /** The text a note on a source page or entry is anchored in; null when the site has none to check against. */
    public static function textOf(?Model $record, int $page = 0): ?string
    {
        return match (true) {
            $record instanceof SourceVolume && $page > 0 => SourcePage::where('source_volume_id', $record->id)->where('page', $page)->value('text')
                // a page without its own text shows its entries' texts
                ?? (SourceItem::where('source_volume_id', $record->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)->pluck('text')->implode("\n") ?: null),
            $record instanceof SourceItem => $record->text,
            default => null,
        };
    }
}
