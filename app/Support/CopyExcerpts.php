<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\TextExcerpt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A copy's incipits and explicits as rows of text_excerpts (backlog item 177, step 14.544): one row each, with its
 * label, its text and its place, and on a row whose text is «برابر 2» or «برابر جلد دوم» the work's excerpt it names
 * (same_as_excerpt_id). Before, they were lists in manuscripts.metadata («incipits», «explicits»), with the first or
 * all of them again in incipit_text and explicit_text.
 *
 * The rows are the record. incipit_text and explicit_text stay as columns derived from them (their texts, a line
 * each), for the search documents, the lists and the statistics; this class is the one that writes both. A writer that
 * still sets a column alone (a word patched in the text, a merge, the panel's new copy) has the rows follow it in the
 * model's hook, or, beside the model, through fromColumns().
 *
 * A copy that fahares:copy-excerpts has not reached yet holds its lists in the metadata still: it is read as before,
 * and the first write makes its rows (materialize). A row without text is the old pointer row of step 13.99, which a
 * copy without text rows still has.
 */
final class CopyExcerpts
{
    public const COLUMNS = ['incipit' => 'incipit_text', 'explicit' => 'explicit_text'];

    /** The metadata lists of before step 14.544 */
    public const META = ['incipit' => 'incipits', 'explicit' => 'explicits'];

    public const WORDS = ['incipit' => 'آغاز', 'explicit' => 'انجام'];

    /** «excerpt_123»: the suggestion field of one row */
    public const FIELD_PREFIX = 'excerpt_';

    /** The kind of a column («incipit_text») or a kind. */
    public static function kindOf(string $columnOrKind): string
    {
        return array_search($columnOrKind, self::COLUMNS, true) ?: $columnOrKind;
    }

    /**
     * A metadata list as items: those with a text, trimmed, with their labels.
     *
     * @return list<array{label: ?string, text: string}>
     */
    public static function metaList(mixed $metadata, string $kind): array
    {
        $meta = is_string($metadata) ? json_decode($metadata, true) : $metadata;
        $list = is_array($meta) ? ($meta[self::META[$kind]] ?? []) : [];
        $out = [];
        foreach (is_array($list) ? $list : [] as $item) {
            $text = trim((string) (is_array($item) ? ($item['text'] ?? '') : (is_scalar($item) ? $item : '')));
            if ($text !== '') {
                $label = is_array($item) ? trim((string) ($item['label'] ?? '')) : '';
                $out[] = ['label' => $label === '' ? null : $label, 'text' => $text];
            }
        }

        return $out;
    }

    /**
     * The items of one kind from a list and the column beside it. They agree when the column is the list's texts, a
     * line each. When not, the column is the later writing (a word patched, a corpus update: those wrote it alone):
     * a list of one takes it whole, a list of several takes its lines when they are as many. Otherwise the list is
     * kept, which the page showed, unless $columnWins (a writer just set the column): its lines are the items then.
     *
     * @param  list<array{label: ?string, text: string}>  $list  items, which may carry other keys (a row's id)
     * @return array{0: list<array>, 1: string} the items and the rule that gave them
     */
    public static function merge(array $list, ?string $column, bool $columnWins): array
    {
        $column = trim((string) $column);
        if (! $list) {
            return $column === '' ? [[], 'none'] : [[['label' => null, 'text' => $column]], 'column'];
        }
        if ($column === '') {
            return $columnWins ? [[], 'emptied'] : [$list, 'list_no_column'];
        }
        $lines = self::lines($column);
        if (array_map(fn ($item) => implode("\n", self::lines((string) $item['text'])), $list) === [implode("\n", $lines)]
            || self::lines(implode("\n", array_column($list, 'text'))) === $lines) {
            return [$list, 'same'];
        }
        if (count($list) === 1) {
            return [[['text' => $column] + $list[0]], 'column_newer'];
        }
        if (count($lines) === count($list)) {
            foreach ($list as $i => $item) {
                $list[$i]['text'] = $lines[$i];
            }

            return [$list, 'column_lines'];
        }
        if (! $columnWins) {
            return [$list, 'list_kept'];
        }

        return [array_map(fn ($i) => ['text' => $lines[$i]] + ($list[$i] ?? ['label' => null]), array_keys($lines)), 'column_relined'];
    }

    /** A text's lines, trimmed, without the empty ones: a column and a list agree when these do. */
    public static function lines(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $text)), 'strlen'));
    }

    /** The copy's rows of a kind that hold a text, in order. */
    public static function rowsOf(Manuscript $copy, string $kind): Collection
    {
        return $copy->excerpts->where('kind', $kind)->whereNotNull('text')->sortBy([['position', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * The copy's incipits or explicits: its rows, or for a copy fahares:copy-excerpts has not reached, its metadata
     * list and column as the command would make them.
     *
     * @return list<array{id: ?int, label: ?string, text: string, row: ?TextExcerpt}>
     */
    public static function items(Manuscript $copy, string $kind): array
    {
        $rows = self::rowsOf($copy, $kind);
        if ($rows->isNotEmpty()) {
            return $rows->map(fn (TextExcerpt $row) => ['id' => $row->id, 'label' => $row->label, 'text' => $row->text, 'row' => $row])->all();
        }
        [$items] = self::merge(self::metaList($copy->metadata, $kind), $copy->getAttribute(self::COLUMNS[$kind]), false);

        return array_map(fn ($item) => ['id' => null, 'row' => null] + $item, $items);
    }

    /** The column of a kind as the rows give it: their texts, a line each. */
    public static function joined(Manuscript $copy, string $kind): ?string
    {
        return implode("\n", self::rowsOf($copy, $kind)->pluck('text')->all()) ?: null;
    }

    /**
     * Makes the copy's incipits and explicits rows where they are not yet (as fahares:copy-excerpts), before a writer
     * changes one. The metadata lists go and the columns follow the rows. Written beside the model and not logged:
     * the texts are the same.
     */
    public static function materialize(Manuscript $copy): void
    {
        $made = false;
        foreach (self::COLUMNS as $kind => $column) {
            if (self::rowsOf($copy, $kind)->isEmpty()) {
                [$items] = self::merge(self::metaList($copy->metadata, $kind), $copy->getAttribute($column), false);
                $made = self::insert($copy->id, $kind, $items) || $made;
            }
        }
        if ($made) {
            $copy->unsetRelation('excerpts');
        }
        self::settle($copy);
    }

    /**
     * The rows follow what a writer set beside them, for the kinds given: a metadata list (a writer of before the rows,
     * such as the corpus commands or a merge of two copies) is the copy's items again, with the column as merge() takes
     * it; else a column it set alone is, line by line when they are as many (merge() with the column winning).
     */
    public static function follow(Manuscript $copy, array $kinds): void
    {
        $meta = is_array($copy->metadata) ? $copy->metadata : [];
        foreach ($kinds as $kind) {
            $rows = self::rowsOf($copy, $kind);
            $column = $copy->getAttribute(self::COLUMNS[$kind]);
            if (array_key_exists(self::META[$kind], $meta)) {
                [$items] = self::merge(self::metaList($meta, $kind), $column, false);
                $ids = $rows->pluck('id')->all();
                foreach ($items as $i => $item) {
                    $items[$i]['id'] = $ids[$i] ?? null;
                }
            } else {
                $base = $rows->map(fn (TextExcerpt $row) => ['id' => $row->id, 'label' => $row->label, 'text' => $row->text])->all();
                [$items] = self::merge($base, $column, true);
            }
            if ($rows->isEmpty()) {
                self::insert($copy->id, $kind, $items) && $copy->unsetRelation('excerpts');
            } else {
                self::write($copy, $kind, $items);
            }
        }
        self::settle($copy);
    }

    /** For writers that set the columns beside the model: the rows of those copies follow them (follow). */
    public static function fromColumns(array $ids): void
    {
        foreach (array_chunk(array_values(array_unique(array_filter($ids))), 500) as $chunk) {
            foreach (Manuscript::whereIn('id', $chunk)->with('excerpts')->get() as $copy) {
                self::follow($copy, array_keys(self::COLUMNS));
            }
        }
    }

    /**
     * Rewrites the copy's rows of a kind as the items given: an item with the id of one of them rewrites that row,
     * one without is added, a row no item names goes. The column is not written: the caller saves it (joined()).
     *
     * @param  list<array{id?: ?int, label?: ?string, text: string}>  $items
     * @return array{0: list<array>, 1: list<array>} the rows that changed, before and after, for the audit log
     */
    public static function write(Manuscript $copy, string $kind, array $items): array
    {
        $rows = self::rowsOf($copy, $kind)->keyBy('id');
        $before = [];
        $after = [];
        $kept = [];
        foreach (array_values($items) as $i => $item) {
            $values = ['label' => $item['label'] ?? null, 'text' => trim((string) $item['text']), 'position' => $i + 1];
            $row = isset($item['id']) ? $rows->get($item['id']) : null;
            if ($row) {
                $kept[$row->id] = true;
                $was = self::snapshot($row);
                $row->fill($values);
                if ($row->isDirty()) {
                    $row->save();
                    $before[] = $was;
                    $after[] = self::snapshot($row);
                }
            } else {
                $row = TextExcerpt::create(['owner_type' => Manuscript::class, 'owner_id' => $copy->id, 'kind' => $kind, 'is_part' => false] + $values);
                $after[] = self::snapshot($row);
            }
        }
        foreach ($rows as $id => $row) {
            if (! isset($kept[$id])) {
                $before[] = self::snapshot($row);
                $after[] = ['id' => $id, 'kind' => $kind, 'removed' => true];
                $row->delete();
            }
        }
        $copy->unsetRelation('excerpts');

        return [$before, $after];
    }

    /** A row as the audit log keeps it. */
    public static function snapshot(TextExcerpt $row): array
    {
        return $row->only(['id', 'kind', 'label', 'text', 'position', 'same_as_excerpt_id', 'same_as_raw']);
    }

    /**
     * Puts back what one change of the rows did (an audit log's «excerpts»): a row it added goes, one it removed comes
     * back with its id, one it changed gets its earlier label, text and place. Rows it did not touch stay as they are.
     */
    public static function restore(Manuscript $copy, array $before, array $after): void
    {
        $was = array_column($before, 'id');
        foreach ($after as $row) {
            if (! in_array($row['id'] ?? null, $was, true)) {
                TextExcerpt::whereKey($row['id'] ?? 0)->where('owner_type', Manuscript::class)->where('owner_id', $copy->id)->delete();
            }
        }
        foreach ($before as $row) {
            $model = TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $copy->id)->find($row['id']) ?? new TextExcerpt;
            $model->forceFill($row + ['owner_type' => Manuscript::class, 'owner_id' => $copy->id, 'is_part' => false])->save();
        }
        $copy->unsetRelation('excerpts');
    }

    /**
     * A change logged before step 14.544 put a whole list back: the copy's rows of that kind become that list, each
     * keeping the id of the row at its place.
     */
    public static function restoreList(Manuscript $copy, string $kind, mixed $list): void
    {
        self::materialize($copy);
        $ids = self::rowsOf($copy, $kind)->pluck('id')->all();
        $items = [];
        foreach (self::metaList([self::META[$kind] => $list], $kind) as $i => $item) {
            $items[] = ['id' => $ids[$i] ?? null] + $item;
        }
        self::write($copy, $kind, $items);
    }

    /** Inserts a copy's first rows of a kind; the old pointer row of the kind becomes the row whose text it read. */
    private static function insert(int $copyId, string $kind, array $items): bool
    {
        $pointer = TextExcerpt::where('owner_type', Manuscript::class)->where('owner_id', $copyId)->where('kind', $kind)->whereNull('text')->first();
        foreach (array_values($items) as $i => $item) {
            $values = ['label' => $item['label'] ?? null, 'text' => trim((string) $item['text']), 'position' => $i + 1];
            if ($pointer && self::isPointer($values['text'])) {
                $pointer->update($values);
                $pointer = null;
                continue;
            }
            TextExcerpt::create(['owner_type' => Manuscript::class, 'owner_id' => $copyId, 'kind' => $kind, 'is_part' => false] + $values);
        }
        // a pointer row whose text is no longer the copy's: fahares:refresh-derived links again what names an excerpt
        $pointer?->delete();

        return (bool) $items;
    }

    /** «برابر 2», «برابر جلد دوم»: a text that may name one of the work's excerpts (not the plain «برابر»). */
    public static function isPointer(string $text): bool
    {
        return (bool) preg_match('/^برابر\s*\S/u', $text) && ! in_array(trim($text), ['برابر است', 'برابر؛', 'برابر.'], true);
    }

    /** The metadata lists go and the columns follow the rows, beside the model: no log, no hook. */
    private static function settle(Manuscript $copy): void
    {
        $update = [];
        $meta = $copy->metadata;
        if (is_array($meta) && array_intersect_key($meta, array_flip(self::META))) {
            $update['metadata'] = array_diff_key($meta, array_flip(self::META));
        }
        foreach (self::COLUMNS as $kind => $column) {
            if (self::rowsOf($copy, $kind)->isNotEmpty() || trim((string) $copy->getAttribute($column)) === '') {
                $joined = self::joined($copy, $kind);
                if ($joined !== $copy->getAttribute($column)) {
                    $update[$column] = $joined;
                }
            }
        }
        if (! $update || ! $copy->exists) {
            return;
        }
        DB::table('manuscripts')->where('id', $copy->id)->update(array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, $update));
        foreach ($update as $column => $value) {
            $copy->setAttribute($column, $value);
            $copy->syncOriginalAttribute($column);
        }
        // a column out of step with what the page showed: the search documents take the rows' text
        if (array_diff_key($update, ['metadata' => 0]) && ! \Laravel\Scout\ModelObserver::syncingDisabledFor(Manuscript::class)) {
            $copy->searchable();
            $copy->work_id && \App\Models\Work::whereKey($copy->work_id)->searchable();
        }
    }
}
