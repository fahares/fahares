<?php

namespace Tests\Feature;

use App\Models\Source;
use App\Models\SourceVolume;
use App\Support\SourceTerms;
use Tests\TestCase;

/** A source's compiler, publisher, printing and volume titles on a page of another language (step 14.778) */
class SourceTermsTest extends TestCase
{
    private function source(array $values): Source
    {
        return Source::create($values + ['code' => 'stm-' . uniqid(), 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'rank' => 10, 'language' => 'fa']);
    }

    public function test_the_makers_of_a_source_are_shown_in_the_pages_language(): void
    {
        $source = $this->source(['title' => 'فهرست آزمون', 'compiler' => 'احمد منزوی', 'publisher' => 'دانشگاه تهران',
            'edition_label' => 'دوم', 'description' => 'معرفی آزمونی']);

        $this->assertSame('احمد منزوی', $source->shown('compiler'), 'a Persian page shows the value itself');

        app()->setLocale('ar');
        $this->assertSame('أحمد منزوي', $source->shown('compiler'));
        $this->assertSame('جامعة طهران', $source->shown('publisher'));
        $this->assertSame('الثانية', $source->shown('edition_label'), 'a bare ordinal is said of «الطبعة»');
        $this->assertSame('معرفی آزمونی', $source->shown('description'), 'a value with no draft is shown as it is');
        $this->assertSame('احمد منزوی', $source->compiler, 'the stored value is never changed');

        $source->setTranslation('compiler', 'ar', 'أحمد المنزوي');
        $this->assertSame('أحمد المنزوي', $source->shown('compiler'), 'one written in the panel stands above the draft');
        $this->assertSame('أحمد منزوي', $source->draftOf('compiler', 'ar'));
    }

    public function test_an_arabic_source_shows_a_value_with_no_draft_in_arabic_letters(): void
    {
        $source = $this->source(['title' => 'الکتاب', 'compiler' => 'فلان بن حسین الکوفی', 'language' => 'ar']);

        app()->setLocale('ar');
        $this->assertSame('فلان بن حسين الكوفي', $source->shown('compiler'));
    }

    public function test_a_volumes_title_is_the_books_title_and_its_number_in_the_pages_language(): void
    {
        $source = $this->source(['title' => 'فهرست کتابخانه آزمون']);
        $source->setTranslation('title', 'ar', 'فهرس مكتبة الاختبار');
        $titles = [
            'فهرست کتابخانه آزمون - جلد 3' => 'فهرس مكتبة الاختبار - المجلد 3',
            'فهرست کتابخانه آزمون - جلد بیست و هشتم' => 'فهرس مكتبة الاختبار - المجلد الثامن والعشرون',
            'فهرست کتابخانه آزمون - جلد سی و یکم' => 'فهرس مكتبة الاختبار - المجلد الحادي والثلاثون',
            'فهرست کتابخانه آزمون - جلد شصتم' => 'فهرس مكتبة الاختبار - المجلد الستون',
            'فهرست کتابخانه آزمون - جلد شصت و سوم' => 'فهرس مكتبة الاختبار - المجلد الثالث والستون',
            'فهرست کتابخانه آزمون - جلد هفتم: کتب عربی' => 'فهرس مكتبة الاختبار - المجلد السابع: الكتب العربية',
            'فهرست کتابخانه آزمون - جلد دوم: اخبار، بخش ۲' => 'فهرس مكتبة الاختبار - المجلد الثاني: الأخبار، القسم ۲',
            'فهرست کتابخانه آزمون - جلد سوم - بخش دوم (مجلد چهارم): تاریخ فلسفه، طب، ریاضی' => 'فهرس مكتبة الاختبار - المجلد الثالث - القسم الثاني (المجلد الرابع): تاريخ الفلسفة، الطب، الرياضيات',
            'فهرست کتابخانه آزمون - جلد اول: آ - ج' => 'فهرس مكتبة الاختبار - المجلد الأول: آ - ج',
            'فهرست کتابخانه آزمون - دفتر دوم' => 'فهرس مكتبة الاختبار - الدفتر الثاني',
            'فهرست کتابخانه‌ آزمون - 12' => 'فهرس مكتبة الاختبار - 12',
            'فهرست کتابخانه آزمون' => 'فهرس مكتبة الاختبار',
            // what the rules cannot read stays whole, never half translated
            'فهرست کتابخانه آزمون - جلد سوم: چیزی ناشناخته' => 'فهرست کتابخانه آزمون - جلد سوم: چیزی ناشناخته',
            'فهرست کتابخانه آزمون - جلد سوم مکرر' => 'فهرست کتابخانه آزمون - جلد سوم مکرر',
            'کتابی دیگر - جلد 2' => 'کتابی دیگر - جلد 2',
        ];

        foreach ($titles as $title => $arabic) {
            $volume = new SourceVolume(['title' => $title]);
            $volume->setRelation('source', $source);
            $this->assertSame($title, $volume->shown_title, 'a Persian page shows the title itself');
            app()->setLocale('ar');
            $this->assertSame($arabic, $volume->shown_title);
            app()->setLocale('fa');
        }
    }

    public function test_a_source_with_no_translation_keeps_its_own_title_before_the_number(): void
    {
        $arabic = $this->source(['title' => 'الوافی بالوفیات', 'language' => 'ar']);
        $persian = $this->source(['title' => 'فهرست بی‌ترجمه']);

        app()->setLocale('ar');
        $this->assertSame('الوافي بالوفيات - المجلد 4', SourceTerms::volumeTitle('الوافی بالوفیات - جلد 4', $arabic));
        $this->assertSame('الوافي بالوفيات - الجزء الثاني', SourceTerms::volumeTitle('الوافی بالوفیات - الجزء الثانی', $arabic));
        $this->assertSame('فهرست بی‌ترجمه - المجلد 4', SourceTerms::volumeTitle('فهرست بی‌ترجمه - جلد 4', $persian));
    }

    public function test_a_volumes_printing_is_its_own_or_its_sources(): void
    {
        $source = $this->source(['title' => 'فهرست آزمون', 'edition_label' => 'اول']);
        $own = new SourceVolume(['title' => 'فهرست آزمون - جلد 1', 'edition_label' => 'دوم']);
        $own->setRelation('source', $source);
        $bare = new SourceVolume(['title' => 'فهرست آزمون - جلد 2']);
        $bare->setRelation('source', $source);

        app()->setLocale('ar');
        $this->assertSame('الثانية', $own->shown_edition_label);
        $this->assertSame('الأولى', $bare->shown_edition_label);
    }

    public function test_a_part_of_a_volume_and_the_year_of_a_printing_are_shown_in_the_pages_language(): void
    {
        $part = new \App\Models\CatalogVolumePart(['title' => 'کتابخانه مجتبی مینوی']);
        $unknown = new \App\Models\CatalogVolumePart(['title' => 'کتابخانه‌ای ناشناخته']);

        $this->assertSame('کتابخانه مجتبی مینوی', $part->shown_title);
        $this->assertSame('۱۴۰۳ ق', SourceTerms::year('۱۴۰۳ ق'));

        app()->setLocale('ar');
        $this->assertSame('مكتبة مجتبى مينوي', $part->shown_title);
        $this->assertSame('کتابخانه‌ای ناشناخته', $unknown->shown_title);
        $this->assertSame('۱۴۰۳ هـ', SourceTerms::year('۱۴۰۳ ق'));
        $this->assertSame('1354-1375 هـ', SourceTerms::year('1354-1375 ق'));
        $this->assertSame('خريف ۱۳۸۸', SourceTerms::year('پاییز ۱۳۸۸'));
        $this->assertSame('د.ت', SourceTerms::year('بی‌تا'));
        $this->assertSame('۱۹۸۲ م', SourceTerms::year('۱۹۸۲ م'));
        $this->assertSame('۱۳۹۰', SourceTerms::year('۱۳۹۰'));
    }

    public function test_the_terms_file_has_no_empty_value(): void
    {
        $terms = require lang_path('ar/source-terms.php');
        $this->assertSame(['compiler', 'publisher', 'edition_label', 'volume', 'volume_head', 'part'], array_keys($terms));
        foreach ($terms as $group => $rows) {
            foreach ($rows as $persian => $arabic) {
                $this->assertNotSame('', trim($arabic), "{$group}: «{$persian}» has an Arabic value");
                $this->assertDoesNotMatchRegularExpression('/[کی]\b|ک/u', $group === 'volume' ? '' : $arabic, "{$group}: «{$persian}» is in Arabic letters");
            }
        }
    }

    public function test_the_source_page_shows_them_in_arabic(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $source = $this->source(['title' => 'فهرست آزمون صفحه', 'compiler' => 'احمد منزوی', 'publisher' => 'دانشگاه تهران', 'edition_label' => 'دوم']);
        $source->setTranslation('title', 'ar', 'فهرس صفحة الاختبار');
        foreach ([1, 2] as $n) {
            SourceVolume::create(['source_id' => $source->id, 'volume_number' => $n, 'title' => "فهرست آزمون صفحه - جلد {$n}"]);
        }

        $this->get('/ar/sources/' . $source->code)->assertOk()
            ->assertSee('أحمد منزوي')->assertSee('جامعة طهران')->assertSee('الثانية')
            // the stored values are still in the page, in the suggestion forms a correction is written against
            ->assertSee('فهرس صفحة الاختبار - المجلد ' . \App\Support\Num::digits('2'));
        $this->get('/fa/sources/' . $source->code)->assertOk()->assertSee('احمد منزوی')->assertSee('فهرست آزمون صفحه - جلد ۲');
    }
}
