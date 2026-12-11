<?php

namespace App\Support;

use App\Models\Cataloger;
use App\Models\Library;
use App\Models\Source;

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
