<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\DB;

/**
 * One printed page (or column) of a source as its text page shows it (plan docs/plans/source-page-text.md): the page's
 * text cut where its entries start, each part with the entry it belongs to. A source whose page texts are on the site
 * (source_pages: Monzavi, Kashf, Idah, Hadiyya) gives the printed page; al-Dhari'a, whose text is kept by entry only,
 * gives its entries' parts on that page.
 *
 * A library catalogue or Fankha has no entries of its own (source_items) but the records made from it: their lines on
 * the page (a work's heading, «● الاربعون حديثاً / حدیث / عربی», a copy's «1. تهران؛ مجلس؛ شماره نسخه: 7728» or
 * «ش 714، نسخ…») are marked and link the work or manuscript.
 */
class PrintedPage
{
    /** The kind of source_page_links that indexes the author lines the page marks (step 14.698). */
    public const AUTHOR_LINE = 'author-line';

    /** A copy's scribe named in its lines, indexed for the person's mentions as the author lines are (step 14.711) */
    public const SCRIBE_LINE = 'scribe-line';

    /** A citation of another source's page that the page reads in its text, indexed for that page's mentions (step 14.741) */
    public const CITATION = 'cite';

    /**
     * @param  Collection<int, SourceItem>  $items  the entries on the page, in their order
     * @param  list<array{item: ?SourceItem, text: string, continued: bool, marks?: list<array{at: int, length: int, url: string, kind: string, title: string}>}>  $blocks
     * @param  list<array{url: string, title: string, kind: string}>  $records  the works and manuscripts marked on the page, in order
     * @param  list<string>  $footnotes  the page's footnotes, a paragraph each, set at its foot
     */
    private function __construct(
        public readonly Source $source,
        public readonly SourceVolume $volume,
        public readonly int $page,
        public readonly Collection $items,
        public readonly array $blocks,
        public readonly bool $frontMatter,
        public readonly ?array $previous,
        public readonly ?array $next,
        public readonly array $records = [],
        public readonly array $footnotes = [],
    ) {
    }

    /** The page, or null when the volume has no text there. */
    public static function find(Source $source, SourceVolume $volume, int $page): ?self
    {
        $items = SourceItem::where('source_volume_id', $volume->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)
            ->orderBy('position')->get()->each->setRelation('source', $source);
        $paged = self::hasPageTexts($volume);
        $row = $paged ? DB::table('source_pages')->where('source_volume_id', $volume->id)->where('page', $page)->first(['id', 'text']) : null;
        if ($paged ? $row === null : $items->isEmpty()) {
            return null;
        }
        $text = $row ? self::linked($row->text, $row->id) : null;
        // a bibliography's footnotes go to the foot of the page, not into the last entry on it
        $footnotes = [];
        if ($text !== null && $source->kind === Source::KIND_BIBLIOGRAPHY) {
            [$text, $footnotes] = self::footnotes($text);
        }

        $blocks = $paged ? self::cut($text, $items, $page) : $items->map(fn (SourceItem $item) => [
            'item' => $item,
            'text' => collect($item->pageSegments())->firstWhere('page', $page)['text'] ?? '',
            'continued' => $item->page_start < $page,
        ])->filter(fn ($b) => $b['text'] !== '')->values()->all();
        $firstEntry = SourceItem::where('source_volume_id', $volume->id)->where('kind', '!=', 'preface')->min('page_start');
        $records = [];
        if ($paged && $items->isEmpty() && count($blocks) === 1) {
            $blocks[0]['marks'] = self::marks($blocks[0]['text'], $source, $volume, $page, $carried);
            $blocks[0]['work'] = $carried;
            $records = collect($blocks[0]['marks'])->where('kind', '!=', 'catalogue')->unique('url')->map(fn ($m) => array_intersect_key($m, array_flip(['url', 'title', 'kind'])))->values()->all();
        }
        self::$copies = self::copies($blocks, $source->code);
        self::$volumes = self::$paged = [];

        return new self($source, $volume, $page, $items, $blocks, $firstEntry !== null && $page < $firstEntry,
            self::neighbour($source, $volume, $page, -1), self::neighbour($source, $volume, $page, 1), $records, $footnotes);
    }

    /**
     * The page's text without its footnotes, and the footnotes: the paragraphs closing the page that open with «( 1 )»
     * or «1 -», never the page's first (as App\Sources\Bibliography\NumberedEntrySegmenter takes them), and only one
     * whose number is marked in the text above it, so that Monzavi's index heading «1 - نام نگارندگان» stays.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function footnotes(string $text): array
    {
        $paragraphs = preg_split('/\n\s*\n/u', trim($text));
        $at = count($paragraphs);
        for ($i = count($paragraphs) - 1; $i > 0; $i--) {
            $body = PageMarks::strip(implode("\n\n", array_slice($paragraphs, 0, $i)));
            if (! preg_match('/^(?:\(\s*([1-9])\s*\)\s|([1-9])\s*-\s)/u', ltrim(PageMarks::strip($paragraphs[$i])), $m)
                || ! preg_match('/\(\s*' . ($m[1] ?: $m[2]) . '\s*\)/u', $body)) {
                break;
            }
            $at = $i;
        }

        return [implode("\n\n", array_slice($paragraphs, 0, $at)), array_map('trim', array_slice($paragraphs, $at))];
    }

    /**
     * The page's text with the records its marks link (source_page_links: an al-Dhari'a title to its entry, step
     * 13.129; a person to his page, step 13.133; a library holding a copy and a subject, step 13.145; the copy itself,
     * step 13.155) written into those marks' kinds, «VB\0url\0title\0entry\0m4», for openTag(); the last part, the mark's
     * ordinal, is its id, which a person's page links to (step 13.136). A mark linking a library and a copy links the
     * copy. Words that are no mark (a shelfmark after a library's mark, a reference to the source itself, step 13.155)
     * are put in a mark of their own, «ref\0url\0title\0entry\0r812» (r and where they start), while the text there
     * is still the words linked.
     */
    private static function linked(string $text, int $pageId): string
    {
        $spans = SourceMentions::hasSpans();
        // an author line's link is the index of a mark the page makes itself (step 14.698), not drawn again
        $links = DB::table('source_page_links')->where('source_page_id', $pageId)->whereNull('rejected_at')->whereNotIn('kind', [self::AUTHOR_LINE, self::SCRIBE_LINE, self::CITATION])
            ->get(['ordinal', 'kind', 'target_type', 'target_id', ...($spans ? ['offset', 'span'] : [])]);
        if ($links->isEmpty()) {
            return $text;
        }
        $ids = fn (string $type) => $links->where('target_type', $type)->pluck('target_id');
        $records = [
            SourceItem::class => SourceItem::with('source')->whereIn('id', $ids(SourceItem::class))->get()->keyBy('id'),
            \App\Models\Person::class => \App\Models\Person::whereIn('id', $ids(\App\Models\Person::class))->get()->keyBy('id'),
            \App\Models\Library::class => \App\Models\Library::whereIn('id', $ids(\App\Models\Library::class))->get()->keyBy('id'),
            \App\Models\Subject::class => \App\Models\Subject::whereIn('id', $ids(\App\Models\Subject::class))->get()->keyBy('id'),
            \App\Models\Work::class => self::worksOf($ids(\App\Models\Work::class)),
            Manuscript::class => Manuscript::with(['work', 'libraryRecord'])->whereIn('id', $ids(Manuscript::class))->get()->keyBy('id'),
            \App\Models\SourcePage::class => \App\Models\SourcePage::with('volume.source')->whereIn('id', $ids(\App\Models\SourcePage::class))->get()->keyBy('id'),
        ];
        $record = fn ($link) => ($records[$link->target_type] ?? collect())->get($link->target_id);
        $target = function ($record): ?array {
            return match (true) {
                $record instanceof SourceItem => [$record->url(), $record->source?->shown_name . "، {$record->placeLabel()}: {$record->title}", 'entry'],
                $record instanceof \App\Models\Subject => [route('subjects.show', $record), __('موضوع: :name', ['name' => $record->tr('name')]), 'subject'],
                $record instanceof \App\Models\Library => [route('libraries.show', $record), __('کتابخانۀ :name، :city', ['name' => $record->tr('name'), 'city' => Vocab::term($record->city)]), 'library'],
                // a union catalogue's heading (Dena, step 14.969)
                $record instanceof \App\Models\Work => [route('works.show', $record), $record->shown_title, 'work-guess'],
                $record instanceof Manuscript => [route('manuscripts.show', $record->id), __('نسخۀ :shelfmark', ['shelfmark' => $record->shownShelfmark()]) . ' ' . ($record->libraryRecord?->tr('name') ?? '') . ($record->work ? '، ' . $record->work->title : ''), 'copy'],
                $record instanceof \App\Models\SourcePage => [$record->url(), Num::digits($record->volume->source->shown_name . '، ' . __('ج') . ' ' . $record->volume->volume_number . '، ' . __('ص') . ' ' . $record->page), 'page'],
                $record !== null => [route('people.show', $record), $record->tr('name'), 'person-guess'],
                default => null,
            };
        };

        // the words of no mark first, from the last, so the places of those before stay right; marks put in here
        // already hold their link, and are not counted below
        $wrap = [];
        foreach ($links->whereNotNull('span') as $link) {
            if (($t = $target($record($link))) && mb_substr($text, $link->offset, mb_strlen($link->span)) === $link->span) {
                $wrap[$link->offset] = [$link, $t];
            }
        }
        krsort($wrap);
        foreach ($wrap as $offset => [$link, [$url, $title, $kind]]) {
            $text = mb_substr($text, 0, $offset) . "\u{E020}{$link->kind}\0{$url}\0{$title} " . __('(پیوند ماشینی)') . "\0{$kind}\0" . ($link->ordinal === null ? "r{$offset}" : '')
                . "\u{E021}{$link->span}\u{E022}" . mb_substr($text, $offset + mb_strlen($link->span));
        }

        // a mark's link: the copy's before the library's
        $byOrdinal = $links->whereNotNull('ordinal')->sortBy(fn ($l) => $l->target_type === Manuscript::class ? 0 : 1)->unique('ordinal')->keyBy('ordinal');
        $n = -1;

        return preg_replace_callback('/\x{E020}([^\x{E021}]*)\x{E021}/u', function ($m) use ($byOrdinal, $record, $target, &$n) {
            if (str_contains($m[1], "\0")) {
                return $m[0];
            }
            $link = $byOrdinal->get(++$n);
            $t = $link && $link->kind === $m[1] ? $target($record($link)) : null;

            return $t ? "\u{E020}{$m[1]}\0{$t[0]}\0{$t[1]} " . __('(پیوند ماشینی)') . "\0{$t[2]}\0m{$n}\u{E021}" : $m[0];
        }, $text);
    }

    /** A heading without its own link (step 14.972), to stand in the link of a work tied to the entry since. */
    public static function unlinked(string $text): string
    {
        return preg_replace('/\x{E020}heading\0[^\x{E021}]*\x{E021}([^\x{E022}]*)\x{E022}/u', '$1', $text);
    }

    /** The works by the ids a link keeps, a work merged into another since (entity_redirects) as the one it went into. */
    private static function worksOf(Collection $ids): Collection
    {
        $works = \App\Models\Work::whereIn('id', $ids)->get()->keyBy('id');
        $gone = $ids->diff($works->keys());
        $into = $gone->isEmpty() ? collect() : \App\Models\EntityRedirect::where('entity_type', 'works')->whereIn('source_id', $gone)->pluck('target_id', 'source_id');
        $targets = $into->isEmpty() ? collect() : \App\Models\Work::whereIn('id', $into)->get()->keyBy('id');
        foreach ($into as $from => $to) {
            if ($targets->has($to)) {
                $works->put($from, $targets[$to]);
            }
        }

        return $works;
    }

    /**
     * The author of each entry the page starts, for al-Dhari'a's author mark (SB): the one author of the entry's work, when
     * the mark names him, its text holding his given name and father's («حسين بن عبد الحق» of «الهی اردبیلی، حسین بن
     * عبدالحق»), or his given name and every word of his nisba, or one of his other names (names()). A work tied to an entry about another (a commentary on
     * it, «شرح …») has another author, whose name the mark does not hold, so it is left unlinked.
     *
     * @param  Collection<int, Collection<int, SourceEntry>>  $works  the works tied to the page's entries, by entry id
     * @return array<int, array{name: string, url: string, title: string}>  by entry id
     */
    public function authors(Collection $works): array
    {
        $authors = [];
        foreach ($this->blocks as $block) {
            $work = $block['item'] ? $works->get($block['item']->id)?->first()?->citable : null;
            $people = $work ? collect([$work->author, ...($work->authors ?? [])])->filter()->unique('id') : collect();
            if ($people->count() !== 1 || ! preg_match('/\x{E020}SB\x{E021}([^\x{E020}-\x{E022}]*)\x{E022}/u', $block['text'], $m)) {
                continue;
            }
            $person = $people->first();
            // «لبعض العلماء المعاصرين للسيد كاظم الرشتي» names him only as another's contemporary (step 14.698)
            if (! preg_match('/^\s*ل?بعض(?![\p{L}\p{M}])/u', $m[1]) && self::names($person, $m[1])) {
                $authors[$block['item']->id] = ['name' => trim($m[1]), 'url' => route('people.show', $person), 'title' => $person->tr('name'), 'id' => $person->id];
            }
        }

        return $authors;
    }

    /**
     * Whether al-Dhari'a's Arabic name names the person (see authors()): it holds his «given بن father» as the site writes
     * it, or his given name and every word of his nisba, or one of his other names (aliases: «خواجه نصیرالدین طوسی»,
     * «صدر المتألهین شیرازی») of two words or more, two of them not common ones like «محمد» or «سید». A word may carry
     * the Arabic «ال», «ل» or «لل» («لمحمد بن زكريا الرازي»).
     */
    /**
     * The author's name in a catalogue entry's lines under its heading (step 14.511), when it names $person: its line,
     * and the name's place and length in the line. The line is one of the four after the heading:
     * - «از: سید محمد کاظم طباطبائی یزدی (1337 ق).» (Masjid-e A'zam), «مؤلف: حسن بن یوسف بن مطهر حلی (۶۴۸ـ۷۲۶ق)»
     *   (Majlis), or «از شیخ مرتضی انصاری متوفای 1281 ، …» (Marvi): the name after «از» or «مؤلف:», up to its dates;
     * - the line right under the heading, «گنابادی ، مظفر بن محمد قاسم، - ۱۰۳۱ ق» (Golpaygani, as Fankha writes a name):
     *   nisba and given name up to the dates or the century.
     * The name ends before «(», «متوفای»/«متوفی», «، -», «، قرن», « - », a digit, or a closing comma or full stop.
     *
     * @return array{0: string, 1: int, 2: int}|null
     */
    private static function authorSpan(string $entryText, \App\Models\Person $person): ?array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $entryText)), fn ($l) => $l !== ''));
        foreach (array_slice($lines, 1, 4, true) as $i => $line) {
            if (preg_match('/^(?:از\s*:?|مؤلف\s*:|مولف\s*:)\s*/u', $line, $m) && mb_strlen($line) > mb_strlen($m[0])) {
                $from = mb_strlen($m[0]);
            } elseif ($i === 1 && preg_match('/^([^،\d۰-۹(]{2,40})\s*،\s*[^،\d۰-۹(]{2,60}،/u', $line, $n)
                // a nisba of three words at most and no word of a sentence («اصل آن از ارشميدس ميباشد، و …», step 14.698)
                && count(preg_split('/\s+/u', trim($n[1]))) <= 3
                && ! preg_match('/(?<![\p{L}\p{M}])(?:از|در|که|آن|این|را|است|ميباشد|میباشد|می‌باشد|و|با|به|بر)(?![\p{L}\p{M}])/u', $n[1])) {
                $from = 0;
            } else {
                continue;
            }
            $rest = mb_substr($line, $from);
            $name = preg_split('/\s*(?:\(|متوف[یا]|،\s*-|،\s*قرن|\s-\s|[0-9۰-۹])/u', $rest, 2)[0];
            // after «از» the name runs into prose (Marvi: «… قرشی. از دانشمندان عامه است», «… عقدایی که به درخواست …»);
            // Golpaygani's «nisba ، given» keeps its comma
            if ($from > 0) {
                $name = preg_split('/\s*(?:[،,.]|\sکه\s|\s(?:استاد|صاحب|معروف|تاریخ|در|دری?[کك])\s)/u', $name . ' ', 2)[0];
            }
            // not rtrim(): it trims bytes, and «،» shares its last byte with «ی»
            $name = preg_replace('/[\s،,.]+$/u', '', $name);
            if (mb_strlen($name) >= 3 && self::names($person, $name)) {
                return [$line, $from, mb_strlen($name)];
            }
        }

        return null;
    }

    private static function names(\App\Models\Person $person, string $marked): bool
    {
        $norm = fn (string $s) => trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\s]/u', ' ', preg_replace('/\p{M}/u', '',
            strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', "\u{200C}" => '', 'ـ' => ''])))));
        $text = ' ' . $norm($marked) . ' ';
        $has = fn (string $phrase) => $phrase !== '' && preg_match('/ ' . implode(' ', array_map(fn ($w) => '(?:ال|لل|ل)?' . preg_quote($w, '/'),
            explode(' ', $phrase))) . ' /u', $text) === 1;

        [$nisba, $given] = array_pad(array_map(fn ($p) => $norm($p), explode('،', $person->name, 2)), 2, '');
        if ($given === '' ? mb_strlen(str_replace(' ', '', $nisba)) > 3 && $has($nisba) : $has($given)) {
            return true;
        }
        $ism = trim(preg_replace('/\s+بن\s.*$/u', '', $given));
        $words = array_filter(explode(' ', $nisba), fn ($w) => mb_strlen($w) > 2);
        if ($ism !== '' && $words && $has($ism) && collect($words)->every($has)) {
            return true;
        }

        $common = ['بن', 'ابن', 'ابو', 'ابی', 'ابا', 'السید', 'سید', 'الشیخ', 'شیخ', 'المولی', 'ملا', 'میرزا', 'المیرزا', 'حاج', 'الحاج', 'محمد', 'علی', 'حسن', 'حسین', 'احمد'];

        return collect($person->aliases ?? [])->contains(function ($alias) use ($norm, $has, $common) {
            $words = explode(' ', $norm((string) $alias));
            $strong = array_filter($words, fn ($w) => mb_strlen($w) > 2 && ! in_array($w, $common, true));

            return count($words) >= 2 && count($strong) >= 2 && collect($words)->reject(fn ($w) => $w === 'بن')->every($has);
        });
    }

    /**
     * The author lines of a page whose text is one block of entries the site keeps as source entries (a catalogue, Fankha:
     * no source items, not a bibliography with footnotes), read straight from its stored text by marks(), without the
     * citations and copies a shown page reads (step 14.698: find() takes about 0.3 s a Fankha page); null for any other
     * page, which goes through find() and authorLines().
     *
     * @return list<array{offset: int, span: string, person: int, role: string}>|null
     */
    public static function authorLinesOf(Source $source, SourceVolume $volume, int $page, string $raw): ?array
    {
        if ($source->kind === Source::KIND_BIBLIOGRAPHY || ! self::hasPageTexts($volume) || str_contains($raw, "\u{E020}")
            || SourceItem::where('source_volume_id', $volume->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)->exists()) {
            return null;
        }
        $found = [];
        foreach (self::marks($raw, $source, $volume, $page, $carried, false) as $mark) {
            if ($mark['kind'] === 'person' && ! empty($mark['person'])) {
                $found[] = ['offset' => $mark['at'], 'span' => mb_substr($raw, $mark['at'], $mark['length']), 'person' => (int) $mark['person'],
                    'role' => $mark['role'] ?? 'author'];
            }
        }

        return $found;
    }

    /**
     * The author lines the page links (step 14.698), where they stand in the page's text as stored: a work's author line
     * in a catalogue or in Fankha (marks()), and al-Dhari'a's author mark (authors()). For the person's page, which lists
     * where the sources name him; source_page_links keeps them under the kind AUTHOR_LINE.
     *
     * @param  Collection<int, Collection<int, SourceEntry>>  $works  as authors() takes them
     * @return list<array{offset: int, span: string, person: int, role: string}>
     */
    public function authorLines(string $raw, Collection $works): array
    {
        $found = [];
        foreach ($this->blocks as $block) {
            foreach ($block['marks'] ?? [] as $mark) {
                if ($mark['kind'] !== 'person' || empty($mark['person'])) {
                    continue;
                }
                // the block's text holds the page's own links as marks: where the line stands in the text without them
                $offset = mb_strlen(PageMarks::strip(mb_substr($block['text'], 0, $mark['at'])));
                $span = PageMarks::strip(mb_substr($block['text'], $mark['at'], $mark['length']));
                if ($span !== '' && mb_substr($raw, $offset, mb_strlen($span)) === $span) {
                    $found[] = ['offset' => $offset, 'span' => $span, 'person' => (int) $mark['person'], 'role' => $mark['role'] ?? 'author'];
                }
            }
        }
        $from = 0;
        foreach ($this->authors($works) as $author) {
            $at = mb_strpos($raw, "\u{E020}SB\u{E021}" . $author['name'], $from);
            if ($at === false) {
                $at = mb_strpos($raw, "\u{E021}" . $author['name'], $from);
            }
            if ($at !== false) {
                $offset = mb_strpos($raw, $author['name'], $at);
                $found[] = ['offset' => $offset, 'span' => $author['name'], 'person' => (int) $author['id'], 'role' => 'author'];
                $from = $offset + 1;
            }
        }

        return $found;
    }

    /** How many columns the page is printed in: the source's, or its volume's or page range's (config/catalogs.php). */
    public function columns(): int
    {
        $set = config("catalogs.columns.{$this->source->code}", 1);
        if (! is_array($set)) {
            return (int) $set;
        }
        $volume = $set[(int) $this->volume->volume_number] ?? [];
        foreach (is_array($volume) ? $volume : [] as [$from, $to, $columns]) {
            if ($this->page >= $from && $this->page <= $to) {
                return $columns;
            }
        }

        return is_array($volume) ? (int) ($set['all'] ?? 1) : $volume;
    }

    /**
     * A piece of the page's text as HTML: escaped, in Persian digits, and
     * - Noor's marks (App\Support\PageMarks) set: a Quran verse with its sura and verse on hover, a hadith, a passage in
     *   Latin letters left to right with its own digits; al-Dhari'a's names kept as data-noor, and the entry's author
     *   («للعلامة الشيخ حسين بن محمد …», Noor's SB) linking the person when $author names him (authors() below);
     * - a line wholly in Latin letters (Fankha's transliteration, «erjā‘-ol-mote‘allemīn») left to right;
     * - the verses of a poem (lines whose hemistichs a tab parts, as the Noor readers write Noor's <poem>) set as a poem:
     *   centred, each hemistich as wide as the longest, the blank lines around it dropped.
     * A mark that runs over a line break or into a poem closes at the line's end and opens again on the next.
     */
    public static function text(string $text, ?array $author = null, ?int $work = null): HtmlString
    {
        $was = self::$work;
        self::$work = $work;
        try {
            return self::lines($text, $author);
        } finally {
            self::$work = $was;
        }
    }

    /**
     * The words of the lines before, for a source whose citations are read by a copy line that may end lines earlier
     * (config page_links.<code>.contextual.across_lines, Dena's «[ف: …]», step 14.559); null where none is.
     */
    private static ?string $carry = null;

    private static function lines(string $text, ?array $author): HtmlString
    {
        $stack = [];
        $parts = [];
        $was = self::$carry;
        self::$carry = self::$citing && config('page_links.' . self::$citing . '.contextual.across_lines') ? '' : null;
        try {
            return self::linesOf($text, $author, $stack, $parts);
        } finally {
            self::$carry = $was;
        }
    }

    private static function linesOf(string $text, ?array $author, array $stack, array $parts): HtmlString
    {
        foreach (explode("\n", $text) as $line) {
            if (str_contains($line, "\t")) {
                if (($parts[array_key_last($parts) ?? -1]['poem'] ?? false) === false) {
                    // the blank line before a poem goes; so does the one after it, below
                    while ($parts && end($parts)['html'] === '' && ! end($parts)['poem']) {
                        array_pop($parts);
                    }
                    $parts[] = ['poem' => true, 'html' => '', 'verses' => []];
                }
                $parts[array_key_last($parts)]['verses'][] = array_map(fn ($h) => self::inline(trim($h), $stack, $author), explode("\t", $line));
                continue;
            }
            $plain = PageMarks::strip($line);
            if (trim($plain) === '') {
                // a blank line, or one with only a mark's opening or closing: its marks still count, its text is none
                self::inline($line, $stack, $author);
                if (! ($parts && end($parts)['poem'])) {
                    $parts[] = ['poem' => false, 'html' => ''];
                }
                continue;
            }
            $parts[] = ['poem' => false, 'html' => ! $stack && $plain === $line && preg_match('/\p{Latin}/u', $line) && ! preg_match('/\p{Arabic}/u', $line)
                ? '<span dir="ltr" class="book-sheet__latin">' . e($line) . '</span>'
                : self::inline($line, $stack, $author)];
        }

        // a poem is a block of its own: no line break before or after it
        $html = '';
        foreach ($parts as $i => $part) {
            if ($part['poem']) {
                $html .= self::poem($part['verses']);
                continue;
            }
            $html .= ($i > 0 && ! $parts[$i - 1]['poem'] ? "\n" : '') . $part['html'];
        }

        return new HtmlString($html);
    }

    /**
     * A poem as the pages set it: its verses, each a list of hemistichs already as HTML, in one grid of two columns,
     * centred, each hemistich as wide as the longest (.book-poem in app.css), stepped by resources/js/poem-fit.js when
     * too wide. A lone hemistich (a verse's other half cut off, a mesra' ending a stanza) keeps a cell of its own, so the
     * verses after it stay in their columns. The page texts (lines()) and the verses of the records' fields
     * (App\Support\Verses, backlog item 120) both use it.
     *
     * @param  array<int, array<int, string>>  $verses
     */
    public static function poem(array $verses): string
    {
        $html = '';
        foreach ($verses as $verse) {
            foreach ($verse as $h) {
                $html .= '<span class="book-poem__h">' . $h . '</span>';
            }
        }

        return '<span class="book-poem" data-poem>' . $html . '</span>';
    }

    /**
     * One line (or hemistich) with its marks as elements; $stack holds the marks still open when it ends. The author's
     * mark, when its text is the one $author names, is kept on the stack with the person's page («SB\0url\0title»).
     */
    private static function inline(string $line, array &$stack, ?array $author = null): string
    {
        $html = implode('', array_map(fn ($kind) => self::openTag($kind, false), $stack));
        $tokens = preg_split('/(\x{E020}[^\x{E021}]*\x{E021}|\x{E022})/u', $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        // the words of the line before each piece: a citation read by the words before it («… المرعشي … رقم ٤٦٣٨ ، ذكرت في
        // فهرسها ١٢ / ٢٠٦», step 14.532) looks back past a link that parts it from them
        $before = self::$carry ?? '';
        foreach ($tokens as $i => $token) {
            if ($token === "\u{E022}") {
                if ($stack) {
                    $html .= self::closeTag(array_pop($stack));
                }
            } elseif (str_starts_with($token, "\u{E020}")) {
                $kind = mb_substr($token, 1, -1);
                if ($kind === 'SB' && $author && trim($tokens[$i + 1] ?? '') === $author['name']) {
                    $kind .= "\0{$author['url']}\0{$author['title']}\0person";
                }
                $stack[] = $kind;
                $html .= self::openTag($kind);
            } else {
                $html .= in_array('latin', $stack, true) ? e($token) : self::prose($token, $before);
                $before .= $token;
            }
        }
        if (self::$carry !== null) {
            self::$carry = mb_substr($before . "\n", -2000);
        }

        return $html . implode('', array_map([self::class, 'closeTag'], array_reverse($stack)));
    }

    /**
     * Running text in Persian digits, with the citations of the site's sources in it linked (backlog item 102): to the
     * cited page's text when the site has it, else to the page in the viewer.
     */
    /** The source whose page is shown, whose way of citing the others its citations are read by (step 14.57). */
    private static ?string $citing = null;

    public static function citing(?string $code): void
    {
        self::$citing = $code;
    }

    private static function prose(string $text, string $before = ''): string
    {
        if (! preg_match('/[0-9۰-۹٠-٩]/u', $text)) {
            return e(Fa::digits($text));
        }
        $html = '';
        // a citation with its copy tag is kept on one line with the stops right after it (step 14.510): the tag is an
        // inline block, and a browser may wrap a «]» or «.» after it to the next line on its own
        $glued = false;
        foreach (BibliographyLinks::inProse($text, self::$citing, $before) as $seg) {
            $label = e(Fa::digits($seg['text']));
            if ($glued) {
                preg_match('/^[\]).،؛:»!؟]*/u', $label, $stops);
                $html .= $stops[0] . '</span>';
                $label = substr($label, strlen($stops[0]));
                $glued = false;
                if ($label === '') {
                    continue;
                }
            }
            $cite = $seg['cite'] ?? null;
            // a volume is looked up once for the page's citations of it (step 14.504); a volume registered more than
            // once (Astan Quds' volume 1, whole and in parts) is each of its rows
            $volumes = $cite ? self::$volumes["{$cite['source']}|{$cite['volume']}"] ??= SourceVolume::with('source')
                ->whereHas('source', fn ($q) => $q->where('code', $cite['source']))->where('volume_number', $cite['volume'])->orderBy('id')->get() : collect();
            $paged = $volumes->first(fn (SourceVolume $v) => self::exists($v, $cite['page'], self::$paged[$v->id] ??= self::hasPageTexts($v)));
            // a citation read but not linked (a catalogue cited only in this source's page texts, step 14.57): the page
            // in the viewer when the site has the volume's images (step 14.505), and the copy of the entry's work on it
            $plain = $cite && ! isset($seg['url']) && ! isset($seg['viewer']);
            $viewer = $plain ? self::image($volumes, $cite['page']) : ($seg['viewer'] ?? null);
            $copy = $plain ? self::copy($cite) : null;
            if ($copy && ($paged || $viewer)) {
                $html .= '<span class="book-sheet__glue">';
                $glued = true;
            }
            if ($paged) {
                $html .= '<a href="' . e(route('source-pages.show', [$cite['source'], $cite['volume'], $cite['page']])) . '" class="book-sheet__cite" data-cite>' . $label . '</a>';
            } elseif ($viewer) {
                $html .= '<a href="#" class="book-sheet__cite" data-cite onclick="event.preventDefault(); window.dispatchEvent(new CustomEvent(\'open-catalog-viewer\', { detail: '
                    . e(json_encode($viewer, JSON_UNESCAPED_UNICODE)) . ' }))">' . $label . '</a>';
            } elseif ($copy) {
                // no page of the catalogue on the site: the citation is the copy's
                $html .= '<a href="' . e($copy['url']) . '" class="book-sheet__cite" title="' . e($copy['title']) . '" data-cite="copy">' . $label . '</a>';
                $copy = null;
            } else {
                $html .= $label;
            }
            if ($copy) {
                $html .= '<a href="' . e($copy['url']) . '" class="book-sheet__copy" title="' . e($copy['title']) . '" data-cite="copy">' . e(__('نسخه')) . '</a>';
            }
        }

        return $html . ($glued ? '</span>' : '');
    }

    /** The cited page in the page viewer, when one of the volume's rows has its images and holds the page (as SourceEntry::viewer). */
    private static function image(Collection $volumes, int $page): ?array
    {
        $volume = $volumes->first(function (SourceVolume $v) use ($page) {
            $last = $v->page_last ?: ($v->pages_count ? ($v->page_first ?: 1) + $v->pages_count - 1 : null);

            return $v->facsimile_code && $v->source?->hasPageImages() && $page >= ($v->page_first ?: 1) && ($last === null || $page <= $last);
        });

        return $volume ? ['catalog' => $volume->facsimile_code, 'catalogName' => $volume->source->shown_name,
            'volume' => $volume->volume_number, 'page' => $page] : null;
    }

    /** @var array<string, Collection<int, SourceVolume>> the cited volumes, by «code|volume», and whether each has page texts, for the page being shown */
    private static array $volumes = [];

    private static array $paged = [];

    /** The work of the entry whose text text() reads, while it reads it (step 14.504). */
    private static ?int $work = null;

    /**
     * The copies of other catalogues the page's citations point to (step 14.504): [«code|volume|page» => [work => [url,
     * title]]], from the entries those catalogues' copies have (source_entries, made from Fankha's «[ف: 26 - 218]»)
     * where the site has no text or image of the cited page.
     */
    private static array $copies = [];

    /**
     * A cited page of a catalogue the site has no page of («مرعشی 3-2» in the Masjid-e A'zam catalogue), as the copy
     * of the citing entry's work its entries put on that page: one query for the page's citations, one for the copies.
     * A page holding no copy of that work, or more than one, leaves the citation plain.
     */
    private static function copies(array $blocks, string $citing): array
    {
        $wanted = [];
        foreach ($blocks as $block) {
            foreach (empty($block['marks']) ? [] : self::pieces($block) as $piece) {
                if (isset($piece['url']) || empty($piece['work']) || ! preg_match('/[0-9۰-۹٠-٩]/u', $piece['text'])) {
                    continue;
                }
                foreach (BibliographyLinks::inProse($piece['text'], $citing) as $seg) {
                    $cite = $seg['cite'] ?? null;
                    if ($cite && ! isset($seg['url']) && ! isset($seg['viewer'])) {
                        $wanted[$cite['source']][$cite['volume']][$cite['page']] = true;
                    }
                }
            }
        }
        if (! $wanted) {
            return [];
        }
        $ids = Source::whereIn('code', array_keys($wanted))->pluck('id', 'code');
        $rows = DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')
            ->where('e.citable_type', Manuscript::class)->where('e.role', SourceEntry::ROLE_ENTRY)
            ->where('e.status', '!=', SourceEntry::STATUS_REJECTED)->whereNotNull('m.work_id')
            ->where(function ($q) use ($wanted, $ids) {
                foreach ($wanted as $code => $volumes) {
                    foreach ($volumes as $volume => $pages) {
                        foreach (array_keys($pages) as $page) {
                            // an entry runs on over a few pages at most: the index on source, volume and first page
                            $q->orWhere(fn ($q) => $q->where('e.source_id', $ids[$code] ?? 0)->where('e.volume_number', $volume)
                                ->whereBetween('e.page_start', [$page - 30, $page])->whereRaw('coalesce(e.page_end, e.page_start) >= ?', [$page]));
                        }
                    }
                }
            })->get(['e.source_id', 'e.volume_number', 'e.page_start', 'e.page_end', 'e.citable_id', 'm.work_id']);

        $codes = $ids->flip();
        $found = [];
        foreach ($wanted as $code => $volumes) {
            foreach ($volumes as $volume => $pages) {
                foreach (array_keys($pages) as $page) {
                    foreach ($rows as $r) {
                        if ($codes[$r->source_id] === $code && (int) $r->volume_number === $volume && $r->page_start <= $page && ($r->page_end ?? $r->page_start) >= $page) {
                            $found["{$code}|{$volume}|{$page}"][(int) $r->work_id][(int) $r->citable_id] = true;
                        }
                    }
                }
            }
        }
        $one = collect($found)->flatMap(fn ($works) => collect($works)->filter(fn ($copies) => count($copies) === 1)->map(fn ($copies) => array_key_first($copies)))->values();
        $manuscripts = Manuscript::with(['work:id,primary_title,clean_title', 'libraryRecord:id,name'])->whereIn('id', $one->unique())->get()->keyBy('id');

        $copies = [];
        foreach ($found as $key => $works) {
            foreach ($works as $work => $held) {
                if (count($held) === 1 && ($m = $manuscripts->get(array_key_first($held)))) {
                    $copies[$key][$work] = ['url' => route('manuscripts.show', $m), 'title' => trim(match (true) {
                        $m->libraryRecord && $m->shelfmark => __('نسخۀ :work در :library، ش :shelfmark', ['work' => $m->work?->primary_title ?? '', 'library' => $m->libraryRecord->tr('name'), 'shelfmark' => $m->shownShelfmark()]),
                        (bool) $m->libraryRecord => __('نسخۀ :work در :library', ['work' => $m->work?->primary_title ?? '', 'library' => $m->libraryRecord->tr('name')]),
                        (bool) $m->shelfmark => __('نسخۀ :work، ش :shelfmark', ['work' => $m->work?->primary_title ?? '', 'shelfmark' => $m->shownShelfmark()]),
                        default => __('نسخۀ :work', ['work' => $m->work?->primary_title ?? '']),
                    })];
                }
            }
        }

        return $copies;
    }

    /** The copy a citation points to, for the work of the entry being read. */
    private static function copy(array $cite): ?array
    {
        return self::$work ? self::$copies["{$cite['source']}|{$cite['volume']}|{$cite['page']}"][self::$work] ?? null : null;
    }

    /** A mark's opening element; $first false for a mark opened again on the next line, which takes no id. */
    private static function openTag(string $kind, bool $first = true): string
    {
        if (str_contains($kind, "\0")) {
            [$noor, $url, $title, $record, $id] = array_pad(explode("\0", $kind), 5, null);

            return '<a href="' . e($url) . '"' . ($id && $first ? ' id="' . $id . '"' : '') . ' class="book-sheet__mark book-sheet__mark--' . $record . '" title="' . e($title) . '" data-noor="' . e($noor) . '" data-record-link="' . $record . '">';
        }
        if (str_starts_with($kind, 'ayah')) {
            $label = Quran::label(trim(substr($kind, 4)));

            return '<span class="book-ayah"' . ($label ? ' title="' . e($label) . '"' : '') . ' data-ayah="' . e(trim(substr($kind, 4))) . '">';
        }

        return match ($kind) {
            'hadith' => '<span class="book-hadith">',
            'latin' => '<bdi dir="ltr" class="book-latin">',
            default => '<span data-noor="' . e($kind) . '">',
        };
    }

    private static function closeTag(string $kind): string
    {
        return match (true) {
            $kind === 'latin' => '</bdi>',
            str_contains($kind, "\0") => '</a>',
            default => '</span>',
        };
    }

    /**
     * The block cut at its marks: plain text, and the marked lines with their record. A piece of plain text carries the
     * work of the entry it stands in, the work of the last line marked before it or, at the head of the page, of the entry
     * running on from the page before (step 14.504), which its citations of
     * other catalogues' copies are read for (copies()).
     *
     * @return list<array{text: string, url?: string, kind?: string, title?: string, work?: ?int}>
     */
    public static function pieces(array $block): array
    {
        $pieces = [];
        $from = 0;
        $work = $block['work'] ?? null;
        $previous = null;
        foreach ($block['marks'] ?? [] as $mark) {
            if ($mark['at'] > $from) {
                $pieces[] = ['text' => mb_substr($block['text'], $from, $mark['at'] - $from), 'work' => $work];
            }
            $marked = mb_substr($block['text'], $mark['at'], $mark['length']);
            // a line marked to its end may end in its citations, «۱ـ لغزالزبدة … ( ذریعه ۱۸: ۳۳۴ ـ سپه ۵: ۴۷۹ …)» in
            // Malek's collections: the mark stops before them, and they are read as the rest of the text is (step 14.613)
            $cut = $mark['kind'] === 'catalogue' ? null : self::citationsAt($marked);
            $pieces[] = ['text' => $cut ? mb_substr($marked, 0, $cut) : $marked] + $mark;
            if ($cut) {
                $pieces[] = ['text' => mb_substr($marked, $cut), 'work' => $mark['work'] ?? $work];
            }
            $from = $mark['at'] + $mark['length'];
            // an author's line right under a heading keeps the heading's work: the same «از: …» under two works of the
            // page is claimed by them in the entries' order, not the order printed (step 14.507)
            $underHeading = $mark['kind'] === 'person' && ($previous['kind'] ?? null) === 'work';
            $work = $mark['kind'] === 'catalogue' || $underHeading ? $work : ($mark['work'] ?? null);
            $previous = $mark;
        }
        $pieces[] = ['text' => mb_substr($block['text'], $from), 'work' => $work];

        return array_values(array_filter($pieces, fn ($p) => $p['text'] !== ''));
    }

    /**
     * Where the citations in a marked line begin: at the «(» or «[» that opens the first citation read in it, else at
     * the citation itself; null when none is read, when it would leave the mark no words, or when the words after the
     * cut read none on their own.
     */
    private static function citationsAt(string $text): ?int
    {
        if (! preg_match('/[0-9۰-۹٠-٩]/u', $text)) {
            return null;
        }
        $at = 0;
        foreach (BibliographyLinks::inProse($text, self::$citing) as $seg) {
            if (isset($seg['cite'])) {
                $head = mb_substr($text, 0, $at);
                $open = max((int) mb_strrpos($head, '('), (int) mb_strrpos($head, '['));
                $cut = $open > 0 ? $open : $at;
                // a citation read by the words before it (Dena's «[ف: …]» by its copy's library) stays in the mark
                $read = array_filter(BibliographyLinks::inProse(mb_substr($text, $cut), self::$citing), fn ($s) => isset($s['cite']));

                return trim(mb_substr($text, 0, $cut)) !== '' && $read ? $cut : null;
            }
            $at += mb_strlen($seg['text']);
        }

        return null;
    }

    /**
     * The lines of the records made from this page: each source entry on it is found by the first line of its text
     * (a work's heading in entry_text, a copy's line in copy_text), and a heading shared by a catalogue's copies
     * («1- القرآن الکریم») links their work, and a work's author line in Fankha («شیروانی، محمد بن حسن، 1033 - 1098
     * قمری»), which opens with the author's name as the site has it, or a catalogue copy's «از: …» line that names its
     * work's one author, links the person. A line is marked to its end, once.
     */
    private static function marks(string $text, Source $source, SourceVolume $volume, int $page, ?int &$carried = null, bool $citations = true): array
    {
        // an entry is read from its first page on; a catalogue's entries are short, so a few pages back is enough, but
        // a copy may stand far after its work's heading (Golpaygani prints a work's copies one after another, step 14.206)
        // by its volume, or by the volume's number where it has none (a one-volume catalogue Fankha cites by page alone)
        $entries = SourceEntry::with('citable')->where('source_id', $source->id)
            ->where(fn ($q) => $q->where('source_volume_id', $volume->id)->orWhere(fn ($q) => $q->whereNull('source_volume_id')->where('volume_number', $volume->volume_number)))
            ->where(fn ($q) => $q->whereBetween('page_start', [$page - 5, $page])
                ->orWhere(fn ($q) => $q->whereBetween('page_start', [$page - 40, $page - 6])->where('shelfmark_page', $page)))->where('role', SourceEntry::ROLE_ENTRY)->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->get()->filter(fn (SourceEntry $e) => $e->citable && in_array($page, array_filter([$e->text_page, $e->shelfmark_page, $e->page_start]), true)
                || ($e->citable && $e->page_start <= $page && ($e->page_end ?? $e->page_start) >= $page))
            ->sortBy('id');
        $entries->loadMorph('citable', [Manuscript::class => ['work:id,primary_title,clean_title,author_id', 'work.author', 'work.authors', 'libraryRecord:id,name', 'scribe'],
            \App\Models\Work::class => ['author', 'authors']]);
        // the work of the entry that runs on from the page before, whose text opens the page (step 14.504)
        $works = $entries->filter(fn (SourceEntry $e) => $e->page_start < $page)
            ->map(fn (SourceEntry $e) => $e->citable instanceof Manuscript ? $e->citable->work_id : $e->citable->id)->filter()->unique();
        $carried = $works->count() === 1 ? (int) $works->first() : null;

        $wanted = [];
        foreach ($entries as $e) {
            $first = fn (?string $t) => trim((string) strtok(trim((string) $t), "\n"));
            if ($e->citable instanceof Manuscript) {
                $wanted[] = [$first($e->copy_text), route('manuscripts.show', $e->citable), 'manuscript', $first($e->copy_text), 'work' => $e->citable->work_id];
                $heading = $first($e->entry_text);
                if (preg_match('/^\(\s*[0-9۰-۹]+(?:\s*\/\s*[0-9۰-۹]+)?\s*\)$/u', $heading)) {
                    // the Majlis catalogue opens an entry with the copy's number, «(۸۹۱۷)» (step 14.511): it is the copy's,
                    // and the work's heading is the treatise's numbered line under it, «۲. اجازه به مهنا …»
                    $wanted[] = [$heading, route('manuscripts.show', $e->citable), 'manuscript',
                        implode('، ', array_filter([$e->citable->work?->primary_title, __('ش') . ' ' . Num::digits((string) ShownShelfmark::text($e->citable->shelfmark, $e->citable->library, $e->citable->city))])), 'work' => $e->citable->work_id];
                    $heading = collect(explode("\n", (string) $e->entry_text))->map(fn ($l) => trim($l))
                        ->first(fn ($l) => preg_match('/^[0-9۰-۹]+\s*[.\-ـ]\s*\S/u', $l)) ?? '';
                }
                if ($e->citable->work && $heading !== '') {
                    $wanted[] = [$heading, route('works.show', $e->citable->work), 'work', $e->citable->work->primary_title, 'work' => $e->citable->work_id];
                }
                // a catalogue's author line under the heading (steps 14.507, 14.511): the work's one author, when the
                // line names him as authors() reads al-Dhari'a's mark; the name alone is linked
                $people = $e->citable->work ? collect([$e->citable->work->author, ...($e->citable->work->authors ?? [])])->filter()->unique('id') : collect();
                if ($people->count() === 1 && ($found = self::authorSpan((string) $e->entry_text, $people->first()))) {
                    $wanted[] = [$found[0], route('people.show', $people->first()), 'person', $people->first()->tr('name'), $e->id,
                        'work' => $e->citable->work_id, 'span' => [$found[1], $found[2]], 'person' => $people->first()->id];
                }
            } else {
                $wanted[] = [$first($e->entry_text), route('works.show', $e->citable), 'work', $e->citable->primary_title ?? $first($e->entry_text), 'work' => $e->citable->id];
                // its authors' lines, each the first of the entry's lines that opens with the author's name
                $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $e->entry_text))));
                foreach (collect([$e->citable->author, ...($e->citable->authors ?? [])])->filter()->unique('id') as $person) {
                    $line = $person->name ? collect($lines)->first(fn ($l) => str_starts_with($l, $person->name)) : null;
                    if ($line) {
                        // the same author's line under another work is that work's: claimed once for each
                        $wanted[] = [$line, route('people.show', $person), 'person', $person->tr('name'), $e->id, 'work' => $e->citable->id, 'person' => $person->id];
                    }
                }
            }
        }

        // a line printed twice («● الفرائض / فقه / عربی» of two authors) is claimed in turn, in the entries' order
        $marks = [];
        $seen = [];
        $after = [];
        foreach ($wanted as $w) {
            [$line, $url, $kind, $title] = $w;
            $needle = mb_substr($line, 0, 40);
            $key = $needle . "\0" . $url . "\0" . ($w[4] ?? '');
            if (mb_strlen($needle) < 4 || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $at = mb_strpos($text, $needle, $after[$needle] ?? 0);
            // the line, at its start, not inside another
            while ($at !== false && $at > 0 && mb_substr($text, $at - 1, 1) !== "\n") {
                $at = mb_strpos($text, $needle, $at + 1);
            }
            if ($at === false) {
                continue;
            }
            $after[$needle] = $at + 1;
            $end = mb_strpos($text, "\n", $at);
            $length = ($end === false ? mb_strlen($text) : $end) - $at;
            // a name inside its line (authorSpan()), where the page prints it as the entry's text has it
            if (isset($w['span'])) {
                [$offset, $length] = $w['span'];
                if (mb_substr($text, $at + $offset, $length) !== mb_substr($line, $offset, $length)) {
                    continue;
                }
                $at += $offset;
            }
            $marks[] = ['at' => $at, 'length' => $length, 'url' => $url, 'kind' => $kind, 'title' => $title, 'work' => $w['work'] ?? null, 'person' => $w['person'] ?? null];
        }
        usort($marks, fn ($a, $b) => $a['at'] <=> $b['at']);

        // overlapping lines keep the first
        $kept = [];
        foreach ($marks as $m) {
            if (! $kept || $m['at'] >= end($kept)['at'] + end($kept)['length']) {
                $kept[] = $m;
            }
        }

        $kept = self::headings($text, $kept, $entries);

        return self::scribes($text, $citations ? self::citations($text, $kept, $entries) : $kept, $entries);
    }

    /**
     * A work's author named in its own heading (step 14.717), as the Malek catalogue prints it: «۲ ـ اسرار التجوید (عربی) :
     * احمدبن زین‌الدین احسائی ، در شش فصل …», «۲ـ مصباح الالغاز از محمد صادق اصفهانی ، …»; the name after « : » or
     * « از », up to a comma, a bracket, a digit or the first word of prose, when it names the work's one author (names(),
     * or the whole of his nisba: «شیخ بهائی»). «از همو» links that author too, when the heading before was his work's.
     * The heading's link is cut around the name.
     */
    private static function headings(string $text, array $marks, Collection $entries): array
    {
        $authors = [];
        foreach ($entries as $e) {
            $work = $e->citable instanceof Manuscript ? $e->citable->work : ($e->citable instanceof \App\Models\Work ? $e->citable : null);
            $people = $work ? collect([$work->author, ...($work->authors ?? [])])->filter()->unique('id') : collect();
            if ($people->count() === 1) {
                $authors[$work->id] = $people->first();
            }
        }
        $norm = fn (string $s) => preg_replace('/[\s\x{200C}ـ]+/u', '', strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']));
        $added = [];
        $before = null;
        foreach ($marks as $m) {
            if ($m['kind'] !== 'work') {
                continue;
            }
            $person = $authors[$m['work'] ?? 0] ?? null;
            [$previous, $before] = [$before, $person];
            $line = mb_substr($text, $m['at'], $m['length']);
            if (! $person || ! preg_match('/^[0-9۰-۹]+\s*[ـ\-.]\s*\S.*?(?:\s:\s*(?:از\s+)?|\sاز\s+)/u', $line, $cue)) {
                continue;
            }
            $from = mb_strlen($cue[0]);
            $from += mb_strlen(mb_substr($line, $from)) - mb_strlen(ltrim(mb_substr($line, $from)));
            $name = preg_split('/\s*(?:[،,.(:؛«]|\s-\s|[0-9۰-۹])/u', mb_substr($line, $from), 2)[0];
            $name = preg_split('/\s(?:در|به|بخط|که|است|تحریر|تألیف|تالیف|نگارش|ترجمه|متوف[یا]|درگذشت\S*|درگـذشت\S*)(?:\s|$)/u', $name . ' ', 2)[0];
            // prose run on after the name («حسین وفائی‌که …», «… بروجردی یادشده»): the last words that are not in his names
            $known = '|' . implode('|', array_map(fn ($n) => $norm(str_replace('،', '', (string) $n)), [(string) $person->name, ...($person->aliases ?? [])])) . '|';
            $words = preg_split('/\s+/u', trim($name));
            while (count($words) > 1) {
                $last = preg_replace('/\x{200C}(?:که|است)$/u', '', end($words));
                if (mb_strlen($norm($last)) >= 3 && str_contains($known, $norm($last))) {
                    $words[count($words) - 1] = $last;
                    break;
                }
                array_pop($words);
            }
            // the first words of the name as printed, whatever its spaces
            if (! preg_match('/^\S+(?:\s+\S+){' . (count($words) - 1) . '}/u', trim($name), $kept)) {
                continue;
            }
            $name = preg_replace('/\x{200C}(?:که|است)$/u', '', $kept[0]);
            $name = preg_replace('/[\s\x{200C}]+$/u', '', $name);
            // «محمدبن …», «علی‌بن …»: the name as names() reads it
            $plain = preg_replace('/(?<=\p{L})\x{200C}?(ابن|بن)(?=\s)/u', ' $1', $name);
            $nisba = trim(explode('،', (string) $person->name)[0]);
            $same = $name === 'همو' ? $previous?->id === $person->id
                : mb_strlen($name) >= 3 && (self::names($person, $plain) || (mb_strlen($norm($nisba)) >= 5 && $norm($name) === $norm($nisba)));
            if ($same) {
                $added[] = ['at' => $m['at'] + $from, 'length' => mb_strlen($name), 'url' => route('people.show', $person), 'kind' => 'person',
                    'title' => $person->tr('name'), 'work' => $m['work'], 'person' => $person->id, 'role' => 'author'];
            }
        }

        return self::cutAround($marks, $added, 'work');
    }

    /**
     * A copy's scribe, linked to his person inside the copy's lines (step 14.711, decision 2 of the plan
     * page-text-linking-all-sources): the copy's `scribe_name` as printed, looked for from the copy's line to the next
     * copy's, when the copy has one scribe and he is a person. «کا: محمد مهدی اصطهباناتی، تا: …» in Fankha,
     * «نسخ ابراهیم بن اسماعیل در 1032» in Masjid-e A'zam, «کاتب: …» in the Majlis catalogue. A name inside the copy's
     * own line cuts that line's link in two around it: the line keeps its copy, the name goes to the person.
     */
    private static function scribes(string $text, array $marks, Collection $entries): array
    {
        $byUrl = $entries->filter(fn (SourceEntry $e) => $e->citable instanceof Manuscript)->keyBy(fn (SourceEntry $e) => route('manuscripts.show', $e->citable));
        // to the next copy: a collection in Masjid-e A'zam opens with its number, «( شماره 5 )», then its treatises, and
        // its hand and scribe come after them
        // (the Majlis catalogue opens a collection with its number, «(۸۸۰۱)», and its copy's line comes after the
        // treatises: both are the same copy's marks)
        $copies = array_filter($marks, fn ($m) => $m['kind'] === 'manuscript');
        $added = [];
        $seen = [];
        foreach ($marks as $m) {
            $copy = $m['kind'] === 'manuscript' ? $byUrl->get($m['url'])?->citable : null;
            if (! $copy || isset($seen[$copy->id]) || ! $copy->scribe || $copy->has_other_scribes) {
                continue;
            }
            $seen[$copy->id] = true;
            $name = trim((string) $copy->scribe_name);
            $single = ! preg_match('/\s/u', $name);
            if (mb_strlen($name) < 4 || preg_match('/^(?:مؤلف|مولف|المؤلف|ناشناخته|نامعلوم|بی‌نام|بی نام)$/u', $name)) {
                continue;
            }
            $end = min([...array_map(fn ($c) => $c['at'], array_filter($copies, fn ($c) => $c['at'] > $m['at'] && $c['url'] !== $m['url'])), $m['at'] + 3000, mb_strlen($text)]);
            // the name as printed, whatever its spaces and half-spaces («نور الله», «نورالله») and its Arabic letters
            $letters = preg_split('//u', preg_replace('/[\s\x{200C}]+/u', '', $name), -1, PREG_SPLIT_NO_EMPTY);
            $pattern = '/' . implode('[\s\x{200C}]*', array_map(fn ($c) => ['ی' => '[یيى]', 'ي' => '[یيى]', 'ى' => '[یيى]', 'ک' => '[کك]', 'ك' => '[کك]',
                'ه' => '[هة]', 'ة' => '[هة]', 'ا' => '[اأإآ]', 'أ' => '[اأإآ]', 'إ' => '[اأإآ]', 'آ' => '[اأإآ]'][$c] ?? preg_quote($c, '/'), $letters)) . '/u';
            $at = false;
            $length = 0;
            $window = mb_substr($text, $m['at'], $end - $m['at']);
            if (preg_match_all($pattern, $window, $found, PREG_OFFSET_CAPTURE)) {
                foreach ($found[0] as [$match, $byte]) {
                    $here = $m['at'] + mb_strlen(substr($window, 0, $byte));
                    $before = mb_substr($text, max(0, $here - 12), min(12, $here));
                    $after = mb_substr($text, $here + mb_strlen($match), 1);
                    // a whole name, not part of a longer word; a name of one word only after the cue that names the scribe
                    $whole = ! preg_match('/[\p{L}\p{M}]$/u', $before) && ! preg_match('/^[\p{L}\p{M}]/u', $after);
                    $cued = preg_match('/(?:کا|کاتب|الكاتب|الناسخ|ناسخ|بخط|به خط|خط|نسخ|نستعلیق|شکسته|ثلث|رقاع|ریحان|تعلیق)\s*[:：]?\s*$/u', $before);
                    if ($whole && (! $single || $cued)) {
                        [$at, $length] = [$here, mb_strlen($match)];
                        break;
                    }
                }
            }
            // the treatises of one collection, each a record, share its copy's line: the name is linked once
            if ($at === false || collect($added)->contains(fn ($a) => $a['at'] === $at)) {
                continue;
            }
            $added[] = ['at' => $at, 'length' => $length, 'url' => route('people.show', $copy->scribe), 'kind' => 'person',
                'title' => $copy->scribe->tr('name'), 'work' => $m['work'] ?? null, 'person' => $copy->scribe->id, 'role' => 'scribe'];
        }
        return self::cutAround($marks, $added, 'manuscript');
    }

    /**
     * Names found inside the page's marks (a scribe in his copy's line, an author in his work's heading): a mark of
     * $kind is cut around each name inside it, and keeps its link on both sides; a name inside another kind of mark, or
     * across a mark's edge, is left unlinked.
     */
    private static function cutAround(array $marks, array $added, string $kind): array
    {
        if (! $added) {
            return $marks;
        }

        $out = [];
        foreach ($marks as $m) {
            $inside = array_values(array_filter($added, fn ($a) => $a['at'] >= $m['at'] && $a['at'] + $a['length'] <= $m['at'] + $m['length']));
            if (! $inside) {
                $out[] = $m;

                continue;
            }
            if ($m['kind'] !== $kind) {
                $added = array_values(array_filter($added, fn ($a) => ! in_array($a, $inside, true)));
                $out[] = $m;

                continue;
            }
            $from = $m['at'];
            foreach ($inside as $a) {
                if ($a['at'] > $from) {
                    $out[] = ['at' => $from, 'length' => $a['at'] - $from] + $m;
                }
                $from = $a['at'] + $a['length'];
            }
            if ($m['at'] + $m['length'] > $from) {
                $out[] = ['at' => $from, 'length' => $m['at'] + $m['length'] - $from] + $m;
            }
        }
        // a name across a mark's edge is left unlinked
        $added = array_values(array_filter($added, fn ($a) => ! collect($marks)->contains(fn ($m) => $a['at'] < $m['at'] + $m['length'] && $m['at'] < $a['at'] + $a['length']
            && ! ($m['kind'] === $kind && $a['at'] >= $m['at'] && $a['at'] + $a['length'] <= $m['at'] + $m['length']))));
        $out = [...$out, ...$added];
        usort($out, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $out;
    }

    /**
     * A copy's «[ف: 26 - 218]» (backlog item 102, part 2): the page of its library's catalogue it cites, as the entry
     * made from that citation (origin fankha_citation, whose citation_text is the bracket as printed) has it, when the
     * site has that page's text or image. It is looked for in the copy's lines, from its line to the next copy's; on the
     * copy's line itself («ش 714، نسخ… [ف: 3 - 12]») the line's mark ends before it.
     */
    private static function citations(string $text, array $marks, Collection $entries): array
    {
        $copies = $entries->filter(fn (SourceEntry $e) => $e->citable instanceof Manuscript)->pluck('citable_id')->unique();
        if ($copies->isEmpty()) {
            return $marks;
        }
        $cited = SourceEntry::with(['source', 'sourceVolume'])->where('citable_type', Manuscript::class)->whereIn('citable_id', $copies)
            ->whereIn('origin', SourceEntry::CITED_ORIGINS)->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->whereNotNull('page_start')->whereNotNull('citation_text')->get()->groupBy('citable_id');
        $byUrl = $entries->filter(fn (SourceEntry $e) => $e->citable instanceof Manuscript)->keyBy(fn (SourceEntry $e) => route('manuscripts.show', $e->citable));

        $added = [];
        $starts = array_column(array_filter($marks, fn ($m) => $m['kind'] === 'manuscript'), 'at');
        foreach ($marks as $i => $m) {
            if ($m['kind'] !== 'manuscript' || ! ($copy = $byUrl->get($m['url']))) {
                continue;
            }
            $end = min([...array_filter($starts, fn ($at) => $at > $m['at']), mb_strlen($text)]);
            foreach ($cited->get($copy->citable_id, []) as $c) {
                $needle = trim($c->citation_text);
                $at = mb_strpos(mb_substr($text, $m['at'], $end - $m['at']), $needle);
                $url = $c->pageTextUrl();
                $viewer = $url ? null : $c->viewer();
                if ($at === false || mb_strlen($needle) < 4 || (! $url && ! $viewer)) {
                    continue;
                }
                $at += $m['at'];
                if ($at < $m['at'] + $m['length']) {
                    $marks[$i]['length'] = mb_strlen(rtrim(mb_substr($text, $m['at'], $at - $m['at'])));
                }
                // inside the brackets, as the prose citations are
                $added[] = ['at' => $at + 1, 'length' => mb_strlen($needle) - 2, 'url' => $url ?? '#', 'kind' => 'catalogue',
                    'title' => $c->cardLabel(), 'viewer' => $viewer];
                break;
            }
        }
        $marks = [...$marks, ...$added];
        usort($marks, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $marks;
    }

    /** The page text of a page the viewer shows (its volume's facsimile_code), when the site has that page's text. */
    public static function urlForViewer(array $viewer): ?string
    {
        $volume = SourceVolume::with('source')->where('facsimile_code', $viewer['catalog'] ?? null)->where('volume_number', (int) ($viewer['volume'] ?? 0))->first();

        return $volume?->source && self::exists($volume, (int) $viewer['page'])
            ? route('source-pages.show', [$volume->source->code, $volume->volume_number, (int) $viewer['page']]) : null;
    }

    /** Whether the volume has a printed page, as the text page and the links to it judge. */
    public static function exists(SourceVolume $volume, int $page, ?bool $paged = null): bool
    {
        return ($paged ?? self::hasPageTexts($volume))
            ? DB::table('source_pages')->where('source_volume_id', $volume->id)->where('page', $page)->exists()
            : SourceItem::where('source_volume_id', $volume->id)->where('page_start', '<=', $page)->where('page_end', '>=', $page)->exists();
    }

    /** «ستون» or «ص», as the source numbers its pages. */
    public function unit(): string
    {
        return $this->source->unit === 'ستون' ? 'ستون' : 'ص';
    }

    /** «ج ۵، ص ۳۳۶۶». */
    public function placeLabel(): string
    {
        return Num::digits(__('ج') . " {$this->volume->volume_number}، " . __($this->unit()) . " {$this->page}");
    }

    /** The page in the page viewer, when the site has the source's page images. */
    public function viewer(): ?array
    {
        $code = $this->source->hasPageImages() ? $this->volume->facsimile_code : null;

        return $code ? ['catalog' => $code, 'catalogName' => $this->source->shown_name,
            'volume' => $this->volume->volume_number, 'page' => $this->page] : null;
    }

    public function thumbUrl(): ?string
    {
        $v = $this->viewer();

        return $v ? asset('storage/catalogs/' . $v['catalog'] . '/v' . str_pad($v['volume'], 2, '0', STR_PAD_LEFT) . '/p' . str_pad($this->page, 4, '0', STR_PAD_LEFT) . '.webp') : null;
    }

    /**
     * The page's text cut where each entry that starts on it begins; the part before the first belongs to the entry
     * that runs on from the page before, if any. An entry is found by its first line, which Noor's pages and entries
     * share.
     */
    private static function cut(string $text, Collection $items, int $page): array
    {
        // an entry that opens with a heading's link (step 14.972) starts at the link's mark, not at the words after it
        $starts = array_map(fn ($s) => [$s[0] - (preg_match('/\x{E020}[^\x{E020}-\x{E022}]*\0[^\x{E020}-\x{E022}]*\x{E021}$/u', mb_substr($text, 0, $s[0]), $m) ? mb_strlen($m[0]) : 0), $s[1]],
            self::entryStarts($text, $items, $page));

        $blocks = [];
        $head = trim(mb_substr($text, 0, $starts[0][0] ?? null));
        if ($head !== '') {
            $blocks[] = ['item' => $items->last(fn (SourceItem $i) => $i->page_start < $page), 'text' => $head, 'continued' => true];
        }
        foreach ($starts as $n => [$at, $item]) {
            $end = $starts[$n + 1][0] ?? null;
            $blocks[] = ['item' => $item, 'text' => trim(mb_substr($text, $at, $end === null ? null : $end - $at)), 'continued' => false];
        }

        return $blocks;
    }

    /**
     * Where in the page's text (in characters) each entry that starts on the page begins, in order: [at, item]. The
     * entry holding a place of the page is the last that starts before it, or else the one running on from the page
     * before (step 13.155, App\Support\PageLinks\PageEntries).
     *
     * @return list<array{0: int, 1: SourceItem}>
     */
    public static function entryStarts(string $text, Collection $items, int $page): array
    {
        // the entries are looked for in the page's words, without Noor's marks (App\Support\PageMarks), and cut where
        // those words stand in the page
        [$plain, $at_in_text] = self::withoutMarks($text);
        $starts = [];
        $from = 0;
        foreach ($items->where('page_start', $page) as $item) {
            $line = trim(strtok((string) $item->text, "\n"));
            $needle = mb_substr($line, 0, 40);
            $at = $needle === '' ? false : mb_strpos($plain, $needle, $from);
            // al-Dhari'a's volume 26 prints the number on a line of its own: «[ 972 ]» then «( ترجمه تاريخ عباسه ) …»,
            // where the entry reads «( 972 : ترجمه تاريخ عباسه ) …»
            if ($at === false && preg_match('/^\(\s*(\d+)\s*:\s*(.+)$/u', $line, $m)
                && ($at = mb_strpos($plain, mb_substr('( ' . $m[2], 0, 40), $from)) !== false
                && preg_match('/\[\s*' . $m[1] . '\s*\]\s*$/u', mb_substr($plain, 0, $at), $number)) {
                $at -= mb_strlen($number[0]);
            }
            if ($at !== false) {
                $starts[] = [$at_in_text[$at], $item];
                $from = $at + 1;
            }
        }

        return $starts;
    }

    /**
     * The text without Noor's marks, and where each of its characters stands in the text with them.
     *
     * @return array{0: string, 1: list<int>}
     */
    public static function withoutMarks(string $text): array
    {
        $plain = '';
        $at = [];
        $i = 0;
        foreach (preg_split('/(' . trim(PageMarks::PATTERN, '/u') . ')/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $k => $token) {
            $length = mb_strlen($token);
            if ($k % 2 === 0 && $length > 0) {
                $plain .= $token;
                array_push($at, ...range($i, $i + $length - 1));
            }
            $i += $length;
        }
        $at[] = $i;

        return [$plain, $at];
    }

    /** The page before or after, in the volume or at the end of the volume next to it: [volume, page]. */
    private static function neighbour(Source $source, SourceVolume $volume, int $page, int $step): ?array
    {
        $found = self::edge($volume, $step, $page);
        if ($found !== null) {
            return ['volume' => $volume->volume_number, 'page' => $found];
        }
        // the volume's front matter comes before its first page, and the next volume's before that volume's first
        // page (step 14.759): such a neighbour has `front`, its place among the front pages, in place of `page`
        if ($step < 0 && ($front = FrontPage::edge($volume, last: true))) {
            return $front;
        }
        $other = SourceVolume::where('source_id', $source->id)->where('volume_number', $volume->volume_number + $step)->first();
        if ($other && $step > 0 && ($front = FrontPage::edge($other, last: false))) {
            return $front;
        }
        $edge = $other ? self::edge($other, -$step) : null;

        return $edge !== null ? ['volume' => $other->volume_number, 'page' => $edge] : null;
    }

    /**
     * The volume's nearest page past $page in the direction of $step; with no $page, the volume's last page for a
     * step of 1 and its first for -1 (the edge a reader comes to from the volume before or after). A volume kept by
     * entry has every page its entries cover.
     */
    public static function edge(SourceVolume $volume, int $step, ?int $page = null): ?int
    {
        $forward = $page !== null ? $step > 0 : $step < 0;
        if (self::hasPageTexts($volume)) {
            $q = DB::table('source_pages')->where('source_volume_id', $volume->id);
            if ($page !== null) {
                $q->where('page', $forward ? '>' : '<', $page);
            }
            $found = $forward ? $q->min('page') : $q->max('page');

            return $found !== null ? (int) $found : null;
        }

        $row = SourceItem::where('source_volume_id', $volume->id)->selectRaw('min(page_start) first_page, max(page_end) last_page')->first();
        if ($row?->first_page === null) {
            return null;
        }
        if ($page === null) {
            return (int) ($forward ? $row->first_page : $row->last_page);
        }
        $to = $page + ($forward ? 1 : -1);

        return $to >= $row->first_page && $to <= $row->last_page ? $to : null;
    }

    private static function hasPageTexts(SourceVolume $volume): bool
    {
        return DB::table('source_pages')->where('source_volume_id', $volume->id)->exists();
    }
}
