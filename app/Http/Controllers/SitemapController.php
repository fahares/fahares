<?php

namespace App\Http\Controllers;

use App\Models\Post;
use App\Support\Indexing;
use App\Support\Locales;
use Carbon\Carbon;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SitemapController extends Controller
{
    /**
     * Number of URLs per sitemap chunk.
     */
    public const CHUNK_SIZE = 20000;

    /**
     * Cache TTL in seconds (2 hours for a short, responsive cache).
     */
    public const CACHE_TTL = 7200;

    /**
     * Characters of text below which an entry of a source is too thin to list (a bare title, a «see …» line), unless
     * a work is tied to it (step 14.107).
     */
    public const ENTRY_MIN_TEXT = 100;

    /**
     * Sitemap Index listing all chunks.
     */
    public function index(): Response
    {
        $xml = Cache::remember('sitemap_index_xml' . $this->languagesKey(), self::CACHE_TTL, function () {
            $types = [
                'static' => 1,
                'works' => max(1, (int) ceil(DB::table('works')->count() / self::CHUNK_SIZE)),
                'manuscripts' => max(1, (int) ceil(DB::table('manuscripts')->count() / self::CHUNK_SIZE)),
                'people' => max(1, (int) ceil(DB::table('people')->count() / self::CHUNK_SIZE)),
                'libraries' => max(1, (int) ceil(DB::table('libraries')->count() / self::CHUNK_SIZE)),
                'catalogers' => max(1, (int) ceil(DB::table('catalogers')->count() / self::CHUNK_SIZE)),
                'entries' => max(1, (int) ceil($this->entryQuery()->count() / self::CHUNK_SIZE)),
            ];

            $now = now()->toIso8601String();
            $lines = [];
            $lines[] = '<?xml version="1.0" encoding="UTF-8"?>';
            $lines[] = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

            foreach ($types as $type => $totalPages) {
                for ($p = 1; $p <= $totalPages; $p++) {
                    $loc = htmlspecialchars(route('sitemap.chunk', ['type' => $type, 'page' => $p]), ENT_XML1, 'UTF-8');
                    $lines[] = '    <sitemap>';
                    $lines[] = "        <loc>{$loc}</loc>";
                    $lines[] = "        <lastmod>{$now}</lastmod>";
                    $lines[] = '    </sitemap>';
                }
            }

            // The sitemaps of each other public language: only what it asks search engines to index (step 14.641)
            foreach ($this->otherLanguages() as $code) {
                $chunks = ['static' => 1];
                if ($this->workLanguage($code) !== null) {
                    $chunks['works'] = max(1, (int) ceil($this->worksIn($code)->count() / self::CHUNK_SIZE));
                }
                foreach ($chunks as $type => $totalPages) {
                    for ($p = 1; $p <= $totalPages; $p++) {
                        $loc = htmlspecialchars(route('sitemap.locale-chunk', ['locale' => $code, 'type' => $type, 'page' => $p]), ENT_XML1, 'UTF-8');
                        $lines[] = '    <sitemap>';
                        $lines[] = "        <loc>{$loc}</loc>";
                        $lines[] = "        <lastmod>{$now}</lastmod>";
                        $lines[] = '    </sitemap>';
                    }
                }
            }

            $lines[] = '</sitemapindex>';
            return implode("\n", $lines);
        });

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    /**
     * Individual sitemap chunk.
     */
    public function chunk(string $type, int $page): Response
    {
        if ($page < 1) {
            abort(404);
        }

        // the default language's sitemaps name each page's copies in the other languages, so they change with them
        $cacheKey = "sitemap_{$type}_{$page}" . $this->languagesKey();

        $xml = Cache::remember($cacheKey, self::CACHE_TTL, function () use ($type, $page) {
            return $this->generateChunkXml($type, $page);
        });

        if ($xml === null) {
            abort(404);
        }

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=utf-8',
        ]);
    }

    /** A sitemap of another public language: its main pages («static») or the works written in it («works») */
    public function localeChunk(string $locale, string $type, int $page): Response
    {
        abort_unless(in_array($locale, $this->otherLanguages(), true), 404);
        abort_if($type === 'works' && $this->workLanguage($locale) === null, 404);

        $xml = Cache::remember("sitemap_{$locale}_{$type}_{$page}" . $this->languagesKey(), self::CACHE_TTL,
            fn () => $this->generateChunkXml($type, $page, $locale));
        abort_if($xml === null, 404);

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    /** @return string[] the public languages other than the default one */
    protected function otherLanguages(): array
    {
        return array_values(array_diff(Locales::publicCodes(), [config('locales.default')]));
    }

    /** Part of the cache keys: empty while the site has one language, so its sitemaps are what they were */
    protected function languagesKey(): string
    {
        // …and the default language's own prefix (step 14.719), so no sitemap of the addresses without it is served
        $own = Locales::prefix(config('locales.default'));

        return ($own !== null ? '_' . $own : '') . (($others = $this->otherLanguages()) ? '_' . implode('-', $others) : '');
    }

    /** The language (languages.name) whose works a language indexes, if it has such a rule */
    protected function workLanguage(string $code): ?string
    {
        return Locales::get($code)['index']['work_language'] ?? null;
    }

    /** The works written in the language a language indexes */
    protected function worksIn(string $code): \Illuminate\Database\Query\Builder
    {
        return DB::table('works')->whereExists(fn ($q) => $q->select(DB::raw(1))->from('language_work')
            ->join('languages', 'languages.id', '=', 'language_work.language_id')
            ->whereColumn('language_work.work_id', 'works.id')
            ->where('languages.name', $this->workLanguage($code)));
    }

    /** The address of a path of the default language in another one: /works/12 is /ar/works/12 */
    protected function localized(string $code, string $path): string
    {
        $prefix = Locales::prefix($code);

        return url(($prefix !== null ? '/' . $prefix : '') . $path);
    }

    /**
     * The copies of a page for a sitemap entry: hreflang => address of each language in $codes, with x-default for
     * the language of the bare address (Locales::root), or else the default one; empty unless there are two.
     */
    protected function alternates(array $codes, callable $address): array
    {
        if (count($codes) < 2) {
            return [];
        }
        $links = [];
        foreach ($codes as $code) {
            $links[Locales::get($code)['hreflang']] = $address($code);
        }
        $root = in_array(Locales::root(), $codes, true) ? Locales::root() : config('locales.default');
        if (in_array($root, $codes, true)) {
            $links['x-default'] = $address($root);
        }

        return $links;
    }

    /**
     * Generate the XML content for a specific sitemap chunk; of another language than the default when $locale is set.
     */
    protected function generateChunkXml(string $type, int $page, ?string $locale = null): ?string
    {
        $locale ??= config('locales.default');
        // Not in tests: the timer would run on for the rest of a ParaTest worker (step 14.603)
        if (! app()->runningUnitTests()) {
            @set_time_limit(180);
        }

        $urls = [];
        $defaultDate = now()->toIso8601String();

        switch ($type) {
            case 'static':
                if ($page !== 1) {
                    return null;
                }
                $urls = $this->getStaticUrls($defaultDate, $locale);
                break;

            case 'works':
                $urls = $this->getWorkUrls($page, $defaultDate, $locale);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            case 'manuscripts':
                $urls = $this->getManuscriptUrls($page, $defaultDate);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            case 'people':
                $urls = $this->getPeopleUrls($page, $defaultDate);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            case 'entries':
                $urls = $this->getEntryUrls($page, $defaultDate);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            case 'catalogers':
                $urls = $this->getCatalogerUrls($page, $defaultDate);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            case 'libraries':
                $urls = $this->getLibraryUrls($page, $defaultDate);
                if (empty($urls) && $page > 1) {
                    return null;
                }
                break;

            default:
                return null;
        }

        $linked = (bool) array_filter($urls, fn ($item) => ! empty($item['alternates']));
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . ($linked ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '') . '>' . "\n";

        foreach ($urls as $item) {
            $loc = htmlspecialchars($item['loc'], ENT_XML1, 'UTF-8');
            $lastmod = htmlspecialchars($item['lastmod'], ENT_XML1, 'UTF-8');
            $changefreq = $item['changefreq'] ?? 'weekly';
            $priority = $item['priority'] ?? '0.7';

            $xml .= "    <url>\n";
            $xml .= "        <loc>{$loc}</loc>\n";
            foreach ($item['alternates'] ?? [] as $hreflang => $href) {
                $xml .= '        <xhtml:link rel="alternate" hreflang="' . $hreflang . '" href="' . htmlspecialchars($href, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "\"/>\n";
            }
            $xml .= "        <lastmod>{$lastmod}</lastmod>\n";
            $xml .= "        <changefreq>{$changefreq}</changefreq>\n";
            $xml .= "        <priority>{$priority}</priority>\n";
            $xml .= "    </url>\n";
        }

        $xml .= '</urlset>';
        return $xml;
    }

    /**
     * Static and taxonomy routes.
     */
    protected function getStaticUrls(string $defaultDate, ?string $locale = null): array
    {
        $default = config('locales.default');
        if (($locale ?? $default) !== $default) {
            return $this->localeStaticUrls($defaultDate, $locale);
        }
        // the main pages that another public language indexes too name their copies there
        $main = function (string $name, mixed $parameters = []) {
            $codes = array_merge([config('locales.default')], array_filter($this->otherLanguages(),
                fn ($code) => in_array($name, Locales::get($code)['index']['routes'] ?? [], true)));

            return $this->alternates($codes, fn ($code) => Locales::route($code, $name, $parameters));
        };

        $urls = [
            [
                'loc' => route('home'),
                'alternates' => $main('home'),
                'lastmod' => $defaultDate,
                'changefreq' => 'daily',
                'priority' => '1.0',
            ],
            [
                'loc' => route('subjects.index'),
                'alternates' => $main('subjects.index'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ],
            [
                'loc' => route('libraries.index'),
                'alternates' => $main('libraries.index'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ],
            [
                'loc' => route('catalogers.index'),
                'alternates' => $main('catalogers.index'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.6',
            ],
            [
                'loc' => route('sources.index'),
                'alternates' => $main('sources.index'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.7',
            ],
            [
                'loc' => route('about'),
                'alternates' => $main('about'),
                'lastmod' => $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.6',
            ],
            [
                'loc' => route('thanks'),
                'alternates' => $main('thanks'),
                'lastmod' => $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.4',
            ],
            [
                'loc' => route('open-data'),
                'alternates' => $main('open-data'),
                'lastmod' => $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.5',
            ],
            [
                'loc' => route('contact'),
                'alternates' => $main('contact'),
                'lastmod' => $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.4',
            ],
            [
                'loc' => route('search'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ],
        ];

        // the Jarideh only while it is shown (step 14.411)
        if (config('app.posts_public')) {
            $urls[] = [
                'loc' => route('posts.index'),
                'alternates' => $main('posts.index'),
                'lastmod' => $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.6',
            ];
        }
        // the statistics: the hub and its topic pages (step 14.263); a page narrowed to a scope stays out (noindex)
        $urls[] = ['loc' => route('insights'), 'alternates' => $main('insights'), 'lastmod' => $defaultDate, 'changefreq' => 'daily', 'priority' => '0.7'];
        foreach (array_keys(config('insights.topics')) as $topic) {
            $urls[] = ['loc' => route('insights.topic', $topic), 'alternates' => $main('insights.topic', $topic), 'lastmod' => $defaultDate, 'changefreq' => 'daily', 'priority' => '0.6'];
        }
        // the researchers' published lists (step 14.596); a list opened by its private link stays out (noindex)
        $urls[] = ['loc' => route('lists.index'), 'lastmod' => $defaultDate, 'changefreq' => 'weekly', 'priority' => '0.5'];
        foreach (\App\Models\Project::whereNotNull('published_at')->latest('published_at')->limit(5000)->get(['id', 'updated_at', 'published_at']) as $list) {
            $urls[] = ['loc' => route('lists.show', $list->id), 'lastmod' => ($list->updated_at ?? $list->published_at)?->toIso8601String() ?? $defaultDate,
                'changefreq' => 'monthly', 'priority' => '0.4'];
        }
        // each source the site has something of (step 13.80); its page texts stay out (noindex)
        $shelf = \App\Support\SourceShelf::counts();
        foreach (\App\Models\Source::orderBy('id')->get(['id', 'code', 'updated_at']) as $source) {
            if (array_sum($shelf[$source->id] ?? []) > 0) {
                $urls[] = [
                    'loc' => route('sources.show', $source->code),
                    'lastmod' => $source->updated_at?->toIso8601String() ?? $defaultDate,
                    'changefreq' => 'monthly',
                    'priority' => '0.6',
                ];
            }
        }
        foreach (config('app.posts_public') ? Post::published()->inLocale(config('locales.default'))->orderBy('id')->get() : [] as $post) {
            $urls[] = [
                'loc' => route('posts.show', $post),
                'lastmod' => $post->updated_at?->toIso8601String() ?? $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.7',
            ];
        }

        // All subjects taxonomy
        $subjects = DB::table('subjects')
            ->select('id', 'name', 'updated_at')
            ->orderBy('id')
            ->get();

        foreach ($subjects as $s) {
            $slug = Str::slug($s->name ?? '', '-', null) ?: 'subject';
            $urls[] = [
                'loc' => $this->localized(config('locales.default'), "/subjects/{$s->id}-{$slug}"),
                'lastmod' => $s->updated_at ? Carbon::parse($s->updated_at)->toIso8601String() : $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.7',
            ];
        }

        return $urls;
    }

    /**
     * The main pages of another language: those of its «index.routes» that need no record, the statistics' topic
     * pages, and its own posts while the Jarideh is shown.
     */
    protected function localeStaticUrls(string $defaultDate, string $locale): array
    {
        $routes = Locales::get($locale)['index']['routes'] ?? [];
        $both = [config('locales.default'), $locale];
        $urls = [];
        $add = function (string $name, mixed $parameters, string $changefreq, string $priority, bool $paired = true) use (&$urls, $routes, $locale, $both, $defaultDate) {
            if (in_array($name, $routes, true)) {
                $urls[] = ['loc' => Locales::route($locale, $name, $parameters),
                    'alternates' => $paired ? $this->alternates($both, fn ($code) => Locales::route($code, $name, $parameters)) : [],
                    'lastmod' => $defaultDate, 'changefreq' => $changefreq, 'priority' => $priority];
            }
        };
        $add('home', [], 'daily', '1.0');
        $add('subjects.index', [], 'weekly', '0.8');
        $add('libraries.index', [], 'weekly', '0.8');
        $add('catalogers.index', [], 'weekly', '0.6');
        $add('sources.index', [], 'weekly', '0.7');
        $add('about', [], 'monthly', '0.6');
        $add('thanks', [], 'monthly', '0.4');
        $add('open-data', [], 'monthly', '0.5');
        $add('contact', [], 'monthly', '0.4');
        $add('insights', [], 'daily', '0.7');
        foreach (array_keys(config('insights.topics')) as $topic) {
            $add('insights.topic', $topic, 'daily', '0.6');
        }
        if (config('app.posts_public')) {
            // each language's posts are its own: the page itself names its version in another language
            $add('posts.index', [], 'weekly', '0.6', false);
            foreach (in_array('posts.show', $routes, true) ? Post::published()->inLocale($locale)->orderBy('id')->get() : [] as $post) {
                $urls[] = ['loc' => Locales::route($locale, 'posts.show', $post),
                    'lastmod' => $post->updated_at?->toIso8601String() ?? $defaultDate, 'changefreq' => 'monthly', 'priority' => '0.7'];
            }
        }

        return $urls;
    }

    /**
     * Works chunk URLs.
     */
    protected function getWorkUrls(int $page, string $defaultDate, ?string $locale = null): array
    {
        $offset = ($page - 1) * self::CHUNK_SIZE;
        $default = config('locales.default');
        $locale ??= $default;
        // the languages that index works written in their own language (step 14.641)
        $indexing = array_values(array_filter($this->otherLanguages(), fn ($code) => $this->workLanguage($code) !== null));

        $query = $locale === $default ? DB::table('works') : $this->worksIn($locale);
        $query->select('works.id', 'works.clean_title', 'works.primary_title', 'works.updated_at');
        if ($locale === $default) {
            foreach ($indexing as $code) {
                $query->selectRaw('EXISTS (SELECT 1 FROM language_work lw JOIN languages l ON l.id = lw.language_id WHERE lw.work_id = works.id AND l.name = ?) AS ' . "in_{$code}", [$this->workLanguage($code)]);
            }
        }
        $rows = $query
            ->orderBy('works.id')
            ->skip($offset)
            ->take(self::CHUNK_SIZE)
            ->get();

        $urls = [];
        foreach ($rows as $row) {
            $title = $row->clean_title ?: $row->primary_title;
            $slug = Str::slug($title, '-', null);
            if (mb_strlen($slug) > 75) {
                $slug = mb_substr($slug, 0, 75);
                $lastHyphen = mb_strrpos($slug, '-');
                if ($lastHyphen > 30) {
                    $slug = mb_substr($slug, 0, $lastHyphen);
                }
            }
            $slug = $slug ?: 'work';
            $routeKey = "{$row->id}-{$slug}";

            $codes = $locale === $default
                ? array_merge([$default], array_filter($indexing, fn ($code) => ! empty($row->{"in_{$code}"})))
                : [$default, $locale];
            $urls[] = [
                'loc' => $this->localized($locale, "/works/{$routeKey}"),
                'alternates' => $this->alternates($codes, fn ($code) => $this->localized($code, "/works/{$routeKey}")),
                'lastmod' => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $defaultDate,
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ];
        }

        return $urls;
    }

    /**
     * Manuscripts chunk URLs.
     */
    protected function getManuscriptUrls(int $page, string $defaultDate): array
    {
        $offset = ($page - 1) * self::CHUNK_SIZE;

        $rows = DB::table('manuscripts')
            ->leftJoin('works', 'manuscripts.work_id', '=', 'works.id')
            ->leftJoin('libraries', 'manuscripts.library_id', '=', 'libraries.id')
            ->select([
                'manuscripts.id',
                'manuscripts.library',
                'manuscripts.shelfmark',
                'manuscripts.updated_at',
                'works.clean_title as work_clean_title',
                'works.primary_title as work_primary_title',
                'libraries.name as library_name',
            ])
            ->orderBy('manuscripts.id')
            ->skip($offset)
            ->take(self::CHUNK_SIZE)
            ->get();

        $urls = [];
        foreach ($rows as $row) {
            $workTitle = $row->work_clean_title ?: $row->work_primary_title;
            $libName = $row->library_name ?? $row->library; // as Manuscript::getPersianSlugAttribute
            $shelfmark = $row->shelfmark;

            $parts = array_filter([$workTitle, $libName, $shelfmark]);
            $text = !empty($parts) ? implode(' ', $parts) : 'نسخه خطی';
            $slug = Str::slug($text, '-', null);
            if (mb_strlen($slug) > 80) {
                $slug = mb_substr($slug, 0, 80);
                $lastHyphen = mb_strrpos($slug, '-');
                if ($lastHyphen > 30) {
                    $slug = mb_substr($slug, 0, $lastHyphen);
                }
            }
            $slug = $slug ?: 'manuscript';
            $routeKey = "{$row->id}-{$slug}";

            $urls[] = [
                'loc' => $this->localized(config('locales.default'), "/manuscripts/{$routeKey}"),
                'lastmod' => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.7',
            ];
        }

        return $urls;
    }

    /**
     * People chunk URLs.
     */
    protected function getPeopleUrls(int $page, string $defaultDate): array
    {
        $offset = ($page - 1) * self::CHUNK_SIZE;

        $rows = DB::table('people')
            ->select('id', 'name', 'updated_at')
            ->orderBy('id')
            ->skip($offset)
            ->take(self::CHUNK_SIZE)
            ->get();

        $urls = [];
        foreach ($rows as $row) {
            // the route key is built from the name alone (Person::getPersianSlugAttribute), so the address is not a 301
            $slug = Str::slug($row->name, '-', null);
            if (mb_strlen($slug) > 75) {
                $slug = mb_substr($slug, 0, 75);
                $lastHyphen = mb_strrpos($slug, '-');
                if ($lastHyphen > 30) {
                    $slug = mb_substr($slug, 0, $lastHyphen);
                }
            }
            $slug = $slug ?: 'person';
            $routeKey = "{$row->id}-{$slug}";

            $urls[] = [
                'loc' => $this->localized(config('locales.default'), "/people/{$routeKey}"),
                'lastmod' => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.6',
            ];
        }

        return $urls;
    }

    /**
     * Libraries chunk URLs.
     */
    protected function getLibraryUrls(int $page, string $defaultDate): array
    {
        $offset = ($page - 1) * self::CHUNK_SIZE;

        $rows = DB::table('libraries')
            ->select('id', 'name', 'full_name', 'city', 'updated_at')
            ->orderBy('id')
            ->skip($offset)
            ->take(self::CHUNK_SIZE)
            ->get();

        $urls = [];
        foreach ($rows as $row) {
            $name = $row->full_name ?: ($row->name . ($row->city ? ' ' . $row->city : ''));
            $slug = Str::slug($name, '-', null);
            if (mb_strlen($slug) > 75) {
                $slug = mb_substr($slug, 0, 75);
                $lastHyphen = mb_strrpos($slug, '-');
                if ($lastHyphen > 30) {
                    $slug = mb_substr($slug, 0, $lastHyphen);
                }
            }
            $slug = $slug ?: 'library';
            $routeKey = "{$row->id}-{$slug}";

            $urls[] = [
                'loc' => $this->localized(config('locales.default'), "/libraries/{$routeKey}"),
                'lastmod' => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.6',
            ];
        }

        return $urls;
    }

    /**
     * Catalogers chunk URLs (backlog item 72): their pages are public records too. Built by the model, which has few
     * rows, so the address is its route key.
     */
    protected function getCatalogerUrls(int $page, string $defaultDate): array
    {
        return \App\Models\Cataloger::orderBy('id')->skip(($page - 1) * self::CHUNK_SIZE)->take(self::CHUNK_SIZE)
            ->get(['id', 'name', 'updated_at'])
            ->map(fn ($c) => [
                'loc' => route('catalogers.show', $c),
                'lastmod' => $c->updated_at?->toIso8601String() ?? $defaultDate,
                'changefreq' => 'monthly',
                'priority' => '0.5',
            ])->all();
    }

    /**
     * The entries of the sources worth a search engine's visit (step 14.107): those with some text of their own, or
     * tied to a work. A printed page of a source stays out (noindex), since its text is these entries' text.
     */
    protected function entryQuery(): \Illuminate\Database\Query\Builder
    {
        return DB::table('source_items')
            ->where(fn ($q) => $q->whereRaw('CHAR_LENGTH(COALESCE(source_items.text, \'\')) >= ?', [self::ENTRY_MIN_TEXT])
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('source_entries')
                    ->whereColumn('source_entries.source_item_id', 'source_items.id')
                    ->where('source_entries.citable_type', \App\Models\Work::class)
                    ->where('source_entries.status', '!=', \App\Models\SourceEntry::STATUS_REJECTED)));
    }

    /**
     * Source entries chunk URLs: /sources/dharia/3/1442, built as SourceItem::url builds them.
     */
    protected function getEntryUrls(int $page, string $defaultDate): array
    {
        $rows = $this->entryQuery()
            ->join('sources', 'sources.id', '=', 'source_items.source_id')
            ->select('source_items.id', 'source_items.volume_number', 'source_items.item_key', 'source_items.updated_at', 'sources.code')
            ->orderBy('source_items.id')
            ->skip(($page - 1) * self::CHUNK_SIZE)
            ->take(self::CHUNK_SIZE)
            ->get();

        return $rows->map(fn ($row) => [
            'loc' => route('source-items.show', [$row->code, $row->volume_number, (new \App\Models\SourceItem(['item_key' => $row->item_key]))->urlKey()]),
            'lastmod' => $row->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : $defaultDate,
            'changefreq' => 'monthly',
            'priority' => '0.5',
        ])->all();
    }
}
