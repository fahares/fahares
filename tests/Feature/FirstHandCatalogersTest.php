<?php

namespace Tests\Feature;

use App\Models\Cataloger;
use App\Models\CatalogVolume;
use App\Models\CatalogVolumePart;
use App\Models\Library;
use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Sources\FirstHandCatalogers;
use App\Support\InsightsScope;
use App\Support\PageList;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The cataloger of a copy Fankha does not cite, from its own entry in a library catalogue (step 14.967). */
class FirstHandCatalogersTest extends TestCase
{
    private string $u;

    private Work $work;

    private Library $library;

    private Source $catalogue;

    private int $volume;

    private Cataloger $cataloger;

    protected function setUp(): void
    {
        parent::setUp();
        config(['scout.driver' => 'collection']);
        $this->u = uniqid();
        $this->work = Work::create(['primary_title' => 'اللمعة', 'clean_title' => 'اللمعة', 'slug' => "fhc-{$this->u}"]);
        $this->library = Library::create(['slug' => "fhc-{$this->u}", 'name' => 'الأوقاف', 'city' => 'موصل', 'country' => 'عراق']);
        $this->catalogue = Source::create(['code' => "fhc-{$this->u}", 'kind' => Source::KIND_LIBRARY_CATALOGUE, 'title' => "فهرس {$this->u}", 'rank' => 10]);
        $this->volume = $this->volume($this->catalogue, 2);
        $this->cataloger = Cataloger::create(['name' => "سالم {$this->u}", 'slug' => "salem-{$this->u}"]);
    }

    private function volume(Source $source, int $number): int
    {
        $columns = ['title' => "{$source->title} - جلد {$number}", 'volume_number' => $number];
        $id = CatalogVolume::create($columns)->id;
        DB::table('source_volumes')->updateOrInsert(['id' => $id], $columns + ['source_id' => $source->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function copy(?Library $library = null): Manuscript
    {
        return Manuscript::create(['work_id' => $this->work->id, 'library_id' => ($library ?? $this->library)->id, 'library' => 'الأوقاف', 'city' => 'موصل', 'shelfmark' => uniqid()]);
    }

    private function entry(Manuscript $copy, array $values = []): SourceEntry
    {
        return SourceEntry::create($values + ['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $this->catalogue->id, 'source_volume_id' => $this->volume,
            'volume_number' => 2, 'page_start' => 40, 'role' => 'entry', 'origin' => 'union_citation', 'status' => 'unverified', 'text_status' => 'none']);
    }

    private function attach(Cataloger $cataloger, ?int $volume = null): void
    {
        CatalogVolume::findOrFail($volume ?? $this->volume)->catalogers()->attach($cataloger->id, ['role' => 'cataloger']);
    }

    private function link(array $options = []): string
    {
        $file = storage_path("framework/testing/fhc-{$this->u}.json");
        file_put_contents($file, json_encode(['volumes' => [['source' => $this->catalogue->code, 'volume' => 2, 'cataloger' => $this->cataloger->slug]]]));
        $code = Artisan::call('catalogs:link-first-hand-catalogers', ['--data' => $file] + $options);
        $output = Artisan::output();
        @unlink($file);
        $this->assertSame(0, $code, $output);

        return $output;
    }

    public function test_the_command_ties_the_copies_to_the_cataloger_of_the_volume_and_undoes_it(): void
    {
        $copy = $this->copy();
        $entry = $this->entry($copy);

        $this->link(['--dry-run' => true]);
        $this->assertNull($entry->fresh()->cataloger_id);
        $this->assertDatabaseMissing('catalog_volume_cataloger', ['catalog_volume_id' => $this->volume]);

        $this->link();
        $this->link();
        $this->assertSame($this->cataloger->id, (int) $entry->fresh()->cataloger_id);
        $this->assertSame(1, $this->cataloger->fresh()->manuscripts_count);
        $this->assertSame(1, $this->cataloger->fresh()->volumes_count);
        $this->assertSame([$copy->id], PageList::resolve(['list' => 'cataloger', 'cataloger' => $this->cataloger->id])['ids'](10));
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee($this->cataloger->name)->assertSee(route('catalogers.show', $this->cataloger));
        $this->get(route('catalogers.show', $this->cataloger))->assertOk()->assertSee('اللمعة');

        $this->link(['--undo' => true]);
        $this->assertNull($entry->fresh()->cataloger_id);
        $this->assertSame(0, $this->cataloger->fresh()->manuscripts_count);
        $this->assertDatabaseMissing('catalog_volume_cataloger', ['catalog_volume_id' => $this->volume]);
    }

    public function test_a_volume_that_has_a_cataloger_keeps_its_own(): void
    {
        $other = Cataloger::create(['name' => "دیگر {$this->u}", 'slug' => "other-{$this->u}"]);
        $this->attach($other);
        $entry = $this->entry($this->copy());
        $this->link();
        $this->assertSame($other->id, (int) $entry->fresh()->cataloger_id);
    }

    public function test_a_match_counts_once_verified_and_a_rejected_entry_never(): void
    {
        $this->attach($this->cataloger);
        $match = $this->entry($copy = $this->copy(), ['origin' => 'match']);
        $this->entry($this->copy(), ['status' => 'rejected']);
        FirstHandCatalogers::assign([$this->volume]);
        $this->assertSame(0, $this->cataloger->catalogedCitations()->count());

        $match->update(['status' => 'verified']);
        $this->assertSame([$copy->id], $this->cataloger->catalogedCopies()->pluck('id')->all());
    }

    public function test_every_cataloger_of_a_joint_volume_has_its_copies_once(): void
    {
        $second = Cataloger::create(['name' => "ظمیاء {$this->u}", 'slug' => "second-{$this->u}"]);
        $this->attach($this->cataloger);
        $this->attach($second);
        $copy = $this->copy();
        $this->entry($copy);
        $this->entry($copy, ['page_start' => 41]);
        FirstHandCatalogers::assign([$this->volume]);
        $this->assertSame(1, $this->cataloger->catalogedCitations()->count());
        $this->assertSame(1, $second->catalogedCitations()->count());
    }

    public function test_a_copy_fankha_cites_and_an_entry_of_a_union_catalogue_are_left(): void
    {
        $this->attach($this->cataloger);
        $cited = $this->entry($copy = $this->copy());
        SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $copy->id, 'source_id' => $this->catalogue->id, 'role' => 'entry',
            'origin' => 'fankha_citation', 'status' => 'verified', 'text_status' => 'none', 'legacy_type' => 'fankha_citation', 'legacy_id' => $copy->id, 'legacy_index' => 0]);
        $union = Source::create(['code' => "fhc-u-{$this->u}", 'kind' => Source::KIND_UNION_CATALOGUE, 'title' => 'معجم', 'rank' => 90, 'visibility' => 'fallback']);
        $volume = $this->volume($union, 1);
        $this->attach($this->cataloger, $volume);
        $second = $this->entry($this->copy(), ['source_id' => $union->id, 'source_volume_id' => $volume, 'origin' => 'catalogue', 'status' => 'verified']);
        $this->assertSame(0, FirstHandCatalogers::assign([$this->volume, $volume]));
        $this->assertNull($cited->fresh()->cataloger_id);
        $this->assertNull($second->fresh()->cataloger_id);
    }

    public function test_a_volume_with_parts_gives_the_part_of_the_library_and_its_cataloger(): void
    {
        $part = CatalogVolumePart::create(['catalog_volume_id' => $this->volume, 'library_id' => $this->library->id, 'title' => 'فهرس مکتبة', 'page_first' => 30, 'page_last' => 50, 'sort' => 0]);
        $part->catalogers()->attach($this->cataloger->id, ['role' => 'cataloger']);
        $elsewhere = Library::create(['slug' => "fhc2-{$this->u}", 'name' => 'دیگر', 'city' => 'نجف', 'country' => 'عراق']);
        $entry = $this->entry($copy = $this->copy());
        $other = $this->entry($this->copy($elsewhere));
        $this->assertSame(1, FirstHandCatalogers::assign([$this->volume]));
        $this->assertSame($part->id, (int) $entry->fresh()->catalog_volume_part_id);
        $this->assertNull($other->fresh()->cataloger_id);
        $this->assertSame(1, $part->fresh()->manuscripts_count);
        $this->get(route('manuscripts.show', $copy))->assertOk()->assertSee('data-cataloger-part', false)->assertSee($this->cataloger->name);
    }

    public function test_a_part_whose_cataloger_is_not_named_counts_its_copies(): void
    {
        $part = CatalogVolumePart::create(['catalog_volume_id' => $this->volume, 'library_id' => $this->library->id, 'title' => 'نسخه‌ها', 'page_first' => 30, 'page_last' => 50, 'sort' => 0]);
        $entry = $this->entry($this->copy());
        $this->entry($this->copy(), ['status' => 'rejected']);
        FirstHandCatalogers::assign([$this->volume]);

        $this->assertSame([$part->id, null], [(int) $entry->fresh()->catalog_volume_part_id, $entry->fresh()->cataloger_id]);
        $this->assertSame(1, (int) $part->fresh()->manuscripts_count);
        $this->assertSame(0, $this->cataloger->catalogedCitations()->count());
    }

    public function test_the_statistics_count_the_copy_for_its_cataloger(): void
    {
        $this->attach($this->cataloger);
        $this->entry($copy = $this->copy());
        FirstHandCatalogers::assign([$this->volume]);
        $scope = new InsightsScope(['library' => $this->library->id]);
        $scope->open();
        $row = $scope->manuscripts()->where('id', $copy->id)->first();
        $scope->close();
        $this->assertSame($this->cataloger->id, (int) $row->cataloger_id);
        $this->assertSame($this->volume, (int) $row->catalog_volume_id);
    }
}
