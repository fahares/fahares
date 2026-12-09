<?php

namespace Tests\Feature;

use App\Support\Fa;
use App\Support\Jalali;
use App\Support\LocalDate;
use App\Support\Num;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** Step 14.557: numbers and the site's own dates in the digits and calendar of the page's language. */
class LocaleFormatsTest extends TestCase
{
    public function test_persian_is_what_fa_and_jalali_give(): void
    {
        $date = Carbon::parse('2026-12-09 14:05:00', 'UTC');
        foreach (['12,345 و ٣٤٥ و ۶۷', 'ج 3، ص 45', '', null, 1405] as $text) {
            $this->assertSame(Fa::digits($text), Num::digits($text));
        }
        foreach ([0, 7, 1234, 71516, 1234567, 12.6, null] as $n) {
            $this->assertSame(Fa::num($n), Num::num($n));
        }
        foreach ([0, 9999, 10000, 71516] as $n) {
            $this->assertSame(Fa::approx($n), Num::approx($n));
        }
        foreach (array_keys(Jalali::FORMATS) as $format) {
            $this->assertSame(Jalali::format($date, $format), LocalDate::format($date, $format));
        }
        $this->assertSame(Jalali::ago($date), LocalDate::ago($date));
        $this->assertSame('', LocalDate::format(null));
        $this->assertSame('<i>۱۸ آذر ۱۴۰۵</i>', Blade::render("<i>@jdate(\$day, 'long')</i>", ['day' => $date]));
    }

    public function test_arabic_has_its_own_digits_and_the_gregorian_calendar(): void
    {
        app()->setLocale('ar');
        $this->assertSame('١٢٬٣٤٥', Num::num(12345));
        $this->assertSame('ج ٣، ص ٤٥ و ٦٧', Num::digits('ج 3، ص ۴۵ و ٦٧'));
        $this->assertSame('٩٬٩٩٩', Num::approx(9999));
        $this->assertSame('٧١ ألف', Num::approx(71516));

        $date = Carbon::parse('2026-12-09 14:05:00', 'UTC');
        $this->assertSame('٢٠٢٦/١٢/٠٩', LocalDate::format($date));
        // Tehran time, as in Persian
        $this->assertSame('٢٠٢٦/١٢/٠٩، ١٧:٣٥', LocalDate::format($date, 'datetime'));
        $long = LocalDate::format($date, 'long');
        $this->assertMatchesRegularExpression('/^٩ \p{Arabic}+ ٢٠٢٦$/u', $long);
        $this->assertSame('<i>' . $long . '</i>', Blade::render("<i>@jdate(\$day, 'long')</i>", ['day' => $date]));
        $this->assertSame('', LocalDate::format(null));
        $this->assertSame('', LocalDate::ago(null));
        $ago = LocalDate::ago(Carbon::now()->subHours(3));
        $this->assertDoesNotMatchRegularExpression('/[0-9۰-۹]|پیش/u', $ago);
        $this->assertStringContainsString('٣', $ago);
    }

    public function test_a_language_can_be_named_whatever_the_page_is(): void
    {
        $this->assertSame('١٢٬٣٤٥', Num::num(12345, 'ar'));
        $this->assertSame('۱۲٬۳۴۵', Num::num(12345));
        app()->setLocale('ar');
        $this->assertSame('۱۲٬۳۴۵', Num::num(12345, 'fa'));
        // Fa does not follow the page: keys and stored text are made with it
        $this->assertSame('۱۲٬۳۴۵', Fa::num(12345));
        $this->assertSame('۲۰۹۰/۲', Fa::digits('2090/2'));
    }

    /** The public templates show numbers through Num; Fa in one of them would stay Persian on an Arabic page. */
    public function test_public_templates_do_not_use_fa_or_jalali(): void
    {
        $left = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'))) as $file) {
            $path = str_replace(resource_path('views') . '/', '', (string) $file);
            if (! str_ends_with($path, '.blade.php') || preg_match('#^(admin/|components/admin/|vendor/|layouts/admin\.)#', $path)) {
                continue;
            }
            if (preg_match('/\b(Fa|Jalali)::(digits|num|approx|format|ago)\(/', file_get_contents((string) $file))) {
                $left[] = $path;
            }
        }
        $this->assertSame([], $left);
    }
}
