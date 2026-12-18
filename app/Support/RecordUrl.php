<?php

namespace App\Support;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads the site's addresses back into the records they show (step 14.561): a manuscript, work, person or library
 * page, a source entry or a source page. A note's text links to the records whose addresses it holds.
 */
class RecordUrl
{
    /** The site's own addresses in a text: on the app's host, the host it is served on, or fahares.net. */
    public static function pattern(): string
    {
        $served = app()->runningInConsole() ? null : request()->getHost();
        $hosts = array_unique(array_filter([parse_url((string) config('app.url'), PHP_URL_HOST), $served, 'fahares.net', 'www.fahares.net']));
        $host = implode('|', array_map(fn ($h) => preg_quote($h, '~'), $hosts));

        return '~https?://(?:' . $host . ')(?::\d+)?((?:/(?:' . self::prefixes() . '))?/(?:manuscripts|works|people|libraries|sources)/[^\s<>"\'«»()،]+)~u';
    }

    /** The language prefixes an address may begin with, as a pattern's alternatives */
    private static function prefixes(): string
    {
        $prefixes = array_filter(array_column(config('locales.supported', []), 'prefix'));

        return implode('|', array_map(fn ($prefix) => preg_quote($prefix, '~'), $prefixes)) ?: '(?!)';
    }

    /**
     * The record an address shows, with its page for a source page; null for any other address.
     *
     * @return array{0: Model, 1: int}|null
     */
    public static function resolve(string $url): ?array
    {
        $path = rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?? $url));
        $path = rtrim($path, '/.،,');
        // the address of any language shows the same record: /fa/works/12, /ar/works/12 and the old /works/12
        $path = preg_replace('~^/(?:' . self::prefixes() . ')(?=/)~', '', $path);

        if (preg_match('~^/(manuscripts|works|people|libraries)/(\d+)~', $path, $m)) {
            $class = ['manuscripts' => Manuscript::class, 'works' => Work::class, 'people' => Person::class, 'libraries' => Library::class][$m[1]];
            $record = $class::find((int) $m[2]);

            return $record ? [$record, 0] : null;
        }
        if (preg_match('~^/sources/([a-z0-9-]+)/(\d+)/page/(\d+)$~', $path, $m)) {
            $source = Source::where('code', $m[1])->first();
            $volume = $source ? SourceVolume::where('source_id', $source->id)->where('volume_number', (int) $m[2])->first() : null;

            return $volume && (int) $m[3] > 0 ? [$volume, (int) $m[3]] : null;
        }
        if (preg_match('~^/sources/([a-z0-9-]+)/(\d+)/([0-9p][0-9.\-]*)$~', $path, $m)) {
            $source = Source::where('code', $m[1])->first();
            $item = $source ? SourceItem::where('source_id', $source->id)->where('volume_number', (int) $m[2])
                ->where('item_key', SourceItem::keyFromUrl($m[3]))->first() : null;

            return $item ? [$item, 0] : null;
        }

        return null;
    }
}
