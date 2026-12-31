<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\User;
use App\Models\Work;
use App\Support\SureLinks;
use Tests\TestCase;

/** Step 14.841: the machine matches whose own data confirms them are verified in bulk, and nothing else is. */
class VerifySureLinksTest extends TestCase
{
    private function copy(array $row): bool
    {
        return SureLinks::sureCopies((object) ($row + ['match_method' => 'shelfmark_title', 'shelfmark' => '5649', 'scribe_name' => null,
            'year' => null, 'folios' => null, 'copy_text' => '5649 نسخ عبدالله بن سيدعلى در 1245 ق. 165 گ 20 * 30']));
    }

    private function work(array $row): bool
    {
        return SureLinks::sureWorks((object) ($row + ['match_method' => 'title_author', 'primary_title' => 'زهر الربیع في الطرائف', 'author_name' => null,
            'person' => 'جزایری، نعمة الله بن عبدالله', 'death' => 1112, 'title' => 'زهر الربيع في الطرائف', 'author_text' => null, 'author_death_year' => null,
            'text' => '( 490 : زهر الربيع ) للسيد نعمة الله بن عبد الله الموسوي الجزائري المتوفى 1112']));
    }

    private function life(array $row): bool
    {
        return SureLinks::sureLives((object) ($row + ['match_method' => 'name_llm', 'name' => 'موصلی، عمر بن بدر', 'birth' => null, 'death' => 622, 'title' => 'عمر الموصلي',
            'author_death_year' => null, 'text' => 'عمر الموصلي 557- 622 ه عمر بن بدر بن سعيد الموصلي']));
    }

    public function test_a_copy_needs_its_number_and_no_other_year(): void
    {
        $this->assertTrue($this->copy([]));
        $this->assertTrue($this->copy(['year' => 1245]));
        $this->assertFalse($this->copy(['year' => 1145]));
        $this->assertFalse($this->copy(['shelfmark' => '5650']));
        // by its number alone: a fact of the copy, and a number of its own
        $this->assertFalse($this->copy(['match_method' => 'shelfmark_single_page']));
        $this->assertTrue($this->copy(['match_method' => 'shelfmark_single_page', 'folios' => 165]));
        // a part of a collection too, unless another line claims it; and any match on two facts
        $part = ['match_method' => 'shelfmark_single_page', 'folios' => 165, 'shelfmark' => '5649/2'];
        $this->assertTrue($this->copy($part));
        $this->assertFalse($this->copy($part + ['rival' => 1]));
        $this->assertFalse($this->copy(['match_method' => 'shelfmark_only', 'folios' => 165]));
        $this->assertTrue($this->copy(['match_method' => 'shelfmark_only', 'folios' => 165, 'year' => 1245]));
        $this->assertFalse($this->copy(['match_method' => 'shelfmark_only', 'folios' => 165, 'year' => 1245, 'rival' => 1]));
    }

    /** Step 14.961: where the printed heading is kept, it must be the copy's work, not one written on it in the same volume. */
    public function test_a_printed_heading_must_be_the_copys_work(): void
    {
        $row = ['shelfmark' => '2044', 'year' => 1024, 'primary_title' => 'حاشية مختصر المعانی', 'author' => 'خطایی، عثمان بن عبدالله',
            'heading' => "(491) الحاشية على «مختصر المعاني»\nلنظام الدين عثمان الخطائي", 'copy_text' => 'نسخة تاريخها ١١ صفر سنة ١٠٢٤ ، رقم ٢٠٤٤.'];
        $this->assertTrue($this->copy($row));
        $this->assertFalse($this->copy(['heading' => "(492) الحاشية على «الحاشية على المختصر»\nوهذه الحاشية على حاشية الخطائي"] + $row));
        $this->assertFalse($this->copy(['primary_title' => 'آداب البحث', 'heading' => '(977) شرح « آداب البحث »'] + $row));
        // with no fact of the copy, the author must be named; an unknown author asks for nothing
        $bare = ['year' => null, 'copy_text' => 'نسخة ضمن مجموعة رقم ٢٠٤٤.'] + $row;
        $this->assertTrue($this->copy($bare));
        $this->assertFalse($this->copy(['heading' => '(491) الحاشية على «مختصر المعاني»'] + $bare));
        $this->assertFalse($this->copy(['heading' => '(491) الحاشية على «مختصر المعاني»', 'copy_text' => 'نسخة بعدها رسالة للخطائي ، رقم ٢٠٤٤.'] + $bare));
        $this->assertTrue($this->copy(['author' => null, 'heading' => '(491) الحاشية على «مختصر المعاني»'] + $bare));
    }

    public function test_a_work_needs_its_title_and_author(): void
    {
        $this->assertTrue($this->work([]));
        $this->assertFalse($this->work(['title' => 'الأنوار النعمانية']));
        $this->assertFalse($this->work(['match_method' => 'cited_number', 'title' => 'زهر الربيع']));
        $this->assertFalse($this->work(['person' => 'هزارجریبی، محمد باقر']));
        $this->assertFalse($this->work(['author_death_year' => 1205]));
        // with no year of death, a trusted method and two parts of the name
        $this->assertTrue($this->work(['death' => null]));
        $this->assertFalse($this->work(['death' => null, 'match_method' => 'title_only']));
        $this->assertFalse($this->work(['death' => null, 'text' => 'للجزايري']));
    }

    public function test_a_close_title_is_the_same_book_and_a_derived_one_is_not(): void
    {
        foreach ([['زهر الربیع فی الطرائف', 'زهر الربيع'], ['فراموشخانه', 'فراموش‌خانه'], ['نفسیه', 'نفسیه'], ['حدائق النجات', 'حدایق النجاة'],
            ['نهج البلاغة (ترجمه)', 'ترجمۀ نهج البلاغة']] as [$a, $b]) {
            $this->assertTrue(SureLinks::closeTitle($a, $b), "{$a} = {$b}");
        }
        foreach ([['کامل الصناعة', 'ترجمة كامل الصناعة'], ['حکمة العین', 'شرح حكمة العين'], ['مساحت', 'حساب'], ['حجیة الظن', 'المقلاد'],
            ['مناجات', 'واردات'], ['نور البصر بحل مسئلة الجبر', 'مسئلة الجبر'], ['کتاب', 'رساله']] as [$a, $b]) {
            $this->assertFalse(SureLinks::closeTitle($a, $b), "{$a} ≠ {$b}");
        }
    }

    public function test_a_life_with_no_year_needs_a_work_of_the_person(): void
    {
        $row = (object) ['match_method' => 'name_llm', 'name' => 'قزوینی، محمد یحیی بن محمد شفیع', 'death' => null, 'title' => 'المولى محمد يحيى بن محمد شفيع القزويني',
            'text' => 'المولى محمد يحيى بن محمد شفيع القزويني ( 1 ) له ترجمان اللغة شرح للقاموس'];
        $life = fn (array $titles, array $over = []) => SureLinks::workLife((object) ($over + (array) $row), $titles, $over['text'] ?? $row->text);
        $this->assertTrue($life(['ترجمان اللغة']));
        $this->assertFalse($life([]));
        $this->assertFalse($life(['شرح اصول', 'اللغة']));
        $this->assertFalse($life(['ترجمان اللغة'], ['match_method' => 'via_works']));
        $this->assertFalse($life(['ترجمان اللغة'], ['name' => 'قزوینی، محمد یحیی بن محمد رضا']));
        // a year that is not his; a note's number is no year
        $this->assertTrue($life(['ترجمان اللغة'], ['death' => 1120]));
        $this->assertFalse($life(['ترجمان اللغة'], ['death' => 1120, 'text' => $row->text . ' توفي 1250']));
    }

    public function test_a_life_needs_the_year_of_death_and_the_name(): void
    {
        $this->assertTrue($this->life([]));
        $this->assertFalse($this->life(['death' => 630]));
        $this->assertFalse($this->life(['death' => null]));
        // the year itself, or one to three years off, with the name he is known by and most of the rest
        $this->assertTrue($this->life(['death' => 624]));
        $this->assertTrue($this->life(['name' => 'موصلی، عمر بن زید']));
        $this->assertFalse($this->life(['name' => 'قاطن، عمر بن بدر']));
        // however the name is spaced
        $this->assertTrue($this->life(['name' => 'موصلی، عبدالله بن بدر', 'death' => 624, 'title' => 'عبد اللّه بن بدر الموصلي', 'text' => 'الموصلي ( ٥٥٧ - ٦٢٢ ه ) عبد اللّه بن بدر']));
        // another son of the same father
        $this->assertFalse($this->life(['name' => 'موصلی، احمد بن بدر']));
        $this->assertFalse($this->life(['name' => 'موصلی، احمد بن بدر', 'death' => 624]));
        $this->assertFalse($this->life(['name' => 'قاطن، عمر بن بدر', 'death' => 624]));
        $this->assertTrue($this->life(['name' => 'موصلی، عمر بن زید', 'birth' => 557]));
        $this->assertFalse($this->life(['author_death_year' => 700]));
    }

    public function test_the_command_verifies_only_the_sure_ones_and_its_batch_is_reverted(): void
    {
        $code = 'sure-links-' . uniqid();
        $source = Source::create(['code' => $code, 'kind' => Source::KIND_BIBLIOGRAPHY, 'rank' => 30, 'title' => 'کتابشناسی آزمون', 'short_name' => 'کتابشناسی آزمون']);
        $volume = SourceVolume::create(['source_id' => $source->id, 'volume_number' => 1, 'facsimile_code' => $code]);
        $author = Person::create(['name' => 'جزایری، نعمة الله بن عبدالله', 'normalized_name' => 'جزایری نعمه الله', 'slug' => 'sure-' . uniqid(), 'death_year_hijri' => 1112]);
        $item = fn (int $n, string $title) => SourceItem::create(['source_id' => $source->id, 'source_volume_id' => $volume->id, 'volume_number' => 1,
            'item_key' => (string) $n, 'position' => $n, 'kind' => 'entry', 'page_start' => $n, 'page_end' => $n, 'title' => $title, 'title_normalized' => $title,
            'text' => "{$title} للسيد نعمة الله الجزائري المتوفى 1112", 'text_status' => 'auto']);
        $tie = function (SourceItem $item, string $title, array $extra = []) use ($author, $source, $volume) {
            $work = Work::create(['primary_title' => $title, 'clean_title' => $title, 'slug' => 'sure-' . uniqid(), 'volume_number' => 1, 'page_start' => 1, 'author_id' => $author->id]);

            return SourceEntry::create($extra + ['citable_type' => Work::class, 'citable_id' => $work->id, 'source_id' => $source->id, 'source_volume_id' => $volume->id,
                'source_item_id' => $item->id, 'volume_number' => 1, 'page_start' => $item->page_start, 'role' => SourceEntry::ROLE_ENTRY,
                'origin' => SourceEntry::ORIGIN_MATCH, 'match_method' => 'title_author', 'confidence' => 95, 'status' => SourceEntry::STATUS_UNVERIFIED]);
        };
        $sure = $tie($item(1, 'زهر الربیع'), 'زهر الربیع');
        $other = $tie($item(2, 'انوار نعمانیه'), 'شرح تهذیب');
        $rejected = $tie($item(3, 'نور الانوار'), 'نور الانوار', ['status' => SourceEntry::STATUS_REJECTED]);
        // one printed entry tied to two works: neither is sure
        $twice = $item(4, 'مسکن الشجون');
        $twins = [$tie($twice, 'مسکن الشجون'), $tie($twice, 'مسکن الشجون')];
        $status = fn () => array_map(fn ($e) => $e->fresh()->status, [$sure, $other, $rejected, ...$twins]);
        $before = $status();

        $this->artisan('sources:verify-sure-links', ['--queue' => ['works']])->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame($before, $status());
        $this->artisan('sources:verify-sure-links', ['--queue' => ['works'], '--apply' => true])->assertFailed();
        $reader = User::firstOrCreate(['email' => 'sure-user@fahares.net'], ['name' => 'کاربر', 'password' => 'password123', 'role' => 'user']);
        $this->artisan('sources:verify-sure-links', ['--queue' => ['works'], '--apply' => true, '--user' => $reader->id])->assertFailed();
        $this->assertSame($before, $status());

        $admin = User::firstOrCreate(['email' => 'sure-admin@fahares.net'], ['name' => 'داور', 'password' => 'password123', 'role' => 'admin']);
        $admin->forceFill(['role' => 'admin'])->save();
        $this->artisan('sources:verify-sure-links', ['--queue' => ['works'], '--apply' => true, '--user' => $admin->id])->assertSuccessful();
        $this->assertSame([SourceEntry::STATUS_VERIFIED, ...array_slice($before, 1)], $status());
        $this->assertSame($admin->id, $sure->fresh()->reviewed_by);

        $batch = SourceEntry::lastBulkVerify('source-links');
        $this->assertContains($sure->id, $batch->old_values['ids']);
        $this->artisan('catalogs:revert-bulk-verify', ['batch' => $batch->id, '--force' => true])->assertSuccessful();
        $this->assertSame($before, $status());
        $this->assertSame(1, AuditLog::where('action', SourceEntry::ACTION_BULK_REVERT)->where('auditable_id', $batch->id)->count());
    }
}
