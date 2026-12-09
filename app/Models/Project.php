<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A project on the user's «میز کار» (step 14.564): bookmarks and notes in the user's own order, with a title and a
 * description, and a bibliography of its records. Private to the user unless shared (step 14.575): a read-only link
 * (`share_token`), or a public list at /lists under `public_name`; its notes are shown only with `share_notes`, and
 * the bookmarks' statuses never. The folders of step 14.551 became projects.
 */
class Project extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['published_at' => 'datetime', 'share_notes' => 'boolean'];
    }

    public function isPublic(): bool
    {
        return $this->published_at !== null;
    }

    /** The read-only link, or null when the project has none. */
    public function shareUrl(): ?string
    {
        return $this->share_token ? route('shared.show', $this->share_token) : null;
    }

    public function publicUrl(): ?string
    {
        return $this->isPublic() ? route('lists.show', $this) : null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProjectItem::class)->orderBy('position')->orderBy('id');
    }

    /** Puts a bookmark or a note at the end of the project; nothing when it is there. */
    public function add(Model $item): ProjectItem
    {
        $existing = ProjectItem::where('project_id', $this->id)->where('itemable_type', $item::class)->where('itemable_id', $item->getKey())->first();
        if ($existing) {
            return $existing;
        }
        $this->touch();

        return ProjectItem::create([
            'project_id' => $this->id, 'itemable_type' => $item::class, 'itemable_id' => $item->getKey(),
            'position' => (int) ProjectItem::where('project_id', $this->id)->max('position') + 1,
        ]);
    }

    /** The projects a list of bookmarks or notes are in: item id => [[id, title], …], in one query. */
    public static function forItems(string $class, $ids): array
    {
        $map = [];
        if (collect($ids)->isEmpty()) {
            return $map;
        }
        $rows = ProjectItem::join('projects', 'projects.id', '=', 'project_items.project_id')
            ->where('itemable_type', $class)->whereIn('itemable_id', collect($ids)->unique()->values())
            ->orderBy('projects.title')->get(['project_items.itemable_id', 'projects.id', 'projects.title']);
        foreach ($rows as $row) {
            $map[$row->itemable_id][] = ['id' => $row->id, 'title' => $row->title];
        }

        return $map;
    }
}
