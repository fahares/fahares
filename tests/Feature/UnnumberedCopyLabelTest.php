<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Work;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** Step 14.744: an unnumbered copy says «بی‌شماره» alone, never «شمارۀ نسخه بی‌شماره» */
class UnnumberedCopyLabelTest extends TestCase
{
    use DatabaseTransactions;

    private function copy(?string $shelfmark): Manuscript
    {
        $work = Work::create(['primary_title' => 'اثر آزمایشی بی‌شماره', 'clean_title' => 'اثر آزمایشی بی‌شماره',
            'slug' => 'unnumbered-' . uniqid(), 'volume_number' => 1, 'page_start' => 1]);
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی', 'city' => 'قم', 'slug' => 'lib-' . uniqid()]);

        return Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'library' => $library->name, 'city' => $library->city, 'shelfmark' => $shelfmark,
            'raw_text' => '1. قم؛ کتابخانۀ آزمایشی؛ بی‌شماره']);
    }

    public function test_an_unnumbered_copy_has_no_shelfmark_label()
    {
        $this->get(route('manuscripts.show', $this->copy(null)))->assertOk()
            ->assertSee('بی‌شماره')
            ->assertDontSee('>شمارۀ نسخه</div>', false)
            ->assertDontSee('شمارۀ نسخه:');
    }

    public function test_a_numbered_copy_keeps_its_label()
    {
        $this->get(route('manuscripts.show', $this->copy('۴۴۷۱')))->assertOk()
            ->assertSee('>شمارۀ نسخه</div>', false)
            ->assertSee('شمارۀ نسخه:');
    }
}
