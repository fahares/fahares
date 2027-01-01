<?php

namespace App\Support;

use App\Models\CatalogVolume;
use App\Models\Language;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\Script;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Models\Work;
use App\Models\WorkPerson;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The part of the data an insights page is about (backlog item 107): the copies of one author's works, of one
 * library, of a span of centuries and so on, read from the query string (`/insights?author=1110&century=5-8`).
 * Some filters are on the works (author, work, subject, language) and the rest on the copies; each side of the
 * page reads its own table narrowed by both. Unknown or malformed values are dropped, so an old link never fails.
 */
class InsightsScope
{
    /** The query parameters, in the order the heading names them */
    public const PARAMS = ['author', 'work', 'subject', 'language', 'scribe', 'library', 'city', 'copy_city', 'script', 'catalog', 'century', 'facsimile'];

    private const WORK_PARAMS = ['author', 'work', 'subject', 'language'];

    // The temporary tables of the scope's copies and works (open)
    private const COPIES = 'insights_scope_copies';
    private const WORKS = 'insights_scope_works';
    private const CITED = 'insights_scope_cited';

    private bool $open = false;

    /** @var array<string, int|string|array{0: int, 1: int}> the valid values, by parameter */
    public array $values = [];

    /** @var array<string, object> the records of the values, for their names */
    public array $records = [];

    public static function fromRequest(Request $request): self
    {
        return self::fromArray($request->only(self::PARAMS));
    }

    public static function fromArray(array $input): self
    {
        $scope = new self;
        foreach (self::PARAMS as $param) {
            $value = $input[$param] ?? null;
            if (! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $value = trim(strtr((string) $value, array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), range(0, 9))));
            $id = ctype_digit($value) && (int) $value > 0 ? (int) $value : null;
            $record = match ($param) {
                'author', 'scribe' => $id ? Person::find($id, ['id', 'name', 'slug']) : null,
                'work' => $id ? Work::find($id, ['id', 'primary_title', 'slug']) : null,
                'subject' => $id ? Subject::with('children:id,parent_id')->find($id, ['id', 'name', 'slug']) : null,
                'language' => $id ? Language::find($id, ['id', 'name']) : null,
                'script' => $id ? Script::find($id, ['id', 'name']) : null,
                'library' => $id ? Library::find($id, ['id', 'name', 'city', 'slug']) : null,
                'catalog' => $id ? CatalogVolume::find($id, ['id', 'title', 'volume_number']) : null,
                'city' => mb_strlen($value) <= 60 && DB::table('manuscripts')->where('city', $value)->exists() ? $value : null,
                'copy_city' => CopyPlaces::isCity($value) ? $value : null,
                'century' => self::centuryRange($value),
                // The originals only, or the facsimiles only (step 14.117)
                'facsimile' => in_array($value, ['0', '1'], true) ? $value : null,
            };
            if ($record === null) {
                continue;
            }
            $scope->values[$param] = is_object($record) ? $id : $record;
            if (is_object($record)) {
                $scope->records[$param] = $record;
            }
        }

        return $scope;
    }

    /** «7» or «5-8» as [5, 8], within the centuries of the data */
    private static function centuryRange(string $value): ?array
    {
        if (! preg_match('/^(\d{1,2})(?:\s*[-–]\s*(\d{1,2}))?$/', $value, $m)) {
            return null;
        }
        $from = (int) $m[1];
        $to = (int) ($m[2] ?? $m[1]);
        [$from, $to] = [min($from, $to), max($from, $to)];

        return $from >= 1 && $to <= 15 ? [$from, $to] : null;
    }

    public function isEmpty(): bool
    {
        return ! $this->values;
    }

    public function get(string $param): mixed
    {
        return $this->values[$param] ?? null;
    }

    /** The values as query parameters, in a fixed order, so one scope has one link and one cache key */
    public function query(): array
    {
        $query = [];
        foreach ($this->values as $param => $value) {
            $query[$param] = $param === 'century' ? ($value[0] === $value[1] ? (string) $value[0] : "{$value[0]}-{$value[1]}") : $value;
        }

        return $query;
    }

    /** The query without one filter, for the way to remove it */
    public function without(string $param): array
    {
        return array_diff_key($this->query(), [$param => true]);
    }

    public function key(): string
    {
        return md5(http_build_query($this->query()));
    }

    /** The copies of the scope, counted in the manuscripts table itself (no open() needed) */
    public function count(): int
    {
        return $this->copies()->count();
    }

    /** The scope's copies as a query on the manuscripts table itself, for a light count that needs no open() */
    public function copies(): Builder
    {
        return $this->conditions(DB::table('manuscripts'));
    }

    public function hasCopyFilter(): bool
    {
        return (bool) array_diff(array_keys($this->values), self::WORK_PARAMS);
    }

    public function hasWorkFilter(): bool
    {
        return (bool) array_intersect(array_keys($this->values), self::WORK_PARAMS);
    }

    /**
     * Copies the scope's copies and works into two narrow temporary tables, with the columns the charts read, so
     * each chart reads them instead of looking its rows up again in the large tables (a library of 48 000 copies
     * took two minutes that way, and the whole data 40 s, as each chart read the large table again). A temporary
     * table lives only in this connection; close() drops it.
     */
    public function open(): void
    {
        $this->close();
        $features = implode(', ', config('insights.features'));
        // The page in centimetres (step 14.314): «15×21سم», «11/5×21/5سم» with «/» for the decimal mark; the longer
        // side is the height whichever is written first. No «?» here: the statement is run with bindings.
        $sized = "dimensions REGEXP '^[0-9]+(/[0-9]+){0,1}×[0-9]+(/[0-9]+){0,1} {0,1}(سم){0,1}$'";
        $one = "CAST(REPLACE(SUBSTRING_INDEX(dimensions, '×', 1), '/', '.') AS DECIMAL(6,1))";
        $other = "CAST(REPLACE(TRIM(REPLACE(SUBSTRING_INDEX(dimensions, '×', -1), 'سم', '')), '/', '.') AS DECIMAL(6,1))";
        // the catalogue volume and cataloger of each copy come from its citation entry (step 14.402). Of the select's
        // unqualified names only id (and cataloger_id) is also a column of the entries. Read in order, the three columns
        // of every entry take half the time of a lookup of each copy's entry in the large table, so for the whole data
        // they are copied first into a narrow temporary table.
        $query = $this->conditions(DB::table('manuscripts'));
        if ($this->isEmpty()) {
            DB::statement('CREATE TEMPORARY TABLE ' . self::CITED . ' (PRIMARY KEY (legacy_id)) '
                . 'SELECT legacy_id, source_volume_id, cataloger_id FROM source_entries WHERE legacy_type = ? AND legacy_index = 0', ['fankha_citation']);
            $query->leftJoin(self::CITED . ' as ce', 'ce.legacy_id', '=', 'manuscripts.id');
        } else {
            \App\Support\EntryColumns::citation($query);
        }
        $copies = $query->select(DB::raw(
            "manuscripts.id, work_id, scribe_id, library_id, collection_key, ce.source_volume_id AS catalog_volume_id, ce.cataloger_id, city, copy_place, copy_date_from, copy_date_to, copy_date_hijri_year, copy_date_certainty, folios, `lines`, commissioned_by, is_facsimile, {$features}, "
            . "CASE WHEN {$sized} THEN GREATEST({$one}, {$other}) END AS page_height, CASE WHEN {$sized} THEN LEAST({$one}, {$other}) END AS page_width, "
            // What the catalogue wrote of each copy (step 14.348): «بی‌تا» and «بی‌کا» are the print's own words
            . "is_bita, is_bika, COALESCE(scribe_name, '') != '' AS scribe_named, COALESCE(script_names, '') != '' AS scripted, "
            . "folios IS NOT NULL OR pages IS NOT NULL AS extent_given, COALESCE(dimensions, '') != '' AS size_given, COALESCE(incipit_text, '') != '' AS incipit_given"
        ));
        DB::statement('CREATE TEMPORARY TABLE ' . self::COPIES . ' (PRIMARY KEY (id), KEY (work_id)) ' . $copies->toSql(), $copies->getBindings());
        // a copy Fankha does not cite: its volume and cataloger are on its own entry in the library catalogue (step 14.967)
        $firstHand = \App\Models\SourceEntry::firstHandCatalogued()->toBase()->groupBy('citable_id')
            ->selectRaw('citable_id, MIN(source_volume_id) AS volume, MIN(cataloger_id) AS cataloger');
        DB::update('UPDATE ' . self::COPIES . ' c JOIN (' . $firstHand->toSql() . ') e ON e.citable_id = c.id '
            . 'SET c.catalog_volume_id = e.volume, c.cataloger_id = e.cataloger WHERE c.catalog_volume_id IS NULL AND c.cataloger_id IS NULL', $firstHand->getBindings());

        $works = $this->hasCopyFilter()
            ? DB::table('works')->whereIn('id', DB::table(self::COPIES)->whereNotNull('work_id')->distinct()->select('work_id'))
            : $this->conditions(DB::table('works'));
        $works->select(['id', 'author_id', 'composition_date_from', 'composition_date_to', 'composition_date_certainty', 'composition_place', 'composition_year_hijri'])
            ->selectRaw("print_info IS NOT NULL AND print_info != '' AS printed")
            // An author the catalogue names, with no record of a person (step 14.339)
            ->selectRaw("author_name IS NOT NULL AND author_name != '' AS author_named");
        DB::statement('CREATE TEMPORARY TABLE ' . self::WORKS . ' (PRIMARY KEY (id), KEY (author_id)) ' . $works->toSql(), $works->getBindings());
        $this->open = true;
    }

    public function close(): void
    {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS ' . self::COPIES . ', ' . self::WORKS . ', ' . self::CITED);
        $this->open = false;
    }

    /** The manuscripts table, or the scope's copies under its name, for a query or a join */
    public function manuscriptsTable(): string
    {
        return $this->table(self::COPIES, 'manuscripts');
    }

    public function worksTable(): string
    {
        return $this->table(self::WORKS, 'works');
    }

    /** The copies of the scope */
    public function manuscripts(): Builder
    {
        return DB::table($this->manuscriptsTable());
    }

    /** The works of the scope: those the work filters name, with a copy the copy filters keep */
    public function works(): Builder
    {
        return DB::table($this->worksTable());
    }

    /** Narrows a query to the scope by a column of copy ids or of work ids; nothing for the whole data */
    public function whereManuscript(Builder $query, string $column): Builder
    {
        return $this->isEmpty() ? $query : $query->join(self::COPIES, self::COPIES . '.id', '=', $column);
    }

    public function whereWork(Builder $query, string $column): Builder
    {
        return $this->isEmpty() ? $query : $query->join(self::WORKS, self::WORKS . '.id', '=', $column);
    }

    private function table(string $temporary, string $name): string
    {
        if (! $this->open) {
            throw new \LogicException('InsightsScope::open() first');
        }

        return "{$temporary} as {$name}";
    }

    /** The scope's conditions on the manuscripts table, or on the works table (its work filters only) */
    private function conditions(Builder $query): Builder
    {
        $copies = $query->from === 'manuscripts';
        foreach ($this->values as $param => $value) {
            if (! $copies && ! in_array($param, self::WORK_PARAMS, true)) {
                continue;
            }
            match ($param) {
                'author', 'work', 'subject', 'language' => $this->onWork($query, $copies ? 'manuscripts.work_id' : 'works.id', $param, $value),
                'scribe' => $query->whereIn('manuscripts.id', DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE)->where('person_id', $value)->select('manuscript_id')),
                'library' => $query->where('manuscripts.library_id', $value),
                'city' => $query->where('manuscripts.city', $value),
                'copy_city' => $query->whereIn('manuscripts.copy_place', CopyPlaces::variants($value) ?: ['']),
                'script' => $query->whereIn('manuscripts.id', DB::table('manuscript_script')->where('script_id', $value)->select('manuscript_id')),
                // The copies the volume describes, as the search's catalogue filter and the source pages take them
                // (step 14.114): its own copies, and those it describes after another catalogue
                'catalog' => $query->whereIn('manuscripts.id', DB::table('source_entries')->where('source_volume_id', $value)
                    ->where('status', '!=', SourceEntry::STATUS_REJECTED)->where('citable_type', Manuscript::class)->select('citable_id')),
                // Copies dated within the centuries, the whole range of the date, as the search takes them
                'century' => Manuscript::whereCopiedWithin($query, ($value[0] - 1) * 100 + 1, $value[1] * 100),
                'facsimile' => $query->where('manuscripts.is_facsimile', $value === '1'),
            };
        }

        return $query;
    }

    private function onWork(Builder $query, string $column, string $param, int $value): void
    {
        match ($param) {
            'work' => $query->where($column, $value),
            'author' => $query->whereIn($column, DB::table('work_people')->where('role', WorkPerson::AUTHOR)->where('person_id', $value)->select('work_id')),
            'subject' => $query->whereIn($column, DB::table('subject_work')
                ->whereIn('subject_id', collect([$value])->concat($this->records['subject']->children->pluck('id')))->select('work_id')),
            'language' => $query->whereIn($column, DB::table('language_work')->where('language_id', $value)->select('work_id')),
        };
    }

    /**
     * The scope's filters that a search tab has too, as its parameters, so a link from a chart to the search keeps
     * them: all of them on the manuscripts tab (step 14.114), the work filters on the works tab.
     */
    public function searchParams(string $type): array
    {
        $map = match ($type) {
            'manuscripts' => ['work' => 'work_id', 'scribe' => 'scribe_id', 'library' => 'library_id', 'city' => 'city', 'subject' => 'subject_id',
                'language' => 'language_id', 'script' => 'script_id', 'copy_city' => 'copy_city', 'author' => 'author_id', 'catalog' => 'source_volume_id', 'facsimile' => 'facsimile'],
            'works' => $this->hasCopyFilter() ? [] : ['author' => 'author_id', 'subject' => 'subject_id', 'language' => 'language_id'],
            default => [],
        };
        $params = [];
        foreach ($map as $param => $name) {
            if (isset($this->values[$param])) {
                $params[$name] = $this->values[$param];
            }
        }
        if ($type === 'manuscripts' && ($century = $this->get('century'))) {
            $params['year_from'] = ($century[0] - 1) * 100 + 1;
            $params['year_to'] = $century[1] * 100;
        }

        return $params;
    }

    /**
     * The filters as [parameter, label, link to the record or null], for the heading and its chips.
     *
     * @return array<int, array{0: string, 1: string, 2: ?string}>
     */
    public function labels(): array
    {
        $labels = [];
        foreach ($this->values as $param => $value) {
            $r = $this->records[$param] ?? null;
            $labels[] = match ($param) {
                'author' => [$param, __('آثار :name', ['name' => $r->tr('name')]), route('people.show', $r)],
                'work' => [$param, __('اثر «:title»', ['title' => $r->primary_title]), route('works.show', $r)],
                'subject' => [$param, __('موضوع :name', ['name' => $r->tr('name')]), route('subjects.show', $r)],
                'language' => [$param, __('به زبان :name', ['name' => $r->tr('name')]), null],
                'scribe' => [$param, __('کتابت :name', ['name' => $r->tr('name')]), route('people.show', $r)],
                'library' => [$param, __('کتابخانۀ :name (:city)', ['name' => $r->tr('name'), 'city' => Vocab::term($r->city)]), route('libraries.show', $r)],
                'city' => [$param, __('کتابخانه‌های :city', ['city' => Vocab::term($value)]), null],
                'copy_city' => [$param, __('کتابت‌شده در :city', ['city' => Vocab::term($value)]), null],
                'script' => [$param, __('به خط :name', ['name' => $r->tr('name')]), null],
                'catalog' => [$param, self::catalogLabel($r), null],
                'facsimile' => [$param, $value === '1' ? __('عکسی') : __('اصل (بی نسخه‌های عکسی)'), null],
                'century' => [$param, $value[0] === $value[1]
                    ? __('سدۀ :n', ['n' => Num::digits($value[0])])
                    : __('سده‌های :from تا :to', ['from' => Num::digits($value[0]), 'to' => Num::digits($value[1])]), null],
            };
        }

        return $labels;
    }

    /** «فهرست …» of a catalogue volume, with its volume number when it has one (the word is not repeated when the title has it) */
    private static function catalogLabel($r): string
    {
        $named = str_starts_with($r->title, 'فهرست');
        $args = ['title' => $r->title, 'n' => $r->volume_number ? Num::digits($r->volume_number) : ''];

        return match (true) {
            $named && (bool) $r->volume_number => __(':title ج :n', $args),
            $named => $r->title,
            (bool) $r->volume_number => __('فهرست :title ج :n', $args),
            default => __('فهرست :title', $args),
        };
    }
}
