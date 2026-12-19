<?php

namespace Tests\Unit;

use App\Support\ArabicSpelling;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArabicSpellingTest extends TestCase
{
    #[DataProvider('titles')]
    public function test_an_arabic_page_spells_a_title_with_arabic_letters(string $title, string $shown): void
    {
        $this->assertSame($shown, ArabicSpelling::shown($title, 'ar'));
    }

    public static function titles(): array
    {
        return [
            ['الکافی', 'الكافي'],
            ['الروضة البهية فی شرح اللمعة الدمشقية', 'الروضة البهية في شرح اللمعة الدمشقية'],
            ['ارشاد الاذهان الی احکام الایمان', 'ارشاد الاذهان الى احكام الايمان'],
            ['مسند ابی یعلی', 'مسند ابي يعلى'],
            ['الرد علی الصوفیة', 'الرد على الصوفية'],
            ['المسائل الکبری', 'المسائل الكبرى'],
            ['دیوان حافظ', 'ديوان حافظ'],
            // a Persian title stays as it is
            ['گلستان سعدی', 'گلستان سعدی'],
            ['نسخه‌های خطی', 'نسخه‌های خطی'],
            ['القرآن', 'القرآن'],
        ];
    }

    public function test_a_persian_page_shows_the_title_as_it_is(): void
    {
        $this->assertSame('الکافی', ArabicSpelling::shown('الکافی', 'fa'));
        $this->assertNull(ArabicSpelling::shown(null, 'ar'));
    }
}
