<?php

namespace App\Support\PageLinks;

use Illuminate\Support\Facades\DB;

/**
 * The work of an entry's heading in a union catalogue's page text (Dena, step 14.969), by the copies under it that
 * sources:link-page-refs linked, and by its title and author:
 *  - copies+title: the work most of them belong to, of those whose title is the heading's;
 *  - copies: no work of theirs has the title, but two or more of them, and two thirds of all, are of one work (the site's
 *    other title for it);
 *  - title+author: no copy tells, and one work alone has the title and the author printed under the heading.
 * Else «several» (two works alike), «other-title» (a copy or a few of a work of another title) or «none».
 */
class HeadingResolver
{
    /** @var array<string, list<int>>|null works by «title|author» */
    private ?array $named = null;

    public function __construct(private readonly WorkTitles $titles = new WorkTitles)
    {
    }

    /**
     * @param  array<int, int>  $votes  copies linked under the heading, by work
     * @return array{0: ?int, 1: string}
     */
    public function resolve(string $heading, ?string $author, array $votes): array
    {
        arsort($votes);
        $titled = array_filter($votes, fn ($work) => $this->titles->agrees($work, $heading), ARRAY_FILTER_USE_KEY);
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

        return count($works) === 1 ? [$works[0], 'title+author'] : [null, $works ? 'several' : 'none'];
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
