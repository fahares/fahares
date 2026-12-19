<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * One page of a volume's front matter (step 14.759): the pages before printed page 1, found by their place in the
 * volume, `position` 1, 2, …, and shown at /sources/{code}/{volume}/front/{position} (App\Support\FrontPage). Kept
 * apart from source_pages, so no reader of the body's pages (links, citations, mentions, coverage) meets them.
 */
class SourceFrontPage extends Model
{
    /**
     * What a front page is, with the label it shows (translated where it is printed). An introduction's page
     * numbered in the print shows its number after the label.
     *
     * @i18n
     */
    public const KINDS = [
        'cip' => 'شناسنامۀ کتاب',
        'title' => 'صفحۀ عنوان',
        'imprint' => 'شناسنامۀ نشر',
        'preface' => 'پیشگفتار ناشر',
        'introduction' => 'مقدمه',
    ];

    protected $guarded = ['id'];

    private static ?bool $ready = null;

    protected function casts(): array
    {
        return ['position' => 'integer', 'printed_page' => 'integer'];
    }

    /**
     * Whether the table exists: a deploy brings the code up about a minute before it migrates, and a page of the
     * body, which looks for the front page before it, must not fail meanwhile.
     */
    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('source_front_pages');
    }

    public function volume(): BelongsTo
    {
        return $this->belongsTo(SourceVolume::class, 'source_volume_id');
    }

    /** «صفحۀ عنوان», «مقدمه، ص ۳», in the page's language. */
    public function label(): string
    {
        $kind = __(self::KINDS[$this->kind] ?? self::KINDS['introduction']);

        return $this->printed_page
            ? __(':kind، ص :page', ['kind' => $kind, 'page' => \App\Support\Num::digits($this->printed_page)])
            : $kind;
    }
}
