<?php

namespace App\Support;

use App\Helpers\TextNormalizer;
use App\Models\Language;
use App\Models\Library;
use App\Models\ManuscriptNote;
use App\Models\ManuscriptPerson;
use App\Models\Script;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Models\WorkPerson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The filters of one search tab, each defined once (backlog item 83, phase 5): as a Meilisearch filter for a
 * search with words, as a database condition for browsing without them, and as a label the page shows with a
 * way to remove it. Unknown or malformed values are dropped, so an old or hand-made link never fails.
 */
class SearchFilters
{
    /**
     * The query parameters of each tab's filters. The first ones narrow the tab to one record's list (the works of
     * an author, the manuscripts of a work or of a scribe), as the pages of those records link to it (phase 6).
     */
    public const PARAMS = [
        // «estimates» is no filter of its own: with it the century also takes the works of no date whose estimated
        // composition may lie in it, and the order by composition falls back on the estimate (step 14.197)
        // «no_hedged» is no filter of its own either (backlog item 18, step 14.773): with it the other filters leave out what
        // the cataloguer gave with doubt, each in its own field: the date for the century and years, the attribution
        // for the scribe and the author, the place for the place of copying
        'works' => ['author_id', 'subject_id', 'language_id', 'century', 'work_form', 'source_id', 'has_autograph', 'estimates', 'no_hedged'],
        'manuscripts' => ['work_id', 'scribe_id', 'author_id', 'library_id', 'city', 'subject_id', 'language_id', 'century', 'year_from', 'year_to', 'script_id',
            'copy_city', 'facsimile', 'folios_from', 'folios_to', 'flags', 'note_types', 'source_volume_id', 'no_hedged'],
        // The people in two tabs (step 14.154): the century is of the death of an author, of the copies of a scribe
        // «estimates» on the authors' tab: the century also takes those of no known century last seen alive in it (step 14.198)
        // «death_century» is no field of the form: the century of the death alone (century_hijri), which the chart
        // of authors by death links to (step 14.271); «century» is any century of the life
        // «life_city» and «life_kind» (step 14.369): an approved period of the life in that city, of that kind, or
        // (both chosen) of that kind in that city
        'authors' => ['role', 'century', 'death_century', 'estimates', 'life_city', 'life_kind'],
        'scribes' => ['role', 'century', 'copy_city', 'life_city', 'life_kind'],
        // The printed entries of the sources (phase 7): which source, which volume
        'sources' => ['source_id', 'volume'],
    ];

    /** Translated where shown (SearchController::filterOptions, chips); keys go to the index @i18n */
    public const WORK_FORMS = [
        'translation' => 'ترجمه',
        'selection' => 'گزیده و تلخیص',
        'treatise' => 'رساله',
        'verse' => 'منظوم (شعر)',
        'table' => 'جدول و تقویم',
        'compilation' => 'جنگ و مجموعه',
        'notes' => 'یادداشت‌ها و تعلیقات',
        'commentary' => 'شرح',
        'lecture_notes' => 'تقریرات',
    ];

    /** @i18n */
    public const FLAGS = [
        'is_autograph' => 'دستخط مؤلف',
        'is_illuminated' => 'مذهّب (تذهیب و سرلوح)',
        'is_illustrated' => 'مصوّر (نگاره)',
        'is_corrected' => 'تصحیح‌شده',
        'has_marginal_notes' => 'دارای حواشی',
        'has_author_marginalia' => 'حواشی مؤلف',
        'is_collated' => 'مقابله‌شده',
        'copied_from_author_copy' => 'کتابت از روی نسخۀ مؤلف',
        'collated_with_author_copy' => 'مقابله با نسخۀ مؤلف',
        'corrected_by_author' => 'مقابله یا تصحیح به دست مؤلف',
    ];

    /** @i18n */
    public const ROLES = [
        'author' => 'پدیدآور',
        'scribe' => 'کاتب',
        'translator' => 'مترجم',
        'donor' => 'واقف و اهداکننده',
    ];

    /** The roles each tab of people can be narrowed to; a scribe who is an author too is in both tabs */
    public const TAB_ROLES = [
        'authors' => ['author', 'translator', 'donor', 'scribe'],
        'scribes' => ['author', 'translator'],
    ];

    /**
     * The people of each of the two tabs, for the engine and for the database (step 14.154). The scribes are those
     * with a copy. The other tab holds everyone else and the scribes who are also an author, a translator or a
     * donor, so a person with no work and no copy yet is still found.
     */
    private const TAB_ENGINE = [
        'authors' => 'is_author = true OR is_translator = true OR is_donor = true OR is_scribe = false',
        'scribes' => 'is_scribe = true',
    ];

    public static function tabEngine(string $type): ?string
    {
        return self::TAB_ENGINE[$type] ?? null;
    }

    public function isPeople(): bool
    {
        return isset(self::TAB_ENGINE[$this->type]);
    }

    /** The bibliographies and biographical works a work can be «mentioned in» */
    public const SOURCE_KINDS = [Source::KIND_BIBLIOGRAPHY, Source::KIND_BIOGRAPHICAL];

    public ?Subject $subject = null;
    public ?Library $library = null;

    /** The libraries chosen; several can be (phase 5), and $library is the first */
    public \Illuminate\Support\Collection $libraries;
    public ?Script $script = null;
    public ?Language $language = null;
    public ?Source $source = null;
    public ?\App\Models\Work $work = null;
    public ?\App\Models\Person $person = null;

    /** The author whose works, or the copies of whose works, are listed (the copies: step 14.114) */
    public ?\App\Models\Person $author = null;

    /** The printed catalogue volume whose copies are listed (step 13.116) */
    public ?\App\Models\SourceVolume $sourceVolume = null;

    /**
     * The parameters that narrow a tab to one record's list; the counts of the other filters are taken within it.
     * The words of each field (`f[…]`, FieldTerms) are words of the search, so the counts are taken within them too.
     */
    public const CONTEXT = ['work_id', 'scribe_id', 'author_id', 'fields'];

    /** @param array<string, mixed> $values the valid values, by parameter */
    public function __construct(public string $type, public array $values = [])
    {
        $this->subject = isset($values['subject_id']) ? Subject::with(['children', 'parent'])->find($values['subject_id']) : null;
        $this->libraries = isset($values['library_id']) ? Library::whereIn('id', $values['library_id'])->get() : collect();
        // Only the libraries that exist stay chosen
        if (isset($this->values['library_id'])) {
            $this->values['library_id'] = $this->libraries->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all() ?: null;
            if (! $this->values['library_id']) {
                unset($this->values['library_id']);
            }
        }
        $this->library = $this->libraries->first();
        $this->script = isset($values['script_id']) ? Script::find($values['script_id']) : null;
        $this->language = isset($values['language_id']) ? Language::find($values['language_id']) : null;
        $this->source = isset($values['source_id']) ? Source::whereIn('kind', self::SOURCE_KINDS)->find($values['source_id']) : null;
        $this->work = isset($values['work_id']) ? \App\Models\Work::find($values['work_id']) : null;
        $this->person = isset($values['scribe_id']) ? \App\Models\Person::find($values['scribe_id']) : null;
        $this->author = isset($values['author_id']) ? \App\Models\Person::find($values['author_id']) : null;
        $this->sourceVolume = isset($values['source_volume_id']) ? \App\Models\SourceVolume::with('source')->find($values['source_volume_id']) : null;
        // A filter whose record is gone is no filter
        foreach (['subject_id' => 'subject', 'script_id' => 'script', 'language_id' => 'language', 'source_id' => 'source',
            'work_id' => 'work', 'scribe_id' => 'person', 'author_id' => 'author', 'source_volume_id' => 'sourceVolume'] as $param => $record) {
            if (isset($this->values[$param]) && ! $this->$record) {
                unset($this->values[$param]);
            }
        }
    }

    public static function fromRequest(Request $request, string $type): self
    {
        $values = [];
        foreach (self::PARAMS[$type] ?? [] as $param) {
            $value = self::clean($param, $param === 'flags' ? [...(array) $request->input('flags', []), ...(array) $request->input('flag')] : $request->input($param));
            if ($param === 'role' && ! in_array($value, self::TAB_ROLES[$type] ?? [], true)) {
                continue;
            }
            if ($value !== null) {
                $values[$param] = $value;
            }
        }
        // Words searched each in its own field, all together (step 14.100)
        if ($fields = FieldTerms::clean($request->input('f'), $type)) {
            $values['fields'] = $fields;
        }

        return new self($type, $values);
    }

    private static function clean(string $param, mixed $value): mixed
    {
        // Several libraries, as library_id[]; one, as library_id, from older links and the record pages
        if ($param === 'library_id') {
            $ids = array_values(array_unique(array_map('intval', array_filter((array) $value, fn ($v) => is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0))));

            return $ids ? array_slice($ids, 0, 30) : null;
        }
        if (is_array($value) && ! in_array($param, ['flags', 'note_types'], true)) {
            return null;
        }

        return match ($param) {
            'subject_id', 'script_id', 'language_id', 'source_id', 'work_id', 'scribe_id', 'author_id', 'source_volume_id' => ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : null,
            'century', 'death_century' => ctype_digit((string) $value) && $value >= 1 && $value <= 15 ? (int) $value : null,
            'volume' => ctype_digit(TextNormalizer::normalize((string) $value)) && (int) TextNormalizer::normalize((string) $value) > 0 ? (int) TextNormalizer::normalize((string) $value) : null,
            'year_from', 'year_to', 'folios_from', 'folios_to' => ctype_digit(TextNormalizer::normalize((string) $value)) ? (int) TextNormalizer::normalize((string) $value) : null,
            'city' => is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 60) : null,
            'copy_city', 'life_city' => CopyPlaces::isCity($value) ? $value : null,
            'life_kind' => is_string($value) && isset(\App\Models\PersonPeriod::KINDS[$value]) ? $value : null,
            'work_form' => isset(self::WORK_FORMS[$value]) ? $value : null,
            'facsimile' => in_array($value, ['0', '1'], true) ? $value : null,
            'has_autograph', 'estimates', 'no_hedged' => $value === '1' ? '1' : null,
            'role' => isset(self::ROLES[$value]) ? $value : null,
            'flags' => array_values(array_unique(array_intersect(array_filter((array) $value, 'is_string'), array_keys(self::FLAGS)))) ?: null,
            // The copies that have a note of every chosen type (step 14.269)
            'note_types' => array_values(array_intersect(array_keys(ManuscriptNote::TYPES), array_filter((array) $value, 'is_string'))) ?: null,
            default => null,
        };
    }

    public function get(string $param): mixed
    {
        return $this->values[$param] ?? null;
    }

    public function isEmpty(): bool
    {
        return ! $this->values;
    }

    /** The ids every field's words match, the fields too broad to be taken whole, and whether the engine failed */
    public function fieldMatches(): ?array
    {
        return isset($this->values['fields']) ? FieldTerms::resolve($this->type, $this->values['fields']) : null;
    }

    /** The labels of the fields whose matches were cut at FieldTerms::CAP */
    public function broadFields(): array
    {
        return array_map(fn ($f) => __(\App\Http\Controllers\SearchController::FIELD_SCOPES[$this->type][$f][0]), $this->fieldMatches()['broad'] ?? []);
    }

    /** The table column of the tab's own id */
    private function idKey(): string
    {
        return ['works' => 'works.id', 'manuscripts' => 'manuscripts.id', 'sources' => 'source_items.id'][$this->type] ?? 'people.id';
    }

    /** The subject and its children, by name for the index and by id for the database */
    private function subjectFamily(): \Illuminate\Support\Collection
    {
        return collect([$this->subject])->concat($this->subject->children);
    }

    /** The column that holds the work: the work's own id, or the manuscript's work */
    private function workKey(): string
    {
        return $this->type === 'works' ? 'works.id' : 'manuscripts.work_id';
    }

    /** [from, to] of the copying or composition years the filters ask for, or null */
    private function yearRange(): ?array
    {
        $from = $this->get('year_from');
        $to = $this->get('year_to');
        if ($century = $this->get('century')) {
            $from = max($from ?? 0, ($century - 1) * 100 + 1);
            $to = min($to ?? PHP_INT_MAX, $century * 100);
        }

        return $from === null && $to === null ? null : [$from, $to === PHP_INT_MAX ? null : $to];
    }

    /** The Meilisearch filter of all the tab's filters, or null */
    public function engine(): ?string
    {
        $quote = fn ($v) => '"' . addslashes((string) $v) . '"';
        $parts = [self::tabEngine($this->type)];
        $plain = (bool) $this->get('no_hedged');

        foreach ($this->values as $param => $value) {
            $parts[] = match ($param) {
                'work_id' => "work_id = {$value}",
                // with the copies the person is the scribe of by another saying (step 14.924), once the scribe is live and
                // the index holds them; «no_hedged» leaves them out with the doubted ones
                'scribe_id' => $plain ? "scribe_ids = {$value} AND NOT hedged_scribe_ids = {$value}"
                    : (\App\Statements\Registry::live('scribe') ? "(scribe_ids = {$value} OR other_scribe_ids = {$value})" : "scribe_ids = {$value}"),
                'author_id' => "author_ids = {$value}" . ($plain ? " AND NOT hedged_author_ids = {$value}" : ''),
                'subject_id' => 'subjects IN [' . $this->subjectFamily()->map(fn ($s) => $quote($s->name))->implode(', ') . ']',
                'language_id' => 'languages = ' . $quote($this->language->name),
                'library_id' => count($value) === 1 ? "library_id = {$value[0]}" : 'library_id IN [' . implode(', ', $value) . ']',
                'city' => 'city = ' . $quote($value),
                'script_id' => 'scripts = ' . $quote($this->script->name),
                'copy_city' => $this->type === 'scribes' ? 'copy_cities = ' . $quote($value) : (($places = collect(CopyPlaces::variants($value))->map(fn ($p) => $quote(TextNormalizer::normalize($p)))->unique()->implode(', ')) !== ''
                    ? "copy_place IN [{$places}]" . ($plain ? ' AND place_hedged != true' : '') : 'id = 0'),
                'facsimile' => 'is_facsimile = ' . ($value === '1' ? 'true' : 'false'),
                'folios_from' => "folios >= {$value}",
                'folios_to' => "folios <= {$value}",
                'flags' => implode(' AND ', array_map(fn ($f) => "{$f} = true", $value)),
                'note_types' => implode(' AND ', array_map(fn ($t) => 'note_types = ' . $quote($t), $value)),
                'work_form' => 'work_form = ' . $quote($value),
                'source_id' => $this->type === 'sources' ? "source_id = {$value}" : "bibliographies = {$value}",
                'volume' => "volume_number = {$value}",
                'has_autograph' => 'has_autograph = true',
                'source_volume_id' => "source_volume_ids = {$value}",
                'role' => "is_{$value} = true",
                'century' => match ($this->type) {
                    // any century of the life (step 14.247)
                    'authors' => $this->get('estimates') ? "life_centuries = {$value} OR alive_century = {$value}" : "life_centuries = {$value}",
                    'scribes' => "copy_centuries = {$value}",
                    default => null,
                },
                'death_century' => "century_hijri = {$value}",
                'life_city' => $this->get('life_kind') ? 'life_places = ' . $quote($this->get('life_kind') . ':' . $value) : 'life_cities = ' . $quote($value),
                'life_kind' => $this->get('life_city') ? null : 'life_kinds = ' . $quote($value),
                'fields' => ($ids = $this->fieldMatches()['ids']) ? 'id IN [' . implode(', ', $ids) . ']' : 'id = 0',
                default => null,
            };
        }
        if (! $this->isPeople() && ($range = $this->yearRange())) {
            [$from, $to] = $range;
            // A copy's whole date within the years (Manuscript::copyBounds); a work's «era»
            [$start, $end] = $this->type === 'works' ? ['era_year', 'era_year'] : ['copy_from', 'copy_to'];
            $part = implode(' AND ', array_filter([$from !== null ? "{$start} >= {$from}" : null, $to !== null ? "{$end} <= {$to}" : null,
                $plain ? ($this->type === 'works' ? 'era_hedged != true' : 'copy_hedged != true') : null]));
            if ($this->type === 'works' && $this->get('estimates')) {
                // ...or, having no era, an estimated composition that reaches into the years
                $estimated = implode(' AND ', array_filter([$to !== null ? "era_estimate_from <= {$to}" : null, $from !== null ? "era_estimate_to >= {$from}" : null]));
                $part = "({$part}) OR ({$estimated})";
            }
            $parts[] = $part;
        }

        $parts = array_filter($parts);

        return $parts ? implode(' AND ', array_map(fn ($p) => "({$p})", $parts)) : null;
    }

    /** The Meilisearch filter of the list the tab is narrowed to (CONTEXT), or null */
    public function contextEngine(): ?string
    {
        $context = new self($this->type, array_intersect_key($this->values, array_flip(self::CONTEXT)));

        return $context->engine();
    }

    /** The same filters on a query of the tab's model */
    public function apply(Builder $query): Builder
    {
        // The copies of a scribe, for the filters of the scribes' tab; the same copies as the index counts (Person::scribeFacts)
        $scribesOf = fn (callable $copies) => $query->whereIn('people.id', $copies(DB::table('manuscript_people')
            ->join('manuscripts', 'manuscripts.id', '=', 'manuscript_people.manuscript_id')->where('manuscript_people.role', ManuscriptPerson::SCRIBE))
            ->select('manuscript_people.person_id'));
        match ($this->type) {
            'authors' => $query->where(fn ($q) => $q->where('is_author', true)->orWhere('is_translator', true)->orWhere('is_donor', true)->orWhere('is_scribe', false)),
            'scribes' => $query->where('is_scribe', true),
            default => null,
        };
        // Without what the cataloguer gave with doubt (no_hedged): a level of doubt, not none or a reviewer's «certain»
        $plain = fn ($q, $column) => $this->get('no_hedged') ? $q->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, [\App\Support\Certainty::PROBABLE, \App\Support\Certainty::DOUBTFUL])) : $q;
        foreach ($this->values as $param => $value) {
            match ($param) {
                // Subqueries on the link tables, not whereHas: the database runs them as one semi-join instead of
                // a lookup per manuscript (10 s for a subject over 324 000 manuscripts)
                'work_id' => $query->where('manuscripts.work_id', $value),
                // ...and the treatises that read the scribe, the hand or a provenance note from their «مجموعه», as their
                // search documents do (CollectionIndex, step 14.329)
                'scribe_id' => $query->whereIn('manuscripts.id', \App\Support\CollectionIndex::with('scribe', $value,
                    $plain(DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE)->where('person_id', $value), 'certainty')->select('manuscript_id'))),
                'author_id' => $query->whereIn($this->workKey(), $plain(DB::table('work_people')->where('role', WorkPerson::AUTHOR)->where('person_id', $value), 'certainty')->select('work_id')),
                'subject_id' => $query->whereIn($this->workKey(), DB::table('subject_work')->whereIn('subject_id', $this->subjectFamily()->pluck('id'))->select('work_id')),
                'language_id' => $query->whereIn($this->workKey(), DB::table('language_work')->where('language_id', $value)->select('work_id')),
                'library_id' => $query->whereIn('manuscripts.library_id', $value),
                'city' => $query->where('city', $value),
                'script_id' => $query->whereIn('manuscripts.id', \App\Support\CollectionIndex::with('script', $value, DB::table('manuscript_script')->where('script_id', $value)->select('manuscript_id'))),
                'copy_city' => $this->type === 'scribes'
                    ? $scribesOf(fn ($copies) => $copies->whereIn('manuscripts.copy_place', CopyPlaces::variants($value)))
                    : $plain($query->whereIn('copy_place', CopyPlaces::variants($value)), 'manuscripts.copy_place_certainty'),
                'facsimile' => $query->where('is_facsimile', $value === '1'),
                'folios_from' => $query->where('folios', '>=', $value),
                'folios_to' => $query->where('folios', '<=', $value),
                'flags' => array_map(fn ($f) => $query->where($f, true), $value),
                'note_types' => array_map(fn ($t) => $query->whereIn('manuscripts.id', \App\Support\CollectionIndex::with('note', $t, ManuscriptNote::copiesWith($t))), $value),
                // a list of forms: the works that have this one among them (step 14.707)
                'work_form' => $query->whereJsonContains('work_form', $value),
                'volume' => $query->where('source_items.volume_number', $value),
                'source_id' => $this->type === 'sources' ? $query->where('source_items.source_id', $value) : $query->whereExists(fn ($q) => $q->from('source_entries')->whereColumn('source_entries.citable_id', 'works.id')
                    ->where('source_entries.citable_type', \App\Models\Work::class)->where('source_entries.source_id', $value)
                    ->where('source_entries.status', '!=', SourceEntry::STATUS_REJECTED)),
                'has_autograph' => $query->whereIn('works.id', DB::table('manuscripts')->where('is_autograph', true)->whereNotNull('work_id')->select('work_id')),
                'source_volume_id' => $query->whereIn('manuscripts.id', DB::table('source_entries')->where('source_volume_id', $value)
                    ->where('status', '!=', SourceEntry::STATUS_REJECTED)->where('citable_type', \App\Models\Manuscript::class)->select('citable_id')),
                'role' => $query->where("is_{$value}", true),
                'century' => match ($this->type) {
                    'authors' => $this->get('estimates')
                        ? $query->where(fn ($q) => \App\Models\Person::whereInCentury($q, (int) $value)->orWhere(fn ($q) => $q->whereNull('century_hijri')
                            ->whereRaw('FLOOR((' . \App\Support\DateEstimates\EstimateText::ALIVE_YEAR_SQL . ' - 1) / 100) + 1 = ?', [$value])))
                        : \App\Models\Person::whereInCentury($query, (int) $value),
                    'scribes' => $scribesOf(fn ($copies) => \App\Models\Manuscript::whereCopiedWithin($copies, ($value - 1) * 100 + 1, $value * 100)),
                    default => null,
                },
                'death_century' => $query->where('people.century_hijri', $value),
                // one approved period that is both, when both are chosen
                'life_city' => $query->whereIn('people.id', DB::table('person_periods')->where('status', \App\Models\PersonPeriod::APPROVED)->where('city', $value)
                    ->when($this->get('life_kind'), fn ($q, $kind) => $q->where('kind', $kind))->select('person_id')),
                'life_kind' => $this->get('life_city') ? null
                    : $query->whereIn('people.id', DB::table('person_periods')->where('status', \App\Models\PersonPeriod::APPROVED)->where('kind', $value)->select('person_id')),
                'fields' => $query->whereIn($this->idKey(), $this->fieldMatches()['ids']),
                default => null,
            };
        }
        if (! $this->isPeople() && ($range = $this->yearRange())) {
            [$from, $to] = $range;
            if ($this->type === 'works') {
                // The year of composition, or else the author's death (the work's «era», as in the index); written
                // so both halves can use an index, rather than a lookup of the author for every work
                $between = fn ($q, $column) => $q->when($from !== null, fn ($q) => $q->where($column, '>=', $from))
                    ->when($to !== null, fn ($q) => $q->where($column, '<=', $to));
                $estimates = (bool) $this->get('estimates');
                // an author known by the century alone counts by its middle, as in the index (Person::eraYear)
                $era = \App\Models\Person::ERA_YEAR_SQL;
                // a part's year is the one it reads from its whole, as in the index (step 14.315)
                $composed = DB::raw(\App\Support\WorkParts::compositionYearSql());
                // ...the composition's date, or the death, as the cataloguer gave it without doubt (no_hedged)
                $composedSure = $this->get('no_hedged') ? DB::raw(\App\Support\WorkParts::compositionCertaintySql()) : null;
                $query->where(fn ($q) => $q->where(fn ($q) => $plain($between($q, $composed)->whereNotNull($composed), $composedSure))
                    ->orWhere(fn ($q) => $q->whereNull($composed)
                        ->whereIn('works.author_id', $plain($between(DB::table('people')->whereRaw($era . ' IS NOT NULL'), DB::raw($era)), 'people.death_certainty')->select('id')))
                    // ...or, having no era, an estimated composition that reaches into the years (as in the index)
                    ->when($estimates, fn ($q) => $q->orWhere(fn ($q) => $q->whereNull($composed)
                        ->where(fn ($q) => $q->whereNull('works.author_id')->orWhereNotIn('works.author_id', DB::table('people')->whereRaw($era . ' IS NOT NULL')->select('id')))
                        ->whereExists(fn ($e) => \App\Support\DateEstimates\EstimateText::placedCompositions($e)->whereColumn('date_estimates.subject_id', 'works.id')
                            ->when($to !== null, fn ($e) => $e->where('date_estimates.year_from', '<=', $to))
                            ->when($from !== null, fn ($e) => $e->where('date_estimates.year_to', '>=', $from))))));
            } else {
                \App\Models\Manuscript::whereCopiedWithin($query, $from, $to);
                $plain($query, 'manuscripts.copy_date_certainty');
            }
        }

        return $query;
    }

    /**
     * The active filters as [label, the parameters to drop to remove it], one per flag.
     *
     * @return array<int, array{0: string, 1: array}>
     */
    public function active(): array
    {
        $fa = fn ($v) => Num::digits($v);
        $chips = [];
        foreach ($this->values as $param => $value) {
            $label = match ($param) {
                'work_id' => __('نسخه‌های اثر: :name', ['name' => $this->work->primary_title]),
                'scribe_id' => __('کتابت :name', ['name' => $this->person->tr('name')]),
                'author_id' => __($this->type === 'manuscripts' ? 'نسخه‌های آثار :name' : 'آثار :name', ['name' => $this->author->tr('name')]),
                'subject_id' => __($this->subject->children->isNotEmpty() ? 'موضوع: :name (با زیرموضوع‌ها)' : 'موضوع: :name', ['name' => $this->subject->title ?: $this->subject->tr('name')]),
                'language_id' => __('زبان: :name', ['name' => $this->language->tr('name')]),
                'library_id' => null,
                'city' => __('شهر کتابخانه: :name', ['name' => Vocab::term($value)]),
                'script_id' => __('خط: :name', ['name' => $this->script->tr('name')]),
                'copy_city' => __('محل کتابت: :name', ['name' => Vocab::term($value)]),
                'facsimile' => __($value === '1' ? 'فقط عکسی' : 'فقط اصل (بی عکسی)'),
                'work_form' => __('قالب: :name', ['name' => __(self::WORK_FORMS[$value])]),
                'source_id' => __($this->type === 'sources' ? 'در :name' : 'یادشده در :name', ['name' => $this->source->shown_name]),
                'volume' => __('جلد :n', ['n' => $fa($value)]),
                'has_autograph' => __('دارای دستخط مؤلف'),
                'estimates' => __($this->type === 'authors' ? 'با سدۀ فعالیت (تخمینی)' : 'با تاریخ‌های تخمینی تألیف'),
                'no_hedged' => __('آنچه فهرست‌نگار با تردید آورده در نتایج نیاید'),
                // «فهرست مرعشی ج ۳»; a book in one volume, by its title alone
                'source_volume_id' => $this->sourceVolume->source->volumes_count === 1
                    ? __('در فهرست: :name', ['name' => $this->sourceVolume->source->shown_name])
                    : __('در فهرست: :name ج :n', ['name' => $this->sourceVolume->source->shown_name, 'n' => $fa($this->sourceVolume->volume_number)]),
                'role' => __($this->type === 'scribes' || $value === 'scribe' ? 'همچنین :role' : 'نقش: :role', ['role' => __(self::ROLES[$value])]),
                'death_century' => __('سدۀ :n (وفات)', ['n' => $fa($value)]),
                'life_city' => __('شهر زندگی: :name', ['name' => Vocab::term($value)]),
                'life_kind' => __('نوع دوره: :name', ['name' => __(\App\Models\PersonPeriod::KINDS[$value])]),
                'century' => __(match ($this->type) { 'works' => 'سدۀ :n (تألیف یا وفات مؤلف)', 'authors' => 'سدۀ :n (زندگی)', default => 'سدۀ :n (کتابت)' }, ['n' => $fa($value)]),
                default => null,
            };
            if ($label) {
                $chips[] = [$label, [$param]];
            }
            if ($param === 'library_id') {
                foreach ($this->libraries as $lib) {
                    $chips[] = [__($lib->city ? 'کتابخانه: :name، :city' : 'کتابخانه: :name', ['name' => $lib->short_name, 'city' => Vocab::term($lib->city)]), ['library_id' => array_values(array_diff($value, [$lib->id]))]];
                }
            }
            if ($param === 'fields') {
                // «کاتب: محمد», each removed alone
                foreach ($value as $field => $term) {
                    $chips[] = [__(':field: :term', ['field' => __(\App\Http\Controllers\SearchController::FIELD_SCOPES[$this->type][$field][0]), 'term' => $term]), ['f' => array_diff_key($value, [$field => 1])]];
                }
            }
            if ($param === 'flags') {
                foreach ($value as $flag) {
                    $chips[] = [__(self::FLAGS[$flag]), ['flags' => array_values(array_diff($value, [$flag]))]];
                }
            }
            if ($param === 'note_types') {
                foreach ($value as $noteType) {
                    $chips[] = [__('یادداشت: :name', ['name' => __(ManuscriptNote::TYPES[$noteType])]), ['note_types' => array_values(array_diff($value, [$noteType]))]];
                }
            }
        }
        // @i18n
        foreach ([['year_from', 'year_to', 'سال'], ['folios_from', 'folios_to', 'برگ']] as [$fromKey, $toKey, $noun]) {
            $from = $this->get($fromKey);
            $to = $this->get($toKey);
            if ($from !== null || $to !== null) {
                $range = match (true) {
                    $from !== null && $to !== null => __('از :from تا :to', ['from' => $fa($from), 'to' => $fa($to)]),
                    $from !== null => __('از :from', ['from' => $fa($from)]),
                    default => __('تا :to', ['to' => $fa($to)]),
                };
                $chips[] = [__(':noun: :range', ['noun' => __($noun), 'range' => $range]), [$fromKey, $toKey]];
            }
        }

        return $chips;
    }

    /** The search page's address without one active filter */
    public static function removeUrl(array $drop): string
    {
        $query = request()->except(['page', 'flag']);
        foreach ($drop as $key => $value) {
            if (is_int($key)) {
                unset($query[$value]);
            } elseif ($value) {
                $query[$key] = $value;
            } else {
                unset($query[$key]);
            }
        }

        return route('search', $query);
    }
}
