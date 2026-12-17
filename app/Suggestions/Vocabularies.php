<?php

namespace App\Suggestions;

use App\Models\Language;
use App\Models\Manuscript;
use App\Models\Script;
use App\Models\Subject;
use App\Models\Work;
use App\Support\CopyScripts;
use Illuminate\Database\Eloquent\Model;

/**
 * The fields whose values are names from one of the site's own lists (step 14.682): a work's subjects and languages,
 * and a copy's scripts. The suggestion forms offer the list to choose from instead of a free text; a name the list
 * lacks may still be proposed, and the reviewer decides whether the site gains it.
 *
 * The value stays the wording the field always held, the names joined: «فقه، اصول» for subjects and languages
 * (WorkTerms reads it), «نسخ و تحریری» for scripts (ScriptNameCleaner reads it, and takes «تحریری» for a second hand
 * only after «و»).
 */
class Vocabularies
{
    /** vocabulary => [model, the separator of its wording] */
    public const LISTS = [
        'subjects' => [Subject::class, '، '],
        'languages' => [Language::class, '، '],
        'scripts' => [Script::class, ' و '],
    ];

    /**
     * The words a library's field is chosen from (step 14.710): the cities and countries the site's libraries are in.
     * One word, not a list of names, and a new one is simply another word: there is no list of its own to add it to,
     * so the reviewer's form treats the field as the text it is. vocabulary => the column of `libraries`.
     */
    public const PICKS = ['cities' => 'city', 'countries' => 'country'];

    /**
     * The list a form offers: the stored (Persian) name, which is submitted, and the name in the page's language, which
     * is shown; for a subject its parent too.
     *
     * @return list<array{name: string, label: string, hint: ?string}>
     */
    public static function options(string $vocab): array
    {
        // kept in the container, not in a static: a new list or term is seen by the next request, queue job or test
        if (! app()->bound(self::CACHE)) {
            app()->scoped(self::CACHE, fn () => new \ArrayObject());
        }
        $cache = app(self::CACHE);
        $key = $vocab . ':' . app()->getLocale();

        return $cache[$key] ??= self::load($vocab);
    }

    /** The lists of this request, by vocabulary and language (a scoped binding, forgotten between queue jobs). */
    private const CACHE = 'vocabularies.options';

    /** Forgets the lists, for whatever changes them within one request or command. */
    public static function flush(): void
    {
        app()->forgetInstance(self::CACHE);
    }

    private static function load(string $vocab): array
    {
        if (isset(self::PICKS[$vocab])) {
            $column = self::PICKS[$vocab];
            $items = \App\Models\Library::query()->whereNotNull($column)->where($column, '!=', '')->distinct()->orderBy($column)->pluck($column)
                ->map(fn ($word) => ['name' => $word, 'label' => \App\Support\Vocab::term($word) ?? $word, 'hint' => null]);

            return self::inPageOrder($items)->values()->all();
        }
        $model = self::LISTS[$vocab][0];
        $query = $model::query()->orderBy('name');
        if ($vocab === 'subjects') {
            $query->with('parent');
        }

        $items = $query->get()->map(fn ($term) => [
            'name' => $term->name,
            'label' => $term->tr('name') ?? $term->name,
            'hint' => $vocab === 'subjects' ? $term->parent?->tr('name') : null,
        ]);

        return self::inPageOrder($items)->values()->all();
    }

    /** On a page of another language, in the order of the names it shows: an Arabic one without its «ال». */
    private static function inPageOrder(\Illuminate\Support\Collection $items): \Illuminate\Support\Collection
    {
        if (app()->getLocale() === config('locales.default')) {
            return $items;
        }
        $collator = class_exists(\Collator::class) ? new \Collator(app()->getLocale()) : null;
        $key = fn ($item) => preg_replace('/^ال/u', '', $item['label']);

        return $items->sort(fn ($a, $b) => $collator ? $collator->compare($key($a), $key($b)) : strcmp($key($a), $key($b)));
    }

    public static function separator(string $vocab): string
    {
        return self::LISTS[$vocab][1];
    }

    /** The names a wording holds, as the field's own reader splits it. */
    public static function names(string $vocab, ?string $wording): array
    {
        if ($vocab === 'scripts') {
            return CopyScripts::namesOf($wording);
        }

        return RecordCreator::terms($wording);
    }

    /** The names of a wording the list does not have: what approving it would add. */
    public static function unknown(string $vocab, ?string $wording): array
    {
        $names = self::names($vocab, $wording);
        if (! $names) {
            return [];
        }
        $known = self::LISTS[$vocab][0]::whereIn('name', $names)->pluck('name')->all();
        $unknown = array_values(array_diff($names, $known));
        if ($vocab === 'scripts') {
            return $unknown;
        }
        // «عربی و فارسی» is two languages the site has (WorkTerms::ids)
        return array_values(array_filter($unknown, function ($name) use ($vocab) {
            $parts = array_filter(array_map('trim', preg_split('/\s+و\s+/u', $name)), 'strlen');

            return count($parts) < 2 || self::LISTS[$vocab][0]::whereIn('name', $parts)->count() < count(array_unique($parts));
        }));
    }

    /**
     * What the form starts from: the names the record is linked to, which are the list's own, rather than the
     * catalogue's wording («هیأت» for the site's «هیئت», «نستعلیق خوش» for «نستعلیق»). A record with no links starts
     * from its wording.
     */
    public static function prefill(Model $record, array $field, ?string $current): string
    {
        $linked = match (true) {
            $record instanceof Work && $field['vocab'] === 'subjects' => $record->subjects()->orderBy('subjects.name')->pluck('subjects.name')->all(),
            $record instanceof Work && $field['vocab'] === 'languages' => $record->languages()->orderBy('languages.name')->pluck('languages.name')->all(),
            $record instanceof Manuscript && $field['vocab'] === 'scripts' && ! isset($field['collection'])
                => $record->scripts()->orderByDesc('manuscript_script.is_primary')->orderBy('scripts.id')->pluck('scripts.name')->all(),
            default => [],
        };
        if (! $linked) {
            $linked = self::names($field['vocab'], $current);
        } elseif ($current !== null && $current !== '') {
            // in the order the wording names them
            $at = fn ($name) => ($pos = mb_strpos($current, $name)) === false ? PHP_INT_MAX : $pos;
            usort($linked, fn ($a, $b) => $at($a) <=> $at($b));
        }

        return implode(self::separator($field['vocab']), $linked);
    }
}
