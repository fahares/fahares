<?php

namespace App\Support\PageLinks;

use App\Console\Commands\TieItemsByTitleCommand;
use App\Sources\Bibliography\ItemMatcher;
use Illuminate\Support\Facades\DB;

/**
 * The work of an entry's heading in a union catalogue's page text (Dena, step 14.969), by the copies under it that
 * sources:link-page-refs linked, and by its title and author:
 *  - copies+title: the work most of them belong to, of those whose title is the heading's;
 *  - copies: no work of theirs has the title, but two or more of them, and two thirds of all, are of one work (the site's
 *    other title for it);
 *  - title+author: no copy tells, and one work alone has the title and the author printed under the heading.
 * With the author printed in running text, a work of another author is left out («other-author»).
 * Else «several» (two works alike), «other-title» (a copy or a few of a work of another title) or «none».
 */
class HeadingResolver
{
    /** @var array<string, list<int>>|null works by «title|author» */
    private ?array $named = null;

    /** @var array{0: array<int, object>, 1: array<string, list<array{0: int, 1: int}>>}|null */
    private ?array $keyed = null;

    /** @var array<int, string> the author of each work looked at */
    private array $authors = [];

    public function __construct(private readonly WorkTitles $titles = new WorkTitles)
    {
    }

    /**
     * @param  array<int, int>  $votes  copies linked under the heading, by work
     * @param  string|null  $line  the words after the title, where the author is named in running text, for a catalogue
     *                             that does not print him as the site does (Monzavi, step 14.972)
     * @param  int|null  $death  the year the book says he died (step 14.982)
     * @return array{0: ?int, 1: string}
     */
    public function resolve(string $heading, ?string $author, array $votes, ?string $line = null, ?int $death = null): array
    {
        arsort($votes);
        $titled = array_filter($votes, fn ($work) => $this->titles->agrees($work, $heading), ARRAY_FILTER_USE_KEY);
        if ($titled && $line !== null) {
            // «حساب» of حسین عشاقی is not قوشچی's, though a copy the site has under his is listed there
            $titled = array_filter($titled, fn ($work) => $this->mayBeOf($work, $heading, $line), ARRAY_FILTER_USE_KEY);
            if (! $titled) {
                return [null, 'other-author'];
            }
        }
        if ($titled) {
            $top = array_keys($titled, max($titled));

            return count($top) === 1 ? [$top[0], 'copies+title'] : [null, 'several'];
        }
        if ($votes) {
            $most = reset($votes);

            return $most >= 2 && $most * 3 >= array_sum($votes) * 2 ? [array_key_first($votes), 'copies'] : [null, 'other-title'];
        }
        $works = [];
        if ($author !== null) {
            $this->named ??= self::index();
            foreach (preg_split('/\s+=\s+/u', $heading) as $name) {
                array_push($works, ...($this->named[Titles::key($name) . '|' . self::name($author)] ?? []));
            }
            $works = array_values(array_unique($works));
        }

        if ($line !== null) {
            $this->keyed ??= self::byTitle();
            $named = [];
            // the title said again is no author's name: «الیاقوت. جیلانی - ترجمۀ الیاقوت» is not of یاقوت حموی
            $said = array_filter(preg_split('/[\s=()]+/u', $heading), fn ($w) => mb_strlen($w) > 3);
            // nor «الحافظ الشیرازی», a book on حافظ شیرازی, his ديوان
            $said = [...$said, ...array_filter(array_map(fn ($w) => preg_replace('/^ال/u', '', $w), $said), fn ($w) => mb_strlen($w) > 3)];
            $line = str_replace($said, ' ', $line);
            foreach (preg_split('/\s+=\s+/u', $heading) as $name) {
                foreach ($this->keyed[1][Titles::key($name)] ?? [] as [$work, $person]) {
                    $him = $this->keyed[0][$person] ?? null;
                    if (! $him || ! TieItemsByTitleCommand::ownNameIn($him->name, $line) || ! self::secondNameIn($him->name, $line)) {
                        continue;
                    }
                    $known = (int) $him->death_year_hijri;
                    $hits = ItemMatcher::authorHits($him->name, $line);
                    // two parts of his name, or one («طوسی، محمد بن حسن») and the year he died
                    if ($hits >= 2 || ($hits === 1 && $death && $known && abs($death - $known) <= 1)) {
                        $named[$work] = ! $death || ! $known || abs($death - $known) <= 5;
                    }
                }
            }
            if ($named && ! array_filter($named)) {
                return [null, 'other-death'];
            }
            $named = array_filter($named);
            $works = array_keys($named);
        }

        return count($works) === 1 ? [$works[0], 'title+author'] : [null, $works ? 'several' : 'none'];
    }

    /** «مجلسی، محمد باقر بن محمد تقی» is not «محمد تقي المجلسي»: the second of a name in two words is in the line too. */
    private static function secondNameIn(string $person, string $line): bool
    {
        $own = trim(str_contains($person, '،') ? explode('،', $person, 2)[1] : $person);
        if (! preg_match('/^(?:(?:میرزا|سید|ملا|شیخ|حاج|امیر)\s+)*محمد\s+(?!بن(?!\p{L}))(\p{L}+)/u', $own, $m)) {
            return true;
        }

        return str_contains(self::name($line), self::name($m[1]));
    }

    /**
     * Whether the author printed may be the work's: a part of his name or his own first name is in the line, a part of his
     * name in the title («دیوان حسن نهاوندی»), or the site names none. Only a line with a man and his father («حسین فرزند
     * عزالدین عشاقی», «محمد بن محب علی تبریزی») names one for certain; not the author of the text commented on («متن از …»).
     */
    private function mayBeOf(int $work, string $heading, string $line): bool
    {
        if (! preg_match('/(?<!\p{L})(?:بن|فرزند)(?!\p{L})/u', $line) || str_starts_with(trim($line), 'متن')) {
            return true;
        }
        $author = $this->authors[$work] ??= (string) DB::table('works as w')->join('people as p', 'p.id', '=', 'w.author_id')->where('w.id', $work)->value('p.name');

        return $author === '' || ItemMatcher::authorHits($author, "{$line} {$heading}") > 0 || TieItemsByTitleCommand::ownNameIn($author, $line);
    }

    /** @return array{0: array<int, object>, 1: array<string, list<array{0: int, 1: int}>>} the authors by id, and the works with their author by title */
    private static function byTitle(): array
    {
        $keyed = [];
        DB::table('works')->whereNotNull('author_id')->select('id', 'primary_title', 'clean_title', 'author_id')->orderBy('id')->chunk(20000, function ($rows) use (&$keyed) {
            foreach ($rows as $w) {
                foreach (array_unique([Titles::key($w->primary_title), Titles::key($w->clean_title)]) as $key) {
                    if ($key !== '') {
                        $keyed[$key][] = [(int) $w->id, (int) $w->author_id];
                    }
                }
            }
        });

        return [DB::table('people')->get(['id', 'name', 'death_year_hijri'])->keyBy('id')->all(), $keyed];
    }

    /** @return array<string, list<int>> */
    private static function index(): array
    {
        $people = DB::table('people')->pluck('name', 'id');
        $named = [];
        DB::table('works')->whereNotNull('author_id')->select('id', 'primary_title', 'clean_title', 'author_id')->orderBy('id')->chunk(20000, function ($rows) use (&$named, $people) {
            foreach ($rows as $w) {
                $author = self::name((string) ($people[$w->author_id] ?? ''));
                foreach (array_unique([Titles::key($w->primary_title), Titles::key($w->clean_title)]) as $key) {
                    if ($key !== '' && $author !== '') {
                        $named["{$key}|{$author}"][] = (int) $w->id;
                    }
                }
            }
        });

        return $named;
    }

    /** A name as the site and the catalogue both write it, «بحرانی، سلیمان بن عبدالله». */
    private static function name(string $name): string
    {
        return preg_replace('/\s+/u', '', strtr($name, ['ي' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', "\u{200C}" => '', '،' => '']));
    }
}
