<?php

namespace Tests\Feature;

use App\Models\Library;
use Tests\TestCase;

/** Where a library is said to be (step 14.727): its city and country as recorded, never a guessed «ایران». */
class LibraryPlaceLabelTest extends TestCase
{
    public function test_the_place_is_the_city_and_a_country_other_than_iran(): void
    {
        $this->assertSame('قم', (new Library(['city' => 'قم', 'country' => 'ایران']))->place_label);
        $this->assertSame('قم', (new Library(['city' => 'قم']))->place_label);
        $this->assertSame('نجف، عراق', (new Library(['city' => 'نجف', 'country' => 'عراق']))->place_label);
    }

    public function test_a_library_without_a_city_shows_its_own_country(): void
    {
        $this->assertSame('عراق', (new Library(['country' => 'عراق']))->place_label);
        $this->assertSame('ایران', (new Library(['city' => ' ', 'country' => 'ایران']))->place_label);
        $this->assertSame('', (new Library)->place_label);
    }
}
