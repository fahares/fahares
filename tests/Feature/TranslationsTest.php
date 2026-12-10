<?php

namespace Tests\Feature;

use App\Models\Work;
use Tests\TestCase;

/**
 * Steps 14.563 and 14.568: the interface strings (backlog item 138). The Persian text is the key, so Persian needs no file; every
 * other language's lang/<code>.json must have each key the code asks for.
 */
class TranslationsTest extends TestCase
{
    /** Keys the code builds at run time, which the scan below cannot see */
    private const DYNAMIC = ['ص', 'ستون', 'فهارس', 'مهر', 'وقف', 'تملک'];

    /** @return array<int, string> the Persian-text keys of __('…'), trans_choice('…') and @lang('…') in the code */
    private function keys(): array
    {
        // labels kept as data in PHP and put through __() where a template prints them
        $keys = array_merge(self::DYNAMIC, ['پدیدآور متن اصلی'], array_values(\App\Support\Insights::DERIVED),
            array_values(\App\Support\SourceReference::PARTS),
            ...array_values(\App\Suggestions\RecordRelations::WORK_TYPES), ...array_values(\App\Suggestions\RecordRelations::MANUSCRIPT_TYPES),
            ...array_values(\App\Suggestions\RecordRelations::CROSS_TYPES));
        foreach ([resource_path('views'), app_path()] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (! str_ends_with((string) $file, '.php')) {
                    continue;
                }
                $source = file_get_contents((string) $file);
                preg_match_all("/(?:__|trans_choice|@lang)\(\s*'((?:[^'\\\\]|\\\\.)*)'/u", $source, $m);
                // one of two keys by a condition: __($many ? 'جلدهای :numbers' : 'جلد :numbers', …)
                preg_match_all("/(?:__|trans_choice)\(\s*(?!')[^?\n}]*?\?\s*'((?:[^'\\\\]|\\\\.)*)'\s*:\s*'((?:[^'\\\\]|\\\\.)*)'/u", $source, $two);
                foreach (array_merge($m[1], $two[1], $two[2]) as $key) {
                    if (preg_match('/[\x{0600}-\x{06FF}]/u', $key)) {
                        $keys[] = str_replace("\\'", "'", $key);
                    }
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string, array<string, string>> lang/<code>.json of every language but the default */
    private function files(): array
    {
        $files = [];
        foreach (array_keys(config('locales.supported')) as $code) {
            if ($code !== config('locales.default')) {
                $files[$code] = json_decode(file_get_contents(lang_path($code . '.json')), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $files;
    }

    public function test_every_string_of_the_code_is_translated(): void
    {
        $keys = $this->keys();
        $this->assertGreaterThan(150, count($keys));
        foreach ($this->files() as $code => $strings) {
            $this->assertSame([], array_values(array_diff($keys, array_keys($strings))), "missing in lang/{$code}.json (scripts/dev/i18n-keys --missing)");
        }
    }

    public function test_a_translation_keeps_the_placeholders_and_breaks_no_markup(): void
    {
        foreach ($this->files() as $code => $strings) {
            foreach ($strings as $key => $value) {
                preg_match_all('/:[a-z_]+/', $key, $m);
                foreach (array_unique($m[0]) as $placeholder) {
                    // «:count» may be spelled out in a plural form («نسختان»)
                    if ($placeholder !== ':count') {
                        $this->assertStringContainsString($placeholder, $value, "{$code}: {$key}");
                    }
                }
                // a string may sit inside a quoted attribute or a script's quoted text
                $this->assertDoesNotMatchRegularExpression('/[\'"<>&\\\\]/', $value, "{$code}: {$key}");
                $this->assertNotSame('', trim($value), "{$code}: {$key}");
            }
        }
    }

    public function test_arabic_is_written_in_arabic_letters(): void
    {
        foreach ($this->files()['ar'] as $key => $value) {
            // Persian-only letters, the Persian yeh and kaf, and Persian digits
            $this->assertDoesNotMatchRegularExpression('/[پچژگیکۀ۰-۹\x{200C}]/u', $value, $key);
        }
    }

    /** __() prints a value with plural forms whole («{0} …|{1} …»): only a key of trans_choice may have them */
    public function test_plural_forms_are_only_on_counted_keys(): void
    {
        $counted = [];
        foreach ([resource_path('views'), app_path()] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (str_ends_with((string) $file, '.php')) {
                    preg_match_all("/trans_choice\(\s*'((?:[^'\\\\]|\\\\.)*)'/u", file_get_contents((string) $file), $m);
                    $counted = array_merge($counted, $m[1]);
                }
            }
        }
        foreach ($this->files() as $code => $lines) {
            $wrong = array_keys(array_filter($lines, fn ($value, $key) => preg_match('/^\{\d+\}|\|\s*[\[{]\d/u', $value) && ! in_array($key, $counted, true), ARRAY_FILTER_USE_BOTH));
            $this->assertSame([], $wrong, "lang/{$code}.json: plural forms on a key the code prints with __()");
        }
    }

    public function test_counts_take_the_arabic_plural_forms(): void
    {
        app()->setLocale('ar');
        $forms = [];
        foreach ([0, 1, 2, 3, 10, 11, 99, 100, 101, 1234] as $n) {
            $forms[$n] = trans_choice(':count نسخۀ خطی', $n, ['count' => \App\Support\Num::num($n)]);
        }
        $this->assertSame('لا نسخ خطية', $forms[0]);
        $this->assertSame('نسخة خطية واحدة', $forms[1]);
        $this->assertSame('نسختان خطيتان', $forms[2]);
        $this->assertSame('٣ نسخ خطية', $forms[3]);
        $this->assertSame('١٠ نسخ خطية', $forms[10]);
        $this->assertSame('١١ نسخة خطية', $forms[11]);
        $this->assertSame('١٠٠ نسخة خطية', $forms[100]);
        $this->assertSame('١٬٢٣٤ نسخة خطية', $forms[1234]);
        // and Persian has the one form
        $this->assertSame('۲ نسخۀ خطی', trans_choice(':count نسخۀ خطی', 2, ['count' => \App\Support\Num::num(2, 'fa')], 'fa'));
    }

    public function test_the_work_page_is_arabic_under_the_prefix_and_persian_as_before(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $work = Work::create(['primary_title' => 'کتاب ترجمه آزمایشی', 'clean_title' => 'کتاب ترجمه آزمایشی', 'slug' => 'tr-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'composition_year_hijri' => 770, 'incipit_text' => 'الحمد لله']);
        $key = rawurlencode($work->getRouteKey());

        $fa = $this->get('/works/' . $key)->assertOk();
        $fa->assertSee('شناسنامۀ اثر')->assertSee('تاریخ تألیف')->assertSee('فهرست نسخه‌ها')->assertSee('هیچ نسخه‌ای برای این اثر ثبت نشده است.');
        $fa->assertDontSee('بطاقة الأثر')->assertDontSee('تاريخ التأليف');

        $ar = $this->get('/ar/works/' . $key)->assertOk();
        $ar->assertSee('بطاقة الأثر')->assertSee('تاريخ التأليف')->assertSee('قائمة النسخ')->assertSee('لم تُسجَّل أي نسخة لهذا الأثر.');
        $ar->assertSee('الصفحة الرئيسية')->assertSee('تسجيل الدخول');
        $ar->assertDontSee('شناسنامۀ اثر')->assertDontSee('فهرست نسخه‌ها');
        // the data is not translated
        $ar->assertSee('کتاب ترجمه آزمایشی')->assertSee('الحمد لله');
        $ar->assertSee('<title>کتاب ترجمه آزمایشی | فهارس</title>', false);
    }

    public function test_the_manuscript_page_is_arabic_under_the_prefix(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $work = Work::create(['primary_title' => 'کتاب ترجمه آزمایشی', 'clean_title' => 'کتاب ترجمه آزمایشی', 'slug' => 'tr-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $manuscript = \App\Models\Manuscript::create(['work_id' => $work->id, 'library' => 'کتابخانۀ آزمایشی', 'city' => 'قم',
            'shelfmark' => '1234', 'copy_date_text' => '1100', 'copy_date_year' => 1100, 'scribe_name' => 'محمد بن علی', 'folio_count' => 120]);
        $key = rawurlencode($manuscript->getRouteKey());

        $fa = $this->get('/manuscripts/' . $key)->assertOk();
        $fa->assertSee('شناسنامۀ نسخۀ خطی')->assertSee('تاریخ کتابت')->assertDontSee('بطاقة النسخة الخطية');

        $ar = $this->get('/ar/manuscripts/' . $key)->assertOk();
        $ar->assertSee('بطاقة النسخة الخطية')->assertSee('تاريخ النسخ')->assertSee('الناسخ');
        $ar->assertDontSee('شناسنامۀ نسخۀ خطی')->assertDontSee('مشارکت در این صفحه');
        // the data is not translated
        $ar->assertSee('کتابخانۀ آزمایشی')->assertSee('محمد بن علی');
    }

    public function test_the_search_home_and_library_pages_are_arabic_under_the_prefix(): void
    {
        config(['locales.supported.ar.status' => 'public']);

        $this->get('/search')->assertOk()->assertSee('دامنۀ جست‌وجو')->assertDontSee('نطاق البحث');
        $this->get('/ar/search')->assertOk()->assertSee('نطاق البحث')->assertDontSee('دامنۀ جست‌وجو');

        $this->get('/ar')->assertOk()->assertSee('مثال:')->assertDontSee('نمونه:');

        $this->get('/libraries')->assertOk()->assertSee('نام کتابخانه یا مرکز')->assertDontSee('اسم المكتبة أو المركز');
        $this->get('/ar/libraries')->assertOk()->assertSee('اسم المكتبة أو المركز')->assertDontSee('نام کتابخانه یا مرکز');
    }

    public function test_the_statistics_sources_and_journal_pages_are_arabic_under_the_prefix(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        config(['app.posts_public' => true]);
        $pages = ['/insights' => ['نسخه‌ها در گذر سده‌ها', 'النسخ عبر القرون'], '/sources' => ['منابع و مراجع', 'المصادر والمراجع'],
            '/subjects' => ['موضوعات و شاخه‌های دانش', 'الموضوعات وفروع العلم'], '/catalogers' => ['فهرست‌نگاران و کتاب‌شناسان', 'المفهرِسون والببليوغرافيون'],
            '/posts' => ['جریده', 'الجريدة']];
        foreach ($pages as $path => [$persian, $arabic]) {
            $this->get($path)->assertOk()->assertSee('>' . $persian . '</h1>', false)->assertDontSee('>' . $arabic . '</h1>', false);
            $this->get('/ar' . $path)->assertOk()->assertSee('>' . $arabic . '</h1>', false)->assertDontSee('>' . $persian . '</h1>', false);
        }
    }
}
