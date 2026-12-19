<?php

namespace Tests\Feature;

use App\Models\Source;
use Tests\TestCase;

/** The sources' titles on a page of another language (step 14.740, backlog item 138) */
class SourceTitleTranslationTest extends TestCase
{
    private function source(array $values): Source
    {
        return Source::create($values + ['code' => 'stt-' . uniqid(), 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 20]);
    }

    public function test_a_persian_title_stays_and_its_translation_stands_beside_it(): void
    {
        $source = $this->source(['title' => 'فهرست کتاب‌های آزمون', 'short_name' => 'آزمون‌نامه', 'language' => 'fa']);

        $this->assertSame('فهرست کتاب‌های آزمون', $source->shown_title);
        $this->assertNull($source->title_translation, 'a Persian page has no translation beside the title');

        app()->setLocale('ar');
        $this->assertSame('فهرست کتاب‌های آزمون', $source->shown_title);
        $this->assertNull($source->title_translation);
        $this->assertSame('آزمون‌نامه', $source->shown_name);

        $source->setTranslation('title', 'ar', 'فهرس كتب الاختبار');
        $source->setTranslation('short_name', 'ar', 'كتاب الاختبار');
        $this->assertSame('فهرست کتاب‌های آزمون', $source->shown_title, 'the title is never replaced');
        $this->assertSame('فهرس كتب الاختبار', $source->title_translation);
        $this->assertSame('كتاب الاختبار', $source->shown_name, 'the short name is the site\'s label and is shown translated');
    }

    public function test_an_arabic_source_is_shown_with_arabic_letters_and_has_no_translation_beside_it(): void
    {
        $source = $this->source(['title' => 'المستدرک علی الصحیحین', 'short_name' => 'المستدرک', 'language' => 'ar']);
        $bare = $this->source(['title' => 'الوافی بالوفیات', 'language' => 'ar']);

        $this->assertSame('المستدرک علی الصحیحین', $source->shown_title);
        $this->assertSame('المستدرک', $source->shown_name);

        app()->setLocale('ar');
        $this->assertSame('المستدرك على الصحيحين', $source->shown_title);
        $this->assertSame('المستدرك', $source->shown_name);
        $this->assertNull($source->title_translation);
        $this->assertSame('الوافي بالوفيات', $bare->shown_name, 'without a short name, the title as it is shown');
        $this->assertSame('المستدرك', $source->draftOf('short_name', 'ar'));
    }

    public function test_the_drafts_file_names_sources_by_code(): void
    {
        $drafts = Source::drafts('ar');
        $this->assertNotEmpty($drafts);
        foreach ($drafts as $code => $row) {
            $this->assertSame([], array_diff(array_keys($row), Source::TRANSLATABLE), "the row of {$code} has only the fields shown in another language");
            $this->assertNotContains('', array_map('trim', $row), "the row of {$code} has no empty value");
        }
        $fankha = new Source(['code' => 'fankha', 'title' => 'فهرستگان نسخه‌های خطی ایران (فنخا)', 'short_name' => 'فنخا', 'language' => 'fa']);
        app()->setLocale('ar');
        $this->assertSame($drafts['fankha']['title'], $fankha->title_translation);
        $this->assertSame([], Source::drafts('fa'));
    }

    public function test_the_source_page_shows_the_translation_under_the_title(): void
    {
        config(['locales.supported.ar.status' => 'public']);
        $source = $this->source(['title' => 'فهرست کتاب‌های آزمون', 'language' => 'fa']);
        $source->setTranslation('title', 'ar', 'فهرس كتب الاختبار');

        $this->get('/ar/sources/' . $source->code)->assertOk()
            ->assertSee('فهرست کتاب‌های آزمون')->assertSee('data-source-translation', false)->assertSee('فهرس كتب الاختبار');
        $this->get('/fa/sources/' . $source->code)->assertOk()
            ->assertSee('فهرست کتاب‌های آزمون')->assertDontSee('data-source-translation', false)->assertDontSee('فهرس كتب الاختبار');
    }

    /** Step 14.747: a record's reference names the source as the page shows it; what is stored keeps sourceName() */
    public function test_an_entry_names_its_source_in_the_pages_language(): void
    {
        $source = $this->source(['title' => 'الذریعة الی تصانیف الشیعة', 'short_name' => 'الذریعة', 'language' => 'ar']);
        $entry = new \App\Models\SourceEntry(['source_id' => $source->id]);
        $entry->setRelation('source', $source);

        $this->assertSame('الذریعة', $entry->shownSourceName());
        app()->setLocale('ar');
        $this->assertSame('الذريعة', $entry->shownSourceName());
        $this->assertSame('الذریعة', $entry->sourceName());
    }
}
