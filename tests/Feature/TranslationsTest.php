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
    private const DYNAMIC = ['ص', 'ستون', 'فهارس', 'مهر', 'وقف', 'تملک', 'پدیدآور متن اصلی'];

    /** @return array<int, string> the Persian-text keys of __('…'), trans_choice('…') and @lang('…') in the code */
    private function keys(): array
    {
        $keys = self::DYNAMIC;
        foreach ([resource_path('views'), app_path(), config_path()] as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root)) as $file) {
                if (! str_ends_with((string) $file, '.php')) {
                    continue;
                }
                $source = file_get_contents((string) $file);
                preg_match_all("/(?:__|trans_choice|@lang)\(\s*'((?:[^'\\\\]|\\\\.)*)'/u", $source, $m);
                // one of two keys by a condition: __($many ? 'جلدهای :numbers' : 'جلد :numbers', …)
                preg_match_all("/(?:__|trans_choice)\(\s*(?!')[^?\n}]*?\?\s*'((?:[^'\\\\]|\\\\.)*)'\s*:\s*'((?:[^'\\\\]|\\\\.)*)'/u", $source, $two);
                foreach (array_merge($m[1], $two[1], $two[2], self::marked($source)) as $key) {
                    if (preg_match('/[\x{0600}-\x{06FF}]/u', $key)) {
                        $keys[] = str_replace("\\'", "'", $key);
                    }
                }
            }
        }

        // the scripts' keys, t('…') in resources/js (step 14.622)
        foreach (\App\Support\JsStrings::keys() as $key) {
            if (preg_match('/[\x{0600}-\x{06FF}]/u', $key)) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * The quoted strings of each statement under an «@i18n» comment: labels kept as data (a constant, a config array) and put
     * through __() where they are printed. «@i18n label, note» takes only the values of those array keys.
     *
     * @return array<int, string>
     */
    private static function marked(string $source): array
    {
        $found = [];
        preg_match_all('/@i18n\b([^\n*]*)/', $source, $marks, PREG_OFFSET_CAPTURE);
        foreach ($marks[0] as $n => [$mark, $at]) {
            $names = array_values(array_filter(preg_split('/[\s,]+/', trim($marks[1][$n][0])), fn ($name) => preg_match('/^[a-z_]+$/', $name)));
            $lineStart = strrpos(substr($source, 0, $at), "\n");
            $line = trim(substr($source, $lineStart === false ? 0 : $lineStart + 1, $at - ($lineStart === false ? 0 : $lineStart + 1)));
            $end = $at + strlen($mark);
            $start = str_starts_with($line, '*') || str_starts_with($line, '/*') ? strpos($source, '*/', $end) + 2 : strpos($source, "\n", $end) + 1;
            $depth = 0;
            $quote = null;
            for ($i = $start, $length = strlen($source); $i < $length; $i++) {
                $c = $source[$i];
                if ($quote !== null) {
                    if ($c === '\\') {
                        $i++;
                    } elseif ($c === $quote) {
                        $quote = null;
                    }
                } elseif ($c === "'" || $c === '"') {
                    $quote = $c;
                } elseif (substr($source, $i, 2) === '//' || substr($source, $i, 2) === '/*') {
                    // a comment may hold an apostrophe: blank it out
                    $end = $source[$i + 1] === '/' ? strpos($source, "\n", $i) : strpos($source, '*/', $i) + 2;
                    $source = substr($source, 0, $i) . str_repeat(' ', $end - $i) . substr($source, $end);
                    $i = $end - 1;
                } elseif ($c === '[' || $c === '(') {
                    $depth++;
                } elseif ($c === ']' || $c === ')') {
                    if (--$depth < 0) {
                        break;
                    }
                } elseif (($c === ';' || $c === ',') && $depth === 0 && trim(substr($source, $start, $i - $start)) !== '') {
                    break;
                }
            }
            $statement = substr($source, $start, $i - $start);
            $names
                ? preg_match_all("/'(?:" . implode('|', $names) . ")'\s*=>\s*'((?:[^'\\\\]|\\\\.)*)'/u", $statement, $m)
                : preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/u", $statement, $m);
            $found = array_merge($found, $m[1]);
        }

        return $found;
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
        foreach ([resource_path('views'), app_path(), config_path()] as $root) {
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
            'volume_number' => 1, 'page_start' => 1, 'composition_year_hijri' => 770, 'incipit_text' => 'الحمد لله', 'language_summary' => 'فارسی']);
        $key = rawurlencode($work->getRouteKey());

        $fa = $this->get('/fa/works/' . $key)->assertOk();
        $fa->assertSee('شناسنامۀ اثر')->assertSee('تاریخ تألیف')->assertSee('فهرست نسخه‌ها')->assertSee('هیچ نسخه‌ای برای این اثر ثبت نشده است.');
        $fa->assertDontSee('بطاقة الأثر')->assertDontSee('تاريخ التأليف');

        $ar = $this->get('/ar/works/' . $key)->assertOk();
        $ar->assertSee('بطاقة الأثر')->assertSee('تاريخ التأليف')->assertSee('قائمة النسخ')->assertSee('لم تُسجَّل أي نسخة لهذا الأثر.');
        $ar->assertSee('الصفحة الرئيسية')->assertSee('تسجيل الدخول');
        $ar->assertDontSee('شناسنامۀ اثر')->assertDontSee('فهرست نسخه‌ها');
        // the data is not translated, and a Persian work's title keeps its letters (step 14.738)
        $ar->assertSee('کتاب ترجمه آزمایشی')->assertSee('الحمد لله');
        $ar->assertSee('<title>کتاب ترجمه آزمایشی | فهارس</title>', false);

        // an Arabic work's title is shown with Arabic letters, and is the same title in Persian
        $arabic = Work::create(['primary_title' => 'الکافی فی الاصول', 'clean_title' => 'الکافی فی الاصول', 'slug' => 'tr-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'language_summary' => 'عربی']);
        $key = rawurlencode($arabic->getRouteKey());
        // (the title itself stays in the page's data: the suggestion form, the JSON-LD)
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('<title>الكافي في الاصول | فهارس</title>', false);
        $this->get('/fa/works/' . $key)->assertOk()->assertSee('الکافی فی الاصول')->assertDontSee('الكافي في الاصول');
    }

    public function test_the_manuscript_page_is_arabic_under_the_prefix(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $work = Work::create(['primary_title' => 'کتاب ترجمه آزمایشی', 'clean_title' => 'کتاب ترجمه آزمایشی', 'slug' => 'tr-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1]);
        $manuscript = \App\Models\Manuscript::create(['work_id' => $work->id, 'library' => 'کتابخانۀ آزمایشی', 'city' => 'قم',
            'shelfmark' => '1234', 'copy_date_text' => '1100', 'copy_date_year' => 1100, 'scribe_name' => 'محمد بن علی', 'folio_count' => 120]);
        $key = rawurlencode($manuscript->getRouteKey());

        $fa = $this->get('/fa/manuscripts/' . $key)->assertOk();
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

        $this->get('/fa/search')->assertOk()->assertSee('دامنۀ جست‌وجو')->assertDontSee('نطاق البحث');
        $this->get('/ar/search')->assertOk()->assertSee('نطاق البحث')->assertDontSee('دامنۀ جست‌وجو');

        $this->get('/ar')->assertOk()->assertSee('مثال:')->assertDontSee('نمونه:');

        $this->get('/fa/libraries')->assertOk()->assertSee('نام کتابخانه یا مرکز')->assertDontSee('اسم المكتبة أو المركز');
        $this->get('/ar/libraries')->assertOk()->assertSee('اسم المكتبة أو المركز')->assertDontSee('نام کتابخانه یا مرکز');
    }

    /** Step 14.602: a language may have its own interface font, loaded and put before the site's on its pages only */
    public function test_an_arabic_page_has_the_arabic_interface_font(): void
    {
        config(['locales.supported.ar.status' => 'public']);

        $this->get('/ar/libraries')->assertOk()
            ->assertSee('&family=Noto+Sans+Arabic:wght@300..900&family=Vazirmatn', false)
            ->assertSee('style="--font-sans: \'Noto Sans Arabic\', \'Vazirmatn\'', false);
        $this->get('/fa/libraries')->assertOk()->assertDontSee('Noto+Sans+Arabic', false)->assertDontSee('--font-sans:', false)
            ->assertSee('family=Noto+Naskh+Arabic:wght@500;700&family=Vazirmatn', false);
    }

    /** Step 14.604: a text in a language the page's readers are not taken to read carries it, and its heading says so */
    public function test_data_of_another_language_carries_its_language(): void
    {
        config(['locales.supported.ar.status' => 'public']);

        $this->assertSame('', \App\Support\DataLang::attr('fa'));
        $this->assertSame(' lang="ar"', \App\Support\DataLang::attr('ar'));
        $this->assertNull(\App\Support\DataLang::label('ar'), 'a Persian reader reads Arabic without a note');

        app()->setLocale('ar');
        $this->assertSame(' lang="fa"', \App\Support\DataLang::attr('fa'));
        $this->assertSame('', \App\Support\DataLang::attr('ar'));
        $this->assertSame('النص بالفارسية', \App\Support\DataLang::label('fa'));
        $this->assertNull(\App\Support\DataLang::label('en'));
        $this->assertNull(\App\Support\DataLang::label(null));
        app()->setLocale('fa');

        $work = \App\Models\Work::create(['primary_title' => 'اثر آزمون زبان داده', 'clean_title' => 'اثر آزمون زبان داده', 'slug' => 'dl-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'description' => 'رساله‌ای است در آداب کتابت.']);
        $key = rawurlencode($work->getRouteKey());
        $this->get('/fa/works/' . $key)->assertOk()->assertSee('رساله‌ای است در آداب کتابت.')
            ->assertDontSee('data-text-language', false)->assertDontSee('max-w-[72ch]" lang=', false);
        $this->get('/ar/works/' . $key)->assertOk()->assertSee('max-w-[72ch]" lang="fa">', false)
            ->assertSee('data-text-language>النص بالفارسية</span>', false);

        $source = \App\Models\Source::create(['code' => 'lang-test', 'kind' => \App\Models\Source::KIND_LIBRARY_CATALOGUE, 'title' => 'فهرس الاختبار', 'language' => 'ar']);
        // a record of another catalogue has no Fankha entry: its entry there says the language
        $work->sourceEntries()->delete();
        $work->sourceEntries()->create(['source_id' => $source->id, 'role' => 'entry', 'origin' => 'catalogue']);
        $this->assertSame('ar', $work->fresh()->sources()->language());
        $this->get('/ar/works/' . $key)->assertOk()->assertDontSee('data-text-language', false)->assertDontSee('max-w-[72ch]" lang=', false);
        $this->get('/fa/works/' . $key)->assertOk()->assertSee('max-w-[72ch]" lang="ar">', false)->assertDontSee('data-text-language', false);
    }

    /** Step 14.622: the scripts get their text and digits in the page's language; the Persian page gets no table */
    public function test_the_scripts_get_their_text_in_the_pages_language(): void
    {
        config(['locales.supported.ar.status' => 'public']);

        $keys = \App\Support\JsStrings::keys();
        $this->assertContains('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.', $keys);
        $this->assertSame('fa-IR', \App\Support\JsStrings::locale('fa'));
        $this->assertSame('ar-EG', \App\Support\JsStrings::locale('ar'));
        $this->assertNull(\App\Support\JsStrings::table());

        $this->get('/fa/libraries')->assertOk()->assertDontSee('faharesI18n', false);
        $page = $this->get('/ar/libraries')->assertOk()->assertSee('window.faharesI18n = {"locale":"ar-EG","t":{', false);
        $page->assertSee(json_encode('ارتباط با سرور برقرار نشد. لطفاً دوباره تلاش کنید.', JSON_UNESCAPED_UNICODE) . ':', false);
    }

    public function test_the_statistics_sources_and_journal_pages_are_arabic_under_the_prefix(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        config(['app.posts_public' => true]);
        $pages = ['/insights' => ['نسخه‌ها در گذر سده‌ها', 'النسخ عبر القرون'], '/sources' => ['منابع و مراجع', 'المصادر والمراجع'],
            '/subjects' => ['موضوعات و شاخه‌های دانش', 'الموضوعات وفروع العلم'], '/catalogers' => ['فهرست‌نگاران و کتاب‌شناسان', 'المفهرِسون والببليوغرافيون'],
            '/posts' => ['جریده', 'الجريدة']];
        foreach ($pages as $path => [$persian, $arabic]) {
            $this->get('/fa' . $path)->assertOk()->assertSee('>' . $persian . '</h1>', false)->assertDontSee('>' . $arabic . '</h1>', false);
            $this->get('/ar' . $path)->assertOk()->assertSee('>' . $arabic . '</h1>', false)->assertDontSee('>' . $persian . '</h1>', false);
        }
    }

    /**
     * Step 14.653: a joined preposition (لـ، بـ، كـ) stands only before a number. Before a name it prints «لـالشريف» where
     * Arabic writes «للشريف», so a sentence with a name takes a word of its own («تأليف :author», «عند :first»).
     */
    public function test_arabic_joins_a_preposition_only_to_a_number(): void
    {
        $numbers = ['n', 'count', 'total', 'people', 'works', 'copies', 'names'];
        $bad = [];
        foreach (json_decode(file_get_contents(lang_path('ar.json')), true) as $key => $value) {
            preg_match_all('/(?<![\x{0600}-\x{06FF}])(?:ال|[لبك])ـ:([a-z_]+)/u', $value, $m);
            foreach ($m[1] as $name) {
                if (! in_array($name, $numbers, true)) {
                    $bad[] = "{$key} → :{$name}";
                }
            }
        }

        $this->assertSame([], $bad, 'A joined preposition before a placeholder that is not a number');
    }
}
