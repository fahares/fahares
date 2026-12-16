<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Step 14.679: a command that writes copies, works or people (DB::table on manuscripts, works or people, or an audit
 * log with corpus_fix) asks which columns reviewers corrected (ProtectedColumns or ReviewedLock), or says in its
 * docblock why it need not (`@reviewed-ok <why>`). A corpus fix of 30 Oct 2026 moved copy 241167 back to the work an
 * approved suggestion had taken it from, and fill-death-years gave person 6637 back the death year two approved
 * suggestions had cleared: neither command asked.
 */
class ReviewedColumnsGuardTest extends TestCase
{
    /**
     * The commands that wrote before this test and do not ask, with what they write (surveyed in step 14.679). A new
     * command does not join this list: it asks, or carries @reviewed-ok. One taken off the list asks from then on.
     */
    private const BEFORE = [
        'AddRulerAliases' => 'people.aliases, only adds spellings (13.128, run)',
        'ArabicPersonNames' => 'people.name_ar drafts; a manual name is kept (14.642)',
        'CopyExcerpts' => 'manuscripts.incipit_text/explicit_text from the excerpt rows\' texts (14.544, run)',
        'DropCitationKey' => 'manuscripts.metadata.catalog_citation removed (14.413, run)',
        'DropRepeatedCitations' => 'source_entries rows only (14.455, run)',
        'EnrichCatalogueCopies' => 'empty manuscript columns, or ones it filled itself (14.655, run)',
        'FillDeathRanges' => 'people.death_from/to/certainty/hedge from life dates; life_dates_raw only where empty (13.101)',
        'FillScribedGaps' => 'people.scribed_gap, derived (14.430)',
        'FillSourceImprints' => 'sources and source_volumes only (14.394, run)',
        'FixCopySideFindings' => 'copy date and scribe, only while the value is still the file\'s «from» (14.444)',
        'FixDescriptivePeople' => 'names, authors and scribes only while they still hold the descriptive value (14.435)',
        'FixScriptScribeLeftovers' => 'scripts and scribe, only while the value is still the file\'s «from» (14.434)',
        'LabelEntryStatuses' => 'works.entry_status where empty (14.467, run)',
        'LinkCatalogVolumes' => 'manuscripts.metadata.catalog_source, derived (12.37)',
        'LinkViaf' => 'people.authority_ids, only adds (14.522, run)',
        'MarkDistinctCopies' => 'manuscripts.metadata.is_distinct_work, only adds (14.479, run)',
        'MarkHedgedAuthors' => 'hedges of works.author_name and people.name; skips rows of a suggestion (14.38, run)',
        'MergeCatalogueTwins' => 'merges through RecordMerger, which ReviewedLock guards (14.85, run)',
        'MergeShelfmarkTwins' => 'merges through RecordMerger (ReviewedLock); its shelfmark rewrite is not guarded (14.387, run)',
        'MoveCitedPart' => 'catalog_volume_id of citation entries, derived (14.152, run)',
        'RebuildScripts' => 'manuscripts.script_names from the «خط:» line; skips copies with approved script suggestions (12.45)',
        'SeedFaharesData' => 'initial load; refuses while verify logs exist unless --discard-corrections (3.1)',
        'SplitAdabAlMashq' => 'the user\'s own decision on those works (14.506, run, one-off); its moves and merges go through ReviewedLock',
        'SplitQuranTranslations' => 'the user\'s own decision on those works (14.461, run, one-off); its moves and merges go through ReviewedLock',
    ];

    private const WRITES = '/DB::table\(\'(?:manuscripts|works|people)\'\)[^;]*?->(?:update|insert|insertGetId|delete)\(|\'corpus_fix\'\s*=>/s';

    private const ASKS = '/ProtectedColumns|ReviewedLock|@reviewed-ok\s+\S/';

    public function test_a_command_that_writes_records_asks_which_columns_reviewers_corrected(): void
    {
        $unguarded = [];
        foreach (glob(app_path('Console/Commands/*.php')) as $file) {
            $name = basename($file, 'Command.php');
            $code = file_get_contents($file);
            if (preg_match(self::WRITES, $code) && ! preg_match(self::ASKS, $code) && ! isset(self::BEFORE[$name])) {
                $unguarded[] = basename($file);
            }
        }

        $this->assertSame([], $unguarded, 'These commands write copies, works or people without asking which columns reviewers '
            . 'corrected: read ProtectedColumns (strip / protectsRows) or go through ReviewedLock, or write `@reviewed-ok <why>` in the docblock.');
    }

    public function test_the_list_of_earlier_commands_only_shrinks(): void
    {
        foreach (array_keys(self::BEFORE) as $name) {
            $file = app_path("Console/Commands/{$name}Command.php");
            if (! is_file($file)) {
                continue;
            }
            $code = file_get_contents($file);
            $this->assertFalse((bool) preg_match(self::ASKS, $code), "{$name} now asks: take it off ReviewedColumnsGuardTest::BEFORE.");
        }
    }
}
