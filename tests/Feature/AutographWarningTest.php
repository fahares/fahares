<?php

namespace Tests\Feature;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\User;
use App\Models\Work;
use App\Statements\Checks\AutographNotByAuthor;
use Tests\TestCase;

/**
 * Step 14.926 (backlog item 206): the reviewer is told when an author's own copy and the author of its work part ways,
 * and the nightly check lists what a batch left apart. Nothing is changed for them.
 */
class AutographWarningTest extends TestCase
{
    private function person(string $name): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'aw-' . uniqid()]);
    }

    /** @return array{0: Work, 1: Manuscript} */
    private function autograph(?Person $author, ?Person $scribe, bool $marked = true): array
    {
        $library = Library::create(['name' => 'کتابخانۀ آزمایشی ' . uniqid(), 'city' => 'قم', 'slug' => 'aw-lib-' . uniqid()]);
        $work = Work::create(['primary_title' => 'اثر آزمایشی', 'clean_title' => 'اثر آزمایشی', 'slug' => 'aw-work-' . uniqid(),
            'volume_number' => 1, 'page_start' => 1, 'author_id' => $author?->id]);
        $copy = Manuscript::create(['work_id' => $work->id, 'sequence_number' => 1, 'volume_number' => 1, 'page_start' => 1,
            'library_id' => $library->id, 'is_autograph' => $marked, 'scribe_id' => $scribe?->id]);

        return [$work, $copy];
    }

    public function test_a_change_of_the_works_author_asks_about_the_scribe_of_its_own_copies(): void
    {
        $this->actingAs(User::factory()->create());
        $author = $this->person('مؤلف نخست');
        [$work, $copy] = $this->autograph($author, $author);

        $work->update(['author_id' => $this->person('مؤلف دوم')->id]);

        $this->assertStringContainsString('مؤلف این اثر عوض شد', (string) session('warning'));
        // nothing was changed for the reviewer
        $this->assertSame($author->id, $copy->fresh()->scribe_id);
    }

    public function test_a_work_that_gets_its_author_asks_about_its_own_copies(): void
    {
        $this->actingAs(User::factory()->create());
        [$work] = $this->autograph(null, null);

        $work->update(['author_id' => $this->person('مؤلف')->id]);

        $this->assertStringContainsString('این اثر مؤلف گرفت', (string) session('warning'));
    }

    public function test_a_change_of_the_scribe_of_an_authors_own_copy_asks_about_the_author(): void
    {
        $this->actingAs(User::factory()->create());
        $author = $this->person('مؤلف');
        [, $copy] = $this->autograph($author, $author, marked: false);

        $copy->update(['scribe_id' => $this->person('کاتب دیگر')->id]);

        $this->assertStringContainsString('کاتبش عوض شد', (string) session('warning'));
    }

    public function test_the_mark_taken_off_while_the_scribe_is_still_the_author_is_said(): void
    {
        $this->actingAs(User::factory()->create());
        $author = $this->person('مؤلف');
        [, $copy] = $this->autograph($author, $author);

        $copy->update(['is_autograph' => false]);

        $this->assertStringContainsString('کاتب آن هنوز مؤلف اثر است', (string) session('warning'));
    }

    public function test_a_copy_moved_to_a_work_of_another_author_is_said(): void
    {
        $this->actingAs(User::factory()->create());
        $author = $this->person('مؤلف');
        [, $copy] = $this->autograph($author, $author);
        [$other] = $this->autograph($this->person('مؤلف دیگر'), null, marked: false);

        $copy->update(['work_id' => $other->id]);

        $this->assertStringContainsString('به اثری رفت که مؤلفش شخص دیگری است', (string) session('warning'));
    }

    public function test_nobody_is_told_without_a_user_and_an_ordinary_copy_says_nothing(): void
    {
        $author = $this->person('مؤلف');
        [$work] = $this->autograph($author, $author);
        $work->update(['author_id' => $this->person('مؤلف دوم')->id]);
        $this->assertNull(session('warning'));

        $this->actingAs(User::factory()->create());
        [$plain, $copy] = $this->autograph($author, $this->person('کاتب'), marked: false);
        $copy->update(['scribe_id' => $this->person('کاتب دیگر')->id]);
        $plain->update(['author_id' => $this->person('مؤلف سوم')->id]);
        $this->assertNull(session('warning'));
    }

    public function test_the_nightly_check_lists_a_marked_copy_whose_scribe_is_not_the_author(): void
    {
        $author = $this->person('مؤلف');
        [, $apart] = $this->autograph($author, $this->person('کاتب دیگر'));
        [, $unlinked] = $this->autograph($author, null);
        [, $right] = $this->autograph($author, $author);
        [, $authorless] = $this->autograph(null, null);

        $found = collect((new AutographNotByAuthor())->find())->pluck('record')->all();

        $this->assertContains($apart->id, $found);
        $this->assertContains($unlinked->id, $found);
        $this->assertNotContains($right->id, $found);
        $this->assertNotContains($authorless->id, $found);
    }
}
