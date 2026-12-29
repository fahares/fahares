<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Visit stats (backlog item 103): the site's own count of the pages people open, tied to the record each one shows.
 *
 * A page that may be counted carries a signed tag (RecordPageView adds it); the browser sends it back once the
 * page has run (app.js, step 14.473), so crawlers that read pages without running them are not counted. The view
 * is then noted as one line appended to a file of the current minute; `fahares:flush-page-views` loads the closed
 * minutes into page_views every minute, so no request waits on an INSERT. Until step 14.473 a view was noted when
 * the page was sent, crawlers included (SiteSetting «visits.beacon_since»).
 * Each view keeps its address and the address's country, so that crawlers passing as readers can be told by their
 * networks (step 14.813, the user's decision; until then no address was kept); no account is. Unique visitors of a
 * day are told apart by a hash of IP and user agent with a salt drawn each day. Since step 14.838 (the user's
 * decision) a view also keeps a random id its browser holds in localStorage, so a reader who comes back is known, the
 * visit it belongs to, the browser and system, the campaign of the link, and, sent when the page is left
 * (recordLeave), how long the page was in view and how far it was read. The single views are kept for good; `fahares:aggregate-page-views` folds each day into page_view_daily, which the stats page reads.
 */
final class PageViews
{
    /** Days are those of the readers, most of them in Iran */
    public const TIMEZONE = 'Asia/Tehran';

    /**
     * What a page whose content depends on its address showed (step 14.813): the copies compared, the place cited,
     * the topic. The page's controller names it with describe(); in page_view_daily its ref is «page|detail».
     */
    public const DETAIL = '_detail';

    /** Route name => the record type it shows, with the record's id in its {id} */
    public const RECORD_ROUTES = [
        'manuscripts.show' => 'manuscript',
        'works.show' => 'work',
        'people.show' => 'person',
        'libraries.show' => 'library',
        'catalogers.show' => 'cataloger',
        'subjects.show' => 'subject',
        'posts.show' => 'post',
    ];

    public const TYPE_LABELS = [
        'manuscript' => 'نسخه‌ها',
        'work' => 'آثار',
        'person' => 'اشخاص',
        'library' => 'کتابخانه‌ها',
        'source_page' => 'صفحه‌های منبع',
        'source_item' => 'مدخل‌های منبع',
        'source' => 'منابع',
        'cataloger' => 'فهرست‌نگاران',
        'subject' => 'موضوعات',
        'post' => 'نوشته‌ها',
        'search' => 'جست‌وجو',
        'page' => 'صفحه‌های دیگر',
    ];

    /**
     * Breakdowns of the whole site, kept in page_view_daily beside the records under these types: _site (key ''),
     * _device (mobile, desktop), _member (member, guest), _locale (the language code of the page; step 14.641),
     * _country (the visitor's country code, '' when not known; step 14.748) and _referrer (a domain, '' for none,
     * «self» for the site)
     */
    public const SITE = '_site';

    /** Seconds a page's tag may be sent back after the page was made (step 14.474) */
    public const TAG_LIFETIME = 1800;

    /** Seconds after which a page left open no longer says how long it was read, and the longest reading counted */
    public const LEAVE_LIFETIME = 43200;

    public const MAX_SECONDS = 3600;

    /** The pages reached from outside the site, keyed «group|type|ref» (step 14.473) */
    public const LANDING = '_landing';

    /** The columns the browser's own facts are kept in (step 14.838) */
    private const FACTS = ['reader', 'session', 'browser', 'os', 'screen', 'campaign', 'zone'];

    /** The referrer of a click inside the site */
    public const SELF = 'self';

    private const MOBILE_AGENTS = '~Mobi|Android|iPhone|iPad|iPod|Opera Mini|IEMobile~i';

    public static function today(): string
    {
        return now(self::TIMEZONE)->toDateString();
    }

    public static function directory(): string
    {
        return config('visits.buffer');
    }

    /**
     * The tag a page that may be counted carries: its record or page and whether the reader is signed in, signed so
     * a script cannot count views of pages it never opened. Null for a page that is not counted.
     */
    public static function tag(Request $request, Response $response): ?string
    {
        if (! self::shouldRecord($request, $response) || ! ($subject = self::subject($request))) {
            return null;
        }
        // The time it was given and a nonce of its own (step 14.474): a tag kept and sent again is counted once
        $payload = rtrim(strtr(base64_encode(json_encode(
            [$subject[0], $subject[1], auth()->check(), now()->getTimestamp(), bin2hex(random_bytes(6)), app()->getLocale(),
                (string) $request->attributes->get('visit.detail', '')], JSON_UNESCAPED_UNICODE
        )), '+/', '-_'), '=');

        return $payload . '.' . self::signature($payload);
    }

    /** Names what the page shows, for the finer counts; a page's name and this are at most 120 characters together */
    public static function describe(Request $request, string $detail): void
    {
        $request->attributes->set('visit.detail', mb_substr($detail, 0, 90));
    }

    /** Leaves the page being answered out of the counts */
    public static function skip(Request $request): void
    {
        $request->attributes->set('visit.skip', true);
    }

    /** Notes the view a page's tag stands for, sent back by the browser that ran the page; never fails the request */
    public static function recordBeacon(Request $request): void
    {
        try {
            $subject = self::readTag($request);
            if (! $subject) {
                return;
            }
            if ($request->has('t')) {
                self::recordLeave($request, $subject);

                return;
            }
            if ($request->has('f')) {
                self::recordDownload($request, $subject);

                return;
            }
            // A tag older than TAG_LIFETIME is not counted: a browser sends it the moment the page has run
            $age = now()->getTimestamp() - (int) $subject[3];
            if ($age > self::TAG_LIFETIME || $age < -60) {
                return;
            }
            // A tag made before step 14.641 has no language: it is the default one
            $default = (string) config('locales.default');
            $locale = isset($subject[5]) && array_key_exists((string) $subject[5], (array) config('locales.supported')) ? (string) $subject[5] : $default;
            $day = self::today();
            $line = json_encode([
                $day,
                (string) $subject[0],
                (string) $subject[1],
                self::visitor($request, $day),
                // The page's own referrer, which the browser read; the beacon's is the page itself
                self::referrerOf(mb_substr((string) $request->input('r'), 0, 2000), $request->getHost()),
                (bool) preg_match(self::MOBILE_AGENTS, (string) $request->userAgent()),
                (bool) $subject[2],
                (string) $subject[4],
                $locale,
                // The country of the address (step 14.748), what the page showed and the address (step 14.813)
                GeoCountry::of($request),
                (string) ($subject[6] ?? ''),
                (string) $request->ip(),
                self::browserFacts($request),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            self::note('views', $line);
        } catch (\Throwable $e) {
            Log::warning('Page view not recorded: ' . $e->getMessage());
        }
    }

    /** The fields of the tag a beacon sent back, or null when it is not one of ours or not from a person */
    private static function readTag(Request $request): ?array
    {
        [$payload, $signature] = array_pad(explode('.', (string) $request->input('v'), 2), 2, '');
        if ($payload === '' || ! hash_equals(self::signature($payload), $signature) || ! self::fromPerson($request)) {
            return null;
        }
        $subject = json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);

        return is_array($subject) && in_array(count($subject), [5, 6, 7], true) ? $subject : null;
    }

    /**
     * What the browser says of itself and the visit (step 14.838): its reader id, the visit's id, browser, system,
     * screen width, the campaign of the link and the time zone of the device. Only well-formed values are kept.
     */
    private static function browserFacts(Request $request): array
    {
        $id = fn (string $key) => preg_match('/^[0-9a-f]{16}$/', (string) $request->input($key)) ? (string) $request->input($key) : null;
        $width = (int) $request->input('w');
        $campaign = trim((string) preg_replace('/[^\p{L}\p{N}\p{Mn} ._|\-]+/u', '', mb_substr((string) $request->input('c'), 0, 300)), ' |');

        return array_filter([
            'reader' => $id('i'),
            'session' => $id('s'),
            'browser' => UserAgents::browser((string) $request->userAgent()),
            'os' => UserAgents::os((string) $request->userAgent()),
            'screen' => $width >= 100 && $width <= 20000 ? $width : null,
            'campaign' => mb_substr($campaign, 0, 100),
            'zone' => self::zoneCountry((string) $request->input('z')) !== null ? (string) $request->input('z') : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    /** The country of a time zone by its name, old names too; '' for one of no country (UTC), null for no zone at all */
    public static function zoneCountry(string $zone): ?string
    {
        if (! preg_match('~^[A-Za-z0-9_+/-]{2,40}$~', $zone)) {
            return null;
        }
        $region = \IntlTimeZone::getRegion($zone);

        return $region === false ? null : (preg_match('/^[A-Z]{2}$/', $region) ? $region : '');
    }

    /**
     * Notes how long a counted page was in view and how far it was scrolled (step 14.838). A page may send this
     * several times, each with its whole time so far; the greatest one stands.
     */
    private static function recordLeave(Request $request, array $subject): void
    {
        $age = now()->getTimestamp() - (int) $subject[3];
        if ($age < -60 || $age > self::LEAVE_LIFETIME) {
            return;
        }
        // Never longer than the page has existed
        $seconds = min(max(0, (int) $request->input('t')), max(0, $age) + 60, self::MAX_SECONDS);
        self::note('leave', json_encode([(string) $subject[4], $seconds, min(100, max(0, (int) $request->input('d')))]));
    }

    /** Notes a click on a download link of the open-data page (step 14.903), as long after its opening as a leave */
    private static function recordDownload(Request $request, array $subject): void
    {
        $age = now()->getTimestamp() - (int) $subject[3];
        if ($age < -60 || $age > self::LEAVE_LIFETIME || [$subject[0], $subject[1]] !== ['page', DownloadClicks::PAGE]) {
            return;
        }
        DownloadClicks::record($request, (string) $subject[4], self::today(), self::browserFacts($request)['reader'] ?? null);
    }

    /** Appends a line to the current minute's file of its kind */
    private static function note(string $kind, string $line): void
    {
        $dir = self::directory();
        is_dir($dir) || @mkdir($dir, 0775, true);
        file_put_contents($dir . "/$kind-" . gmdate('YmdHi') . '.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    private static function signature(string $payload): string
    {
        return substr(hash_hmac('sha256', 'page-view|' . $payload, (string) config('app.key')), 0, 20);
    }

    /** A page that may be counted: a page a person opened, not an error, a fetch, the panel or a prefetch */
    public static function shouldRecord(Request $request, Response $response): bool
    {
        return $request->isMethod('GET')
            && $response->getStatusCode() === 200
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && ! $request->ajax() && ! $request->expectsJson() && ! $request->hasHeader('X-Livewire')
            && ! $request->is('admin', 'admin/*', 'up')
            && ! $request->attributes->get('visit.skip')
            && self::fromPerson($request);
    }

    private static function fromPerson(Request $request): bool
    {
        return ! in_array($request->ip(), ['127.0.0.1', '::1'], true)
            // A browser always names its languages; scripts and many crawlers that pass as browsers do not
            && trim((string) $request->headers->get('Accept-Language')) !== ''
            && Visitors::isPerson($request);
    }

    /** [type, key] of the page: the record and its id, a source page or entry by its address, or the route */
    public static function subject(Request $request): ?array
    {
        $route = $request->route();
        // a page under a language prefix counts as the page itself
        $name = Locales::routeName($route);
        if (! $name) {
            return null;
        }
        if (isset(self::RECORD_ROUTES[$name])) {
            $id = (int) $route->parameter('id');

            return $id > 0 ? [self::RECORD_ROUTES[$name], (string) $id] : null;
        }

        return match ($name) {
            'source-pages.show' => ['source_page', $route->parameter('code') . '/' . (int) $route->parameter('volume') . '/' . (int) $route->parameter('page')],
            'source-items.show' => ['source_item', $route->parameter('code') . '/' . (int) $route->parameter('volume') . '/' . mb_substr((string) $route->parameter('key'), 0, 40)],
            'sources.show' => ['source', (string) $route->parameter('code')],
            // The tab searched: works, manuscripts or people
            'search' => ['search', mb_substr((string) $request->query('type', ''), 0, 20)],
            default => ['page', mb_substr($name, 0, 120)],
        };
    }

    /** The referring site's domain only, «self» for a click inside the site, null when there is none */
    public static function referrerOf(string $url, string $ownHost): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }
        $host = preg_replace('~^www\.~', '', strtolower($host));
        // www.fahares.net and fahares.net are one site
        if ($host === preg_replace('~^www\.~', '', strtolower($ownHost))) {
            return self::SELF;
        }

        return mb_substr($host, 0, 100);
    }

    /** One reader of one day */
    public static function visitor(Request $request, string $day): string
    {
        return substr(hash('sha256', self::salt($day) . '|' . $request->ip() . '|' . $request->userAgent()), 0, 16);
    }

    /** The day's random salt, drawn by the first view of the day and deleted after it (see flush) */
    private static function salt(string $day): string
    {
        $dir = self::directory();
        is_dir($dir) || @mkdir($dir, 0775, true);
        $file = "$dir/salt-$day";
        if (! is_file($file) && ($handle = @fopen($file, 'x'))) {
            fwrite($handle, bin2hex(random_bytes(32)));
            fclose($handle);
        }
        // Another request may have created it a moment ago and not yet written it
        for ($try = 0; $try < 20; $try++) {
            $salt = (string) @file_get_contents($file);
            if (strlen($salt) === 64) {
                return $salt;
            }
            usleep(5000);
        }

        throw new \RuntimeException('No salt for ' . $day);
    }

    /**
     * Loads the noted views into page_views and returns their number. Files of the last two minutes may still be
     * written to and wait for the next run, unless $all. Salts of past days are deleted here.
     */
    public static function flush(bool $all = false): int
    {
        $dir = self::directory();
        $open = $all ? [] : ['views-' . gmdate('YmdHi') . '.jsonl', 'views-' . gmdate('YmdHi', time() - 60) . '.jsonl'];
        $loaded = 0;
        foreach (glob("$dir/views-*.jsonl") ?: [] as $file) {
            // Renaming claims the file, so two runs never load it twice
            if (in_array(basename($file), $open, true) || ! @rename($file, "$file.loading")) {
                continue;
            }
            $loaded += self::load("$file.loading");
        }
        // Left by a run that stopped half-way
        foreach (glob("$dir/views-*.jsonl.loading") ?: [] as $file) {
            if (filemtime($file) < time() - 600) {
                $loaded += self::load($file);
            }
        }
        // After the views, so the views the times belong to are in the table
        foreach (glob("$dir/leave-*.jsonl") ?: [] as $file) {
            if ($all || substr(basename($file), 6, 12) < gmdate('YmdHi', time() - 60)) {
                self::loadLeaves($file);
            }
        }
        foreach (glob("$dir/salt-*") ?: [] as $file) {
            if (substr(basename($file), 5) < self::today()) {
                @unlink($file);
            }
        }
        // The loaded nonces are kept for today and yesterday only
        $yesterday = now(self::TIMEZONE)->subDay()->toDateString();
        foreach (glob("$dir/seen-*") ?: [] as $file) {
            if (substr(basename($file), 5) < $yesterday) {
                @unlink($file);
            }
        }

        return $loaded;
    }

    /**
     * Loads one closed file into page_views. A view whose tag nonce was loaded before (today or yesterday, which a
     * tag cannot outlive) is a tag sent again and is left out (step 14.474). Under a lock, since the nightly
     * aggregate flushes too and two runs must not both let the same nonce through.
     */
    private static function load(string $file): int
    {
        $dir = self::directory();
        $lock = fopen("$dir/seen.lock", 'c');
        flock($lock, LOCK_EX);
        try {
            $seen = self::seenNonces();
            $rows = $nonces = [];
            // The file's name is the minute its views were noted in, in UTC (step 14.815)
            $minute = preg_match('/views-(\d{12})\./', basename($file), $m) ? Carbon::createFromFormat('YmdHi', $m[1], 'UTC')->startOfMinute() : null;
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $view = json_decode($line, true);
                // 7 fields: a view noted before step 14.474, with no nonce; 9 before step 14.748, with no country; 10
                // before step 14.813, with no detail and address; 12 before step 14.838, with no facts of the browser
                if (! is_array($view) || ! in_array(count($view), [7, 8, 9, 10, 12, 13], true)) {
                    continue;
                }
                [$day, $type, $key, $visitor, $referrer, $mobile, $member] = $view;
                if (isset($view[7])) {
                    $nonce = (string) $view[7];
                    if (isset($seen[$nonce])) {
                        continue;
                    }
                    $seen[$nonce] = true;
                    $nonces[] = $nonce;
                }
                $facts = is_array($view[12] ?? null) ? $view[12] : [];
                $rows[] = ['day' => $day, 'type' => $type, 'ref' => $key, 'visitor' => $visitor, 'referrer' => $referrer,
                    'is_mobile' => (bool) $mobile, 'is_member' => (bool) $member,
                    'locale' => isset($view[8]) ? mb_substr((string) $view[8], 0, 10) : null,
                    'country' => isset($view[9]) && preg_match('/^[A-Z]{2}$/', (string) $view[9]) ? (string) $view[9] : null,
                    'detail' => ($view[10] ?? '') !== '' ? mb_substr((string) $view[10], 0, 90) : null,
                    'ip' => filter_var($view[11] ?? '', FILTER_VALIDATE_IP) ?: null, 'noted_at' => $minute,
                    'nonce' => isset($view[7]) ? substr((string) $view[7], 0, 12) : null]
                    + array_merge(array_fill_keys(self::FACTS, null), array_intersect_key($facts, array_flip(self::FACTS)));
            }
            foreach (array_chunk($rows, 1000) as $chunk) {
                DB::table('page_views')->insert($chunk);
            }
            if ($nonces) {
                file_put_contents("$dir/seen-" . self::today(), implode("\n", $nonces) . "\n", FILE_APPEND);
            }
            @unlink($file);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return count($rows);
    }

    /** Adds the reading times of one closed file to their views; run twice, the result is the same */
    private static function loadLeaves(string $file): void
    {
        $greatest = [];
        foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $leave = json_decode($line, true);
            if (! is_array($leave) || count($leave) !== 3) {
                continue;
            }
            [$nonce, $seconds, $scroll] = $leave;
            $known = $greatest[$nonce] ?? [0, 0];
            $greatest[$nonce] = [max($known[0], (int) $seconds), max($known[1], (int) $scroll)];
        }
        foreach ($greatest as $nonce => [$seconds, $scroll]) {
            DB::update('UPDATE page_views SET seconds = GREATEST(COALESCE(seconds, 0), ?), scroll = GREATEST(COALESCE(scroll, 0), ?) WHERE nonce = ?',
                [$seconds, $scroll, (string) $nonce]);
        }
        @unlink($file);
    }

    /** The nonces loaded today and yesterday, as nonce => true */
    private static function seenNonces(): array
    {
        $dir = self::directory();
        $seen = [];
        foreach ([self::today(), now(self::TIMEZONE)->subDay()->toDateString()] as $day) {
            foreach (@file("$dir/seen-$day", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $nonce) {
                $seen[$nonce] = true;
            }
        }

        return $seen;
    }

    /** The day's counts from the single views: one row per record or page, and the site's breakdowns */
    public static function dayRows(string $day): array
    {
        $views = fn () => DB::table('page_views')->where('day', $day);
        $count = 'COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors';
        $rows = [];
        $add = function ($type, $key, $row) use ($day, &$rows) {
            $rows[] = ['day' => $day, 'type' => $type, 'ref' => (string) $key, 'views' => (int) $row->views, 'visitors' => (int) $row->visitors];
        };

        foreach ($views()->select('type', 'ref')->selectRaw($count)->groupBy('type', 'ref')->get() as $row) {
            $add($row->type, $row->ref, $row);
        }
        $site = $views()->selectRaw($count)->first();
        if (! $site->views) {
            return [];
        }
        $add(self::SITE, '', $site);
        foreach ($views()->select('is_mobile')->selectRaw($count)->groupBy('is_mobile')->get() as $row) {
            $add('_device', $row->is_mobile ? 'mobile' : 'desktop', $row);
        }
        foreach ($views()->select('is_member')->selectRaw($count)->groupBy('is_member')->get() as $row) {
            $add('_member', $row->is_member ? 'member' : 'guest', $row);
        }
        $default = (string) config('locales.default');
        foreach ($views()->selectRaw('COALESCE(locale, ?) AS lang', [$default])->selectRaw($count)->groupBy('lang')->get() as $row) {
            $add('_locale', $row->lang, $row);
        }
        // '' for a view whose country is not known (step 14.748)
        foreach ($views()->selectRaw("COALESCE(country, '') AS cc")->selectRaw($count)->groupBy('cc')->get() as $row) {
            $add('_country', $row->cc, $row);
        }
        foreach ($views()->selectRaw("COALESCE(referrer, '') AS host")->selectRaw($count)->groupBy('host')->get() as $row) {
            $add('_referrer', $row->host, $row);
        }
        foreach (self::landingRows($day) as $key => $row) {
            $add(self::LANDING, $key, $row);
        }
        foreach ($views()->whereNotNull('detail')->select('ref', 'detail')->selectRaw($count)->groupBy('ref', 'detail')->get() as $row) {
            // page_view_daily.ref holds 120 characters
            $add(self::DETAIL, mb_substr("{$row->ref}|{$row->detail}", 0, 120), $row);
        }

        return $rows;
    }

    /**
     * The pages reached from outside the site on a day (step 14.473), as «group|type|ref» => (object) [views,
     * visitors], the group being that of the referrer (Referrers::group). Visitors are summed over the referrers.
     */
    public static function landingRows(string $day): array
    {
        $landing = [];
        $rows = DB::table('page_views')->where('day', $day)->whereNotNull('referrer')->where('referrer', '<>', self::SELF)
            ->select('type', 'ref', 'referrer')->selectRaw('COUNT(*) AS views, COUNT(DISTINCT visitor) AS visitors')
            ->groupBy('type', 'ref', 'referrer')->get();
        foreach ($rows as $row) {
            $group = Referrers::group((string) $row->referrer);
            if ($group === 'direct' || ! isset(Referrers::GROUPS[$group])) {
                continue;
            }
            // page_view_daily.ref holds 120 characters
            $key = mb_substr("$group|{$row->type}|{$row->ref}", 0, 120);
            $landing[$key] ??= (object) ['views' => 0, 'visitors' => 0];
            $landing[$key]->views += (int) $row->views;
            $landing[$key]->visitors += (int) $row->visitors;
        }

        return $landing;
    }

    /** Adds the landing pages to the folded days whose single views are still kept; returns the days */
    public static function foldLanding(): array
    {
        $last = self::lastAggregated();
        if (! $last) {
            return [];
        }
        $days = DB::table('page_views')->where('day', '<=', $last)->distinct()->orderBy('day')->pluck('day')
            ->map(fn ($day) => Carbon::parse($day)->toDateString());
        foreach ($days as $day) {
            $rows = [];
            foreach (self::landingRows($day) as $key => $row) {
                $rows[] = ['day' => $day, 'type' => self::LANDING, 'ref' => $key, 'views' => $row->views, 'visitors' => $row->visitors];
            }
            DB::transaction(function () use ($day, $rows) {
                DB::table('page_view_daily')->where('day', $day)->where('type', self::LANDING)->delete();
                DB::table('page_view_daily')->insert($rows);
            });
        }

        return $days->all();
    }

    /** The last day folded into page_view_daily; the views of later days are counted from page_views */
    public static function lastAggregated(): ?string
    {
        return DB::table('page_view_daily')->max('day');
    }

    /**
     * Folds the past days into page_view_daily: each day after the last one folded, and that day again in case
     * views of it were loaded late. Returns the days folded.
     */
    public static function aggregate(): array
    {
        $last = self::lastAggregated();
        $days = DB::table('page_views')->where('day', '<', self::today())
            ->when($last, fn ($q) => $q->where('day', '>=', $last))
            ->distinct()->orderBy('day')->pluck('day')
            ->map(fn ($day) => Carbon::parse($day)->toDateString());

        foreach ($days as $day) {
            $rows = self::dayRows($day);
            DB::transaction(function () use ($day, $rows) {
                DB::table('page_view_daily')->where('day', $day)->delete();
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('page_view_daily')->insert($chunk);
                }
            });
        }

        return $days->all();
    }

    /**
     * Counts from $since: page_view_daily for the folded days and page_views for the rest, as rows of
     * day, type, ref, views, visitors. $types limits them to these types.
     */
    public static function rows(string $since, array $types, ?string $until = null): \Illuminate\Support\Collection
    {
        $last = self::lastAggregated();
        $folded = $last ? DB::table('page_view_daily')->where('day', '>=', $since)->where('day', '<=', $last)
            ->when($until, fn ($q) => $q->where('day', '<=', $until))->whereIn('type', $types)->get(['day', 'type', 'ref', 'views', 'visitors']) : collect();

        $live = DB::table('page_views')->where('day', '>=', $since)->when($last, fn ($q) => $q->where('day', '>', $last))
            ->when($until, fn ($q) => $q->where('day', '<=', $until))->distinct()->pluck('day')
            ->flatMap(fn ($day) => self::dayRows(Carbon::parse($day)->toDateString()))
            ->filter(fn ($row) => in_array($row['type'], $types, true))
            ->map(fn ($row) => (object) $row);

        return $folded->map(function ($row) {
            $row->day = Carbon::parse($row->day)->toDateString();

            return $row;
        })->concat($live)->values();
    }

    /**
     * The most viewed records or pages of a type from $since: ref => (object) [views, visitors], visitors being the
     * sum of each day's unique visitors. Summed in the database, since a year of records is too many rows to load.
     * The ranges of days in $except, [from, to] each, are left out.
     */
    public static function top(string $type, string $since, int $limit = 10, ?string $until = null, array $except = []): \Illuminate\Support\Collection
    {
        $last = self::lastAggregated();
        $without = fn ($q) => array_map(fn ($range) => $q->whereNotBetween('day', $range), $except);
        // Each side is cut to a few times the limit before they are merged; enough when the days left unfolded are few
        $folded = $last ? DB::table('page_view_daily')->tap($without)->where('type', $type)->whereBetween('day', [$since, min($last, $until ?? $last)])
            ->select('ref')->selectRaw('SUM(views) AS views, SUM(visitors) AS visitors')
            ->groupBy('ref')->orderByDesc('views')->limit($limit * 5)->get() : collect();
        $live = DB::table('page_views')->tap($without)->where('type', $type)->where('day', '>=', $since)->when($last, fn ($q) => $q->where('day', '>', $last))
            ->when($until, fn ($q) => $q->where('day', '<=', $until))
            ->select('ref')->selectRaw('COUNT(*) AS views, COUNT(DISTINCT day, visitor) AS visitors')
            ->groupBy('ref')->orderByDesc('views')->limit($limit * 5)->get();

        $merged = [];
        foreach ($folded->concat($live) as $row) {
            $merged[$row->ref] ??= (object) ['views' => 0, 'visitors' => 0];
            $merged[$row->ref]->views += (int) $row->views;
            $merged[$row->ref]->visitors += (int) $row->visitors;
        }

        return collect($merged)->sortByDesc('views')->take($limit);
    }

    /** The most opened contents of a page (describe()) from $since: detail => (object) [views, visitors], as in top() */
    public static function topDetails(string $page, string $since, int $limit = 10, ?string $until = null, array $except = []): \Illuminate\Support\Collection
    {
        $last = self::lastAggregated();
        $without = fn ($q) => array_map(fn ($range) => $q->whereNotBetween('day', $range), $except);
        $folded = $last ? DB::table('page_view_daily')->tap($without)->where('type', self::DETAIL)->where('ref', 'like', addcslashes($page, '%_\\') . '|%')
            ->whereBetween('day', [$since, min($last, $until ?? $last)])->select('ref')->selectRaw('SUM(views) AS views, SUM(visitors) AS visitors')
            ->groupBy('ref')->orderByDesc('views')->limit($limit * 5)->get()
            ->each(fn ($row) => $row->ref = mb_substr($row->ref, mb_strlen($page) + 1)) : collect();
        $live = DB::table('page_views')->tap($without)->where('type', 'page')->where('ref', $page)->whereNotNull('detail')
            ->where('day', '>=', $since)->when($last, fn ($q) => $q->where('day', '>', $last))
            ->when($until, fn ($q) => $q->where('day', '<=', $until))->select('detail AS ref')->selectRaw('COUNT(*) AS views, COUNT(DISTINCT day, visitor) AS visitors')
            ->groupBy('detail')->orderByDesc('views')->limit($limit * 5)->get();

        return $folded->concat($live)->groupBy('ref')
            ->map(fn ($rows) => (object) ['views' => (int) $rows->sum('views'), 'visitors' => (int) $rows->sum('visitors')])
            ->sortByDesc('views')->take($limit);
    }

    /**
     * The networks with the most views from $since (step 14.813), the first three numbers of an IPv4 address or the
     * first four groups of an IPv6 one: many addresses of one network with a view or two each are a crawler.
     */
    public static function networks(string $since, int $limit = 15, ?string $until = null): \Illuminate\Support\Collection
    {
        return self::groupNetworks(DB::table('page_views')->where('day', '>=', $since)->when($until, fn ($q) => $q->where('day', '<=', $until)))->orderByDesc('views')->limit($limit)->get();
    }

    /** The views of a query by network: network, country, views, ips, members */
    public static function groupNetworks(\Illuminate\Database\Query\Builder $views): \Illuminate\Database\Query\Builder
    {
        return $views->whereNotNull('ip')
            ->selectRaw("IF(ip LIKE '%:%', CONCAT(SUBSTRING_INDEX(ip, ':', 4), '::/64'), CONCAT(SUBSTRING_INDEX(ip, '.', 3), '.0/24')) AS network")
            ->selectRaw('MAX(country) AS country, COUNT(*) AS views, COUNT(DISTINCT ip) AS ips, SUM(is_member) AS members')
            ->groupBy('network');
    }

    /** All views of one record or page, for its admins (folded days and the rest) */
    public static function total(string $type, string $key): int
    {
        $last = self::lastAggregated();

        return (int) DB::table('page_view_daily')->where('type', $type)->where('ref', $key)->sum('views')
            + DB::table('page_views')->where('type', $type)->where('ref', $key)->when($last, fn ($q) => $q->where('day', '>', $last))->count();
    }
}
