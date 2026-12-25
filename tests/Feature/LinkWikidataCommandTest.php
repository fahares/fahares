<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Person;
use Tests\TestCase;

/** people:link-wikidata (step 14.830, backlog item 212): only adds an item, and never against a reviewer or another person. */
class LinkWikidataCommandTest extends TestCase
{
    private function person(string $name, ?array $ids = null): Person
    {
        return Person::create(['name' => $name, 'normalized_name' => $name, 'slug' => 'lwd-' . uniqid(), 'authority_ids' => $ids]);
    }

    public function test_it_adds_an_item_once_and_leaves_the_rest_alone(): void
    {
        $plain = $this->person('مالک آزمون', ['viaf' => '113733357']);
        $other = $this->person('شافعی آزمون', ['wikidata' => 'Q990000001']);
        $taken = $this->person('جاحظ آزمون');
        $reviewed = $this->person('طبری آزمون');
        AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $reviewed->id, 'action' => 'verify',
            'old_values' => ['authority_ids' => ['wikidata' => 'Q1']], 'new_values' => ['authority_ids' => null, 'direct_edit' => true]]);
        $file = storage_path('framework/testing/lwd-' . uniqid() . '.tsv');
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, "# slug\titem\n{$plain->slug}\tQ990000002\tname\n{$other->slug}\tQ990000003\n{$taken->slug}\tQ990000001\n{$reviewed->slug}\tQ990000004\nlwd-nobody\tQ990000005\n");

        $this->artisan('people:link-wikidata', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('1 people given their Wikidata item, 0 unchanged, 4 left (dry run).')->assertSuccessful();
        $this->assertSame(['viaf' => '113733357'], $plain->refresh()->authority_ids);

        $this->artisan('people:link-wikidata', ['file' => $file])->expectsOutputToContain('1 people given')->assertSuccessful();
        $this->assertEquals(['viaf' => '113733357', 'wikidata' => 'Q990000002'], $plain->refresh()->authority_ids);
        $this->assertSame('Q990000001', $other->refresh()->authority_ids['wikidata']);
        $this->assertNull($taken->refresh()->authority_ids);
        $this->assertNull($reviewed->refresh()->authority_ids);

        $this->artisan('people:link-wikidata', ['file' => $file])->expectsOutputToContain('0 people given their Wikidata item, 1 unchanged, 4 left.')->assertSuccessful();
        $this->assertSame(1, AuditLog::where('auditable_type', Person::class)->where('auditable_id', $plain->id)->where('action', 'update')->count());
        unlink($file);
    }
}
