<?php

namespace App\Models;

use App\Support\RecordUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\HtmlString;

/**
 * A note on the user's «میز کار» (step 14.561): plain text, private to the user. It is about the records it links
 * to: one chosen where it was written (`manual`), and every record whose address the text holds (`text`), which
 * the text shows by its title.
 */
class Note extends Model
{
    public const MAX_BODY = 20000;

    /** The most addresses of one note read into links. */
    private const MAX_TEXT_LINKS = 30;

    protected $guarded = ['id'];

    /** The projects the note is in, as `Project::forItems()` gives them; set by the desk's loader, never saved. */
    public array $projectList = [];

    protected function casts(): array
    {
        return ['pinned' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        // a note deleted leaves its projects (step 14.564)
        static::deleted(fn (self $note) => ProjectItem::where('itemable_type', self::class)->where('itemable_id', $note->id)->delete());
    }

    public function links(): HasMany
    {
        return $this->hasMany(NoteLink::class)->orderBy('id');
    }

    /** Links the note to a record chosen by hand; nothing when it already is. */
    /** @param  array{quote: string, prefix: ?string, suffix: ?string}|null  $anchor  the piece of a source's text it is on */
    public function linkTo(Model $record, int $page = 0, ?array $anchor = null): NoteLink
    {
        $link = NoteLink::firstOrCreate(
            ['note_id' => $this->id, 'linkable_type' => $record::class, 'linkable_id' => $record->getKey(), 'page' => $page],
            ['user_id' => $this->user_id, 'origin' => 'manual', 'title' => mb_substr(Bookmark::describe($record, $page)['title'] ?? '', 0, 255)],
        );
        if ($anchor) {
            $link->update($anchor + ['lost' => false, 'origin' => 'manual']);
        }

        return $link;
    }

    /** Reads the site's addresses in the text again: the links they make replace the earlier ones of the text. */
    public function syncTextLinks(): void
    {
        preg_match_all(RecordUrl::pattern(), $this->body, $matches);
        $urls = array_slice(array_unique(array_map(fn ($u) => rtrim($u, '.،,;:!?'), $matches[0])), 0, self::MAX_TEXT_LINKS);

        NoteLink::where('note_id', $this->id)->where('origin', 'text')->delete();
        $seen = NoteLink::where('note_id', $this->id)->get(['linkable_type', 'linkable_id', 'page'])
            ->map(fn ($l) => $l->linkable_type . ':' . $l->linkable_id . ':' . $l->page)->flip();
        foreach ($urls as $url) {
            [$record, $page] = RecordUrl::resolve($url) ?? [null, 0];
            $key = $record ? $record::class . ':' . $record->getKey() . ':' . $page : null;
            if (! $record || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            NoteLink::create([
                'note_id' => $this->id, 'user_id' => $this->user_id, 'linkable_type' => $record::class,
                'linkable_id' => $record->getKey(), 'page' => $page, 'origin' => 'text', 'url' => mb_substr($url, 0, 500),
                'title' => mb_substr(Bookmark::describe($record, $page)['title'] ?? '', 0, 255),
            ]);
        }
    }

    /**
     * The text for the page: escaped, with its line breaks, and with every address a link. The site's addresses
     * the note links to show their record's title. Reads the loaded `links`.
     */
    public function html(): HtmlString
    {
        $titles = $this->links->whereNotNull('url')->mapWithKeys(fn ($l) => [$l->url => $l->title])->all();
        $escaped = e($this->body);

        $html = preg_replace_callback('~https?://[^\s<>"\'«»]+~u', function ($m) use ($titles) {
            $url = html_entity_decode(rtrim($m[0], '.،,;:!?)'), ENT_QUOTES);
            $tail = mb_substr($m[0], mb_strlen(e($url)));
            if (isset($titles[$url]) && $titles[$url] !== '') {
                return '<a href="' . e($url) . '" class="desk-chip" data-note-record>' . e($titles[$url]) . '</a>' . $tail;
            }
            $short = preg_replace('~^https?://(www\.)?~', '', $url);

            return '<a href="' . e($url) . '" class="text-cinnabar hover:underline break-all" rel="nofollow noopener" target="_blank" dir="ltr">'
                . e(mb_strimwidth($short, 0, 60, '…')) . '</a>' . $tail;
        }, $escaped);

        return new HtmlString(nl2br($html, false));
    }

    /** The title, or the first line with the site's addresses as their records' titles, for the quick note's list. */
    public function heading(): string
    {
        if ($this->title) {
            return $this->title;
        }
        $titles = $this->relationLoaded('links') ? $this->links->whereNotNull('url')->pluck('title', 'url')->all() : [];
        $text = preg_replace_callback(RecordUrl::pattern(), function ($m) use ($titles) {
            $url = rtrim($m[0], '.،,;:!?');

            return ($titles[$url] ?? '') . substr($m[0], strlen($url));
        }, $this->body) ?? '';
        $line = trim(strtok($text, "\n") ?: '');

        return mb_strimwidth($line !== '' ? $line : 'یادداشت', 0, 90, '…');
    }

    /** The note as the desk's scripts read it. */
    public function toDesk(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'body' => $this->body,
            'html' => (string) $this->html(),
            'heading' => $this->heading(),
            'pinned' => $this->pinned,
            'updated' => \App\Support\Jalali::format($this->updated_at, 'long_time'),
            'projects' => $this->projectList,
            'links' => $this->links->map(fn (NoteLink $l) => [
                'id' => $l->id, 'title' => $l->title, 'url' => $l->row['url'] ?? null, 'origin' => $l->origin,
                'type' => Bookmark::TYPES[$l->type()][1] ?? '',
                'quote' => $l->quote, 'lost' => (bool) $l->lost,
            ])->values()->all(),
        ];
    }
}
