<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Which views a visit report counts (step 14.868): those of a country, a device, a language, members or guests, one
 * page, or the readers who came by one way in. It reads the single views, which are kept from FIRST_DAY on.
 */
final class VisitFilter
{
    public const DEVICES = ['mobile' => 'موبایل', 'desktop' => 'دسکتاپ'];

    public const MEMBERS = ['member' => 'کاربر واردشده', 'guest' => 'مهمان'];

    /** The country of a view whose country is not known */
    public const UNKNOWN = 'unknown';

    /** @var array<string, string> what arrivals() read, by the days asked for */
    private array $arrivals = [];

    /** @param array{0: string, 1: string}|null $page the type and ref of the one page counted */
    public function __construct(
        public readonly ?string $country = null,
        public readonly ?string $device = null,
        public readonly ?string $source = null,
        public readonly ?string $locale = null,
        public readonly ?string $member = null,
        public readonly ?array $page = null,
    ) {
    }

    public static function fromRequest(Request $request): self
    {
        $value = fn (string $key) => is_string($value = $request->query($key)) ? $value : '';
        $among = fn (string $key, array $known) => array_key_exists($value($key), $known) ? $value($key) : null;
        $country = $value('country');
        [$type, $ref] = array_pad(explode('|', $value('page'), 2), 2, '');

        return new self(
            $country === self::UNKNOWN || preg_match('/^[A-Z]{2}$/', $country) ? $country : null,
            $among('device', self::DEVICES),
            $among('source', Referrers::GROUPS),
            $among('locale', (array) config('locales.supported')),
            $among('member', self::MEMBERS),
            isset(PageViews::TYPE_LABELS[$type]) && mb_strlen($ref) <= 120 && str_contains($value('page'), '|') ? [$type, $ref] : null,
        );
    }

    /** The same without the page */
    public function general(): self
    {
        return new self($this->country, $this->device, $this->source, $this->locale, $this->member);
    }

    public function isActive(): bool
    {
        return $this->query() !== [];
    }

    /** Crawlers passed as guests on desktops, so views of phones or of members are readers' on any day */
    public function leavesCrawlersOut(): bool
    {
        return $this->device === 'mobile' || $this->member === 'member';
    }

    /** The query of a link that keeps the filter */
    public function query(): array
    {
        return array_filter(['country' => $this->country, 'device' => $this->device, 'source' => $this->source, 'locale' => $this->locale,
            'member' => $this->member, 'page' => $this->page ? implode('|', $this->page) : null], fn ($value) => $value !== null);
    }

    /** Limits a query of page_views between two days, without the ranges of days in $except */
    public function apply(Builder $views, string $since, string $until, array $except = []): Builder
    {
        foreach ($except as $range) {
            $views->whereNotBetween('day', $range);
        }
        $default = (string) config('locales.default');

        return $views
            ->when($this->country, fn ($q) => $this->country === self::UNKNOWN ? $q->whereNull('country') : $q->where('country', $this->country))
            ->when($this->device, fn ($q) => $q->where('is_mobile', $this->device === 'mobile'))
            ->when($this->member, fn ($q) => $q->where('is_member', $this->member === 'member'))
            ->when($this->locale, fn ($q) => $q->where(fn ($w) => $w->where('locale', $this->locale)
                ->when($this->locale === $default, fn ($w) => $w->orWhereNull('locale'))))
            ->when($this->page, fn ($q) => $q->where('type', $this->page[0])->where('ref', $this->page[1]))
            // All the views of a day of those who came by this way at least once in it; a visitor's hash is of one day only
            ->when($this->source, fn ($q) => $q->whereRaw('visitor IN (' . $this->arrivals($since, $until, $except) . ')'));
    }

    /**
     * The visitors who came by this way, as a list of SQL strings. Read once for all the queries of a report: as a
     * subquery of each it took seconds, half a minute with the day in it. Not bound, since a statement takes 65,535
     * bindings and a year has more visitors.
     */
    private function arrivals(string $since, string $until, array $except): string
    {
        return $this->arrivals[json_encode([$since, $until, $except])] ??= (function () use ($since, $until, $except) {
            $views = DB::table('page_views')->whereBetween('day', [$since, $until]);
            foreach ($except as $range) {
                $views->whereNotBetween('day', $range);
            }
            if ($this->source === 'direct') {
                $views->whereNull('referrer');
            } else {
                $hosts = (clone $views)->whereNotNull('referrer')->distinct()->pluck('referrer');
                $views->whereIn('referrer', $hosts->filter(fn ($host) => Referrers::group((string) $host) === $this->source)->values()->all());
            }
            $quote = DB::getPdo()->quote(...);

            return $views->distinct()->pluck('visitor')->map(fn ($visitor) => $quote((string) $visitor))->implode(',') ?: "''";
        })();
    }
}
