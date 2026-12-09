<?php

namespace App\Models;

use App\Http\Controllers\SearchController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A search the user keeps on their «میز کار» (step 14.569): its tab and parameters, as /search reads them. When
 * `notify` is on, `desk:check-follows` runs it each morning and keeps the results added to the site since then
 * (`new_ids`, the latest `KEEP_NEW`) until the user has seen them.
 */
class SavedSearch extends Model
{
    public const KEEP_NEW = 200;

    /** The most a user may keep. */
    public const LIMIT = 50;

    /** The parameters of /search that are not the search itself. */
    public const DROPPED = ['_token', 'page', 'per_page', 'format', 'total'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['params' => 'array', 'notify' => 'boolean', 'checked_at' => 'datetime', 'new_ids' => 'array', 'new_count' => 'integer'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (self $search) => ProjectItem::where('itemable_type', self::class)->where('itemable_id', $search->id)->delete());
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function url(): string
    {
        return route('search', $this->params);
    }

    /** The model of the tab's results. */
    public function model(): string
    {
        return SearchController::MODELS[$this->type] ?? Work::class;
    }

    public function typeLabel(): string
    {
        return SearchController::LABELS[$this->type][0] ?? '';
    }

    /** The filters by a record that a title names: parameter => [model, its name's column]. */
    private const NAMED = [
        'work_id' => [Work::class, 'primary_title'], 'author_id' => [Person::class, 'name'], 'scribe_id' => [Person::class, 'name'],
        'library_id' => [Library::class, 'name'], 'subject_id' => [Subject::class, 'name'],
    ];

    /** «شرح لمعه» در نسخه‌ها، آب حیات; the records of the filters are named, the other filters counted. */
    public static function defaultTitle(string $type, array $params): string
    {
        $q = trim((string) ($params['q'] ?? ''));
        $label = SearchController::LABELS[$type][0] ?? 'جست‌وجو';
        $names = [];
        $others = 0;
        foreach (array_diff_key($params, array_flip(['q', 'type', 'scope', 'sort'])) as $key => $value) {
            [$class, $column] = self::NAMED[$key] ?? [null, null];
            $name = $class && is_scalar($value) ? $class::whereKey((int) $value)->value($column) : null;
            $name ? $names[] = $name : $others++;
        }
        $title = ($q !== '' ? '«' . $q . '» در ' . $label : $label) . ($names ? '، ' . implode('، ', $names) : '')
            . ($others ? ' (با ' . \App\Support\Fa::digits((string) $others) . ' فیلتر' . ($names ? ' دیگر' : '') . ')' : '');

        return mb_substr($title, 0, 160);
    }

    /** Takes the new results of a run: kept with the earlier ones not yet seen, the newest first. */
    public function addNew(array $ids): void
    {
        $this->new_ids = array_slice(array_values(array_unique(array_merge($ids, $this->new_ids ?? []))), 0, self::KEEP_NEW);
        $this->new_count += count($ids);
    }

    public function seen(): void
    {
        $this->update(['new_ids' => null, 'new_count' => 0]);
    }
}
