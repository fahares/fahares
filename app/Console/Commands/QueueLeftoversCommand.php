<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\PersonReview;
use App\Support\EntryColumns;
use App\Support\PersonNameMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sends two lists left over to the panel's review queues (step 14.477), so a reviewer can settle them one by one:
 *
 * - authors (backlog item 179): the works whose author is a name with no person, after works:link-named-authors
 *   (step 14.470). A name with exactly one person of that name gives each of its works an item of «پیوند پدیدآور»
 *   (PersonReview author_link, as step 14.17 made them); any other name is one item of «پدیدآور بی‌شخص» (author_name)
 *   with its works and the people it may be: its namesakes, or else the people whose other names are this name (PersonNameMatcher, up to five).
 * - shekasteh (backlog item 54): the copies of docs/review-shekasteh-before-11th-century.md that still have «شکسته» in
 *   their script and a date before 1001 AH, as items of «شکسته پیش از قرن ۱۱» (ManuscriptReview early_shekasteh).
 *   --wider adds every other copy of that kind, those whose catalogue writes «شکسته نستعلیق» outright.
 *
 * An item already queued is left as it is, whatever its status; an open author_name item takes the name's new works.
 * Without --apply nothing is written. Safe to run again.
 */
class QueueLeftoversCommand extends Command
{
    protected $signature = 'reviews:queue-leftovers
        {--apply : Write; without it the command only reports}
        {--only= : authors or shekasteh; both when left out}
        {--wider : shekasteh: also every copy in «شکسته» dated before 1001 AH, not only the list}
        {--list=docs/review-shekasteh-before-11th-century.md : shekasteh: the list of copies (their ids in fahares.net/manuscripts/… links)}';

    protected $description = 'Queue the works whose author is a name only and the early «شکسته» copies for review in the panel (step 14.477)';

    public const STEP = 'step 14.477';

    private array $counts = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $only = $this->option('only');
        if ($only !== null && ! in_array($only, ['authors', 'shekasteh'], true)) {
            $this->error('--only is authors or shekasteh');

            return self::FAILURE;
        }
        $this->counts = [];
        $run = function () use ($apply, $only) {
            if ($only !== 'shekasteh') {
                $this->authors($apply);
            }
            if ($only !== 'authors') {
                $this->shekasteh($apply);
            }
        };
        $apply ? DB::transaction($run) : $run();

        foreach ($this->counts as $what => $n) {
            $this->line("{$what}: {$n}");
        }
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }

    private function authors(bool $apply): void
    {
        $groups = EntryColumns::query('works', ['id', 'author_name'])
            ->whereNull('works.author_id')->whereNotNull('works.author_name')->where('works.author_name', '!=', '')
            ->orderBy('works.id')->get()->groupBy(fn ($w) => LinkNamedAuthorsCommand::key($w->author_name));
        $this->line(sprintf('authors: %d works under %d names with no person', $groups->flatten(1)->count(), $groups->count()));
        $matcher = new PersonNameMatcher;

        foreach ($groups as $key => $group) {
            $spellings = $group->groupBy(fn ($w) => trim($w->author_name))->sortByDesc(fn ($g) => $g->count());
            $name = (string) $spellings->keys()->first();
            $people = Person::whereIn('name', $spellings->keys()->all())->get();

            if ($people->count() === 1) {
                $person = $people->first();
                foreach ($group as $w) {
                    $itemKey = 'author_link:work:' . $w->id;
                    if (PersonReview::where('type', 'author_link')->where('key', $itemKey)->exists()) {
                        $this->counts['author_link: already queued'] = ($this->counts['author_link: already queued'] ?? 0) + 1;

                        continue;
                    }
                    $this->counts['author_link: works queued'] = ($this->counts['author_link: works queued'] ?? 0) + 1;
                    if ($apply) {
                        PersonReview::create(['type' => 'author_link', 'key' => $itemKey, 'person_ids' => [$person->id], 'status' => 'open',
                            'reason' => 'نام پدیدآور در فهرست همان نام این شخص است، ولی نامی عام است و تاریخی ندارد (' . self::STEP . ')',
                            'suggestion' => ['work_id' => $w->id, 'translit' => null, 'source' => self::STEP]]);
                    }
                }

                continue;
            }

            // as RecordCreator::personDuplicates, with one index for every name
            $near = $people->isEmpty() ? array_values(array_unique($matcher->ids(PersonNameMatcher::clean($name)))) : [];
            $candidates = $people->count() > 1 ? $people->sortByDesc('works_count')->pluck('id')->all()
                : ($near ? Person::whereIn('id', $near)->orderByDesc('works_count')->orderByDesc('manuscripts_count')->limit(5)->pluck('id')->all() : []);
            $kind = $people->count() > 1 ? 'namesakes' : ($candidates ? 'near' : null);
            $this->counts['author_name: names' . ($kind ? " with {$kind}" : ' with no candidate')] = ($this->counts['author_name: names' . ($kind ? " with {$kind}" : ' with no candidate')] ?? 0) + 1;
            $this->counts['author_name: works'] = ($this->counts['author_name: works'] ?? 0) + $group->count();
            $itemKey = self::nameKey($key);
            $existing = PersonReview::where('type', 'author_name')->where('key', $itemKey)->first();
            $suggestion = ['name' => $name, 'spellings' => $spellings->keys()->all(), 'work_ids' => $group->pluck('id')->all(),
                'candidates' => $kind, 'source' => self::STEP];
            if ($existing) {
                $this->counts['author_name: already queued'] = ($this->counts['author_name: already queued'] ?? 0) + 1;
                if ($apply && $existing->isOpen()) {
                    $suggestion['work_ids'] = array_values(array_unique([...(array) ($existing->suggestion['work_ids'] ?? []), ...$suggestion['work_ids']]));
                    $suggestion['spellings'] = array_values(array_unique([...(array) ($existing->suggestion['spellings'] ?? []), ...$suggestion['spellings']]));
                    $existing->update(['suggestion' => $suggestion, 'person_ids' => $candidates]);
                }

                continue;
            }
            if ($apply) {
                PersonReview::create(['type' => 'author_name', 'key' => $itemKey, 'person_ids' => $candidates, 'status' => 'open',
                    'reason' => match ($kind) {
                        'namesakes' => 'چند شخص با همین نام در سایت هست',
                        'near' => 'شخصی با همین نام نیست؛ نام‌های نزدیک',
                        default => 'شخصی با این نام در سایت نیست',
                    } . ' (' . self::STEP . ')',
                    'suggestion' => $suggestion]);
            }
        }
    }

    /** An author_name item's key: the name's comparable form, which the panel's search reads, cut to fit the column */
    public static function nameKey(string $key): string
    {
        return 'name:' . (mb_strlen($key) > 150 ? mb_substr($key, 0, 140) . ':' . substr(md5($key), 0, 8) : $key);
    }

    private function shekasteh(bool $apply): void
    {
        $file = (string) $this->option('list');
        $file = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($file)) {
            $this->warn("no list {$file}");

            return;
        }
        preg_match_all('~/manuscripts/(\d+)~', file_get_contents($file), $m);
        $listed = array_values(array_unique(array_map('intval', $m[1])));
        $this->line(sprintf('shekasteh: %d copies in the list', count($listed)));
        // still «شکسته» and before 1001 AH: a copy mended since is left out
        $matching = fn ($q) => $q->where('script_names', 'like', '%شکسته%')->where(fn ($q) => $q->where('copy_date_hijri_year', '<=', 1000)
            ->orWhere(fn ($q) => $q->whereNull('copy_date_hijri_year')->where('copy_date_to', '<=', 1000)));
        $copies = Manuscript::whereIn('id', $listed)->where($matching)->get(['id', 'script_names', 'copy_date_raw', 'copy_date_hijri_year', 'copy_date_from', 'copy_date_to']);
        foreach (array_diff($listed, $copies->pluck('id')->all()) as $id) {
            $now = Manuscript::find($id, ['id', 'script_names', 'copy_date_raw']);
            $this->line("  left out #{$id}: " . ($now ? "now «{$now->script_names}», «{$now->copy_date_raw}»" : 'no such copy'));
            $this->counts['shekasteh: left out (mended or gone)'] = ($this->counts['shekasteh: left out (mended or gone)'] ?? 0) + 1;
        }
        $rows = $copies->map(fn ($c) => [$c, 'item54']);
        if ($this->option('wider')) {
            $rows = $rows->concat(Manuscript::whereNotIn('id', $listed)->where($matching)->orderBy('id')
                ->get(['id', 'script_names', 'copy_date_raw', 'copy_date_hijri_year', 'copy_date_from', 'copy_date_to'])->map(fn ($c) => [$c, 'wider']));
        }
        foreach ($rows as [$copy, $list]) {
            $key = 'manuscript:' . $copy->id;
            if (ManuscriptReview::where('type', 'early_shekasteh')->where('key', $key)->exists()) {
                $this->counts['shekasteh: already queued'] = ($this->counts['shekasteh: already queued'] ?? 0) + 1;

                continue;
            }
            $this->counts["shekasteh: queued ({$list})"] = ($this->counts["shekasteh: queued ({$list})"] ?? 0) + 1;
            if ($apply) {
                ManuscriptReview::create(['type' => 'early_shekasteh', 'key' => $key, 'manuscript_id' => $copy->id, 'status' => 'open',
                    'reason' => $list === 'item54' ? 'فهرست «شکسته» دارد و تاریخ کتابت پیش از ۱۰۰۱ق است (مورد ۵۴)' : 'شکسته نستعلیق پیش از ۱۰۰۱ق',
                    'suggestion' => ['script_names' => $copy->script_names, 'copy_date_raw' => $copy->copy_date_raw,
                        'year' => $copy->copy_date_hijri_year ?? $copy->copy_date_to, 'list' => $list, 'source' => self::STEP]]);
            }
        }
    }
}
