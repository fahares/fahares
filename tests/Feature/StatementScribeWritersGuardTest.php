<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Step 14.957, part 9-2 of docs/plans/statement-model-phase2-step9.md (backlog item 206): the code that may write a
 * copy's scribe columns outside App\Statements is a known list. Those writers were not rewritten when the scribe went
 * to the statement model (step 7): a reviewer's decision reaches the model through its «verify» log
 * (App\Statements\Decided), and any other write is read as the record's saying before the next rebuild, because the
 * columns no longer match what the model laid (`entities.laid_hash`).
 *
 * That bridge covers a new writer too, but it has to be a known one: a file of `app/` that names a scribe column and
 * writes something is listed here. Before adding a file, see that what it writes is right to be read as «what the
 * record's source says» (a person's name written in `scribe_name` is not: part 9-3), or write through
 * App\Statements\Gateway instead.
 */
class StatementScribeWritersGuardTest extends TestCase
{
    private const COLUMNS = 'scribe_id|scribe_name|is_bika|has_other_scribes|scribe_certainty|scribe_hedge_raw';

    private const WRITES = '/->(?:update|forceFill|fill|save|saveQuietly|insert|upsert|updateQuietly)\(|::(?:create|forceCreate|insert|upsert|updateOrCreate|firstOrCreate)\(/';

    /** Relative to app/. */
    private const KNOWN = [
        'Console/Commands/AddCorpusWorksCommand.php',
        'Console/Commands/FixAutographNoScribeCommand.php',
        'Console/Commands/FixCopySideFindingsCommand.php',
        'Console/Commands/FixDescriptivePeopleCommand.php',
        'Console/Commands/FixPersonNamesCommand.php',
        'Console/Commands/FixScriptScribeLeftoversCommand.php',
        'Console/Commands/ImportCatalogueCopiesCommand.php',
        'Console/Commands/ImportUnionCatalogueCommand.php',
        'Console/Commands/MarkHedgedAuthorsCommand.php',
        'Console/Commands/MergeCatalogueTwinsCommand.php',
        'Console/Commands/MergeMoayyedTwinsCommand.php',
        'Console/Commands/RebuildCopiesCommand.php',
        'Console/Commands/SeedFaharesDataCommand.php',
        'Console/Commands/SplitScribeHedgesCommand.php',
        'Http/Controllers/Admin/AuditLogController.php',
        'Http/Controllers/Admin/ManuscriptController.php',
        'Http/Controllers/SearchController.php',
        'Models/Concerns/SyncsPrimaryContributor.php',
        'Models/ManuscriptPerson.php',
        'Models/Manuscript.php',
        'Models/SavedSearch.php',
        'Services/PersonMerger.php',
        'Services/PersonReviewQueue.php',
        'Suggestions/ContributorRelations.php',
        'Suggestions/ManuscriptCreator.php',
        'Suggestions/RecordMerger.php',
        'Suggestions/RecordRemover.php',
        'Suggestions/RecordSplitter.php',
        'Suggestions/ReviewDesk.php',
        'Suggestions/TextMarks.php',
        'Suggestions/Triage/NoteTriage.php',
        'Support/FankhaOcrFix.php',
        'Support/PersonNames.php',
    ];

    public function test_the_writers_of_the_scribe_columns_are_the_known_ones(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(app_path()) + 1));
            if ($file->getExtension() !== 'php' || str_starts_with($path, 'Statements/')) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (preg_match('/' . self::COLUMNS . '/', $code) && preg_match(self::WRITES, $code)) {
                $found[] = $path;
            }
        }
        sort($found);

        $this->assertSame([], array_values(array_diff($found, self::KNOWN)),
            'A file names a scribe column and writes something, and is not a known writer: see the note above this test.');
        $this->assertSame([], array_values(array_diff(self::KNOWN, $found)), 'A known writer no longer writes: take it off the list.');
    }
}
