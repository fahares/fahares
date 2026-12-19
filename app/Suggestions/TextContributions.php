<?php

namespace App\Suggestions;

use App\Models\Note;
use App\Models\NoteLink;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\TextCorrection;
use App\Models\User;
use App\Support\Num;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The readers' work on the sources' text in «اصلاحات و تعلیقات» (backlog item 205, step 14.753): their published
 * notes on a piece of a source's text («تعلیق») and their corrections of it that were accepted. They are listed beside
 * the approved suggestions of Contributions and counted with them; a name stands beside one only where its writer
 * allowed it (`credit_name`), as on a suggestion.
 */
class TextContributions
{
    /** The kind of the contributions page's filter that lists these. */
    public const KIND = 'text';

    // @i18n
    public const KIND_LABEL = 'تعلیق و اصلاح متن منابع';

    /** A correction shown on the text: written into it, or shown beside it as a mistake of the print. */
    public const CORRECTION_STATUSES = ['applied', 'published'];

    /** The published notes on a piece of a source's text. */
    public static function notes(): Builder
    {
        return Note::query()->where('public_status', 'published')
            ->whereHas('links', fn ($q) => $q->whereNotNull('quote'));
    }

    /** The accepted corrections of a source's text. */
    public static function corrections(): Builder
    {
        return TextCorrection::query()->whereIn('status', self::CORRECTION_STATUSES);
    }

    /** One user's, under their name; anonymous ones stay unlinked from them. */
    public static function credited(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId)->whereNotNull('credit_name')->where('credit_name', '!=', '');
    }

    /** The date a note or a correction is listed under, as SQL. */
    public static function dateColumn(string $entry): string
    {
        return $entry === 'note' ? 'COALESCE(notes.published_at, notes.updated_at)' : 'COALESCE(text_corrections.reviewed_at, text_corrections.updated_at)';
    }

    /**
     * Who is shown beside one: the name the writer allowed, the site's editors for a staff member's own, else «یک
     * پژوهشگر».
     *
     * @return array{kind: string, name: string, user: ?User, url: ?string}
     */
    public static function contributor(Model $entry): array
    {
        $name = trim((string) $entry->credit_name);
        if ($name !== '' && $entry->user) {
            return ['kind' => 'credited', 'name' => $name, 'user' => $entry->user, 'url' => route('contributors.show', $entry->user)];
        }
        if ($entry->user?->canAccessAdmin()) {
            return ['kind' => 'staff', 'name' => __(Contributions::STAFF_LABEL), 'user' => null, 'url' => null];
        }

        return ['kind' => 'anonymous', 'name' => __(Contributions::ANONYMOUS_LABEL), 'user' => null, 'url' => null];
    }

    /**
     * The notes as the page lists them, by id.
     *
     * @param  Collection<int, Note>  $notes
     * @return array<int, array>
     */
    public static function noteItems(Collection $notes): array
    {
        $notes->load(['user', 'links' => fn ($q) => $q->whereNotNull('quote')->with('linkable')]);
        $items = [];
        // what came of a suggestion made from the note (step 14.763)
        $outcomes = NoteOutcomes::of($notes->modelKeys());
        foreach ($notes as $note) {
            $link = $note->links->first();
            $place = $link ? self::place($link->linkable, (int) $link->page) : null;
            $items[$note->id] = [
                'entry' => 'note',
                'id' => $note->id,
                'date' => $note->published_at ?? $note->updated_at,
                'contributor' => self::contributor($note),
                'action' => __('تعلیق بر متن منبع'),
                'place' => $place ? ['url' => $place['url'] . '#note-' . $note->id] + $place : null,
                'quote' => $link?->quote,
                'title' => $note->title,
                'text' => mb_strimwidth((string) $note->body, 0, 600, '…'),
                'replacement' => null,
                'outcome' => $outcomes[$note->id] ?? null,
            ];
        }

        return $items;
    }

    /**
     * The corrections as the page lists them, by id.
     *
     * @param  Collection<int, TextCorrection>  $corrections
     * @return array<int, array>
     */
    public static function correctionItems(Collection $corrections): array
    {
        $corrections->load(['user', 'linkable']);
        $items = [];
        foreach ($corrections as $c) {
            $place = self::place($c->linkable, (int) $c->page);
            $items[$c->id] = [
                'entry' => 'correction',
                'id' => $c->id,
                'date' => $c->reviewed_at ?? $c->updated_at,
                'contributor' => self::contributor($c),
                'action' => $c->kind === 'print' ? __('غلط چاپی در خود منبع') : __('اصلاح متن منبع'),
                'place' => $place,
                'quote' => $c->quote,
                'title' => null,
                'text' => $c->reason ? mb_strimwidth($c->reason, 0, 600, '…') : null,
                'replacement' => $c->replacement,
            ];
        }

        return $items;
    }

    /**
     * Where a piece stands, in the page's language: the source's short name, volume and page, with the page's address.
     *
     * @return array{label: string, url: string, lang: ?string}|null
     */
    public static function place(?Model $record, int $page): ?array
    {
        if ($record instanceof SourceItem && $record->source) {
            return ['label' => $record->source->shown_name . __('،') . ' ' . $record->placeLabel(), 'url' => $record->url(), 'lang' => $record->source->language];
        }
        if ($record instanceof SourceVolume && $page > 0 && $record->source) {
            return [
                'label' => $record->source->shown_name . __('،') . ' ' . Num::digits(__('ج :volume، ص :page', ['volume' => $record->volume_number, 'page' => $page])),
                'url' => route('source-pages.show', [$record->source->code, $record->volume_number, $page]),
                'lang' => $record->source->language,
            ];
        }

        return null;
    }

    /**
     * The notes and corrections on the printed text a record's entry shows (step 14.758): those on the entry or on
     * its pages whose piece is in that text, in the order of their pieces. A page holds other entries too, so a piece
     * is matched in the text as it is, never by likeness.
     *
     * @return list<array>
     */
    public static function forEntry(\App\Models\SourceEntry $entry, string $text): array
    {
        $targets = match (true) {
            (bool) $entry->sourceItem => NoteLink::textTargets($entry->sourceItem, 0),
            $entry->source_volume_id && $entry->page_start => array_map(fn ($p) => [SourceVolume::class, (int) $entry->source_volume_id, $p],
                range($entry->page_start, min(max($entry->page_start, (int) $entry->page_end), $entry->page_start + 30))),
            default => [],
        };
        $folded = \App\Support\TextAnchor::fold($text);
        if (! $targets || $folded === '' || ! in_array((int) $entry->source_id, self::annotatedSources(), true)) {
            return [];
        }
        $at = function (?string $quote) use ($folded) {
            $q = \App\Support\TextAnchor::fold($quote);

            return $q === '' ? false : mb_strpos($folded, $q);
        };

        $links = NoteLink::query()->onText($targets)->whereNotNull('quote')->where('lost', false)
            ->whereIn('note_id', self::notes()->select('notes.id'))->get(['note_id', 'quote'])
            ->filter(fn ($l) => $at($l->quote) !== false)->unique('note_id');
        $corrections = self::corrections()->where(function ($q) use ($targets) {
            foreach ($targets as [$type, $id, $page]) {
                $q->orWhere(fn ($q) => $q->where('linkable_type', $type)->where('linkable_id', $id)->where('page', $page));
            }
        })->get()->filter(fn ($c) => $at($c->quote) !== false);

        $notes = $links->isEmpty() ? [] : self::noteItems(Note::whereIn('id', $links->pluck('note_id'))->get());
        $items = array_merge(
            // a note on several pieces shows the one in this text
            array_map(fn ($i) => ['quote' => $q = $links->firstWhere('note_id', $i['id'])->quote, 'at' => $at($q)] + $i, array_values($notes)),
            array_map(fn ($i) => $i + ['at' => $at($i['quote'])], array_values(self::correctionItems($corrections))),
        );
        usort($items, fn ($a, $b) => [$a['at'], $a['date']] <=> [$b['at'], $b['date']]);

        return $items;
    }

    /**
     * The sources whose text has a note or a correction, read once a request: a record's page asks for each of its
     * entries, and most sources have none.
     *
     * @return list<int>
     */
    public static function annotatedSources(): array
    {
        return once(function () {
            $of = fn ($query, string $table) => $query
                ->leftJoin('source_volumes as sv', fn ($j) => $j->on('sv.id', '=', "{$table}.linkable_id")->where("{$table}.linkable_type", SourceVolume::class))
                ->leftJoin('source_items as si', fn ($j) => $j->on('si.id', '=', "{$table}.linkable_id")->where("{$table}.linkable_type", SourceItem::class))
                ->selectRaw('COALESCE(sv.source_id, si.source_id) AS source_id');
            $notes = $of(DB::table('note_links')->whereNotNull('note_links.quote')->whereIn('note_links.note_id', self::notes()->select('notes.id')), 'note_links');
            $corrections = $of(self::corrections()->toBase(), 'text_corrections');

            return DB::query()->fromSub($notes->union($corrections), 's')->whereNotNull('source_id')->pluck('source_id')->map(fn ($id) => (int) $id)->all();
        });
    }

    /**
     * The notes and corrections on one source's text (step 14.758), as rows of `t` (note, correction), `id`, `vol` and
     * `pg`: the volume and page of the piece, the first of a note on several. A note on an entry stands at the entry's
     * first page.
     */
    public static function sourceRows(\App\Models\Source $source): \Illuminate\Database\Query\Builder
    {
        $place = function ($query, string $table) use ($source) {
            return $query
                ->leftJoin('source_volumes as sv', fn ($j) => $j->on('sv.id', '=', "{$table}.linkable_id")->where("{$table}.linkable_type", SourceVolume::class))
                ->leftJoin('source_items as si', fn ($j) => $j->on('si.id', '=', "{$table}.linkable_id")->where("{$table}.linkable_type", SourceItem::class))
                ->where(fn ($q) => $q->where('sv.source_id', $source->id)->orWhere('si.source_id', $source->id));
        };
        $vol = 'COALESCE(sv.volume_number, si.volume_number)';
        $pg = 'CASE WHEN sv.id IS NOT NULL THEN %s.page ELSE si.page_start END';
        $notes = $place(DB::table('note_links')->whereNotNull('note_links.quote')->whereIn('note_links.note_id', self::notes()->select('notes.id')), 'note_links')
            ->selectRaw("'note' AS t, note_links.note_id AS id, MIN({$vol}) AS vol, MIN(" . sprintf($pg, 'note_links') . ') AS pg')
            ->groupBy('note_links.note_id');
        $corrections = $place(self::corrections()->toBase(), 'text_corrections')
            ->selectRaw("'correction' AS t, text_corrections.id AS id, {$vol} AS vol, " . sprintf($pg, 'text_corrections') . ' AS pg');

        return DB::query()->fromSub($notes->unionAll($corrections), 'r');
    }

    /**
     * How many notes and corrections stand on a source's text, and on how many pages; nothing counted when none.
     *
     * @return array{notes: int, corrections: int, pages: int}
     */
    public static function sourceCounts(\App\Models\Source $source): array
    {
        $row = self::sourceRows($source)
            ->selectRaw("SUM(t = 'note') AS notes, SUM(t = 'correction') AS corrections, COUNT(DISTINCT vol, pg) AS pages")->first();

        return ['notes' => (int) ($row->notes ?? 0), 'corrections' => (int) ($row->corrections ?? 0), 'pages' => (int) ($row->pages ?? 0)];
    }
}
