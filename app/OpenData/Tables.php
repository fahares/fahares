<?php

namespace App\OpenData;

use App\Models\Claim;
use App\Models\Manuscript;
use App\Models\ManuscriptPerson;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Support\SourceVisibility;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The tables of Fahares' open data (backlog item 203, step 14.692; plan docs/plans/open-data.md): for each, the rows a
 * guest of the site may see and the columns that are published, by name. A column is published only when it is listed
 * here: a column added to the database later stays out until someone adds it, so nothing private leaves by accident.
 * Left out on purpose: users and whatever names them (reviewed_by, created_by, suggestion_id…), the review queues and
 * their rejected or proposed rows, statistics, the texts of the sources (source_pages, the entries' and the printed
 * items' texts) and the machine translations.
 *
 * Each table is [name, title, title_en, description, query, key, columns, row?]: `query` gives a builder whose select
 * has the columns' names, `key` the column it is read in order by (null: a link table, read in pages), `columns` the
 * list of [name, type, title] in their order (types of Frictionless Data: integer, number, string, boolean, datetime,
 * object, array), and `row` an optional map from the database row to the published values.
 */
final class Tables
{
    public const SITE = 'https://fahares.net';

    /** The kinds of record a polymorphic column names, by their published word. */
    public const RECORD_TYPES = [Manuscript::class => 'manuscript', Work::class => 'work', Person::class => 'person'];

    /** The words other tables already use for a kind of record (entity_redirects, date_estimates), by the published one. */
    public const RECORD_WORDS = [
        'manuscripts' => 'manuscript', 'works' => 'work', 'people' => 'person', 'libraries' => 'library',
        'cataloger_library' => 'cataloger_to_library', 'manuscript' => 'manuscript', 'work' => 'work', 'person' => 'person',
    ];

    /** Who read a manuscript's note (`typed_by`), in three words. */
    public const READERS = [
        'field' => 'human', 'editor' => 'human', 'site' => 'human', 'rule' => 'human',
        'sonnet' => 'model', 'opus' => 'model', 'catalogue' => 'online_catalogue',
    ];

    /** @param  array<string, bool>  $firstHand  "type:id" of the records a guest sees in a first-hand source (FirstHand) */
    public function __construct(private readonly array $firstHand = [])
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return [
            $this->manuscripts(), $this->works(), $this->people(), $this->libraries(),
            $this->simple('subjects', 'موضوع‌ها', 'Subjects', 'موضوع‌های آثار، با موضوع بالادست.', 'subjects',
                [['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'], ['name', 'string', 'نام'], ['parent_id', 'integer', 'موضوع بالادست'], ['description', 'string', 'توضیح']],
                fn ($r) => ['url' => self::SITE . "/s/{$r->id}"]),
            $this->simple('languages', 'زبان‌ها', 'Languages', 'زبان‌های آثار.', 'languages',
                [['id', 'integer', 'شناسه'], ['name', 'string', 'نام'], ['code', 'string', 'کد']]),
            $this->simple('scripts', 'خط‌ها', 'Scripts', 'خط‌های نسخه‌ها.', 'scripts',
                [['id', 'integer', 'شناسه'], ['name', 'string', 'نام'], ['description', 'string', 'توضیح']]),
            $this->collections(),
            $this->link('collection_readings', 'رساله‌های مجموعه‌ها', 'Collection readings', 'نسخه‌های هر مجموعه و ترتیبشان.', 'collection_readings',
                [['collection_id', 'integer', 'مجموعه'], ['manuscript_id', 'integer', 'نسخه'], ['kind', 'string', 'گونه'], ['ref', 'string', 'جای در مجموعه']], 'id'),
            // the live scribes, role scribe of manuscript_people (step 13.151); manuscript_scribe is the frozen table of before it (step 14.779)
            $this->link('manuscript_scribes', 'کاتبان نسخه‌ها', 'Manuscript scribes', 'کاتب یا کاتبان هر نسخه، با قطعیت نسبت هر کاتب.', 'manuscript_people',
                [['manuscript_id', 'integer', 'نسخه'], ['person_id', 'integer', 'شخص'], ['name', 'string', 'نام چنان‌که در فهرست آمده'], ['position', 'integer', 'ترتیب'], ['note', 'string', 'یادداشت'],
                    ['certainty', 'string', 'قطعیت'], ['hedge_raw', 'string', 'واژۀ تردید']], 'id', where: ['role' => ManuscriptPerson::SCRIBE]),
            $this->link('manuscript_people', 'اشخاص دیگر نسخه‌ها', 'Manuscript people', 'اشخاص دیگر هر نسخه به نقششان: مالک، واقف، مصحح و مانند آن.', 'manuscript_people',
                [['manuscript_id', 'integer', 'نسخه'], ['person_id', 'integer', 'شخص'], ['name', 'string', 'نام چنان‌که در فهرست آمده'], ['role', 'string', 'نقش'], ['label_raw', 'string', 'عبارت فهرست'], ['certainty', 'string', 'قطعیت'], ['hedge_raw', 'string', 'واژۀ تردید'], ['note', 'string', 'یادداشت'], ['position', 'integer', 'ترتیب']], 'id'),
            $this->link('manuscript_scripts', 'خط نسخه‌ها', 'Manuscript scripts', 'خط یا خط‌های هر نسخه.', 'manuscript_script',
                [['manuscript_id', 'integer', 'نسخه'], ['script_id', 'integer', 'خط'], ['is_primary', 'boolean', 'خط اصلی']], null, ['manuscript_id', 'script_id']),
            // the live authors, role author of work_people (step 13.151); work_author is the frozen table of before it (step 14.779)
            $this->link('work_authors', 'پدیدآوران آثار', 'Work authors', 'پدیدآور یا پدیدآوران هر اثر، با قطعیت نسبت هر پدیدآور.', 'work_people',
                [['work_id', 'integer', 'اثر'], ['person_id', 'integer', 'شخص'], ['name', 'string', 'نام چنان‌که در منبع آمده'], ['position', 'integer', 'ترتیب'], ['note', 'string', 'یادداشت'],
                    ['certainty', 'string', 'قطعیت'], ['hedge_raw', 'string', 'واژۀ تردید']], 'id', where: ['role' => WorkPerson::AUTHOR]),
            $this->link('work_people', 'اشخاص دیگر آثار', 'Work people', 'اشخاص دیگر هر اثر به نقششان: مترجم، شارح، مهدی‌الیه و مانند آن.', 'work_people',
                [['work_id', 'integer', 'اثر'], ['person_id', 'integer', 'شخص'], ['name', 'string', 'نام چنان‌که در منبع آمده'], ['role', 'string', 'نقش'], ['label_raw', 'string', 'عبارت منبع'], ['note', 'string', 'یادداشت'], ['position', 'integer', 'ترتیب'], ['certainty', 'string', 'قطعیت'], ['hedge_raw', 'string', 'واژۀ تردید'], ['source_entry_id', 'integer', 'ارجاع']], 'id'),
            $this->link('work_languages', 'زبان آثار', 'Work languages', 'زبان یا زبان‌های هر اثر.', 'language_work',
                [['work_id', 'integer', 'اثر'], ['language_id', 'integer', 'زبان']], null, ['work_id', 'language_id']),
            $this->link('work_subjects', 'موضوع آثار', 'Work subjects', 'موضوع یا موضوع‌های هر اثر.', 'subject_work',
                [['work_id', 'integer', 'اثر'], ['subject_id', 'integer', 'موضوع']], null, ['work_id', 'subject_id']),
            $this->link('work_relations', 'روابط آثار', 'Work relations', 'رابطۀ اثرها با هم: شرح، حاشیه، ترجمه، تلخیص و مانند آن.', 'work_relations',
                [['id', 'integer', 'شناسه'], ['work_id', 'integer', 'اثر'], ['related_work_id', 'integer', 'اثر وابسته'], ['type', 'string', 'گونۀ رابطه'], ['note', 'string', 'یادداشت'], ['source', 'string', 'مأخذ رابطه'], ['confidence', 'integer', 'اطمینان']], 'id'),
            $this->link('manuscript_relations', 'روابط نسخه‌ها', 'Manuscript relations', 'رابطۀ نسخه‌ها با هم: رونوشت، مقابله و مانند آن.', 'manuscript_relations',
                [['id', 'integer', 'شناسه'], ['manuscript_id', 'integer', 'نسخه'], ['related_manuscript_id', 'integer', 'نسخۀ وابسته'], ['type', 'string', 'گونۀ رابطه'], ['note', 'string', 'یادداشت'], ['source', 'string', 'مأخذ رابطه']], 'id'),
            $this->personPeriods(),
            $this->link('redirects', 'شناسه‌های ادغام‌شده', 'Redirects', 'رکوردی که در رکورد دیگری ادغام شده: شناسۀ کهنه به شناسۀ ماندگار.', 'entity_redirects',
                [['entity_type', 'string', 'گونۀ رکورد (cataloger_to_library: فهرست‌نگاری که کتابخانه بود)'], ['old_id', 'integer', 'شناسۀ کهنه'], ['target_id', 'integer', 'شناسۀ ماندگار']], 'id',
                select: ['entity_type', 'source_id as old_id', 'target_id', 'id'], row: fn ($r) => ['entity_type' => self::recordType((string) $r->entity_type)]),
            $this->sources(), $this->sourceVolumes(), $this->volumeParts(), $this->catalogers(),
            $this->link('cataloger_volumes', 'فهرست‌نگاران جلدها', 'Volume catalogers', 'فهرست‌نگاران هر جلد منبع.', 'catalog_volume_cataloger',
                [['source_volume_id', 'integer', 'جلد'], ['cataloger_id', 'integer', 'فهرست‌نگار'], ['role', 'string', 'نقش']], 'id', select: ['catalog_volume_id as source_volume_id', 'cataloger_id', 'role', 'id']),
            $this->link('cataloger_volume_parts', 'فهرست‌نگاران بخش‌ها', 'Volume part catalogers', 'فهرست‌نگاران هر بخش کتابخانه‌ای یک جلد.', 'catalog_volume_part_cataloger',
                [['volume_part_id', 'integer', 'بخش'], ['cataloger_id', 'integer', 'فهرست‌نگار'], ['role', 'string', 'نقش']], 'id', select: ['catalog_volume_part_id as volume_part_id', 'cataloger_id', 'role', 'id']),
            $this->link('cataloger_sources', 'فهرست‌نگاران منابع', 'Source catalogers', 'پدیدآوران منابع کتاب‌شناختی و زندگی‌نامه‌ای.', 'cataloger_source',
                [['source_id', 'integer', 'منبع'], ['cataloger_id', 'integer', 'فهرست‌نگار'], ['role', 'string', 'نقش']], 'id'),
            $this->sourceItems(), $this->sourceEntries(),
            $this->notes(), $this->excerpts(), $this->dateEstimates(), $this->claims(), $this->workTextRelations(),
        ];
    }

    private function manuscripts(): array
    {
        $plain = ['work_id', 'library_id', 'collection_id', 'scribe_id', 'scribe_name', 'scribe_certainty', 'scribe_hedge_raw', 'has_other_scribes', 'city', 'library', 'shelfmark',
            'is_bika', 'is_bita', 'is_autograph', 'autograph_hedge', 'copy_date_raw', 'copy_date_hijri_year', 'copy_date_from', 'copy_date_to',
            'copy_date_kind', 'copy_date_start_to', 'copy_date_end_from', 'copy_date_certainty', 'copy_date_hedge_raw', 'copy_date_note',
            'copy_place', 'copy_place_certainty', 'copy_place_hedge_raw', 'copy_city', 'copy_region', 'commissioned_by', 'script_names', 'script_style', 'folios', 'pages', 'extent_raw',
            'range_from', 'range_to', 'range_from_number', 'range_to_number', 'lines', 'lines_raw', 'line_counts', 'dimensions', 'paper',
            'binding', 'incipit_text', 'explicit_text', 'is_corrected', 'has_marginal_notes', 'is_ruled', 'has_catchwords', 'is_facsimile',
            'is_collated', 'is_illuminated', 'is_illustrated', 'has_author_marginalia', 'copied_from_author_copy', 'collated_with_author_copy',
            'corrected_by_author'];

        return [
            'name' => 'manuscripts', 'title' => 'نسخه‌ها', 'title_en' => 'Manuscripts',
            'description' => 'نسخه‌های خطی: جای نگه‌داری، اثر، کاتب، تاریخ و جای کتابت، و ویژگی‌های ظاهری.',
            'query' => fn () => DB::table('manuscripts')->select(['id', ...$plain, 'metadata', 'updated_at']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'],
                ['work_id', 'integer', 'اثر'], ['library_id', 'integer', 'کتابخانه'], ['collection_id', 'integer', 'مجموعه'],
                ['scribe_id', 'integer', 'کاتب'], ['scribe_name', 'string', 'نام کاتب چنان‌که در فهرست آمده'], ['scribe_certainty', 'string', 'قطعیت کاتب'], ['scribe_hedge_raw', 'string', 'واژۀ تردید کاتب'], ['has_other_scribes', 'boolean', 'کاتبان دیگر دارد'],
                ['city', 'string', 'شهر کتابخانه'], ['library', 'string', 'نام کتابخانه چنان‌که در فهرست آمده'], ['shelfmark', 'string', 'شمارۀ نسخه'],
                ['is_bika', 'boolean', 'بی‌کاتب (بی‌کا)'], ['is_bita', 'boolean', 'بی‌تاریخ (بی‌تا)'], ['is_autograph', 'boolean', 'دستخط مؤلف'], ['autograph_hedge', 'string', 'تردید در دستخط مؤلف'],
                ['copy_date_raw', 'string', 'تاریخ کتابت چنان‌که در فهرست آمده'], ['copy_date_hijri_year', 'integer', 'سال کتابت (قمری)'],
                ['copy_date_from', 'integer', 'آغاز بازۀ تاریخ کتابت'], ['copy_date_to', 'integer', 'پایان بازۀ تاریخ کتابت'], ['copy_date_kind', 'string', 'گونۀ تاریخ کتابت'],
                ['copy_date_start_to', 'integer', 'پایان آغازِ بازه'], ['copy_date_end_from', 'integer', 'آغاز پایانِ بازه'], ['copy_date_certainty', 'string', 'قطعیت تاریخ کتابت'],
                ['copy_date_hedge_raw', 'string', 'واژۀ تردید تاریخ کتابت'], ['copy_date_note', 'string', 'یادداشت تاریخ کتابت'],
                ['copy_place', 'string', 'جای کتابت'], ['copy_place_certainty', 'string', 'قطعیت جای کتابت'], ['copy_place_hedge_raw', 'string', 'واژۀ تردید جای کتابت'], ['copy_city', 'string', 'شهر کتابت'], ['copy_region', 'string', 'ناحیۀ کتابت'], ['commissioned_by', 'string', 'سفارش‌دهنده'],
                ['script_names', 'string', 'خط'], ['script_style', 'string', 'شیوۀ خط'], ['folios', 'integer', 'شمار برگ'], ['pages', 'integer', 'شمار صفحه'], ['extent_raw', 'string', 'اندازۀ متن چنان‌که در فهرست آمده'],
                ['range_from', 'string', 'آغاز جای در مجموعه'], ['range_to', 'string', 'پایان جای در مجموعه'], ['range_from_number', 'integer', 'آغاز جای در مجموعه (عدد)'], ['range_to_number', 'integer', 'پایان جای در مجموعه (عدد)'],
                ['lines', 'integer', 'شمار سطر'], ['lines_raw', 'string', 'سطر چنان‌که در فهرست آمده'], ['line_counts', 'array', 'شمارهای سطر'], ['dimensions', 'string', 'اندازه'],
                ['paper', 'string', 'کاغذ'], ['binding', 'string', 'جلد'], ['incipit_text', 'string', 'آغاز'], ['explicit_text', 'string', 'انجام'],
                ['is_corrected', 'boolean', 'تصحیح‌شده'], ['has_marginal_notes', 'boolean', 'حاشیه دارد'], ['is_ruled', 'boolean', 'جدول‌کشی‌شده'], ['has_catchwords', 'boolean', 'رکابه دارد'],
                ['is_facsimile', 'boolean', 'نسخۀ عکسی'], ['is_collated', 'boolean', 'مقابله‌شده'], ['is_illuminated', 'boolean', 'تذهیب‌شده'], ['is_illustrated', 'boolean', 'مصور'],
                ['has_author_marginalia', 'boolean', 'حاشیۀ مؤلف دارد'], ['copied_from_author_copy', 'boolean', 'از نسخۀ مؤلف کتابت‌شده'], ['collated_with_author_copy', 'boolean', 'با نسخۀ مؤلف مقابله‌شده'], ['corrected_by_author', 'boolean', 'به دست مؤلف تصحیح‌شده'],
                ['ownership_and_seals', 'array', 'تملک‌ها و مهرها'], ['residual_notes', 'array', 'یادداشت‌های دیگر فهرست'], ['editorial_notes', 'array', 'یادداشت‌های ویرایشی'],
                ['record_origin', 'string', 'مأخذ رکورد (فهرست برخطی که رکورد از آن آمده)'], ['online_record_id', 'string', 'شناسۀ رکورد در آن فهرست'], ['online_record_url', 'string', 'نشانی رکورد در آن فهرست'],
                ['updated_at', 'datetime', 'آخرین تغییر'],
            ],
            'row' => function (object $r): array {
                $meta = self::json($r->metadata) ?: [];
                $online = null;
                foreach (['vhmml', 'fihrist', 'islamicworks', 'princeton', 'nlai'] as $catalogue) {
                    if (is_array($meta[$catalogue] ?? null) && empty($meta[$catalogue]['added'])) {
                        $online = [$catalogue, $meta[$catalogue]];
                        break;
                    }
                }

                return [
                    'url' => self::SITE . "/m/{$r->id}",
                    'line_counts' => self::json($r->line_counts),
                    'ownership_and_seals' => self::listOrNull($meta['ownership_and_seals'] ?? null),
                    'residual_notes' => self::listOrNull($meta['residual_notes'] ?? null),
                    'editorial_notes' => self::listOrNull($meta['editorial_notes'] ?? null),
                    'record_origin' => $online[0] ?? null,
                    'online_record_id' => isset($online[1]['record']) ? (string) $online[1]['record'] : null,
                    'online_record_url' => $online[1]['url'] ?? ($meta['provenance']['url'] ?? null),
                ];
            },
        ];
    }

    private function works(): array
    {
        $plain = ['author_id', 'author_name', 'has_other_authors', 'primary_title', 'alternative_titles', 'transliteration', 'composition_date_raw',
            'composition_year_hijri', 'composition_date_from', 'composition_date_to', 'composition_date_kind', 'composition_date_start_to',
            'composition_date_end_from', 'composition_date_certainty', 'composition_date_hedge_raw', 'work_form', 'subject_summary',
            'language_summary', 'incipit_text', 'explicit_text', 'description', 'entry_status', 'print_info', 'dedication', 'composition_place',
            'composition_city', 'composition_region'];

        return [
            'name' => 'works', 'title' => 'آثار', 'title_en' => 'Works',
            'description' => 'آثار (کتاب‌ها و رساله‌ها): عنوان، پدیدآور، زمان و جای تألیف، زبان و موضوع.',
            'query' => fn () => DB::table('works')->select(['id', ...$plain, 'updated_at']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'],
                ['author_id', 'integer', 'پدیدآور'], ['author_name', 'string', 'نام پدیدآور چنان‌که در منبع آمده'], ['has_other_authors', 'boolean', 'پدیدآوران دیگر دارد'],
                ['primary_title', 'string', 'عنوان'], ['alternative_titles', 'array', 'عنوان‌های دیگر'], ['transliteration', 'string', 'آوانویسی'],
                ['composition_date_raw', 'string', 'تاریخ تألیف چنان‌که در منبع آمده'], ['composition_year_hijri', 'integer', 'سال تألیف (قمری)'],
                ['composition_date_from', 'integer', 'آغاز بازۀ تاریخ تألیف'], ['composition_date_to', 'integer', 'پایان بازۀ تاریخ تألیف'], ['composition_date_kind', 'string', 'گونۀ تاریخ تألیف'],
                ['composition_date_start_to', 'integer', 'پایان آغازِ بازه'], ['composition_date_end_from', 'integer', 'آغاز پایانِ بازه'],
                ['composition_date_certainty', 'string', 'قطعیت تاریخ تألیف'], ['composition_date_hedge_raw', 'string', 'واژۀ تردید تاریخ تألیف'],
                ['work_form', 'array', 'قالب‌ها (رساله، منظوم…)'], ['subject_summary', 'string', 'موضوع چنان‌که در منبع آمده'], ['language_summary', 'string', 'زبان چنان‌که در منبع آمده'],
                ['incipit_text', 'string', 'آغاز'], ['explicit_text', 'string', 'انجام'], ['description', 'string', 'توضیح'],
                ['entry_status', 'string', 'وضع شناسایی اثر'], ['print_info', 'string', 'چاپ'], ['dedication', 'string', 'اهدا'],
                ['composition_place', 'string', 'جای تألیف'], ['composition_city', 'string', 'شهر تألیف'], ['composition_region', 'string', 'ناحیۀ تألیف'],
                ['updated_at', 'datetime', 'آخرین تغییر'],
            ],
            'row' => fn (object $r) => ['url' => self::SITE . "/w/{$r->id}", 'alternative_titles' => self::json($r->alternative_titles), 'work_form' => self::json($r->work_form)],
        ];
    }

    private function people(): array
    {
        $plain = ['name', 'name_ar', 'name_ar_source', 'aliases', 'aliases_ar', 'alias_transliterations', 'transliteration', 'birth_year_hijri',
            'death_year_hijri', 'century_hijri', 'death_year_gregorian', 'life_dates_raw', 'death_from', 'death_to', 'death_kind',
            'death_start_to', 'death_end_from', 'death_certainty', 'death_hedge_raw', 'bio_notes', 'is_author', 'is_scribe', 'is_translator',
            'is_donor', 'scribed_from', 'scribed_to', 'authority_ids'];

        return [
            'name' => 'people', 'title' => 'اشخاص', 'title_en' => 'People',
            'description' => 'پدیدآوران، کاتبان و دیگر اشخاص: نام‌ها، تاریخ‌ها، نقش‌ها و شناسه‌های مستند (VIAF و مانند آن).',
            'query' => fn () => DB::table('people')->select(['id', ...$plain, 'updated_at']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'], ['name', 'string', 'نام'],
                ['name_ar', 'string', 'نام به املای عربی'], ['name_ar_source', 'string', 'مأخذ نام عربی (manual دستی، rule قاعده، model مدل زبانی)'],
                ['aliases', 'array', 'نام‌های دیگر'], ['aliases_ar', 'object', 'املای عربی نام‌های دیگر'], ['alias_transliterations', 'object', 'آوانویسی نام‌های دیگر'], ['transliteration', 'string', 'آوانویسی'],
                ['birth_year_hijri', 'integer', 'سال زادن (قمری)'], ['death_year_hijri', 'integer', 'سال درگذشت (قمری)'], ['century_hijri', 'integer', 'سدۀ زندگی (قمری)'], ['death_year_gregorian', 'integer', 'سال درگذشت (میلادی)'],
                ['life_dates_raw', 'string', 'تاریخ‌های زندگی چنان‌که در منبع آمده'], ['death_from', 'integer', 'آغاز بازۀ درگذشت'], ['death_to', 'integer', 'پایان بازۀ درگذشت'], ['death_kind', 'string', 'گونۀ تاریخ درگذشت'],
                ['death_start_to', 'integer', 'پایان آغازِ بازه'], ['death_end_from', 'integer', 'آغاز پایانِ بازه'], ['death_certainty', 'string', 'قطعیت تاریخ درگذشت'], ['death_hedge_raw', 'string', 'واژۀ تردید تاریخ درگذشت'],
                ['bio_notes', 'string', 'یادداشت زندگی‌نامه'], ['is_author', 'boolean', 'پدیدآور'], ['is_scribe', 'boolean', 'کاتب'], ['is_translator', 'boolean', 'مترجم'], ['is_donor', 'boolean', 'واقف یا اهداکننده'],
                ['scribed_from', 'integer', 'نخستین سال کتابت'], ['scribed_to', 'integer', 'واپسین سال کتابت'], ['authority_ids', 'object', 'شناسه‌های مستند'],
                ['updated_at', 'datetime', 'آخرین تغییر'],
            ],
            'row' => fn (object $r) => [
                'url' => self::SITE . "/p/{$r->id}", 'aliases' => self::json($r->aliases), 'aliases_ar' => self::json($r->aliases_ar),
                'alias_transliterations' => self::json($r->alias_transliterations), 'authority_ids' => self::json($r->authority_ids),
            ],
        ];
    }

    private function libraries(): array
    {
        return [
            'name' => 'libraries', 'title' => 'کتابخانه‌ها', 'title_en' => 'Libraries',
            'description' => 'کتابخانه‌ها و گنجینه‌هایی که نسخه‌ها در آن‌ها نگه‌داری می‌شود.',
            'query' => fn () => DB::table('libraries')->select(['id', 'name', 'full_name', 'aliases', 'city', 'country', 'description', 'links']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'], ['name', 'string', 'نام'], ['full_name', 'string', 'نام کامل'], ['aliases', 'array', 'نام‌های دیگر'],
                ['city', 'string', 'شهر'], ['country', 'string', 'کشور'], ['description', 'string', 'توضیح'], ['links', 'array', 'پیوندها'],
            ],
            'row' => fn (object $r) => ['url' => self::SITE . "/l/{$r->id}", 'aliases' => self::json($r->aliases), 'links' => self::json($r->links)],
        ];
    }

    private function collections(): array
    {
        return [
            'name' => 'collections', 'title' => 'مجموعه‌ها', 'title_en' => 'Collections',
            'description' => 'مجموعه‌ها: چند رساله در یک جلد، با ویژگی‌های مشترکشان.',
            'query' => fn () => DB::table('collections')->select(['id', 'library_id', 'key', 'kind', 'binding', 'dimensions', 'folios', 'paper', 'script_names',
                'script_style', 'lines', 'lines_raw', 'scribe_id', 'scribe_name', 'copy_date_raw', 'copy_place', 'basis']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['library_id', 'integer', 'کتابخانه'], ['key', 'string', 'شمارۀ مجموعه'], ['kind', 'string', 'گونه'], ['binding', 'string', 'جلد'],
                ['dimensions', 'string', 'اندازه'], ['folios', 'integer', 'شمار برگ'], ['paper', 'string', 'کاغذ'], ['script_names', 'string', 'خط'], ['script_style', 'string', 'شیوۀ خط'],
                ['lines', 'integer', 'شمار سطر'], ['lines_raw', 'string', 'سطر چنان‌که در فهرست آمده'], ['scribe_id', 'integer', 'کاتب'], ['scribe_name', 'string', 'نام کاتب'],
                ['copy_date_raw', 'string', 'تاریخ کتابت'], ['copy_place', 'string', 'جای کتابت'], ['basis', 'string', 'پایۀ شناختن مجموعه'],
            ],
        ];
    }

    private function personPeriods(): array
    {
        return [
            'name' => 'person_periods', 'title' => 'دوره‌های زندگی اشخاص', 'title_en' => 'Person periods',
            'description' => 'دوره‌هایی از زندگی اشخاص در شهرها (اقامت، تحصیل، سفر…)، فقط آنچه بازبینی و تأیید شده.',
            'query' => fn () => DB::table('person_periods')->where('status', 'approved')->select(['id', 'person_id', 'kind', 'origin', 'place', 'city', 'region',
                'period_from', 'period_to', 'period_kind', 'period_start_to', 'period_end_from', 'period_certainty', 'period_hedge_raw', 'note', 'source_entry_id']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['person_id', 'integer', 'شخص'], ['kind', 'string', 'گونه'], ['origin', 'string', 'مأخذ'], ['place', 'string', 'جای'], ['city', 'string', 'شهر'], ['region', 'string', 'ناحیه'],
                ['period_from', 'integer', 'آغاز (قمری)'], ['period_to', 'integer', 'پایان (قمری)'], ['period_kind', 'string', 'گونۀ بازه'], ['period_start_to', 'integer', 'پایان آغازِ بازه'],
                ['period_end_from', 'integer', 'آغاز پایانِ بازه'], ['period_certainty', 'string', 'قطعیت'], ['period_hedge_raw', 'string', 'واژۀ تردید'], ['note', 'string', 'یادداشت'], ['source_entry_id', 'integer', 'ارجاع'],
            ],
        ];
    }

    /** The sources a guest may see: all but those hidden from every reader (SourceVisibility). */
    private static function openSources(): Builder
    {
        return DB::table('sources')->where(fn ($q) => $q->whereNull('visibility')->orWhere('visibility', '!=', SourceVisibility::HIDDEN))->select('id');
    }

    private function sources(): array
    {
        return [
            'name' => 'sources', 'title' => 'منابع', 'title_en' => 'Sources',
            'description' => 'منابع: فهرست‌های نسخه‌ها، کتاب‌شناسی‌ها، زندگی‌نامه‌ها و فهرست‌های برخط.',
            'query' => fn () => DB::table('sources')->whereIn('id', self::openSources())->select(['id', 'code', 'kind', 'visibility', 'title', 'short_name', 'library_id',
                'edition_of_id', 'edition_label', 'compiler', 'publisher', 'publication_place', 'publication_year', 'volumes_count', 'unit', 'description', 'language', 'links']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'], ['code', 'string', 'کد'], ['kind', 'string', 'گونه'],
                ['secondhand', 'boolean', 'مأخذ دست دوم (برگرفته از منابع دیگر، مانند فنخا)'],
                ['title', 'string', 'عنوان'], ['short_name', 'string', 'نام کوتاه'], ['library_id', 'integer', 'کتابخانه'], ['edition_of_id', 'integer', 'چاپی دیگر از منبع'], ['edition_label', 'string', 'نام چاپ'],
                ['compiler', 'string', 'پدیدآور'], ['publisher', 'string', 'ناشر'], ['publication_place', 'string', 'جای نشر'], ['publication_year', 'string', 'سال نشر'], ['volumes_count', 'integer', 'شمار جلد'],
                ['unit', 'string', 'واحد شماره‌گذاری (صفحه یا ستون)'], ['description', 'string', 'توضیح'], ['language', 'string', 'زبان'], ['links', 'array', 'پیوندها'],
            ],
            'row' => fn (object $r) => ['url' => self::SITE . "/sources/{$r->code}", 'secondhand' => $r->visibility === SourceVisibility::FALLBACK, 'links' => self::json($r->links)],
        ];
    }

    private function sourceVolumes(): array
    {
        return [
            'name' => 'source_volumes', 'title' => 'جلدهای منابع', 'title_en' => 'Source volumes', 'description' => 'جلدهای هر منبع.',
            'query' => fn () => DB::table('source_volumes')->whereIn('source_id', self::openSources())->select(['id', 'source_id', 'volume_number', 'title', 'edition_of_id',
                'edition_label', 'publisher', 'publication_place', 'publication_year', 'pages_count', 'page_first', 'page_last', 'manuscripts_range', 'source_url']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['source_id', 'integer', 'منبع'], ['volume_number', 'integer', 'شمارۀ جلد'], ['title', 'string', 'عنوان'], ['edition_of_id', 'integer', 'چاپی دیگر از جلد'],
                ['edition_label', 'string', 'نام چاپ'], ['publisher', 'string', 'ناشر'], ['publication_place', 'string', 'جای نشر'], ['publication_year', 'string', 'سال نشر'], ['pages_count', 'integer', 'شمار صفحه'],
                ['page_first', 'integer', 'نخستین صفحه'], ['page_last', 'integer', 'واپسین صفحه'], ['manuscripts_range', 'string', 'بازۀ شمارۀ نسخه‌ها'], ['source_url', 'string', 'نشانی جلد در وب'],
            ],
        ];
    }

    private function volumeParts(): array
    {
        return [
            'name' => 'volume_parts', 'title' => 'بخش‌های کتابخانه‌ای جلدها', 'title_en' => 'Volume parts',
            'description' => 'جلدی که فهرست چند کتابخانه است: هر بخش و کتابخانه‌اش.',
            'query' => fn () => DB::table('catalog_volume_parts')->select(['id', 'catalog_volume_id as source_volume_id', 'library_id', 'title', 'page_first', 'page_last', 'sort']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['source_volume_id', 'integer', 'جلد'], ['library_id', 'integer', 'کتابخانه'], ['title', 'string', 'عنوان'],
                ['page_first', 'integer', 'نخستین صفحه'], ['page_last', 'integer', 'واپسین صفحه'], ['sort', 'integer', 'ترتیب'],
            ],
        ];
    }

    private function catalogers(): array
    {
        return [
            'name' => 'catalogers', 'title' => 'فهرست‌نگاران', 'title_en' => 'Catalogers', 'description' => 'فهرست‌نگاران و پدیدآوران منابع.',
            'query' => fn () => DB::table('catalogers')->select(['id', 'name', 'slug', 'bio', 'birth_year_solar', 'death_year_solar', 'birth_year_hijri', 'death_year_hijri', 'person_id', 'links']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['url', 'string', 'نشانی در فهارس'], ['name', 'string', 'نام'], ['bio', 'string', 'زندگی‌نامه'],
                ['birth_year_solar', 'integer', 'سال زادن (شمسی)'], ['death_year_solar', 'integer', 'سال درگذشت (شمسی)'], ['birth_year_hijri', 'integer', 'سال زادن (قمری)'], ['death_year_hijri', 'integer', 'سال درگذشت (قمری)'],
                ['person_id', 'integer', 'شخص'], ['links', 'array', 'پیوندها'],
            ],
            'row' => fn (object $r) => ['url' => self::SITE . '/catalogers/' . ($r->slug ? "{$r->id}-{$r->slug}" : $r->id), 'links' => self::json($r->links)],
        ];
    }

    private function sourceItems(): array
    {
        return [
            'name' => 'source_items', 'title' => 'مدخل‌های چاپی منابع', 'title_en' => 'Source items',
            'description' => 'مدخل‌های کتاب‌شناسی‌ها و زندگی‌نامه‌ها چنان‌که چاپ شده‌اند: عنوان، پدیدآور، جلد و صفحه. متن مدخل‌ها در این انتشار نیست.',
            'query' => fn () => DB::table('source_items')->whereIn('source_id', self::openSources())->select(['id', 'source_id', 'source_volume_id', 'volume_number', 'item_key',
                'position', 'entry_number', 'parent_id', 'kind', 'page_start', 'page_end', 'title', 'author_text', 'author_death_year']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['source_id', 'integer', 'منبع'], ['source_volume_id', 'integer', 'جلد'], ['volume_number', 'integer', 'شمارۀ جلد'], ['item_key', 'string', 'کلید مدخل'],
                ['position', 'integer', 'ترتیب'], ['entry_number', 'integer', 'شمارۀ مدخل'], ['parent_id', 'integer', 'مدخل بالادست'], ['kind', 'string', 'گونه'],
                ['page_start', 'integer', 'صفحۀ آغاز'], ['page_end', 'integer', 'صفحۀ پایان'], ['title', 'string', 'عنوان'], ['author_text', 'string', 'پدیدآور چنان‌که در منبع آمده'], ['author_death_year', 'integer', 'سال درگذشت پدیدآور'],
            ],
        ];
    }

    private function sourceEntries(): array
    {
        $types = array_keys(self::RECORD_TYPES);

        return [
            'name' => 'source_entries', 'title' => 'ارجاع‌ها به منابع', 'title_en' => 'Source entries',
            'description' => 'جای هر نسخه، اثر یا شخص در منابع: منبع، جلد، صفحه و شمارۀ مدخل. ارجاع‌های ردشده و متن مدخل‌ها در این انتشار نیست.',
            'query' => fn () => DB::table('source_entries as e')->join('sources as s', 's.id', '=', 'e.source_id')
                ->whereIn('e.source_id', self::openSources())->whereIn('e.citable_type', $types)->where('e.status', '!=', SourceEntry::STATUS_REJECTED)
                ->select(['e.id', 'e.citable_type', 'e.citable_id', 'e.source_id', 'e.source_volume_id', 'e.catalog_volume_part_id', 'e.cataloger_id', 'e.source_item_id',
                    'e.volume_number', 'e.page_start', 'e.page_end', 'e.entry_number', 'e.shelfmark_page', 'e.role', 'e.is_primary', 'e.citation_text', 'e.locations', 'e.url',
                    'e.origin', 'e.match_method', 'e.confidence', 'e.status', 's.visibility']),
            'key' => 'id', 'qualified_key' => 'e.id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['record_type', 'string', 'گونۀ رکورد (manuscript، work، person)'], ['record_id', 'integer', 'شناسۀ رکورد'],
                ['source_id', 'integer', 'منبع'], ['source_volume_id', 'integer', 'جلد'], ['volume_part_id', 'integer', 'بخش کتابخانه‌ای جلد'], ['cataloger_id', 'integer', 'فهرست‌نگار'], ['source_item_id', 'integer', 'مدخل چاپی'],
                ['volume_number', 'integer', 'شمارۀ جلد'], ['page_start', 'integer', 'صفحۀ آغاز'], ['page_end', 'integer', 'صفحۀ پایان'], ['entry_number', 'integer', 'شمارۀ مدخل'], ['shelfmark_page', 'string', 'صفحۀ شمارۀ نسخه'],
                ['role', 'string', 'نقش ارجاع'], ['is_primary', 'boolean', 'رکورد از این مدخل ساخته شده'], ['citation_text', 'string', 'عبارت ارجاع'], ['locations', 'array', 'جاهای دیگر'], ['url', 'string', 'نشانی رکورد در فهرست برخط'],
                ['origin', 'string', 'مأخذ پیوند'], ['match_method', 'string', 'روش تطبیق'], ['confidence', 'integer', 'اطمینان تطبیق'], ['status', 'string', 'وضع (verified بازبینی‌شده، unverified بازبینی‌نشده)'],
                ['secondhand', 'boolean', 'مأخذ دست دوم'], ['record_has_firsthand', 'boolean', 'رکورد مأخذ دست‌اولی با برگه یا متن دارد'],
            ],
            'row' => fn (object $r) => [
                'record_type' => self::RECORD_TYPES[$r->citable_type], 'record_id' => $r->citable_id, 'volume_part_id' => $r->catalog_volume_part_id,
                'locations' => self::json($r->locations), 'secondhand' => $r->visibility === SourceVisibility::FALLBACK,
                'record_has_firsthand' => $r->citable_type === Person::class ? null : isset($this->firstHand[self::RECORD_TYPES[$r->citable_type] . ':' . $r->citable_id]),
            ],
        ];
    }

    private function notes(): array
    {
        return [
            'name' => 'manuscript_notes', 'title' => 'یادداشت‌های نسخه‌ها', 'title_en' => 'Manuscript notes',
            'description' => 'یادداشت‌های فهرست دربارۀ هر نسخه (تملک، وقف، مهر، حاشیه…). ستون reader می‌گوید آن را انسان خوانده، مدل زبانی، یا از فهرست برخط آمده است.',
            'query' => fn () => DB::table('manuscript_notes')->select(['id', 'manuscript_id', 'position', 'type', 'text', 'also', 'by_author', 'by_author_hedge', 'hedge', 'typed_by', 'lang']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['manuscript_id', 'integer', 'نسخه'], ['position', 'integer', 'ترتیب'], ['type', 'string', 'گونه'], ['text', 'string', 'متن'],
                ['also', 'array', 'گونه‌های دیگر'], ['by_author', 'boolean', 'به دست مؤلف'], ['by_author_hedge', 'string', 'تردید در دست مؤلف'], ['hedge', 'string', 'واژۀ تردید'],
                ['reader', 'string', 'خواننده (human انسان، model مدل زبانی، online_catalogue فهرست برخط)'], ['typed_by', 'string', 'خوانندۀ دقیق'], ['lang', 'string', 'زبان متن'],
            ],
            'row' => fn (object $r) => ['also' => self::json($r->also), 'reader' => self::READERS[$r->typed_by] ?? null],
        ];
    }

    private function excerpts(): array
    {
        return [
            'name' => 'text_excerpts', 'title' => 'آغاز و انجام', 'title_en' => 'Text excerpts',
            'description' => 'آغاز و انجام نسخه‌ها و آثار، چنان‌که در فهرست آمده؛ چند آغاز یا انجام برای مجموعه‌ها.',
            'query' => fn () => DB::table('text_excerpts')->whereIn('owner_type', [Manuscript::class, Work::class])
                ->select(['id', 'owner_type', 'owner_id', 'kind', 'n', 'label', 'is_part', 'text', 'position', 'same_as_excerpt_id']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['record_type', 'string', 'گونۀ رکورد'], ['record_id', 'integer', 'شناسۀ رکورد'], ['kind', 'string', 'گونه (incipit آغاز، explicit انجام)'],
                ['n', 'integer', 'شماره'], ['label', 'string', 'برچسب'], ['is_part', 'boolean', 'بخشی از متن'], ['text', 'string', 'متن'], ['position', 'integer', 'ترتیب'], ['same_as_excerpt_id', 'integer', 'همان بریدۀ دیگر'],
            ],
            'row' => fn (object $r) => ['record_type' => self::RECORD_TYPES[$r->owner_type], 'record_id' => $r->owner_id],
        ];
    }

    private function dateEstimates(): array
    {
        return [
            'name' => 'date_estimates', 'title' => 'تخمین تاریخ‌ها', 'title_en' => 'Date estimates',
            'description' => 'تخمین: بازه‌ای که هوشواره از روی تاریخ‌های دیگر برای تاریخی ناگفته استنتاج کرده، با زنجیرۀ دلیل. داده‌ای خودکار است و بازبینی نشده.',
            'query' => fn () => DB::table('date_estimates')->select(['id', 'subject_type', 'subject_id', 'field', 'year_from', 'year_to', 'from_rule', 'from_evidence_type',
                'from_evidence_id', 'from_evidence_field', 'from_depth', 'to_rule', 'to_evidence_type', 'to_evidence_id', 'to_evidence_field', 'to_depth']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['record_type', 'string', 'گونۀ رکورد'], ['record_id', 'integer', 'شناسۀ رکورد'], ['field', 'string', 'تاریخ'],
                ['year_from', 'integer', 'زودترین سال (قمری)'], ['year_to', 'integer', 'دیرترین سال (قمری)'],
                ['from_rule', 'string', 'قاعدۀ زودترین'], ['from_evidence_type', 'string', 'گونۀ دلیل زودترین'], ['from_evidence_id', 'integer', 'شناسۀ دلیل زودترین'], ['from_evidence_field', 'string', 'تاریخِ دلیل زودترین'], ['from_depth', 'integer', 'گام‌های استنتاج زودترین'],
                ['to_rule', 'string', 'قاعدۀ دیرترین'], ['to_evidence_type', 'string', 'گونۀ دلیل دیرترین'], ['to_evidence_id', 'integer', 'شناسۀ دلیل دیرترین'], ['to_evidence_field', 'string', 'تاریخِ دلیل دیرترین'], ['to_depth', 'integer', 'گام‌های استنتاج دیرترین'],
            ],
            'row' => fn (object $r) => [
                'record_type' => self::recordType($r->subject_type), 'record_id' => $r->subject_id,
                'from_evidence_type' => $r->from_evidence_type ? self::recordType($r->from_evidence_type) : null,
                'to_evidence_type' => $r->to_evidence_type ? self::recordType($r->to_evidence_type) : null,
            ],
        ];
    }

    private function claims(): array
    {
        return [
            'name' => 'claims', 'title' => 'گزاره‌های پذیرفته از منابع', 'title_en' => 'Accepted claims',
            'description' => 'مقدارهایی که از مدخل منبعی خوانده و پذیرفته شده‌اند (فقط پذیرفته‌ها).',
            'query' => fn () => DB::table('claims')->where('status', Claim::STATUS_ACCEPTED)->select(['id', 'subject_type', 'subject_id', 'field', 'value_text', 'value_json',
                'source_entry_id', 'method', 'certainty', 'is_negative']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['record_type', 'string', 'گونۀ رکورد'], ['record_id', 'integer', 'شناسۀ رکورد'], ['field', 'string', 'فیلد'], ['value_text', 'string', 'مقدار'],
                ['value_json', 'object', 'مقدار ساختاری'], ['source_entry_id', 'integer', 'ارجاع'], ['method', 'string', 'روش خواندن'], ['certainty', 'string', 'قطعیت'], ['is_negative', 'boolean', 'گزارۀ منفی'],
            ],
            'row' => fn (object $r) => ['record_type' => self::recordType($r->subject_type), 'record_id' => $r->subject_id, 'value_json' => self::json($r->value_json)],
        ];
    }

    private function workTextRelations(): array
    {
        return [
            'name' => 'work_text_relations', 'title' => 'روابط متنی آثار', 'title_en' => 'Work text relations',
            'description' => 'آثاری که منبع در کنار اثری یاد کرده (شروح، حواشی، ترجمه‌ها…)، با پیوندشان به اثر یا شخص در فهارس؛ پیوندهای پیشنهادیِ بازبینی‌نشده نیستند.',
            'query' => fn () => DB::table('work_text_relations')->where(fn ($q) => $q->whereNull('link_status')->orWhere('link_status', 'linked'))
                ->select(['id', 'work_id', 'side', 'type', 'text', 'note', 'source', 'position', 'entry_key', 'linked_work_id', 'linked_person_id', 'link_source', 'link_status', 'confidence']),
            'key' => 'id',
            'columns' => [
                ['id', 'integer', 'شناسه'], ['work_id', 'integer', 'اثر'], ['side', 'string', 'سو'], ['type', 'string', 'گونۀ رابطه'], ['text', 'string', 'عبارت منبع'], ['note', 'string', 'یادداشت'],
                ['source', 'string', 'منبع'], ['position', 'integer', 'ترتیب'], ['entry_key', 'string', 'کلید مدخل'], ['linked_work_id', 'integer', 'اثر پیوندخورده'], ['linked_person_id', 'integer', 'شخص پیوندخورده'],
                ['link_source', 'string', 'مأخذ پیوند'], ['link_status', 'string', 'وضع پیوند'], ['confidence', 'number', 'اطمینان'],
            ],
        ];
    }

    /** A table read straight from one database table, by its id, with the listed columns. */
    private function simple(string $name, string $title, string $titleEn, string $description, string $table, array $columns, ?\Closure $row = null): array
    {
        $select = array_values(array_filter(array_column($columns, 0), fn ($c) => $c !== 'url'));

        return ['name' => $name, 'title' => $title, 'title_en' => $titleEn, 'description' => $description,
            'query' => fn () => DB::table($table)->select($select), 'key' => 'id', 'columns' => $columns, 'row' => $row];
    }

    /**
     * A link table: read by `key` when it has one (its id stays out of the published columns unless listed), or in
     * pages ordered by `order`.
     */
    private function link(string $name, string $title, string $titleEn, string $description, string $table, array $columns, ?string $key,
        array $order = [], ?array $select = null, ?\Closure $row = null, array $where = []): array
    {
        $select ??= [...array_column($columns, 0), ...($key && ! in_array($key, array_column($columns, 0), true) ? [$key] : [])];

        return ['name' => $name, 'title' => $title, 'title_en' => $titleEn, 'description' => $description,
            'query' => fn () => DB::table($table)->select($select)->where($where), 'key' => $key, 'order' => $order, 'columns' => $columns, 'row' => $row];
    }

    /** The published word for a kind of record, from a model's class or a word another table uses. */
    private static function recordType(string $type): string
    {
        return self::RECORD_TYPES[$type] ?? self::RECORD_WORDS[$type] ?? strtolower(class_basename($type));
    }

    public static function json(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value)) {
            return $value;
        }
        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    private static function listOrNull(mixed $value): ?array
    {
        return is_array($value) && $value !== [] ? array_values($value) : null;
    }
}
