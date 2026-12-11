<?php

namespace App\Console\Commands;

use App\Models\Person;
use App\Support\ArabicNames\Check;
use App\Support\ArabicNames\Rules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The Arabic names of people (step 14.642, backlog item 138).
 *
 *   people:arabic-names rules [--write]            the rules' draft for every person with no better name
 *   people:arabic-names export --file=… [--only=]  the names a language model is to write, as TSV
 *   people:arabic-names import --file=… [--write]  a model's drafts, checked one by one
 *
 * Without --write nothing is written: the run says what it would do. A name with the source «manual» is never
 * replaced, a model's draft is not replaced by the rules', and a second run of the same input changes nothing. The
 * Persian name is only read. The search index is not touched here: run `scout:import "App\Models\Person"` after it.
 */
class ArabicPersonNamesCommand extends Command
{
    protected $signature = 'people:arabic-names {action : rules, export or import} {--file=} {--only=all : export: authors, rest or all} {--write} {--refused= : import: a file for the refused lines}';

    protected $description = 'Draft the Arabic names of people by rule, or read a language model\'s drafts';

    public function handle(): int
    {
        return match ($this->argument('action')) {
            'rules' => $this->rules(),
            'export' => $this->export(),
            'import' => $this->import(),
            default => $this->fail('rules, export or import'),
        };
    }

    private function rules(): int
    {
        $counts = ['new' => 0, 'changed' => 0, 'same' => 0, 'kept' => 0, 'none' => 0, 'cleared' => 0];
        DB::table('people')->select(['id', 'name', 'name_ar', 'name_ar_source'])->orderBy('id')->chunk(2000, function ($people) use (&$counts) {
            foreach ($people as $p) {
                if (in_array($p->name_ar_source, [Person::NAME_MANUAL, Person::NAME_MODEL], true)) {
                    $counts['kept']++;

                    continue;
                }
                $draft = Rules::draft((string) $p->name)['name'] ?? null;
                $key = $draft === $p->name_ar ? ($draft === null ? 'none' : 'same') : ($draft === null ? 'cleared' : ($p->name_ar === null ? 'new' : 'changed'));
                $counts[$key]++;
                if ($this->option('write') && $draft !== $p->name_ar) {
                    DB::table('people')->where('id', $p->id)->update(['name_ar' => $draft, 'name_ar_source' => $draft === null ? null : Person::NAME_RULE]);
                }
            }
        });
        $this->table(array_keys($counts), [$counts]);
        $this->line($this->option('write') ? 'written' : 'dry run: nothing written');

        return self::SUCCESS;
    }

    /** id, name, the other names (JSON), the rules' draft, the headings of the person in the Arabic sources */
    private function export(): int
    {
        $file = $this->option('file') ?: $this->fail('--file');
        $hints = [];
        DB::table('source_entries as e')->join('sources as s', 's.id', '=', 'e.source_id')->join('source_items as i', 'i.id', '=', 'e.source_item_id')
            ->where('e.citable_type', Person::class)->where('e.status', '!=', 'rejected')->where('s.language', 'ar')
            ->orderBy('e.id')->get(['e.citable_id', 'i.title'])
            ->each(function ($r) use (&$hints) {
                if (count($hints[$r->citable_id] ?? []) < 3) {
                    $hints[$r->citable_id][] = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $r->title)), 0, 80);
                }
            });
        $out = fopen($file, 'w');
        $n = 0;
        $only = $this->option('only');
        DB::table('people')->select(['id', 'name', 'aliases', 'name_ar_source', 'is_author'])->orderBy('id')->chunk(2000, function ($people) use (&$n, $out, $hints, $only) {
            foreach ($people as $p) {
                $draft = Rules::draft((string) $p->name)['name'] ?? null;
                $aliases = array_values((array) json_decode((string) $p->aliases, true));
                $wanted = $p->is_author || $draft === null || $aliases;
                if ($p->name_ar_source === Person::NAME_MANUAL || $only === 'authors' && ! $p->is_author || $only === 'rest' && $wanted || $only === 'model' && ! $wanted) {
                    continue;
                }
                fwrite($out, implode("\t", [$p->id, strtr((string) $p->name, "\t\n", '  '), json_encode($aliases, JSON_UNESCAPED_UNICODE), $draft ?? '', implode(' | ', array_unique($hints[$p->id] ?? []))]) . "\n");
                $n++;
            }
        });
        fclose($out);
        $this->line("$n names to $file");

        return self::SUCCESS;
    }

    /** Lines of «id TAB arabic name TAB {"persian alias": "arabic alias"}» (the third column may be missing). */
    private function import(): int
    {
        $file = $this->option('file') ?: $this->fail('--file');
        $counts = ['written' => 0, 'same' => 0, 'manual' => 0, 'refused' => 0, 'unknown' => 0, 'alias refused' => 0];
        $refused = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $cells = explode("\t", $line);
            $person = ctype_digit($cells[0]) ? DB::table('people')->where('id', (int) $cells[0])->first(['id', 'name', 'aliases', 'aliases_ar_manual', 'name_ar', 'name_ar_source', 'aliases_ar']) : null;
            if (! $person) {
                $counts['unknown']++;
                $refused[] = "unknown\t$line";

                continue;
            }
            if ($person->name_ar_source === Person::NAME_MANUAL) {
                $counts['manual']++;

                continue;
            }
            $arabic = trim(preg_replace('/\s+/u', ' ', $cells[1] ?? ''));
            if ($why = Check::refusal((string) $person->name, $arabic)) {
                $counts['refused']++;
                $refused[] = "$why\t{$person->name}\t$line";

                continue;
            }
            $known = (array) json_decode((string) $person->aliases, true);
            $aliases = [];
            foreach ((array) json_decode($cells[2] ?? '', true) as $persian => $alias) {
                if (! is_string($alias) || ! in_array($persian, $known, true) || Check::refusal((string) $persian, $alias)) {
                    $counts['alias refused']++;
                    $refused[] = "alias\t$persian\t" . (is_string($alias) ? $alias : '?') . "\t{$person->id}";

                    continue;
                }
                $aliases[$persian] = trim($alias);
            }
            // the Arabic of a name a person wrote or approved stays (step 14.658)
            $manual = (array) json_decode((string) ($person->aliases_ar_manual ?? ''), true);
            $aliases = array_intersect_key((array) json_decode((string) $person->aliases_ar, true), array_flip($manual)) + $aliases;
            $aliasesJson = $aliases ? json_encode($aliases, JSON_UNESCAPED_UNICODE) : null;
            $old = $person->aliases_ar ? json_encode(json_decode($person->aliases_ar, true), JSON_UNESCAPED_UNICODE) : null;
            if ($person->name_ar === $arabic && $person->name_ar_source === Person::NAME_MODEL && $old === $aliasesJson) {
                $counts['same']++;

                continue;
            }
            $counts['written']++;
            if ($this->option('write')) {
                DB::table('people')->where('id', $person->id)->update(['name_ar' => $arabic, 'name_ar_source' => Person::NAME_MODEL, 'aliases_ar' => $aliasesJson ?? $person->aliases_ar]);
            }
        }
        if ($this->option('refused')) {
            file_put_contents($this->option('refused'), implode("\n", $refused) . ($refused ? "\n" : ''));
        }
        $this->table(array_keys($counts), [$counts]);
        $this->line($this->option('write') ? 'written' : 'dry run: nothing written');

        return self::SUCCESS;
    }
}
