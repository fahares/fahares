<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\Work;
use App\Support\InsightsShown;
use Tests\TestCase;

/** Step 14.872: the lists of the insights pages name people and works in the page's language */
class InsightsShownTest extends TestCase
{
    public function test_names_and_titles_are_shown_in_the_pages_language()
    {
        $person = Person::create(['name' => 'احسائی، احمد', 'normalized_name' => 'احسائی احمد', 'slug' => 'p-' . uniqid(), 'name_ar' => 'الأحسائي، أحمد', 'name_ar_source' => 'manual']);
        $work = Work::create(['primary_title' => 'الکافی', 'clean_title' => 'الکافی', 'slug' => 'w-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $row = ['key' => $work->getRouteKey(), 'title' => 'الکافی', 'count' => 3, 'author' => 'احسائی، احمد', 'author_key' => $person->getRouteKey()];
        $data = ['authors' => ['items' => [['id' => $person->id, 'key' => $person->getRouteKey(), 'name' => 'احسائی، احمد', 'count' => 5]]], 'top_works' => ['items' => [$row]]];

        InsightsShown::prime($data);
        $this->assertSame('احسائی، احمد', InsightsShown::name('احسائی، احمد'));
        $this->assertSame('الکافی', InsightsShown::title($row));

        app()->setLocale('ar');
        InsightsShown::prime($data);
        $this->assertSame('الأحسائي، أحمد', InsightsShown::name('احسائی، احمد'));
        $this->assertSame('الكافي', InsightsShown::title($row));
        // a name with no other form, and a row that is not in the page's data, stay as they are
        $this->assertSame('نام ناشناخته', InsightsShown::name('نام ناشناخته'));
        $this->assertSame('عنوان', InsightsShown::title(['key' => '999999-x', 'title' => 'عنوان']));

        app()->setLocale('fa');
        InsightsShown::prime($data);
        $this->assertSame('احسائی، احمد', InsightsShown::name('احسائی، احمد'));
    }
}
