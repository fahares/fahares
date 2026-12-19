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

    /** The places of the text the notes and corrections stand on: their count stands beside the corrected records'. */
    public static function placeCount(): int
    {
        $notes = NoteLink::query()->whereNotNull('quote')
            ->whereIn('note_id', self::notes()->select('id'))
            ->selectRaw("CONCAT(linkable_type, ':', linkable_id, ':', page) AS k");
        $corrections = self::corrections()->selectRaw("CONCAT(linkable_type, ':', linkable_id, ':', page) AS k");

        return (int) \Illuminate\Support\Facades\DB::query()->fromSub($notes->toBase()->union($corrections->toBase()), 'p')->count();
    }
}
