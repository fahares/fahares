<?php

namespace App\Suggestions\Triage;

use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Support\TextAnchor;
use App\Support\TextSearch;
use Illuminate\Database\Eloquent\Model;

/**
 * The record a relation the language model proposes points at (step 14.764): the work a copy is said to be of, or the
 * copy it is said to be the same as. Found only from what the note says (a link, a Fankha page, a title and author,
 * a library and shelfmark); a suggestion is made only when exactly one record answers, else the reviewer gets the
 * few that might.
 */
final class TriageTargets
{
    private const LIMIT = 40;

    /** @return list<Model> */
    public static function find(string $kind, Model $record, array $proposal): array
    {
        $ref = (string) ($proposal['target_ref'] ?? '');

        return match ($kind) {
            'move_to_work' => self::works($record, $ref, (string) ($proposal['target_title'] ?? ''), (string) ($proposal['target_author'] ?? '')),
            'duplicate' => self::copies($record, $ref, (string) ($proposal['target_place'] ?? ''), (string) ($proposal['target_shelfmark'] ?? '')),
            default => [],
        };
    }

    /**
     * The copy's own work stays in the list (step 14.775): when it is the one answer, the note asks for what is already so.
     *
     * @return list<Work>
     */
    private static function works(Model $copy, string $ref, string $title, string $author): array
    {
        $ref = self::digits($ref);
        if (preg_match('~/works/(\d+)~u', $ref, $m)) {
            return Work::whereKey((int) $m[1])->get()->all();
        }
        $t = TextAnchor::fold($title);
        $words = self::words($title, 4);
        $authors = self::words($author, 5);
        // a Fankha page the note names: the works whose entries are on it, matched by a word of the title or the author
        if (preg_match('/فنخا\D{0,6}(\d+)\D{1,8}?(\d+)/u', $ref, $m)) {
            $pool = Work::whereIn('id', SourceEntry::where('citable_type', Work::class)->whereHas('source', fn ($q) => $q->where('code', 'fankha'))
                ->where('volume_number', (int) $m[1])->where('page_start', '<=', (int) $m[2])
                ->whereRaw('COALESCE(page_end, page_start) >= ?', [(int) $m[2]])->select('citable_id'))->get();
            $scored = $pool->map(fn (Work $w) => [$w, self::score($w, $t, $words, $authors)])->filter(fn ($x) => $x[1] > 0);
            $best = $scored->max(fn ($x) => $x[1]);

            return $scored->filter(fn ($x) => $x[1] === $best)->map(fn ($x) => $x[0])->values()->all();
        }
        if (mb_strlen($t) < 3) {
            return [];
        }

        return TextSearch::where(Work::query(), ['primary_title', 'clean_title'], $title)->limit(self::LIMIT)->get()
            ->filter(fn (Work $w) => self::titled($w, $t) && (! $authors || self::by($w, $authors)))->values()->all();
    }

    /** On a Fankha page: the title's whole or a word of it, and the author when the note names one (0: not this one). */
    private static function score(Work $w, string $t, array $words, array $authors): int
    {
        if ($authors && ! self::by($w, $authors)) {
            return 0;
        }
        $titles = implode(' ', array_map(fn ($x) => TextAnchor::fold($x), array_filter([$w->primary_title, $w->clean_title])));
        $title = self::titled($w, $t) ? 2 : (array_filter($words, fn ($x) => str_contains($titles, $x)) ? 1 : 0);

        return $authors ? $title + 1 : $title;
    }

    private static function titled(Work $w, string $t): bool
    {
        $titles = array_map(fn ($x) => TextAnchor::fold($x), array_filter([$w->primary_title, $w->clean_title]));

        return $t !== '' && (bool) array_filter($titles, fn ($x) => $x === $t || (mb_strlen($t) >= 6 && str_contains($x, $t)));
    }

    private static function by(Work $w, array $authors): bool
    {
        $by = TextAnchor::fold($w->author_name);

        return $by !== '' && (bool) array_filter($authors, fn ($a) => str_contains($by, $a));
    }

    /** @return list<Manuscript> */
    private static function copies(Model $copy, string $ref, string $place, string $shelfmark): array
    {
        $ref = self::digits($ref);
        if (preg_match('~/manuscripts/(\d+)~u', $ref, $m)) {
            return Manuscript::whereKey((int) $m[1])->whereKeyNot($copy->getKey())->get()->all();
        }
        $shelfmark = trim(self::digits($shelfmark));
        $p = TextAnchor::fold($place);
        if ($shelfmark === '' || $p === '') {
            return [];
        }

        return Manuscript::with('libraryRecord')->where('shelfmark_key', $shelfmark)->whereKeyNot($copy->getKey())->limit(self::LIMIT)->get()
            ->filter(function (Manuscript $m) use ($p) {
                $names = array_map(fn ($x) => TextAnchor::fold($x), array_filter([$m->library, $m->libraryRecord?->name, $m->libraryRecord?->full_name, $m->libraryRecord?->city, $m->city]));

                return (bool) array_filter($names, fn ($n) => str_contains($n, $p) || str_contains($p, $n));
            })->values()->all();
    }

    /** @return list<string> the folded words of a title or a name, of $min letters or more, but the common ones */
    private static function words(string $text, int $min): array
    {
        $common = ['رساله', 'رسالة', 'کتاب', 'شرح', 'حاشیه', 'حاشیة', 'محمد', 'احمد', 'الدین'];

        return array_values(array_filter(array_map(fn ($x) => TextAnchor::fold($x), preg_split('/[\s،,]+/u', $text)),
            fn ($x) => mb_strlen($x) >= $min && ! in_array($x, array_map(fn ($c) => TextAnchor::fold($c), $common), true)));
    }

    private static function digits(string $text): string
    {
        return strtr($text, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
    }
}
