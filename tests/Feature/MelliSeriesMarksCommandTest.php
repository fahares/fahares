<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Support\FankhaOcrFix;
use App\Support\MelliSeries;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The National Library's series mark in its copies' shelfmarks (step 14.720): «2897/1» of the Persian series becomes
 * «2897/1-ف», «2897» of the Arabic one «2897-ع»; the volume key follows, and a printed number still finds the copy.
 */
class MelliSeriesMarksCommandTest extends TestCase
{
    /** @var int[] */
    private array $libraries = [];

    /** @var int[] */
    private array $works = [];

    /** @var int[] */
    private array $manuscripts = [];

    private ?int $library = null;

    protected function setUp(): void
    {
        parent::setUp();
        // the command and the readers know the library by its slug; a test run may find it there already
        $this->library = DB::table('libraries')->where('slug', MelliSeries::LIBRARY_SLUG)->value('id');
        if (! $this->library) {
            $this->library = $this->libraries[] = DB::table('libraries')->insertGetId(['city' => 'تهران', 'name' => 'ملی', 'slug' => MelliSeries::LIBRARY_SLUG]);
        }
    }

    protected function tearDown(): void
    {
        AuditLog::where('auditable_type', Manuscript::class)->whereIn('auditable_id', $this->manuscripts)->delete();
        DB::table('source_entries')->where('legacy_type', 'manuscript')->whereIn('legacy_id', $this->manuscripts)->delete();
        DB::table('manuscripts')->whereIn('id', $this->manuscripts)->orWhereIn('work_id', $this->works)->delete();
        DB::table('works')->whereIn('id', $this->works)->delete();
        DB::table('libraries')->whereIn('id', $this->libraries)->delete();
        parent::tearDown();
    }

    private function copy(string $shelfmark, string $citation, ?int $library = null): int
    {
        $work = $this->works[] = \Tests\Support\InsertRecords::work(['primary_title' => 'رسالۀ آزمایشی سری ' . uniqid(), 'clean_title' => 'رسالۀ آزمایشی سری',
            'slug' => 'test-melli-mark-' . uniqid(), 'volume_number' => 99, 'page_start' => 1]);

        return $this->manuscripts[] = \Tests\Support\InsertRecords::copy([
            'work_id' => $work, 'sequence_number' => 1, 'volume_number' => 99, 'page_start' => 1, 'page_end' => 1, 'city' => 'تهران',
            'library' => 'ملی', 'library_id' => $library ?? $this->library, 'shelfmark' => $shelfmark, 'shelfmark_key' => $shelfmark,
            'collection_key' => Manuscript::collectionKeyOf($shelfmark),
            'raw_text' => "12. تهران؛ ملی؛ شماره نسخه: {$shelfmark}\nخط: نسخ، بی‌کا {$citation}",
        ]);
    }

    private function row(int $copy): object
    {
        return DB::table('manuscripts')->where('id', $copy)->first(['shelfmark', 'shelfmark_key', 'collection_key']);
    }

    public function test_the_series_a_shelfmark_takes()
    {
        $text = fn (string $c) => "1. تهران؛ ملی؛ شماره نسخه: 1\nخط: نسخ {$c}";
        $this->assertSame('ف', MelliSeries::series($text('[ف: 5-396]'), '2277/5'));
        $this->assertSame('ع', MelliSeries::series($text('[ف: 11-687]'), '2277/5'));
        $this->assertSame('ع', MelliSeries::series($text('[ف: 10-363]'), '1778'));
        // outside the volume's numbers, no volume, a shelfmark with a mark or words
        $this->assertNull(MelliSeries::series($text('[ف: 10-363]'), '1450'));
        $this->assertNull(MelliSeries::series($text('[رایانه]'), '6935'));
        $this->assertNull(MelliSeries::series($text('[ف: 5-396]'), '2277/5-ف'));
        $this->assertNull(MelliSeries::series($text('[ف: 1-213]'), '146-عکسی'));

        $this->assertSame(['ف', 'ع', 'ف', null, null], array_map([MelliSeries::class, 'mark'], ['2277/5-ف', '1778-ع', '2077/5- ف', '230رف', '1359/9عکسی']));
        $this->assertSame(['2277/5', '1778', '6935'], array_map([MelliSeries::class, 'bare'], ['2277/5-ف', '1778-ع', '6935']));
        $this->assertSame(['2277/6-ف', '6935', '1778-ع'], [MelliSeries::carry('2277/5-ف', '2277/6'), MelliSeries::carry('6935', '6935'), MelliSeries::carry('1779-ع', '1778-ع')]);
    }

    public function test_it_marks_both_series_and_their_volume_keys_and_reverts()
    {
        $persian = $this->copy('2277/5', '[ف: 5-396]');
        $arabic = $this->copy('2277/5', '[ف: 11-687]');
        $plain = $this->copy('1778', '[ف: 10-363]');
        $outside = $this->copy('1450', '[ف: 10-363]');
        $database = $this->copy('6935', '[رایانه]');
        $backup = storage_path('app/private/test-melli-marks-' . uniqid() . '.json');

        $this->artisan('fahares:melli-series-marks')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame('2277/5', $this->row($persian)->shelfmark);

        $this->artisan('fahares:melli-series-marks', ['--apply' => true, '--backup' => $backup])->assertSuccessful();
        $this->assertEquals((object) ['shelfmark' => '2277/5-ف', 'shelfmark_key' => '2277/5-ف', 'collection_key' => '2277-ف'], $this->row($persian));
        $this->assertEquals((object) ['shelfmark' => '2277/5-ع', 'shelfmark_key' => '2277/5-ع', 'collection_key' => '2277-ع'], $this->row($arabic));
        $this->assertSame('1778-ع', $this->row($plain)->shelfmark);
        $this->assertSame(['1450', '6935'], [$this->row($outside)->shelfmark, $this->row($database)->shelfmark]);
        $this->assertSame('1778-ع', Manuscript::plainVolumeKeyOf('1778-ع'));
        $this->assertNull(Manuscript::find($plain)->seriesMark());
        $this->assertTrue(AuditLog::where('auditable_type', Manuscript::class)->where('auditable_id', $persian)->where('new_values->corpus_fix', 'step 14.720 melli-series-marks')->exists());

        // a second run passes the marked ones over
        $this->artisan('fahares:melli-series-marks', ['--apply' => true, '--backup' => $backup . '2'])->expectsOutputToContain('Nothing to change')->assertSuccessful();

        $this->artisan('fahares:melli-series-marks', ['--revert' => $backup])->assertSuccessful();
        $this->assertEquals((object) ['shelfmark' => '2277/5', 'shelfmark_key' => '2277/5', 'collection_key' => '2277'], $this->row($persian));
        $this->assertSame('1778', $this->row($plain)->shelfmark);
        @unlink($backup);
    }

    public function test_a_printed_number_still_finds_a_marked_copy()
    {
        $copy = $this->copy('2277/5', '[ف: 5-396]');
        $this->artisan('fahares:melli-series-marks', ['--apply' => true, '--backup' => storage_path('app/private/test-melli-marks-' . uniqid() . '.json')])->assertSuccessful();
        $marked = Manuscript::find($copy);

        // the panel's printed reading takes the copy's mark
        $this->assertSame('2277/6-ف', FankhaOcrFix::storedShelfmark($marked, '2277/6'));
        // the direct answer finds it by the printed number, first
        $this->assertSame($copy, \App\Support\DirectAnswer::byShelfmark($this->library, '2277/5')->first()?->id);

        // another library's «-ف» is its own (a film in Tehran University's library): no mark is carried there
        $other = $this->libraries[] = DB::table('libraries')->insertGetId(['city' => 'تهران', 'name' => 'دانشگاه آزمایشی', 'slug' => 'test-uni-' . uniqid()]);
        $film = $this->copy('3810-ف', '[ف: 5-396]', $other);
        $this->assertSame('3810', FankhaOcrFix::storedShelfmark(Manuscript::find($film), '3810'));
    }
}
