<?php

namespace App\Console\Commands;

use App\Console\Commands\MatchCatalogEditionCommand as Format;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceVolume;
use App\Sources\Extractors\Extractors;
use App\Sources\Extractors\NumberedCopyCatalogueExtractor as Copies;
use App\Sources\TextRefresh;
use Illuminate\Console\Command;

/**
 * Takes the printed text of every copy a source cites that has none yet (step 14.206): the entries made from Fankha's
 * references to a library catalogue whose page texts came later, such as Golpaygani's. Each is found near the page
 * it has (TextRefresh::find, with the extractor's own reading of a misprinted shelfmark), and its address becomes the
 * one found: the page of the entry's heading, the copy's page and its number. --extractor sets the source's printed
 * format first (one of Extractors::FORMATS). A citation of a one-volume catalogue that names its page alone, «[ف: 62]»,
 * is read at that page (backlog item 147). A page outside the entry's volume (Golpaygani's «[ف: 1-4301]», backlog item
 * 140) is read in the volume whose pages hold it, or, when its last digits fell off («[ف: 4-188]» for p. 1884), at the
 * pages of its own volume that begin with it; an entry with no page is sought through its whole volume. Such a move
 * is taken only when one place alone shows the copy's own numbers. A text already taken, or written by hand, is never touched, so a second
 * run finds nothing to do. With --by-title, a copy not found near its page is sought through its whole volume (step
 * 14.829: Fankha's «[ف: 1-343]» for a copy printed on p. 434), and taken where its number stands once in the volume,
 * under a heading with at least half of its work's title. With --shift, the copies of a range of cited pages that are
 * still not found are read at the page as many pages away (step 14.869: Fankha's «[ف: 5-139]» to «[ف: 5-190]» of the
 * Sepahsalar catalogue are printed on pp. 250 to 302). Each change is an «update» in the audit log, so it rolls back like any other.
 */
class TakeSourceTextsCommand extends Command
{
    protected $signature = 'sources:take-texts
        {source : The source, by id or code}
        {--extractor= : Set the source\'s printed format first}
        {--by-title : Seek a copy not found near its page through its whole volume, by its number and its work\'s title}
        {--shift= : Pages cited too low or high, «5:139-190:111»: volume 5, cited pages 139 to 190, printed about 111 pages later}
        {--dry-run : Report what would change without saving}
        {--show=15 : How many copies not found to list}';

    protected $description = 'Take the printed text of the copies a source cites that have none yet';

    /** The source's volumes that have page texts, for byTitle(). */
    private ?\Illuminate\Support\Collection $volumes = null;

    public function handle(): int
    {
        $source = Source::where('id', $this->argument('source'))->orWhere('code', $this->argument('source'))->first();
        if (! $source) {
            $this->error("No source {$this->argument('source')}");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $shift = null;
        if ($this->option('shift')) {
            if (! preg_match('/^(\d+):(\d+)-(\d+):(-?\d+)$/', $this->option('shift'), $m)) {
                $this->error('--shift is VOLUME:FIRST-LAST:PAGES, as 5:139-190:111');

                return self::FAILURE;
            }
            $shift = array_map(intval(...), array_slice($m, 1));
        }
        if ($extractor = $this->option('extractor')) {
            if (! isset(Extractors::FORMATS[$extractor])) {
                $this->error("Unknown extractor {$extractor}: " . implode(', ', array_keys(Extractors::FORMATS)));

                return self::FAILURE;
            }
            $source->extractor = $extractor;
            $dry || $source->save();
        }
        if (! Extractors::for($source->extractor)) {
            $this->error("{$source->title} has no extractor: pass --extractor");

            return self::FAILURE;
        }

        $ids = SourceEntry::where('source_id', $source->id)->where('citable_type', Manuscript::class)
            ->where('text_status', SourceEntry::TEXT_NONE)->orderBy('volume_number')->orderBy('page_start')->orderBy('id')->pluck('id');
        $stats = ['without text' => $ids->count(), 'no page or pages' => 0, 'not found' => 0, 'taken' => 0, 'page from the citation' => 0, 'volume or page moved' => 0, 'by a misprint' => 0, 'address changed' => 0];
        $missed = [];
        $single = $source->volumes()->count() === 1;
        // a batch at a time: a large catalogue's copies (the Majlis catalogue's 40,000) at once outgrow PHP's memory
        foreach ($ids->chunk(1000) as $batch) {
            $order = $batch->flip();
            $entries = SourceEntry::with(['sourceVolume', 'citable.work'])->whereIn('id', $batch->all())->get()->sortBy(fn ($e) => $order[$e->id]);
            foreach ($entries as $entry) {
                $entry->setRelation('source', $source);
                // Fankha cites a one-volume catalogue «[ف: 62]», a page with no volume, which the import left without a page
                $cited = null;
                if (! $entry->page_start && $single && $entry->source_volume_id
                    && preg_match('/^\s*\[\s*ف\s*:\s*(\d+)\s*\]\s*$/u', (string) $entry->citation_text, $c)) {
                    $cited = (int) $c[1];
                    $entry->page_start = $cited;
                }
                $moved = null;
                if (! Extractors::canRead($entry)) {
                    $stats['no page or pages']++;

                    continue;
                }
                $found = $entry->page_start ? TextRefresh::find($entry, null, null) : null;
                if (! $found && ($place = $this->relocate($entry, $source) ?? ($this->option('by-title') ? $this->byTitle($entry) : null) ?? $this->shifted($entry, $shift))) {
                    [$volume, $found] = $place;
                    $moved = $entry->only(['source_volume_id', 'volume_number', 'page_start']);
                    $entry->forceFill(['source_volume_id' => $volume->id, 'volume_number' => $volume->volume_number])->setRelation('sourceVolume', $volume);
                    $stats['volume or page moved']++;
                }
                if (! $found && ! $entry->page_start) {
                    $stats['no page or pages']++;

                    continue;
                }
                if (! $found) {
                    $stats['not found']++;
                    $missed[] = [$entry->id, $entry->volumeNumber(), $entry->page_start, $entry->citable?->shelfmark];

                    continue;
                }
                $stats['taken']++;
                $cited && $stats['page from the citation']++;
                // a copy whose printed numbers are not its own was taken for a misprint of one of them
                if ($source->extractor === 'numbered_copies' && Copies::numbers((string) preg_replace('/^.*?شماره\s*:?/u', '', strtok((string) $found['copy_text'], "\n")))
                    !== Copies::numbers((string) $entry->citable?->shelfmark)) {
                    $stats['by a misprint']++;
                }
                if (! $cited && ! $moved && $found['page_start'] !== $entry->page_start) {
                    $stats['address changed']++;
                }
                if ($dry) {
                    $moved && $this->line("  moved: #{$entry->id} v{$moved['volume_number']} p{$moved['page_start']} → v{$entry->volume_number} p{$found['page_start']}");

                    continue;
                }
                $old = TextRefresh::apply($entry, null, null, $found);
                if ($cited) {
                    $old['page_start'] = null;
                }
                if ($moved) {
                    $old = $moved + $old;
                    $this->line("  moved: #{$entry->id} v{$moved['volume_number']} p{$moved['page_start']} → v{$entry->volume_number} p{$found['page_start']}");
                }
                AuditLog::create([
                    'user_id' => null,
                    'auditable_type' => SourceEntry::class,
                    'auditable_id' => $entry->id,
                    'action' => 'update',
                    'old_values' => array_diff_key($old, ['id' => 0]),
                    'new_values' => $entry->fresh()->only([...TextRefresh::COLUMNS, ...($moved ? ['source_volume_id', 'volume_number'] : [])]) + ['command' => 'sources:take-texts'],
                ]);
            }
        }
        Extractors::forget();

        $this->table(['', 'count'], collect($stats)->map(fn ($n, $k) => [$k, number_format($n)])->values()->all());
        foreach (array_slice($missed, 0, (int) $this->option('show')) as [$id, $volume, $page, $shelfmark]) {
            $this->line("  not found: #{$id} v{$volume} p{$page} {$shelfmark}");
        }
        $dry && $this->warn('Dry run: nothing is saved.');

        return self::SUCCESS;
    }

    /**
     * The one place in the entry's own volume (or, for the Marashi library, in any volume) that shows its copy's number, if the text there has at least half the
     * words of the work's title; null when the number stands at two places, or only a misprint of it was read.
     *
     * @return array{0: SourceVolume, 1: array}|null
     */
    private function byTitle(SourceEntry $entry): ?array
    {
        $title = ClaimShelfmarksCommand::words((string) $entry->citable?->work?->primary_title);
        if (! $title || ! preg_match('/\d+/', Format::digits((string) $entry->citable->shelfmark), $number)) {
            return null;
        }
        $volumes = collect([$entry->sourceVolume]);
        // the Marashi library's numbers run through its volumes: a number stands in one of them, whichever Fankha says
        if ($entry->source->extractor === 'marashi') {
            $volumes = $volumes->concat($this->volumes ??= $entry->source->volumes()->get()->filter(fn ($v) => Extractors::pages($v->id)))->unique('id');
        }
        $places = [];
        foreach ($volumes as $volume) {
            $probe = (clone $entry)->forceFill(['source_volume_id' => $volume->id])->setRelation('sourceVolume', $volume);
            foreach (array_keys(Extractors::pages($volume->id)) as $page) {
                $found = Extractors::extract($probe, $page, null, true);
                // the number opens the copy's text or the entry's, or closes the copy's
                $head = $found ? Format::digits(strtok((string) $found['copy_text'], "\n") . "\n" . strtok((string) $found['entry_text'], "\n")
                    . "\n" . \Illuminate\Support\Str::afterLast((string) $found['copy_text'], "\n")) : '';
                if ($found && preg_match('/(?<!\d)' . $number[0] . '(?!\d)/', $head)) {
                    $places[$volume->id . '|' . $found['shelfmark_page'] . '|' . $found['entry_number']] ??= [$volume, $found];
                }
            }
        }
        if (count($places) !== 1) {
            return null;
        }
        [$volume, $found] = reset($places);
        // the brief Majlis catalogue names a scrap by no more than «یادداشتهای متفرقه», Fankha «متفرقات», «احادیث», «اشعار»
        if ($entry->source->extractor === 'majlis_brief' && preg_match('/^\W*یادداشت/u', (string) $found['entry_text'])) {
            return [$volume, $found];
        }
        // the print runs words together, «قواعدالاحکام»: a longer word counts inside another too
        $words = ClaimShelfmarksCommand::words($found['entry_text'] . ' ' . $found['copy_text']);
        $all = implode(' ', $words);
        $seen = array_filter($title, fn ($word) => in_array($word, $words, true) || (mb_strlen($word) >= 4 && str_contains($all, $word)));
        if (count($seen) / count($title) < 0.5) {
            return null;
        }

        return [$volume, $found];
    }

    /**
     * The copy at the page --shift gives for its cited one, or a page beside it.
     *
     * @param  array{0: int, 1: int, 2: int, 3: int}|null  $shift  volume, first and last cited page, pages to add
     * @return array{0: SourceVolume, 1: array}|null
     */
    private function shifted(SourceEntry $entry, ?array $shift): ?array
    {
        $page = (int) $entry->page_start;
        if (! $shift || (int) $entry->sourceVolume?->volume_number !== $shift[0] || $page < $shift[1] || $page > $shift[2]) {
            return null;
        }
        foreach ([0, 1, -1] as $beside) {
            if ($found = Extractors::extract($entry, $page + $shift[3] + $beside)) {
                return [$entry->sourceVolume, $found];
            }
        }

        return null;
    }

    /**
     * Another place for an entry whose page is outside its volume, or that has none (backlog item 140): the volume
     * whose pages hold its page; else the pages of its own volume whose number begins with its page, a page whose
     * last digits fell off; else, for an entry with no page, its whole volume. Only a place that alone shows the
     * copy's own numbers is taken, never a misprint of them.
     *
     * @return array{0: SourceVolume, 1: array}|null
     */
    private function relocate(SourceEntry $entry, Source $source): ?array
    {
        $own = $entry->sourceVolume;
        $page = (int) $entry->page_start;
        if (! $own || ! $own->page_first || ! $own->page_last || ($page && $page >= $own->page_first && $page <= $own->page_last)) {
            return null;
        }
        $shelfmark = (string) $entry->citable?->shelfmark;
        $exact = fn (?array $found) => $found && ($source->extractor !== 'numbered_copies'
            || Copies::numbers((string) preg_replace('/^.*?شماره\s*:?/u', '', strtok((string) $found['copy_text'], "\n"))) === Copies::numbers($shelfmark));
        $in = function (SourceVolume $volume, iterable $pages, bool $near = false) use ($entry, $exact) {
            $probe = (clone $entry)->forceFill(['source_volume_id' => $volume->id, 'volume_number' => $volume->volume_number])->setRelation('sourceVolume', $volume);
            $places = [];
            foreach ($pages as $p) {
                $probe->page_start = $p;
                $found = $near ? TextRefresh::find($probe, null, null) : Extractors::extract($probe, $p, null, true);
                if ($exact($found)) {
                    $places[$found['shelfmark_page'] . '|' . $found['entry_number']] ??= $found;
                }
            }

            return count($places) === 1 ? [$volume, reset($places)] : null;
        };

        if ($page) {
            $holder = $source->volumes()->where('id', '!=', $own->id)->where('page_first', '<=', $page)->where('page_last', '>=', $page)->get();
            if ($holder->count() === 1 && ($place = $in($holder->first(), [$page], true))) {
                return $place;
            }
            $pages = array_filter(array_keys(Extractors::pages($own->id)), fn ($p) => $p > $page && str_starts_with((string) $p, (string) $page));

            return $pages ? $in($own, $pages) : null;
        }

        return $in($own, array_keys(Extractors::pages($own->id)));
    }
}
