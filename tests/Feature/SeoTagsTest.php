<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Step 14.539: the record pages' titles, meta descriptions, schema.org data and headings. */
class SeoTagsTest extends TestCase
{
    private Library $library;

    private Person $author;

    private Work $work;

    private Manuscript $copy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = Library::create(['name' => 'کتابخانۀ سئو آزمایشی', 'city' => 'قم', 'country' => 'ایران', 'slug' => 'seo-lib-'.uniqid(),
            'description' => 'کتابخانه‌ای برای آزمون.']);
        $this->author = Person::create(['name' => 'مؤلف سئو آزمایشی', 'normalized_name' => 'مؤلف سئو آزمایشی', 'slug' => 'seo-'.uniqid(),
            'death_year_hijri' => 736, 'death_year_gregorian' => 1336, 'bio_notes' => "عارف و نویسنده.\nزادۀ سمنان.", 'aliases' => ['سمنانی آزمایشی']]);
        $this->work = Work::create(['primary_title' => 'کتاب سئو آزمایشی', 'clean_title' => 'کتاب سئو آزمایشی', 'slug' => 'seo-'.uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'composition_year_hijri' => 770, 'composition_date_raw' => '770ق',
            'description' => 'معرفی این کتاب در <b>سه</b> مقاله.', 'alternative_titles' => [['title' => 'عنوان دیگر آزمایشی']]]);
        DB::table('work_people')->insert(['work_id' => $this->work->id, 'person_id' => $this->author->id, 'role' => 'author', 'position' => 0]);
        DB::table('works')->where('id', $this->work->id)->update(['author_id' => $this->author->id]);
        $this->copy = Manuscript::create(['work_id' => $this->work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $this->library->id, 'library' => $this->library->name, 'city' => 'قم', 'shelfmark' => '2090/2',
            'scribe_name' => 'کاتب آزمایشی', 'copy_date_hijri_year' => 1087, 'folios' => 120, 'raw_text' => '1. قم']);
        DB::table('works')->where('id', $this->work->id)->update(['manuscripts_count' => 1]);
        $this->work->refresh();
    }

    /** @return array<int, array> the page's schema.org blocks */
    private function schemas(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return array_map(fn ($json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $m[1]);
    }

    private function ofType(array $schemas, string $type): array
    {
        foreach ($schemas as $schema) {
            if (($schema['@type'] ?? null) === $type) {
                return $schema;
            }
        }
        $this->fail("No {$type} block");
    }

    private function meta(string $html, string $name): string
    {
        $this->assertMatchesRegularExpression('#<meta (?:name|property)="'.preg_quote($name, '#').'" content="([^"]*)"#u', $html);
        preg_match('#<meta (?:name|property)="'.preg_quote($name, '#').'" content="([^"]*)"#u', $html, $m);

        return html_entity_decode($m[1]);
    }

    private function assertHeadings(string $html, int $h1 = 1): void
    {
        $this->assertSame($h1, preg_match_all('#<h1[\s>]#', $html), 'one h1');
        $this->assertSame(0, preg_match_all('#<h([1-6])[^>]*>\s*</h\1>#', $html), 'no empty heading');
        foreach (['ورود به فهارس', 'دسترسی سریع', 'امکانات پژوهشی', 'گزارش اشکال یا پیشنهاد', 'تصویر این صفحه در دسترس نیست', 'هوشواره'] as $text) {
            $this->assertDoesNotMatchRegularExpression('#<h[1-6][^>]*>[^<]*'.$text.'#u', $html, "no heading «{$text}»");
        }
    }

    public function test_the_work_page_names_its_author_and_facts(): void
    {
        $html = $this->get(route('works.show', $this->work))->assertOk()->getContent();

        $this->assertStringContainsString('<title>کتاب سئو آزمایشی، اثر مؤلف سئو آزمایشی | فهارس</title>', $html);
        $description = $this->meta($html, 'description');
        $this->assertStringStartsWith('کتاب سئو آزمایشی اثر مؤلف سئو آزمایشی (تألیف ۷۷۰ق). ۱ نسخۀ خطی در فهارس. معرفی این کتاب در سه مقاله.', $description);
        $this->assertSame($description, $this->meta($html, 'og:description'));

        $book = $this->ofType($this->schemas($html), 'Book');
        $this->assertSame('کتاب سئو آزمایشی', $book['name']);
        $this->assertSame(['عنوان دیگر آزمایشی'], $book['alternateName']);
        $this->assertSame('مؤلف سئو آزمایشی', $book['author']['name']);
        $this->assertSame(route('people.show', $this->author), $book['author']['url']);
        $this->assertSame('معرفی این کتاب در سه مقاله.', $book['description']);
        $crumbs = $this->ofType($this->schemas($html), 'BreadcrumbList')['itemListElement'];
        $this->assertSame(['فهارس', 'کتاب سئو آزمایشی'], array_column($crumbs, 'name'));
        $this->assertHeadings($html);
    }

    public function test_the_manuscript_page_names_its_scribe_date_and_work(): void
    {
        $html = $this->get(route('manuscripts.show', $this->copy))->assertOk()->getContent();

        $this->assertStringContainsString('<title>نسخۀ خطی کتاب سئو آزمایشی، کتابت ۱۰۸۷ق | کتابخانۀ سئو آزمایشی (2090/2)</title>', $html);
        $this->assertSame('نسخۀ خطی کتاب سئو آزمایشی اثر مؤلف سئو آزمایشی، به خط کاتب آزمایشی، کتابت ۱۰۸۷ق، ۱۲۰ برگ؛ در کتابخانۀ سئو آزمایشی (قم)، شمارۀ 2090/2.',
            $this->meta($html, 'description'));

        $schemas = $this->schemas($html);
        $ms = $this->ofType($schemas, 'Manuscript');
        $this->assertSame('2090/2', $ms['identifier']);
        $this->assertSame(route('works.show', $this->work), $ms['exampleOfWork']['url']);
        $this->assertSame(route('libraries.show', $this->library), $ms['holdingArchive']['url']);
        $this->assertSame('کاتب آزمایشی', $ms['creator']['name']);
        $this->assertSame(['فهارس', 'کتابخانۀ سئو آزمایشی', 'کتاب سئو آزمایشی', '2090/2'], array_column($this->ofType($schemas, 'BreadcrumbList')['itemListElement'], 'name'));
        $this->assertHeadings($html);
    }

    public function test_the_person_page_has_a_person_block(): void
    {
        $html = $this->get(route('people.show', $this->author))->assertOk()->getContent();

        $this->assertStringContainsString('<title>مؤلف سئو آزمایشی (د. ۷۳۶ ق) | اعلام و پدیدآوران فهارس</title>', $html);
        $this->assertStringContainsString('عارف و نویسنده. زادۀ سمنان.', $this->meta($html, 'description'));
        $this->assertSame('profile', $this->meta($html, 'og:type'));
        $person = $this->ofType($this->schemas($html), 'Person');
        $this->assertSame('مؤلف سئو آزمایشی', $person['name']);
        $this->assertSame(['سمنانی آزمایشی'], $person['alternateName']);
        $this->assertSame('1336', $person['deathDate']);
        $this->assertHeadings($html);
    }

    public function test_the_library_page_has_a_library_block(): void
    {
        $html = $this->get(route('libraries.show', $this->library))->assertOk()->getContent();

        $this->assertStringStartsWith('۱ نسخۀ خطی در کتابخانۀ سئو آزمایشی (قم، ایران)، در فهارس. کتابخانه‌ای برای آزمون.', $this->meta($html, 'description'));
        $library = $this->ofType($this->schemas($html), 'Library');
        $this->assertSame('قم', $library['address']['addressLocality']);
        $this->assertSame(['فهارس', 'کتابخانه‌ها', 'کتابخانۀ سئو آزمایشی'], array_column($this->ofType($this->schemas($html), 'BreadcrumbList')['itemListElement'], 'name'));
        $this->assertHeadings($html);
    }

    public function test_the_home_page_names_the_site_and_its_search(): void
    {
        $html = $this->get(route('home'))->assertOk()->getContent();

        $site = $this->ofType($this->schemas($html), 'WebSite');
        $this->assertSame(route('search').'?q={search_term_string}', $site['potentialAction']['target']['urlTemplate']);
        $this->ofType($this->schemas($html), 'Organization');
        $this->assertHeadings($html);
    }

    public function test_a_title_with_a_script_tag_cannot_break_out_of_the_json(): void
    {
        $this->work->update(['primary_title' => 'عنوان </script><script>alert(1)</script> "نقل"']);
        $html = $this->get(route('works.show', $this->work->fresh()))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertSame('عنوان </script><script>alert(1)</script> "نقل"', $this->ofType($this->schemas($html), 'Book')['name']);
    }
}
