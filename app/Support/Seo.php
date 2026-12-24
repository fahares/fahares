<?php

namespace App\Support;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Support\Str;

/**
 * Titles, meta descriptions and schema.org data of the record pages (step 14.539).
 *
 * Each record's title and description are built from its own data (author, dates, language, subject, how many copies),
 * so the many works of one title read apart in search results and Google sees what each page holds.
 */
class Seo
{
    // @i18n
    public const SITE = 'فهارس';

    /** Google shows about this many characters of a description. */
    public const DESCRIPTION_LENGTH = 300;

    public static function workTitle(Work $work): string
    {
        $author = $work->author_label;

        return ($author ? __(':title، اثر :author', ['title' => $work->shown_title, 'author' => $author]) : $work->shown_title).' | '.__(self::SITE);
    }

    /** @param  string|null  $intro  the work's introduction as the page shows it */
    public static function workDescription(Work $work, ?string $intro = null): string
    {
        $head = $work->shown_title;
        if ($author = $work->author_label) {
            $head = __(':title اثر :author', ['title' => $head, 'author' => $author]);
        }
        if ($year = $work->effective_composition_year) {
            $head .= ' '.__('(تألیف :yearق)', ['year' => Num::digits($year)]);
        }
        $facts = [];
        if ($languages = self::names($work->languages)) {
            $facts[] = __('به زبان :languages', ['languages' => $languages]);
        }
        if ($subjects = self::names($work->subjects)) {
            $facts[] = __('در :subjects', ['subjects' => $subjects]);
        }
        $text = $head.($facts ? '، '.implode('، ', $facts) : '').'.';
        if ($work->manuscripts_count > 0) {
            $text .= ' '.trans_choice(':count نسخۀ خطی در فهارس.', $work->manuscripts_count, ['count' => Num::num($work->manuscripts_count)]);
        }

        return self::withIntro($text, $intro);
    }

    public static function manuscriptTitle(Manuscript $manuscript): string
    {
        $title = __('نسخۀ خطی :title', ['title' => $manuscript->work?->shown_title ?? __('بی‌عنوان')]);
        if ($year = $manuscript->copy_date_hijri_year) {
            $title .= '، '.__('کتابت :yearق', ['year' => Num::digits($year)]);
        }

        return $title.' | '.self::libraryName($manuscript).' ('.(Bidi::isolate(ShownShelfmark::text($manuscript->shelfmark, $manuscript->library, $manuscript->city)) ?? __('بی‌شماره')).')';
    }

    public static function manuscriptDescription(Manuscript $manuscript): string
    {
        $work = $manuscript->work;
        $text = __('نسخۀ خطی :title', ['title' => $work?->shown_title ?? __('بی‌عنوان')]);
        if ($author = $work?->author_label) {
            $text .= ' '.__('اثر :author', ['author' => $author]);
        }
        $facts = [];
        if ($manuscript->scribe_name) {
            $facts[] = __('به خط :scribe', ['scribe' => $manuscript->scribe_label]);
        }
        if ($manuscript->copy_date_hijri_year) {
            $facts[] = __('کتابت :yearق', ['year' => Num::digits($manuscript->copy_date_hijri_year)]);
        } elseif ($century = $manuscript->century_text) {
            $facts[] = __('کتابت :century', ['century' => Num::digits($century)]);
        }
        if ($manuscript->script_names) {
            $facts[] = __('خط :script', ['script' => Str::limit(trim((string) Vocab::terms($manuscript->script_names)), 30, '')]);
        }
        if ($manuscript->folios) {
            $facts[] = trans_choice(':count برگ', (int) $manuscript->folios, ['count' => Num::digits($manuscript->folios)]);
        }
        $text .= ($facts ? '، '.implode('، ', $facts) : '').'؛ '.__('در :library', ['library' => self::libraryName($manuscript)]);
        if ($city = $manuscript->libraryRecord?->city ?? $manuscript->city) {
            $text .= ' ('.Vocab::term($city).')';
        }
        if ($manuscript->shelfmark) {
            $text .= '، '.__('شمارۀ :shelfmark', ['shelfmark' => Bidi::isolate(ShownShelfmark::text($manuscript->shelfmark, $manuscript->library, $manuscript->city))]);
        }

        return $text.'.';
    }

    public static function personTitle(Person $person): string
    {
        return $person->tr('name').($person->life_span ? ' ('.$person->life_span.')' : '').' | '.__('اعلام و پدیدآوران :site', ['site' => __(self::SITE)]);
    }

    public static function personDescription(Person $person): string
    {
        $text = $person->tr('name').($person->life_span ? ' ('.$person->life_span.')' : '').'.';
        $counts = [];
        if ($person->works_count > 0) {
            $counts[] = trans_choice(':count اثر', (int) $person->works_count, ['count' => Num::num($person->works_count)]);
        }
        if ($person->manuscripts_count > 0) {
            $counts[] = trans_choice(':count نسخۀ کتابت‌شده', (int) $person->manuscripts_count, ['count' => Num::num($person->manuscripts_count)]);
        }
        if ($counts) {
            $text .= ' '.implode(' '.__('و').' ', $counts).' '.__('در فهارس.');
        }

        return self::withIntro($text, $person->bio_notes);
    }

    public static function libraryDescription(Library $library): string
    {
        $place = implode('، ', array_filter([Vocab::term($library->city), Vocab::term($library->country)]));
        $text = ($library->manuscripts_count > 0 ? trans_choice(':count نسخۀ خطی', (int) $library->manuscripts_count, ['count' => Num::num($library->manuscripts_count)]) : __('نسخه‌های خطی'))
            .' '.__('در :library', ['library' => $library->display_name]).($place !== '' ? ' ('.$place.')' : '').'، '.__('در :site', ['site' => __(self::SITE)]).'.';

        return self::withIntro($text, $library->description);
    }

    // ---- schema.org ----

    /** @param  string|null  $intro  the work's introduction as the page shows it */
    public static function workSchema(Work $work, ?string $intro = null): array
    {
        $languages = $work->languages->pluck('code')->filter()->values()->all();

        return self::clean([
            '@context' => 'https://schema.org',
            '@type' => 'Book',
            '@id' => route('works.show', $work).'#work',
            'name' => $work->primary_title,
            'alternateName' => self::list($work->alternative_titles),
            'author' => self::authorRef($work),
            'inLanguage' => count($languages) === 1 ? $languages[0] : ($languages ?: null),
            'about' => $work->subjects->map(fn ($s) => ['@type' => 'Thing', 'name' => $s->tr('name')])->values()->all() ?: null,
            'description' => self::plain($intro, self::DESCRIPTION_LENGTH),
            'url' => route('works.show', $work),
        ]);
    }

    /**
     * The work's author for schema.org, unless the catalogue gave the work to them with doubt: schema.org cannot say
     * «probably», so a doubtful or probable attribution is not declared (backlog item 18, the user's decision, step 14.766).
     */
    private static function authorRef(Work $work): ?array
    {
        $author = $work->effective_author;
        if (! $author) {
            return null;
        }
        $from = $work->traitSource('author');
        $doubted = \App\Models\WorkPerson::where('work_id', $from->id)->where('person_id', $author->id)->where('role', \App\Models\WorkPerson::AUTHOR)
            ->whereIn('certainty', [\App\Support\Certainty::PROBABLE, \App\Support\Certainty::DOUBTFUL])->exists();

        return $doubted ? null : self::personRef($author);
    }

    public static function manuscriptSchema(Manuscript $manuscript): array
    {
        $work = $manuscript->work;
        $library = $manuscript->libraryRecord;

        return self::clean([
            '@context' => 'https://schema.org',
            '@type' => 'Manuscript',
            'name' => __('نسخۀ خطی :title', ['title' => $work?->primary_title ?? __('بی‌عنوان')]),
            'identifier' => $manuscript->shelfmark,
            'holdingArchive' => self::clean([
                '@type' => 'ArchiveOrganization',
                'name' => self::libraryName($manuscript),
                'url' => $library ? route('libraries.show', $library) : null,
            ]),
            'exampleOfWork' => $work ? self::clean([
                '@type' => 'Book',
                '@id' => route('works.show', $work).'#work',
                'name' => $work->primary_title,
                'url' => route('works.show', $work),
                'author' => self::authorRef($work),
            ]) : null,
            // a scribe the catalogue named with doubt is not declared (backlog item 18, step 14.766)
            'creator' => $manuscript->scribe_certainty ? null : ($manuscript->scribe ? self::personRef($manuscript->scribe)
                : ($manuscript->scribe_name ? ['@type' => 'Person', 'name' => $manuscript->scribe_label] : null)),
            'numberOfPages' => $manuscript->pages ?: null,
            'description' => self::manuscriptDescription($manuscript),
            'url' => route('manuscripts.show', $manuscript),
        ]);
    }

    public static function personSchema(Person $person): array
    {
        return self::clean([
            '@context' => 'https://schema.org',
            '@type' => 'Person',
            '@id' => route('people.show', $person).'#person',
            'name' => $person->tr('name'),
            'alternateName' => self::list($person->aliases),
            // a Gregorian year is the one date schema.org can read; the Hijri dates stay in the description
            // ...and no death date the catalogue gave with doubt (backlog item 18, step 14.766)
            'deathDate' => $person->death_year_gregorian && ! $person->death_certainty ? (string) $person->death_year_gregorian : null,
            'description' => self::plain(self::personDescription($person), self::DESCRIPTION_LENGTH),
            'sameAs' => collect($person->authorityLinks())->pluck('url')->filter()->values()->all() ?: null,
            'url' => route('people.show', $person),
        ]);
    }

    public static function librarySchema(Library $library): array
    {
        return self::clean([
            '@context' => 'https://schema.org',
            '@type' => 'Library',
            'name' => $library->display_name,
            'alternateName' => $library->full_name && $library->full_name !== $library->raw_display_name ? $library->tr('full_name') : null,
            'address' => ($library->city || $library->country) ? self::clean([
                '@type' => 'PostalAddress',
                'addressLocality' => Vocab::term($library->city),
                'addressCountry' => Vocab::term($library->country),
            ]) : null,
            'logo' => $library->logo_url,
            'description' => self::plain($library->description, self::DESCRIPTION_LENGTH),
            'url' => route('libraries.show', $library),
        ]);
    }

    /** The site itself and its search box, for the home page. */
    public static function siteSchema(): array
    {
        $home = route('home');

        return [
            [
                '@context' => 'https://schema.org',
                '@type' => 'WebSite',
                '@id' => $home.'#website',
                'name' => self::SITE,
                'alternateName' => __('پایگاه جامع کتاب‌شناسی و نسخه‌شناسی مکتوب'),
                'url' => $home,
                'inLanguage' => 'fa',
                'publisher' => ['@id' => $home.'#organization'],
                'potentialAction' => [
                    '@type' => 'SearchAction',
                    'target' => ['@type' => 'EntryPoint', 'urlTemplate' => route('search').'?q={search_term_string}'],
                    'query-input' => 'required name=search_term_string',
                ],
            ],
            [
                '@context' => 'https://schema.org',
                '@type' => 'Organization',
                '@id' => $home.'#organization',
                'name' => self::SITE,
                'url' => $home,
                'logo' => VersionedAsset::url('images/brand/shamseh-256.png'),
            ],
        ];
    }

    /** The open-data releases (config/open-data.php), for their page: read by dataset search engines (step 14.816). */
    public static function datasetSchema(): array
    {
        $od = config('open-data');
        $types = ['csv' => 'text/csv', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'jsonl' => 'application/jsonl', 'parquet' => 'application/vnd.apache.parquet', 'sqlite' => 'application/vnd.sqlite3'];

        return self::clean([
            '@context' => 'https://schema.org',
            '@type' => 'Dataset',
            '@id' => 'https://doi.org/' . $od['doi'],
            'name' => __('دادۀ باز فهارس'),
            'alternateName' => 'Fahares open data: manuscripts of the Islamic world',
            'description' => __('همۀ دادۀ قابل انتشار فهارس، یکجا و رایگان، در قالب‌های CSV، اکسل، JSON Lines و SQLite، با پروانۀ CC BY 4.0.')
                . ' ' . __('نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و مجموعه‌ها، موضوع‌ها، زبان‌ها و خط‌ها، با پیوندهای میان آن‌ها: پدیدآور، کاتب، شارح، شرح و حاشیه و ترجمه.'),
            'url' => route('open-data'),
            'sameAs' => $od['repository'],
            'identifier' => 'https://doi.org/' . $od['release_doi'],
            'version' => $od['release'],
            'dateModified' => $od['released_at'],
            'license' => 'https://creativecommons.org/licenses/by/4.0/',
            'isAccessibleForFree' => true,
            'creator' => ['@type' => 'Organization', 'name' => self::SITE, 'url' => route('home')],
            'keywords' => ['manuscripts', 'Islamic manuscripts', 'Persian manuscripts', 'Arabic manuscripts', 'codicology', 'library catalogues'],
            'distribution' => collect($od['files'])->map(fn ($file, $format) => [
                '@type' => 'DataDownload',
                'name' => $file[0],
                'encodingFormat' => $types[$format] ?? null,
                'contentSize' => $file[1] . ' B',
                'contentUrl' => $od['releases'] . '/download/' . $od['release'] . '/' . $file[0],
            ])->values()->all(),
        ]);
    }

    /**
     * The page's place in the site, as schema.org's BreadcrumbList.
     *
     * @param  array<int, array{0: string, 1: string|null}>  $trail  [name, url] after the home page; the last is the page
     */
    public static function breadcrumbs(array $trail): array
    {
        $items = [[__(self::SITE), route('home')], ...$trail];

        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect($items)->values()->map(fn ($item, $i) => self::clean([
                '@type' => 'ListItem',
                'position' => $i + 1,
                'name' => $item[0],
                'item' => $item[1] ?? null,
            ]))->all(),
        ];
    }

    /** The JSON of a schema.org block, safe inside a script element. */
    public static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PRETTY_PRINT);
    }

    // ---- helpers ----

    private static function libraryName(Manuscript $manuscript): string
    {
        return $manuscript->libraryRecord?->display_name ?? Vocab::term((string) $manuscript->library);
    }

    private static function personRef(Person $person): array
    {
        return ['@type' => 'Person', '@id' => route('people.show', $person).'#person', 'name' => $person->tr('name'), 'url' => route('people.show', $person)];
    }

    private static function names($models): ?string
    {
        $names = $models->map(fn ($m) => $m->tr('name'))->filter()->unique()->take(3)->values()->all();

        return $names ? implode(' '.__('و').' ', $names) : null;
    }

    /** A list field: strings, or items with a title (a work's other titles). */
    private static function list($value): ?array
    {
        $items = array_map(fn ($v) => is_array($v) ? ($v['title'] ?? null) : $v, (array) $value);
        $items = array_values(array_unique(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : null, $items))));

        return $items ?: null;
    }

    private static function withIntro(string $text, ?string $intro): string
    {
        $intro = self::plain($intro);

        return Str::limit($intro !== null ? $text.' '.$intro : $text, self::DESCRIPTION_LENGTH, '…');
    }

    /** Text without tags or line breaks, or null when empty. */
    private static function plain(?string $text, ?int $limit = null): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
        if ($text === '') {
            return null;
        }

        return $limit ? Str::limit($text, $limit, '…') : $text;
    }

    /** Drops empty members, so the JSON names only what the record has. */
    private static function clean(array $data): array
    {
        return array_filter($data, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
