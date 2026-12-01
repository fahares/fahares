<?php

namespace App\Console\Commands;

use App\Jobs\SyncWorkBibliographies;
use App\Models\AuditLog;
use App\Models\Source;
use App\Models\SourceCitationForm;
use App\Sources\CitationFormEditor;
use App\Sources\CitationForms;
use App\Sources\SourceMerger;
use App\Sources\SourceRegistrar;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The corpus's table of the names Fankha writes for the sources of the works' bibliographies (step 14.494, backlog
 * item 42; fahares-corpus catalogs/bibliography_sources.tsv and bibliography_names.tsv, copied to database/data).
 *
 * - A source of the table not in the registry is made, with its volumes, as the panel's «منبع تازه» makes one
 *   (SourceRegistrar). One whose title is like a registered source's is left, and reported, unless --despite-similar
 *   names it (دائرة‌المعارف بزرگ اسلامی is like the catalogues of that centre's library, and not one of them).
 * - Its names become a citation form of Fankha (citing source fankha, context bibliography): they are how Fankha
 *   writes it, «مشترک» or «ریو», which another source's text may not mean.
 * - A name the table marks new for a source the site already reads («حاجی خلیفه» and «چلبی» for کشف الظنون) is
 *   added to that source's form of no citing source, beside its pattern (CitationForms::pattern).
 *
 * Each form is saved as the panel saves one (CitationFormController::run): the strings its pattern finds are read
 * before and after, the works whose strings read otherwise get their entries again, and the change is logged with a
 * snapshot of the entries, so the panel's history (or the audit log's rollback) undoes it. Run again, it changes
 * nothing.
 */
class ImportBibliographyNamesCommand extends Command
{
    public const SOURCES = 'database/data/bibliography_sources.tsv';

    public const NAMES = 'database/data/bibliography_names.tsv';

    public const MARK = 'جدول هم‌ارزهای مآخذ آثار (گام ۱۴.۴۹۴، مورد ۴۲)';

    protected $signature = 'sources:import-bibliography-names
        {--dry-run : Report what each source and form would do, without saving}
        {--only= : Only these keys, comma separated}
        {--despite-similar= : Make these keys though a registered source\'s title is like theirs, comma separated}
        {--now : Make the works\' entries again here, not in the queue}';

    protected $description = 'Register the sources of the corpus table of bibliography names, and read their names in the works\' bibliographies';

    public function handle(CitationFormEditor $editor): int
    {
        [$sources, $names] = [self::read(base_path(self::SOURCES)), self::read(base_path(self::NAMES))];
        $only = array_filter(explode(',', (string) $this->option('only')));
        $dry = (bool) $this->option('dry-run');
        $despite = array_filter(explode(',', (string) $this->option('despite-similar')));
        $fankha = Source::where('code', 'fankha')->firstOrFail();
        $byKey = collect($names)->groupBy('key');
        $totals = ['made' => 0, 'similar' => 0, 'forms' => 0, 'works' => []];

        foreach ($sources as $row) {
            $key = $row['key'];
            if ($only && ! in_array($key, $only, true)) {
                continue;
            }
            $source = Source::where('code', $key)->first();
            $new = $byKey->get($key, collect())->when($source !== null && $row['registered'] === 'yes', fn ($c) => $c->where('new', 'yes'))
                ->pluck('name')->flatMap(fn ($n) => self::spellings($n))->unique()->values()->all();
            if (! $source && $row['registered'] === 'yes') {
                $this->warn("{$key}: in the table as registered, not in the registry; left");

                continue;
            }
            if (! $source && ($merged = Source::mergedInto($key))) {
                $this->warn("{$key}: the code of a merged source (now #{$merged}); left");

                continue;
            }
            // a source of the table itself is no duplicate: «بروکلمان، ذیل» holds «بروکلمان»'s title
            if (! $source && ! in_array($key, $despite, true)
                && ($similar = array_values(array_diff(SourceRegistrar::similar($row['title']), Source::whereIn('code', array_column($sources, 'key'))->pluck('id')->all())))) {
                $this->warn("{$key}: «{$row['title']}» is like #" . implode(', #', $similar) . '; left');
                $totals['similar']++;

                continue;
            }
            if (! $new) {
                continue;
            }

            DB::beginTransaction();
            try {
                if (! $source) {
                    $source = SourceRegistrar::create(self::values($row), metadata: ['made_by' => 'sources:import-bibliography-names', 'images' => false,
                        'bibliography_table' => array_filter(['fankha_name' => $row['short_name'], 'edition_known' => $row['edition'] !== '?',
                            'note' => $row['note'] ?: null], fn ($v) => $v !== null)]);
                    $totals['made']++;
                    $this->line("{$key}: made #{$source->id} «{$source->title}», " . $source->volumes_count . ' volumes');
                }
                // a new source's names are Fankha's; a registered source's new names join the form any source uses
                $citing = $row['registered'] === 'yes' ? null : $fankha->id;
                $form = SourceCitationForm::where('cited_source_id', $source->id)->where('citing_source_id', $citing)
                    ->where('context', 'bibliography')->first();
                $had = (array) ($form?->names ?? []);
                $add = array_values(array_diff($new, $had));
                if (! $add) {
                    DB::rollBack();

                    continue;
                }
                $values = ['names' => array_values(array_merge($had, $add))];
                $old = $form ? self::state($form) : null;
                $patterns = [$form?->pattern(), CitationForms::pattern($form?->regex, $values['names'])];
                $made = $form;
                $change = $form
                    ? fn () => $form->update($values)
                    : function () use ($source, $citing, $values, &$made) {
                        $made = SourceCitationForm::create(['cited_source_id' => $source->id, 'citing_source_id' => $citing,
                            'context' => 'bibliography', 'notes' => self::MARK] + $values);
                    };
                $effect = $editor->run($source, $change, $patterns, 'bibliography', 'fankha', dry: false);
                $snapshot = CitationFormEditor::snapshot($effect['works']);
                if (! $dry) {
                    $effect['queued'] = $effect['works'] ? $this->sync($editor, $effect['works']) : false;
                    AuditLog::create([
                        'user_id' => null,
                        'auditable_type' => SourceCitationForm::class,
                        'auditable_id' => $made->id,
                        'action' => $form ? 'update' : 'create',
                        'old_values' => ($old ?? []) + ($snapshot ? ['snapshot' => SourceMerger::pack($snapshot)] : []) ?: null,
                        'new_values' => self::state($made->fresh()) + ['effect' => collect($effect)->only(['read', 'gained', 'taken', 'lost', 'moved', 'other', 'unread', 'queued'])->all()
                            + ['works' => count($effect['works'])], 'command' => 'sources:import-bibliography-names'],
                    ]);
                }
                $dry ? DB::rollBack() : DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            } finally {
                CitationForms::forget();
            }
            SourceMerger::forget([$source->id]);
            $totals['forms']++;
            $totals['works'] = array_merge($totals['works'], $effect['works']);
            $this->line(sprintf('%s: %s %s; read %d, gained %d, lost %d, moved %d, unread %d; %d works%s',
                $key, $form ? 'names added:' : 'form of', implode('، ', $add), $effect['read'], $effect['gained'], $effect['lost'], $effect['moved'],
                $effect['unread'], count($effect['works']), $effect['taken'] ? ' (taken from ' . json_encode($effect['taken'], JSON_UNESCAPED_UNICODE) . ')' : ''));
            foreach (array_slice($effect['samples']['lost'] ?? [], 0, 3) as $s) {
                $this->line('    lost: ' . $s['text']);
            }
        }
        $this->info(sprintf('%s %d sources and %d forms; %d works%s; %d left for a like title.',
            $dry ? 'Would make' : 'Made', $totals['made'], $totals['forms'], count(array_unique($totals['works'])), $dry ? ' would be read again' : '', $totals['similar']));

        return self::SUCCESS;
    }

    /** The works' entries made again: here with --now, else as the panel does (a large set in the queue). */
    private function sync(CitationFormEditor $editor, array $works): bool
    {
        if ($this->option('now')) {
            SyncWorkBibliographies::run($works);

            return false;
        }

        return $editor->sync($works);
    }

    /** A table row as SourceRegistrar wants it. */
    private static function values(array $row): array
    {
        return [
            'code' => $row['key'], 'kind' => $row['kind'], 'title' => $row['title'], 'short_name' => $row['short_name'] ?: null,
            'compiler' => $row['authors'] ?: null, 'edition_label' => $row['edition'] !== '?' && $row['edition'] !== '' ? mb_substr($row['edition'], 0, 100) : null,
            'volumes' => max(1, (int) $row['volumes']), 'unit' => 'صفحه',
        ];
    }

    /**
     * The spellings of a name a form needs beside it: the comma of «بروکلمان، ذیل» is read as a space (BibliographyLinks
     * joins a name to the one a comma parts it from), and «مؤ» is also written «مو».
     *
     * @return list<string>
     */
    public static function spellings(string $name): array
    {
        $name = trim(preg_replace(['/\s*[،,]\s*/u', '/\s+/u'], ' ', $name));

        return array_values(array_unique([$name, str_replace('ؤ', 'و', $name)]));
    }

    /** @return list<array<string, string>> the rows of a TSV of the corpus, its «#» lines left out */
    public static function read(string $path): array
    {
        $lines = array_values(array_filter(file($path, FILE_IGNORE_NEW_LINES), fn ($l) => $l !== '' && ! str_starts_with($l, '#')));
        $head = explode("\t", array_shift($lines));

        return array_map(fn ($l) => array_combine($head, array_pad(explode("\t", $l), count($head), '')), $lines);
    }

    private static function state(SourceCitationForm $form): array
    {
        return collect($form->only(['cited_source_id', 'citing_source_id', 'context', 'names', 'regex', 'options', 'notes', 'examples']))
            ->map(fn ($v, $k) => in_array($k, ['cited_source_id', 'citing_source_id'], true) && $v !== null ? (int) $v : $v)->all();
    }
}
