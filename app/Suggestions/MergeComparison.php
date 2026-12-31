<?php

namespace App\Suggestions;

use App\Helpers\TextNormalizer;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use Illuminate\Database\Eloquent\Model;

/**
 * The comparison step of a merge (backlog items 46 and 90). It lists every field where the removed record holds
 * something the kept one lacks or holds differently, and what the admin may do with it: keep the kept record's value,
 * take the removed record's, or, for lists and notes, keep both. The defaults lose nothing, so a quick merge stays one
 * click: an empty field is filled, lists and «yes» flags are combined, two notes are kept one after the other, and
 * where the two give a field differently the kept record's value stays and the removed record's becomes an alternative
 * reading (قول دیگر) of the kept record, citing it (step 14.39). For a person, the removed name becomes another name, a
 * hidden misspelt form, or the kept person's own name.
 *
 * apply() writes the choices onto the kept record (unsaved), records the alternative readings, and returns the choices
 * with each changed column's value before and after and the readings made, for the audit log; undo() puts back the
 * columns not edited since and removes those readings.
 *
 * Not compared, since the merge itself carries them: titles (they become other titles), the person's other names,
 * a library's name and city, the Fankha address, the shelfmark, and the source text (raw_text), whose entry moves
 * to the kept record (see RecordMerger::moveAttachments).
 */
class MergeComparison
{
    public const KEEP = 'target';
    public const TAKE = 'source';
    public const BOTH = 'both';
    // The removed person's name only
    public const ALIAS = 'alias';
    public const WRONG = 'wrong';
    // A conflicting value: the kept one stays, the removed one becomes an alternative reading
    public const READING = 'reading';

    // Registry fields the merge carries itself, or that name the record's place rather than describe it
    private const SKIP = ['primary_title', 'alternative_titles', 'language_summary', 'fankha_page', 'shelfmark', 'name', 'aliases'];

    // Texts that describe one thing of the record (its paper, its binding, its opening and closing words), not notes
    // that may stand one after the other
    private const ONE_THING = ['paper', 'binding', 'incipit_text', 'explicit_text'];

    // Words two catalogues use for one colour
    private const SAME_WORDS = ['سیاه' => 'مشکی'];

    // Keys of a map whose value is one thing, never two joined
    private const ONE_VALUE_KEYS = ['catalog_citation'];

    // Columns no suggestion field covers
    private const EXTRA = [
        Manuscript::class => [
            'metadata' => ['label' => 'داده‌های دیگر نسخه (مهرها و تملک‌ها، آغاز و انجام‌های چندگانه، فوائد و رسائل…)', 'kind' => 'map', 'columns' => ['metadata']],
        ],
        Person::class => [
            'is_translator' => ['label' => 'مترجم', 'kind' => 'flag', 'columns' => ['is_translator']],
            'is_donor' => ['label' => 'واقف', 'kind' => 'flag', 'columns' => ['is_donor']],
        ],
        Library::class => [
            'logo' => ['label' => 'نشان کتابخانه', 'kind' => 'value', 'columns' => ['logo_path', 'logo_width', 'logo_height', 'logo_on_dark']],
        ],
    ];

    // Keys of a manuscript's metadata, as the comparison names them
    private const META_LABELS = [
        'incipits' => 'آغازها', 'explicits' => 'انجام‌ها', 'ownership_and_seals' => 'مهرها و تملک‌ها',
        'residual_notes' => 'فوائد و رسائل', 'former_locations' => 'نشانی‌های پیشین',
    ];

    /** @return array<string, array{label: string, kind: string, columns: string[], bit_label?: string}> */
    public static function specs(string $class): array
    {
        $specs = [];
        foreach (SuggestionRegistry::fields($class) as $name => $field) {
            // A list kept in metadata (seals) is compared with the rest of the metadata
            if (in_array($name, self::SKIP, true) || ($field['input'] === 'list' && isset($field['meta_key']))) {
                continue;
            }
            // links are typed as lines but kept as a list of rows
            $kind = ! empty($field['links']) ? 'list' : match ($field['input']) {
                'boolean' => 'flag',
                'list' => 'list',
                'textarea', 'quote' => 'text',
                'person' => 'contributor',
                'catalog_page' => null,
                default => 'value',
            };
            if ($kind) {
                // A date with its year, a contributor with their link, and «بی‌کاتب» / «بی‌تاریخ» go together
                $columns = array_values(array_filter([$name, $field['id_column'] ?? null, $field['year_column'] ?? null, $field['bit_column'] ?? null]));
                $specs[$name] = ['label' => $field['label'], 'kind' => $kind, 'columns' => $columns] + array_intersect_key($field, ['bit_label' => 1, 'bit_column' => 1]);
            }
        }

        return $specs + (self::EXTRA[$class] ?? []);
    }

    /**
     * The fields to decide, in the registry's order: the removed person's name first.
     *
     * @return array<int, array{key: string, label: string, kind: string, target: string[], source: string[], options: array<string, string>, default: string, note?: string}>
     */
    public static function rows(Model $source, Model $target): array
    {
        $rows = [];
        if ($source instanceof Person && TextNormalizer::normalize($source->name) !== TextNormalizer::normalize($target->name)) {
            $rows[] = [
                'key' => 'name', 'label' => 'نام', 'kind' => 'name',
                'target' => [$target->name], 'source' => [$source->name],
                'options' => [
                    self::ALIAS => 'نام رکورد حذف‌شونده «نام دیگر» شخص شود',
                    self::WRONG => 'نام رکورد حذف‌شونده نادرست است: فقط برای جست‌وجو بماند و در صفحۀ شخص در فهرست نام‌ها نیاید',
                    self::TAKE => 'نام رکورد حذف‌شونده نام اصلی شود و نام کنونی «نام دیگر» شود',
                ],
                'default' => self::ALIAS,
            ];
        }

        foreach (self::specs($source::class) as $key => $spec) {
            $s = self::value($source, $spec);
            $t = self::value($target, $spec);
            if (self::blank($s)) {
                continue;
            }
            $row = ['key' => $key, 'label' => $spec['label'], 'kind' => $spec['kind'], 'target' => self::display($t, $spec), 'source' => self::display($s, $spec)];

            if ($spec['kind'] === 'flag') {
                if ($t) {
                    continue;
                }
                $rows[] = $row + ['options' => [self::TAKE => '«بله» شود', self::KEEP => '«خیر» بماند'], 'default' => self::TAKE];
                continue;
            }
            if (self::blank($t)) {
                $rows[] = $row + ['options' => [self::TAKE => 'از رکورد حذف‌شونده پر شود', self::KEEP => 'خالی بماند'], 'default' => self::TAKE];
                continue;
            }
            // «بی‌کا» / «بی‌تا» says the catalogue names no scribe or date: its silence is no reading against a value
            if (isset($spec['bit_label']) && $s === $spec['bit_label']) {
                continue;
            }
            if (in_array($spec['kind'], ['list', 'map'], true)) {
                if (self::same(self::combine($t, $s), $t)) {
                    continue;
                }
                $rows[] = $row + ['options' => [self::BOTH => 'هر دو یکی شوند', self::KEEP => 'فقط مقدار رکورد ماندنی', self::TAKE => 'فقط مقدار رکورد حذف‌شونده'], 'default' => self::BOTH];
                continue;
            }
            if (self::same($s, $t)) {
                continue;
            }
            // A field the record page shows readings of: the removed record's value can stay as one
            $reading = isset(SuggestionRegistry::fields($source::class)[$key])
                ? [self::READING => 'مقدار رکورد ماندنی بماند و مقدار رکورد حذف‌شونده «قول دیگر» شود'] : [];
            $options = $reading + [self::KEEP => 'فقط مقدار رکورد ماندنی بماند (مقدار دیگر کنار می‌رود)', self::TAKE => 'مقدار رکورد حذف‌شونده جایگزین شود'];
            $default = $reading ? self::READING : self::KEEP;
            if ($spec['kind'] === 'text' && in_array($key, self::ONE_THING, true)) {
                // Two catalogues describing one binding or quoting one opening: never the two run together
                // (تیماج مشکی / تیماج سیاه). The removed one's words, when they add nothing, are dropped; a fuller
                // wording takes the place of the shorter; and a different one becomes a reading (step 14.699)
                $alike = self::alike((string) $s, (string) $t);
                if ($alike === 'contained') {
                    continue;
                }
                $options = $options + [self::BOTH => 'هر دو، پشت هم'];
                $default = $alike === 'fuller' ? self::TAKE : $default;
            } elseif ($spec['kind'] === 'text') {
                $options = [self::BOTH => 'هر دو، پشت هم'] + $options;
                $default = self::BOTH;
            }
            if ($spec['kind'] === 'contributor') {
                // Contributors live in their own table too; a change goes through the contributor tools
                $options = $reading + [self::KEEP => 'فقط مقدار رکورد ماندنی بماند (مقدار دیگر کنار می‌رود)'];
                $row['note'] = 'برای عوض کردن ' . $spec['label'] . '، پس از ادغام از ابزار «' . $spec['label'] . '» استفاده کنید.';
            }
            $rows[] = $row + ['options' => $options, 'default' => $default];
        }

        return $rows;
    }

    /**
     * Each row's choice: the submitted one when the row offers it, else the default.
     *
     * @return array<string, string>
     */
    public static function choices(array $rows, ?array $submitted): array
    {
        $chosen = [];
        foreach ($rows as $row) {
            $choice = $submitted[$row['key']] ?? null;
            $chosen[$row['key']] = is_string($choice) && isset($row['options'][$choice]) ? $choice : $row['default'];
        }

        return $chosen;
    }

    /**
     * Writes the choices onto $target without saving it. The person's name is left to PersonMerger.
     *
     * @return array{choices: array<string, string>, before: array<string, mixed>, after: array<string, mixed>}
     */
    public static function apply(Model $source, Model $target, ?array $submitted = null): array
    {
        $choices = self::choices(self::rows($source, $target), $submitted);
        $specs = self::specs($source::class);
        $before = [];
        $after = [];
        $readings = [];
        foreach ($choices as $key => $choice) {
            $spec = $specs[$key] ?? null;
            if ($spec && $choice === self::READING) {
                $readings[] = self::reading($source, $target, $key, $spec)->id;
                continue;
            }
            if (! $spec || $choice === self::KEEP) {
                continue;
            }
            $values = $choice === self::BOTH
                ? [$spec['columns'][0] => self::merged(self::value($target, $spec), self::value($source, $spec), $spec['kind'])]
                : array_combine($spec['columns'], array_map(fn ($c) => self::read($source, $c), $spec['columns']));
            // A union catalogue's running number is a key, not a text to join: the kept copy keeps its own (step 14.942)
            if ($choice === self::BOTH && isset($values['metadata']['union'], $target->metadata['union'])) {
                $values['metadata']['union'] = $target->metadata['union'];
            }
            foreach ($values as $column => $value) {
                if (! self::same(self::read($target, $column), $value)) {
                    $before[$column] = self::read($target, $column);
                    $target->{$column} = $after[$column] = $value;
                }
            }
        }

        return ['choices' => $choices, 'before' => $before, 'after' => $after, 'reading_ids' => $readings];
    }

    /**
     * The removed record's value of a field the two give differently, as an approved alternative reading of the kept
     * record. Its holder is the removed record: for a copy, the catalogue it cites.
     */
    private static function reading(Model $source, Model $target, string $key, array $spec): \App\Models\FieldSuggestion
    {
        // As a suggestion holds it; none (or «بی‌کاتب», «بی‌تاریخ») is «نامشخص», as the site shows it (step 14.13)
        $stored = fn (Model $m) => trim((string) self::read($m, $spec['columns'][0])) !== '' ? (string) self::read($m, $spec['columns'][0]) : 'نامشخص';
        $citation = $source instanceof Manuscript ? trim((string) $source->catalog_citation, '[] ') : '';
        $label = SuggestionRegistry::describe($source)['label'];

        return \App\Models\FieldSuggestion::create([
            'suggestable_type' => $target::class,
            'suggestable_id' => $target->getKey(),
            'kind' => 'field',
            'field_name' => $key,
            'current_value' => $stored($target),
            'suggested_value' => $stored($source),
            'rationale_citation' => $citation ?: null,
            'credit_name' => mb_substr($citation ? 'فهرست ' . $citation : $label, 0, 120),
            'status' => 'approved',
            'standing' => 'alternative',
            'public_note' => mb_substr(sprintf('قول رکوردی که در این رکورد ادغام شد («%s»%s).', $label, $citation ? '؛ ' . $citation : ''), 0, 2000),
            'resolution' => ['applied' => false, 'origin' => 'merge', 'merged_id' => $source->getKey()],
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);
    }

    /** Puts back the columns apply() changed, unless they were edited since, and removes its readings. Leaves $target unsaved. */
    public static function undo(Model $target, array $applied): void
    {
        foreach ((array) ($applied['before'] ?? []) as $column => $value) {
            if (self::same(self::read($target, $column), $applied['after'][$column] ?? null)) {
                $target->{$column} = $value;
            }
        }
        \App\Models\FieldSuggestion::whereIn('id', (array) ($applied['reading_ids'] ?? []))->delete();
    }

    /** A column of the record; its source values (the bibliography, the Fankha text) are its entries' since step 14.407. */
    private static function read(Model $record, string $column): mixed
    {
        // a copy's incipits and explicits are its rows (step 14.544): the comparison still sees them as the lists of
        // its metadata, and a merged list written there becomes the rows again (CopyExcerpts::follow)
        if ($record instanceof Manuscript && $column === 'metadata') {
            $metadata = is_array($record->metadata) ? $record->metadata : [];
            foreach (\App\Support\CopyExcerpts::META as $kind => $key) {
                $items = array_map(fn ($item) => ['label' => $item['label'], 'text' => $item['text']], SuggestionRegistry::quoteList($record, \App\Support\CopyExcerpts::COLUMNS[$kind]));
                $items ? $metadata[$key] = $items : $metadata = array_diff_key($metadata, [$key => 0]);
            }

            return $metadata;
        }
        if ($record instanceof \App\Models\Work && $column === 'bibliography') {
            return \App\Sources\RecordEntries::bibliographyOf($record);
        }
        if (($record instanceof \App\Models\Work || $record instanceof Manuscript) && isset(\App\Sources\RecordEntries::COLUMNS[$column])) {
            return \App\Sources\RecordEntries::fankhaOf($record)[\App\Sources\RecordEntries::COLUMNS[$column]];
        }

        return $record->{$column};
    }

    /** The columns' values, the first one standing for the field. */
    private static function value(Model $record, array $spec): mixed
    {
        $value = self::read($record, $spec['columns'][0]);
        // «بی‌کاتب» / «بی‌تاریخ» is a value of its own
        if (self::blank($value) && isset($spec['bit_column']) && $record->{$spec['bit_column']}) {
            return $spec['bit_label'];
        }

        return $value;
    }

    private static function blank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [] || $value === false;
    }

    /** Equal up to spelling variants, list order and numeric type. */
    /**
     * How the removed record's text stands to the kept one's: 'contained' when, letters only and one colour word for
     * another, it says nothing the kept one does not; 'fuller' when the kept one is part of it; else null.
     */
    private static function alike(string $source, string $target): ?string
    {
        $letters = fn (string $text) => preg_replace('/[^\p{L}]+/u', '', strtr(TextNormalizer::normalize($text), self::SAME_WORDS));
        [$s, $t] = [$letters($source), $letters($target)];
        if ($s === '' || str_contains($t, $s)) {
            return 'contained';
        }

        return $t !== '' && str_contains($s, $t) ? 'fuller' : null;
    }

    /** The item of a list of quotations that holds the same words as $text, and how $text stands to it */
    private static function twin(array $items, string $text): ?array
    {
        foreach ($items as $index => $item) {
            if (is_array($item) && isset($item['text']) && ($alike = self::alike($text, (string) $item['text']))) {
                return ['index' => $index, 'alike' => $alike];
            }
        }

        return null;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_array($a) || is_array($b)) {
            return self::key((array) ($a ?? [])) === self::key((array) ($b ?? []));
        }
        if (is_bool($a) || is_bool($b)) {
            return (bool) $a === (bool) $b;
        }

        return TextNormalizer::normalize((string) $a) === TextNormalizer::normalize((string) $b);
    }

    private static function key(array $value): string
    {
        if (array_is_list($value)) {
            $value = array_map(fn ($v) => is_array($v) ? self::key($v) : TextNormalizer::normalize((string) $v), $value);
            sort($value);
        } else {
            ksort($value);
            $value = array_map(fn ($v) => is_array($v) ? self::key($v) : TextNormalizer::normalize((string) $v), $value);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }

    /** Both values kept: a list or map combined, a note written after the other. */
    private static function merged(mixed $target, mixed $source, string $kind): mixed
    {
        return $kind === 'text' ? rtrim((string) $target) . "\n\n" . ltrim((string) $source) : self::combine($target, $source);
    }

    /** Lists united without repeats; in a map each key combined, a differing text kept after the other. */
    private static function combine(mixed $target, mixed $source): mixed
    {
        if (self::blank($target)) {
            return $source;
        }
        if (self::blank($source) || self::same($target, $source)) {
            return $target;
        }
        if (! is_array($target) || ! is_array($source)) {
            return is_string($target) && is_string($source) ? rtrim($target) . "\n\n" . ltrim($source) : $target;
        }
        if (array_is_list($target) && array_is_list($source)) {
            $known = array_map(fn ($v) => self::key((array) $v), $target);
            foreach ($source as $item) {
                // One opening or closing quoted by two catalogues is one item: the fuller wording stays (step 14.699)
                $twin = is_array($item) && isset($item['text']) ? self::twin($target, (string) $item['text']) : null;
                if ($twin !== null) {
                    if ($twin['alike'] === 'fuller') {
                        $target[$twin['index']]['text'] = $item['text'];
                        $known[$twin['index']] = self::key((array) $target[$twin['index']]);
                    }
                    continue;
                }
                if (! in_array(self::key((array) $item), $known, true)) {
                    $target[] = $item;
                    $known[] = self::key((array) $item);
                }
            }

            return $target;
        }
        foreach ($source as $k => $v) {
            // a copy's catalogue reference names one entry: the kept copy's stays, and the other one's entry moves to
            // it with the merge (step 14.85)
            if (in_array($k, self::ONE_VALUE_KEYS, true) && ! self::blank($target[$k] ?? null)) {
                continue;
            }
            $target[$k] = array_key_exists($k, $target) ? self::combine($target[$k], $v) : $v;
        }

        return $target;
    }

    /** @return string[] the value as lines for the comparison table */
    private static function display(mixed $value, array $spec): array
    {
        if (self::blank($value)) {
            return [];
        }
        if ($spec['kind'] === 'flag') {
            return [$value ? 'بله' : 'خیر'];
        }
        if ($spec['kind'] === 'map') {
            $lines = [];
            foreach ((array) $value as $k => $v) {
                if (! self::blank($v)) {
                    $lines[] = (self::META_LABELS[$k] ?? $k) . ': ' . self::text($v);
                }
            }

            return $lines;
        }
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn ($v) => self::text($v), $value), 'strlen'));
        }
        if ($spec['columns'][0] === 'logo_path') {
            return [basename((string) $value)];
        }

        return [is_int($value) ? \App\Support\Fa::digits($value) : (string) $value];
    }

    private static function text(mixed $v): string
    {
        if (is_array($v)) {
            $parts = array_filter(array_map(fn ($x) => is_array($x) ? ($x['text'] ?? $x['title'] ?? self::text($x)) : (string) $x, $v), fn ($x) => is_string($x) && trim($x) !== '');

            return \Illuminate\Support\Str::limit(implode(' · ', $parts), 300);
        }

        return \Illuminate\Support\Str::limit((string) $v, 300);
    }
}
