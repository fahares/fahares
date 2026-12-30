<?php

namespace Tests\Feature;

use App\Support\CopyTerms;
use Tests\TestCase;

/** The short fields of a copy on an Arabic page (step 14.883) */
class CopyTermsTest extends TestCase
{
    public function test_a_phrase_of_known_words_is_shown_in_arabic(): void
    {
        $this->assertSame('تيماج بنّي', CopyTerms::shown('تیماج قهوه‌ای', 'binding', 'ar'));
        $this->assertSame('تيماج بنّي', CopyTerms::shown('تیماج قهوه ای', 'binding', 'ar'));
        $this->assertSame('الخميس 14 صفر 1131هـ', CopyTerms::shown('پنج‌شنبه 14 صفر 1131ق', 'copy_date', 'ar'));
        $this->assertSame('الثلاثاء 3 جمادى الأولى 1050هـ', CopyTerms::shown('سه شنبه 3 جمادی الاول 1050ق', 'copy_date', 'ar'));
        $this->assertSame('النصف الثاني من القرن 11', CopyTerms::shown('نیمه دوم قرن 11', 'copy_date', 'ar'));
        $this->assertSame('منتصف رمضان 627هـ', CopyTerms::shown('نیمه رمضان 627ق', 'copy_date', 'ar'));
        $this->assertSame('15 سطراً', CopyTerms::shown('15 سطر', 'lines', 'ar'));
    }

    /** Step 14.922: a phrase's own wording stands above its words, and «و» joins the word after it */
    public function test_a_phrase_has_its_own_wording_and_a_joined_conjunction(): void
    {
        $this->assertSame('نوع من الترمة', CopyTerms::shown('نوعی ترمه', 'paper', 'ar'));
        $this->assertSame('القرن 12 احتمالاً', CopyTerms::shown('محتملاً قرن 12', 'copy_date', 'ar'));
        $this->assertSame('مقوّى بكعب تيماج أسود', CopyTerms::shown('مقوایی عطف تیماج مشکی', 'binding', 'ar'));
        $this->assertSame('تيماج أسود وأحمر', CopyTerms::shown('تیماج مشکی و قرمز', 'binding', 'ar'));
        $this->assertSame('أواخر القرن 11 وأوائل القرن 12', CopyTerms::shown('اواخر قرن 11 و اوایل قرن 12', 'copy_date', 'ar'));
        // a number is not joined
        $this->assertSame('القرن 10 و 11', CopyTerms::shown('قرن 10 و 11', 'copy_date', 'ar'));
    }

    public function test_one_unknown_word_leaves_the_phrase_as_written(): void
    {
        $phrase = 'تیماج سبز ضربی با ضرب «محمد باقر»';
        $this->assertSame($phrase, CopyTerms::shown($phrase, 'binding', 'ar'));
        $this->assertFalse(CopyTerms::reads($phrase, 'binding', 'ar'));
        $this->assertTrue(CopyTerms::reads('تیماج', 'binding', 'ar'));
    }

    public function test_a_persian_page_and_an_empty_value_are_untouched(): void
    {
        $this->assertSame('تیماج قهوه‌ای', CopyTerms::shown('تیماج قهوه‌ای', 'binding', 'fa'));
        $this->assertNull(CopyTerms::shown(null, 'binding', 'ar'));
        $this->assertSame('نجف اشرف', CopyTerms::place('نجف اشرف', 'fa'));
    }

    public function test_a_word_is_read_by_its_own_field(): void
    {
        // «ق» is the Hijri year in a date and nothing in a binding
        $this->assertSame('1241هـ', CopyTerms::shown('1241ق', 'copy_date', 'ar'));
        $this->assertSame('1241ق', CopyTerms::shown('1241ق', 'binding', 'ar'));
    }

    public function test_a_place_is_read_part_by_part(): void
    {
        $this->assertSame('النجف الأشرف', CopyTerms::place('نجف اشرف', 'ar'));
        $this->assertSame('القاهرة، مصر (؟)', CopyTerms::place('قاهره، مصر (؟)', 'ar'));
        $this->assertSame('يزد مدرسة شفيعيه', CopyTerms::place('یزد مدرسه شفیعیه', 'ar'));
        // a name with a Persian letter keeps its letters
        $this->assertSame('لنگر شهباز', CopyTerms::place('لنگر شهباز', 'ar'));
    }

    public function test_a_leaf_side_is_shown_in_arabic_letters(): void
    {
        $this->assertSame('88ب–97أ', CopyTerms::folio('88پ–97ر', 'ar'));
        $this->assertSame('۸۸ب', CopyTerms::folio('۸۸پ', 'ar'));
        $this->assertSame('88پ–97ر', CopyTerms::folio('88پ–97ر', 'fa'));
        $this->assertSame('12', CopyTerms::folio('12', 'ar'));
    }

    public function test_no_term_holds_a_persian_letter(): void
    {
        foreach (require lang_path('ar/copy-terms.php') as $field => $words) {
            $this->assertContains($field, CopyTerms::FIELDS);
            foreach ($words as $word => $term) {
                $this->assertDoesNotMatchRegularExpression('/[کیپچژگ\x{200C}]/u', $term, "$field: $word");
            }
        }
    }
}
