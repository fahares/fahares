<?php

namespace Tests\Feature;

use Tests\TestCase;

/** The list of works the import of the Iraqi mu'jam entered twice (steps 14.934 and 14.942) and the lists of the other imports */
class IraqDuplicatesListTest extends TestCase
{
    private function pairs(string $source, string $kind = 'merges'): array
    {
        // the second reading of the pairs left uncertain (step 14.942) is a list of its own
        return array_merge(...array_map(fn ($file) => json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)[$kind] ?? [],
            glob(database_path("data/{$source}_duplicate_works*.json"))));
    }

    public function test_the_list_is_whole()
    {
        $merges = $this->pairs('iraq');
        $removed = array_column($merges, 'remove');
        $this->assertNotEmpty($merges);
        $this->assertSame(count($removed), count(array_unique($removed)));
        $this->assertSame([], array_values(array_intersect($removed, array_column($merges, 'keep'))), 'no kept work is removed too');
        foreach (array_merge($merges, $this->pairs('iraq', 'uncertain')) as $pair) {
            $this->assertNotSame('', $pair['keep_title']);
            $this->assertNotSame('', $pair['remove_title']);
            $this->assertNotSame($pair['keep'], $pair['remove']);
        }
    }

    public function test_no_work_is_removed_in_two_lists_and_no_chain_comes_back()
    {
        $to = array_column($this->pairs('iraq'), 'keep', 'remove');
        foreach (['azhar', 'princeton'] as $source) {
            $other = array_column($this->pairs($source), 'keep', 'remove');
            $this->assertSame([], array_values(array_intersect(array_keys($to), array_keys($other))), "also removed in the list of {$source}");
            $to += $other;
        }
        foreach (array_keys($to) as $work) {
            for ($id = $work, $steps = 0; isset($to[$id]); $id = $to[$id]) {
                $this->assertLessThan(5, ++$steps, "the merges of #{$work} go round");
            }
        }
    }
}
