<?php

namespace App\Support;

use App\Helpers\TextNormalizer;
use Illuminate\Contracts\Database\Query\Builder as BuilderContract;
use Illuminate\Support\Facades\DB;

/**
 * A search by part of a text in the database (`like '%…%'`) that does not care how the text was typed: the Arabic
 * «ي» and «ك» find the Persian «ی» and «ک», «أ»، «إ» and «آ» find «ا», «ة» and «ۀ» find «ه», the vowel marks, the
 * tatweel and the hamza are left out, a ZWNJ is a space and Persian digits are Latin ones. Both sides are brought to
 * the forms of TextNormalizer::normalize: what is typed in PHP, the column in SQL (the collation of the tables,
 * utf8mb4_unicode_ci, holds «ي» and «ی» apart). For the small lists of the site and the panel (catalogers,
 * libraries, subjects, a reader's notes); a work's whole table takes about half a second.
 */
final class TextSearch
{
    /** Single letters to one letter, as TextNormalizer::normalize writes them. */
    private const LETTERS = [
        'ی' => "ي\u{0649}ئ",
        'ک' => 'ك',
        'ا' => "أإآٱ\u{0670}\u{FE8D}\u{FE8E}",
        'و' => 'ؤ',
        // «ۀ» too, which TextNormalizer keeps: «نامۀ» finds «نامه»
        'ه' => "ةۃہۂھۀ",
    ];

    /** Left out: the vowel marks and the hamza, the tatweel, the small waw and yeh, the ZWJ and the direction marks. */
    private const DROPPED = "\u{064B}-\u{065F}\u{0621}\u{0640}\u{06E5}\u{06E6}\u{200D}\u{061C}\u{200B}\u{200E}\u{200F}\u{202A}-\u{202E}\u{2066}-\u{2069}\u{FEFF}";

    /** What is typed, in the forms the column is brought to. */
    public static function needle(?string $text): string
    {
        return strtr(TextNormalizer::normalize($text), ['ۀ' => 'ه']);
    }

    /** The `like` pattern of what is typed: anywhere in the text. */
    public static function pattern(?string $text): string
    {
        return '%' . addcslashes(self::needle($text), '%_\\') . '%';
    }

    /** An SQL expression (a column, or `?`) brought to the forms of needle(). */
    public static function sql(string $expression): string
    {
        $sql = $expression;
        foreach (self::LETTERS as $to => $from) {
            $sql = "regexp_replace({$sql}, '[{$from}]', '{$to}')";
        }
        $sql = "regexp_replace({$sql}, '[" . self::DROPPED . "]', '')";
        foreach (['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'] as $digit => $persian) {
            $sql = "replace({$sql}, '{$persian}', '{$digit}')";
        }
        foreach (['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'] as $digit => $arabic) {
            $sql = "replace({$sql}, '{$arabic}', '{$digit}')";
        }

        return "regexp_replace({$sql}, '[[:space:]\u{200C}\u{00A0}]+', ' ')";
    }

    /** The column (`name`, `works.primary_title`) as an expression of sql(). */
    public static function column(string $column): string
    {
        return self::sql(DB::getQueryGrammar()->wrap($column));
    }

    /**
     * Narrows the query to rows where one of the columns holds what is typed, as one group of `or`: TextSearch::where($q,
     * ['name', 'bio'], $search). Nothing is added for an empty text.
     *
     * @param  string|string[]  $columns
     */
    public static function where(BuilderContract $query, string|array $columns, ?string $text, string $boolean = 'and'): BuilderContract
    {
        $pattern = self::pattern($text);
        if ($pattern === '%%') {
            return $query;
        }

        return $query->where(function ($w) use ($columns, $pattern) {
            foreach ((array) $columns as $column) {
                $w->orWhereRaw(self::column($column) . ' like ?', [$pattern]);
            }
        }, null, null, $boolean);
    }

    /** where() joined with `or`. */
    public static function orWhere(BuilderContract $query, string|array $columns, ?string $text): BuilderContract
    {
        return self::where($query, $columns, $text, 'or');
    }
}
