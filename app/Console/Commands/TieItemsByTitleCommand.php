<?php

namespace App\Console\Commands;

use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\Work;
use App\Sources\Bibliography\ItemMatcher;
use App\Support\PageLinks\Titles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Ties a bibliography's entries to the site's works by their title and their author line (step 14.530), for a book no
 * other source cites by page, so that sources:link-items has nothing to go by (Ahl al-Bayt fi al-Maktaba al-Arabiyya):
 * an entry is tied when one work's title is the entry's (Titles::key) and the entry's second line names that work's
 * author («لشمس الدين ، محمّد بن محمّد الجزري …», two or more parts of his name, ItemMatcher::authorHits). The tie is a
 * source_entries row of origin match, unverified (ⓘ), as link-items makes; a work already tied to the entry is left.
 *
 * Then the author line links the author (source_page_links, kind «author»): the line after its «ل», up to his death
 * («المتوفّى …»), a date or a full stop. Run again, it changes only its own rows, and never one a person reviewed or
 * an editor rejected.
 */
class TieItemsByTitleCommand extends Command
{
    public const LEGACY_TYPE = 'title_author_tie';

    public const KIND_AUTHOR = 'author';

    protected $signature = 'sources:tie-items-by-title
        {source : The code of the bibliography whose entries are tied}
        {--under-author : Also tie the books listed under an author\'s heading (sub-entries, as in سرکیس), by that heading}
        {--dry-run : Report what would be tied and linked, without saving}';

    protected $description = 'Tie a bibliography\'s entries to works by title and author line, and link the author line';

    public function handle(): int
    {
        $source = Source::where('code', $this->argument('source'))->firstOrFail();
        // step 14.777: with --under-author, a book under an author's heading too, whose author line is the heading
        $kinds = $this->option('under-author') ? [SourceItem::KIND_ENTRY, SourceItem::KIND_SUB_ENTRY] : [SourceItem::KIND_ENTRY];
        $items = SourceItem::where('source_id', $source->id)->whereIn('kind', $kinds)->orderBy('id')
            ->get(['id', 'source_volume_id', 'volume_number', 'entry_number', 'title', 'text', 'page_start', 'page_end', 'kind', 'parent_id']);
        $headings = SourceItem::whereIn('id', $items->where('kind', SourceItem::KIND_SUB_ENTRY)->pluck('parent_id')->filter()->unique())->pluck('title', 'id');
        $keys = $items->mapWithKeys(fn ($i) => [$i->id => Titles::key($i->title)])->filter(fn ($k) => mb_strlen($k) >= 4);
        $wanted = array_flip($keys->values()->all());
        $byKey = [];
        DB::table('works')->select('id', 'primary_title', 'clean_title', 'author_id')->orderBy('id')
            ->chunk(20000, function ($works) use ($wanted, &$byKey) {
                foreach ($works as $w) {
                    foreach (array_unique([Titles::key($w->primary_title), Titles::key($w->clean_title)]) as $k) {
                        if (isset($wanted[$k])) {
                            $byKey[$k][$w->id] = $w;
                        }
                    }
                }
            });
        $people = Person::whereIn('id', collect($byKey)->flatten(1)->pluck('author_id')->filter()->unique())->get()->keyBy('id');

        $ties = [];
        foreach ($items as $item) {
            $works = $byKey[$keys[$item->id] ?? ''] ?? [];
            $under = $item->kind === SourceItem::KIND_SUB_ENTRY;
            if ($under && ! isset($headings[$item->parent_id])) {
                continue;
            }
            $line = $under ? (string) $headings[$item->parent_id] : self::authorLine((string) $item->text);
            $named = array_filter($works, fn ($w) => $w->author_id && isset($people[$w->author_id])
                && ItemMatcher::authorHits($people[$w->author_id]->name, $line) >= 2 && self::ownNameIn($people[$w->author_id]->name, $line));
            if (count($named) === 1) {
                $work = reset($named);
                // the heading is the author's own entry, not a line of this book: no author link
                $ties[] = ['item' => $item, 'work' => $work, 'person' => $people[$work->author_id], 'line' => $line, 'link' => ! $under];
            }
        }
        $this->info(count($ties) . " of {$items->count()} entries tie to a work by title and author line");
        foreach ($ties as $t) {
            $this->line("  {$t['item']->volume_number}/{$t['item']->page_start} «{$t['item']->title}» → #{$t['work']->id} «{$t['work']->primary_title}», {$t['person']->name}");
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $made = ['tied' => 0, 'kept' => 0, 'dropped' => 0, 'authors' => 0];
        DB::transaction(function () use ($source, $ties, &$made) {
            foreach ($ties as $t) {
                $item = $t['item'];
                if (SourceEntry::where('source_item_id', $item->id)->where('citable_type', Work::class)->where('citable_id', $t['work']->id)
                    ->where('legacy_type', '!=', self::LEGACY_TYPE)->exists()) {
                    $made['kept']++;

                    continue;
                }
                $row = SourceEntry::firstOrNew(['legacy_type' => self::LEGACY_TYPE, 'legacy_id' => $item->id]);
                // a tie a person reviewed stays as they left it
                if ($row->exists && $row->status !== SourceEntry::STATUS_UNVERIFIED) {
                    $made['kept']++;

                    continue;
                }
                $row->fill([
                    'citable_type' => Work::class, 'citable_id' => $t['work']->id, 'source_id' => $source->id,
                    'source_volume_id' => $item->source_volume_id, 'source_item_id' => $item->id, 'volume_number' => $item->volume_number,
                    'page_start' => $item->page_start, 'page_end' => $item->page_end > $item->page_start ? $item->page_end : null,
                    'entry_number' => $item->entry_number, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_MATCH,
                    'match_method' => 'title_author_line', 'confidence' => 80, 'status' => SourceEntry::STATUS_UNVERIFIED,
                    'text_volume_number' => $item->volume_number, 'text_page' => $item->page_start,
                ] + ($row->text_status === SourceEntry::TEXT_EDITED ? [] : ['entry_text' => $item->text, 'text_status' => SourceEntry::TEXT_AUTO]))->save();
                $made['tied']++;
            }
            // a tie of an earlier run that this run no longer makes goes, unless a person reviewed it (step 14.776)
            $made['dropped'] = SourceEntry::where('legacy_type', self::LEGACY_TYPE)->where('source_id', $source->id)
                ->where('status', SourceEntry::STATUS_UNVERIFIED)->whereNotIn('legacy_id', array_map(fn ($t) => $t['item']->id, $ties))->delete();
            $made['authors'] = $this->authorLinks($source, $ties);
        });
        $this->info("{$made['tied']} tied, {$made['kept']} kept as they were, {$made['dropped']} of an earlier run dropped, {$made['authors']} author lines linked");

        return self::SUCCESS;
    }

    /** The author lines of the tied entries as source_page_links to their author, made again but for those rejected. */
    private function authorLinks(Source $source, array $ties): int
    {
        $pages = DB::table('source_pages')->join('source_volumes', 'source_volumes.id', '=', 'source_pages.source_volume_id')
            ->where('source_volumes.source_id', $source->id);
        $scope = DB::table('source_page_links')->where('kind', self::KIND_AUTHOR)->where('target_type', Person::class)
            ->whereIn('source_page_id', (clone $pages)->select('source_pages.id'));
        $rejected = (clone $scope)->whereNotNull('rejected_at')->get(['source_page_id', 'offset'])->map(fn ($r) => "{$r->source_page_id}:{$r->offset}")->flip();
        (clone $scope)->whereNull('rejected_at')->delete();
        $rows = [];
        foreach ($ties as $t) {
            $page = (clone $pages)->where('source_volumes.volume_number', $t['item']->volume_number)->where('source_pages.page', $t['item']->page_start)
                ->first(['source_pages.id', 'source_pages.text']);
            if (! $t['link'] || ! $page || ! ($span = self::authorSpan($t['line']))) {
                continue;
            }
            $offset = mb_strpos($page->text, $span);
            if ($offset === false || isset($rejected["{$page->id}:{$offset}"])) {
                continue;
            }
            $rows[] = ['source_page_id' => $page->id, 'ordinal' => null, 'offset' => $offset, 'span' => $span, 'kind' => self::KIND_AUTHOR,
                'text' => mb_substr($t['line'], 0, 500), 'target_type' => Person::class, 'target_id' => $t['person']->id,
                'method' => 'title_author_line', 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('source_page_links')->insertOrIgnore($rows);

        return count($rows);
    }

    /**
     * Whether the line names the man by his own first name, not only as someone's father (step 14.776): «بحرانی، علی بن
     * سلیمان» is not «سليمان بن عبد الله بن علي الماحوزي», though both name سليمان and بحراني. The first word after the
     * comma of the site's name (after a title of honour) must be a word of the line («القاسم» or «لمحمد» for «قاسم» or
     * «محمد») that no «بن» stands before, or, five
     * letters or more, be in the line with its spaces taken out («روز بهان» for «روزبهان»).
     */
    public static function ownNameIn(string $person, string $line): bool
    {
        // letters made one, marks taken out, «ال» kept («اللّٰه» stays a word)
        $norm = fn (string $t) => preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', strtr($t, ['ي' => 'ی', 'ى' => 'ی',
            'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ئ' => 'ی', 'ؤ' => 'و', 'ء' => '']));
        $ism = trim(str_contains($person, '،') ? explode('،', $person, 2)[1] : $person);
        // «اصفهانی، میرزا مهدی»: the name after a title of honour
        $ismWords = array_values(array_diff(preg_split('/\s+/u', $norm($ism)), ['میرزا', 'سید', 'ملا', 'شیخ', 'حاج', 'اقا', 'امیر']));
        $first = $ismWords[0] ?? '';
        if (mb_strlen($first) < 2) {
            return false;
        }
        $words = preg_split('/[\s()\[\]«»*،,.:\-]+/u', $norm($line), -1, PREG_SPLIT_NO_EMPTY);
        $seen = false;
        foreach ($words as $i => $word) {
            // «القاسم» for «قاسم», and «لمحمد» or «للحسن» after the «ل» of the author line
            if (in_array($word, [$first, 'ال' . $first, 'ل' . $first, 'لل' . $first], true)) {
                $seen = true;
                // «بن علی» is his father's name, «عبد الهادی» another name than «الهادی»
                if (! in_array($words[$i - 1] ?? '', ['بن', 'ابن', 'بنت', 'عبد'], true)) {
                    return true;
                }
            }
        }

        return ! $seen && mb_strlen($first) >= 5 && str_contains(implode('', $words), $first);
    }

    /**
     * The entry's author line: the second line, or (step 14.776) a later line that names the author as معجم التراث
     * الکلامی does («المؤلف: …», after a «[بالفارسية]» line).
     */
    public static function authorLine(string $text): string
    {
        $lines = explode("\n", $text);
        foreach (array_slice($lines, 1, 4) as $line) {
            if (preg_match('/^\s*المؤلف\s*:/u', $line)) {
                return $line;
            }
        }

        return $lines[1] ?? '';
    }

    /**
     * The author's words of the line: after its «ل» (also after a dash, «- لشمس الدين …» as in ایضاح المکنون) or its
     * «المؤلف:» or «تأليف», up to «المتوفّى», «ص» (the book that names him, in ایضاح), a date, a note or a full stop; or a line of the name and its dates alone (step 14.776).
     */
    public static function authorSpan(string $line): ?string
    {
        // «لشمس الدين …», and «للحافظ السيوطي …» (ل on ال), whose words start after «لل»
        // a line that is the name and its dates alone, «محمد باقر … الزنجاني (... - 1400 ه‍).», as معجم التراث الکلامی
        if (preg_match('/^\s*([^()\[\]:،.]{4,90}?)\s*\([^()]*[0-9٠-٩۰-۹.][^()]*\)\.?\s*$/u', $line, $d) && ! preg_match('/^\s*(?:-\s*)?ل/u', $line)) {
            return trim($d[1]);
        }
        if (! preg_match('/^\s*(?:-\s*)?(?:المؤلف\s*:\s*|تأليف\s+|لل|ل)/u', $line, $m)) {
            return null;
        }
        $rest = mb_substr($line, mb_strlen($m[0]));
        $name = preg_split('/\s*(?:،?\s*المتو[فّ]+[ىي]|،?\s*المتوفی|،?\s*المعروف|،?\s*مؤلّ?ف|،?\s*المولود|،?\s*نزيل|،?\s*من أعلام|\s+ص\s|\s+(?:صاحب|نزيل|الشهير|المعروف|المتخلص)\s|[\.(\[:]|[0-9٠-٩۰-۹])/u', $rest, 2)[0];
        $name = preg_replace('/[\s،,]+$/u', '', $name);
        // at most 90 letters, cut at a word
        if (mb_strlen($name) > 90) {
            $name = preg_replace('/[\s،,]+\S*$/u', '', mb_substr($name, 0, 90));
        }

        return mb_strlen($name) >= 4 ? $name : null;
    }
}
