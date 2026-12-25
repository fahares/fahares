<?php

namespace App\Support;

use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Source;
use App\Models\Work;

/**
 * A record's external links (step 14.482, backlog items 180 and 7): a list of labelled URLs kept in its `links` column
 * as [{kind, label, url}]. The kind names what the link is; the label, when empty, is the kind's own name. A library's
 * «portal» (its digital copies) is shown on its copies' pages too.
 */
final class ExternalLinks
{
    /**
     * The kinds a record of each class may have: kind => its name, which is also the label of a link without one.
     * @i18n
     */
    public const KINDS = [
        Library::class => [
            'website' => 'وبگاه کتابخانه',
            'portal' => 'نسخه‌های دیجیتال',
            'other' => 'پیوند دیگر',
        ],
        Cataloger::class => [
            'website' => 'وبگاه شخصی',
            'other' => 'پیوند دیگر',
        ],
        // an online catalogue's website, such as Fihrist's or vHMML's (step 14.644)
        Source::class => [
            'website' => 'وبگاه منبع',
            'other' => 'پیوند دیگر',
        ],
        // a work's printed editions and translations that can be read online (step 14.834)
        Work::class => [
            'edition' => 'چاپ برخط',
            'translation' => 'ترجمه',
            'other' => 'پیوند دیگر',
        ],
    ];

    public const MAX = 20;

    /** The kinds of a record or class, as [kind => name]. */
    public static function kinds(object|string $record): array
    {
        return self::KINDS[is_object($record) ? $record::class : $record] ?? [];
    }

    /**
     * The validation rules of a list of links under $key (e.g. «links» or «values.links»). A row with neither label nor
     * URL is dropped before (rows()); a row with a label alone fails on its URL.
     */
    public static function rules(object|string $record, string $key): array
    {
        return [
            $key => ['nullable', 'array', 'max:' . self::MAX],
            "{$key}.*.kind" => ['required', 'string', 'in:' . implode(',', array_keys(self::kinds($record)))],
            "{$key}.*.label" => ['nullable', 'string', 'max:255'],
            "{$key}.*.url" => ['required', 'string', 'max:2048', 'url:http,https'],
        ];
    }

    public const MESSAGES = [
        'url' => 'نشانی پیوند باید با http:// یا https:// آغاز شود.',
        'required' => 'نشانی پیوند را بنویسید.',
        'max' => 'پیوند بیش از اندازه است.',
    ];

    /** The validation messages of the rules under $key. */
    public static function messages(string $key): array
    {
        return [
            "{$key}.*.url.url" => self::MESSAGES['url'],
            "{$key}.*.url.required" => self::MESSAGES['required'],
            "{$key}.*.url.max" => self::MESSAGES['max'],
            "{$key}.max" => 'بیش از ' . self::MAX . ' پیوند نمی‌شود.',
        ];
    }

    /** The rows as sent by a form, trimmed, before validation: a row with neither label nor URL is dropped. */
    public static function rows(mixed $rows): array
    {
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $row = [
                'kind' => trim((string) ($row['kind'] ?? '')) ?: 'other',
                'label' => trim((string) ($row['label'] ?? '')),
                'url' => trim((string) ($row['url'] ?? '')),
            ];
            if ($row['label'] !== '' || $row['url'] !== '') {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** The validated rows as the column keeps them: an empty label is null, a URL given twice is kept once; none is null. */
    public static function normalize(?array $rows): ?array
    {
        $out = [];
        foreach ($rows ?? [] as $row) {
            $url = trim((string) $row['url']);
            if ($url === '' || isset($out[$url])) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $out[$url] = ['kind' => (string) $row['kind'], 'label' => $label === '' ? null : $label, 'url' => $url];
        }

        return array_values($out) ?: null;
    }

    /**
     * The links as lines of a suggestion (step 14.689): «label: url», or the URL alone where the link has no label of
     * its own.
     */
    public static function toLines(object $record): ?string
    {
        $lines = array_map(fn ($l) => trim((($l['label'] ?? null) ? $l['label'] . ': ' : '') . $l['url']), array_filter((array) ($record->links ?? []), fn ($l) => ! empty($l['url'])));

        return $lines ? implode("\n", $lines) : null;
    }

    /**
     * The lines of an approved suggestion as the column keeps them: each line a URL and what stands before it its label.
     * A URL the record has keeps its kind; a new one is «other». A line with no URL is refused.
     */
    public static function fromLines(object $record, ?string $value): ?array
    {
        $kinds = [];
        foreach ((array) ($record->links ?? []) as $link) {
            if (! empty($link['url'])) {
                $kinds[$link['url']] = $link['kind'] ?? 'other';
            }
        }
        $rows = [];
        foreach (preg_split('/\R/u', (string) $value) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! preg_match('~https?://\S+~u', $line, $m) || ! filter_var($m[0], FILTER_VALIDATE_URL)) {
                throw new \InvalidArgumentException(self::MESSAGES['url'] . ' («' . \Illuminate\Support\Str::limit($line, 60) . '»)');
            }
            // by characters, not bytes: trim() with «،» or «—» in its list cut the last byte of a label ending in «ی» (step 14.689)
            $label = preg_replace('/^[\s:：\-–—|،,]+|[\s:：\-–—|،,]+$/u', '', str_replace($m[0], '', $line));
            $rows[] = ['kind' => $kinds[$m[0]] ?? 'other', 'label' => $label, 'url' => $m[0]];
        }
        if (count($rows) > self::MAX) {
            throw new \InvalidArgumentException('بیش از ' . self::MAX . ' پیوند نمی‌شود.');
        }

        return self::normalize($rows);
    }

    /** The links of a record for a page: [kind, label, url, host], a missing label being its kind's name. */
    public static function of(object $record, ?string $kind = null): array
    {
        $kinds = self::kinds($record);
        $links = [];
        foreach ((array) ($record->links ?? []) as $link) {
            if (empty($link['url']) || ($kind !== null && ($link['kind'] ?? null) !== $kind)) {
                continue;
            }
            $links[] = [
                'kind' => $link['kind'] ?? 'other',
                'label' => ($link['label'] ?? null) ?: __($kinds[$link['kind'] ?? 'other'] ?? 'پیوند'),
                'url' => $link['url'],
                'host' => preg_replace('/^www\./', '', (string) parse_url($link['url'], PHP_URL_HOST)),
            ];
        }

        return $links;
    }
}
