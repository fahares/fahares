<?php

namespace App\Console\Commands;

use App\Support\BrokenPageMarks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Puts Noor's marks back in the page texts written without their signs (step 14.835, App\Support\BrokenPageMarks), in
 * the texts the site has, so a page corrected since keeps its corrections. Running it again changes nothing.
 */
class RestorePageMarksCommand extends Command
{
    /** The books scripts/sources/noor_reference_books.py wrote */
    public const SOURCES = ['ayan', 'fuqaha', 'hadith-mss', 'kalam-turath', 'mosaffa', 'mushar-ar', 'mushar-authors', 'mushar-fa', 'rawdat', 'sarkis', 'tabaqat', 'tazkira'];

    protected $signature = 'sources:restore-page-marks {--dry-run : Count what would change without writing}';

    protected $description = 'Restore the marks of verses and Latin passages that Noor page texts hold as bare words';

    public function handle(): int
    {
        $rows = [];
        $changed = 0;
        $volumes = DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->whereIn('s.code', self::SOURCES)->pluck('s.code', 'v.id');
        foreach ($volumes as $volume => $code) {
            DB::table('source_pages')->where('source_volume_id', $volume)->where('text', 'regexp', 'ayah [0-9]|hadith|latin')
                ->select(['id', 'text'])->chunkById(200, function ($pages) use (&$rows, &$changed, $code) {
                    foreach ($pages as $page) {
                        [$text, $done] = BrokenPageMarks::restore($page->text);
                        if ($text === $page->text) {
                            continue;
                        }
                        $changed++;
                        $rows[$code] ??= ['source' => $code, 'pages' => 0] + array_fill_keys(array_keys($done), 0);
                        $rows[$code]['pages']++;
                        foreach ($done as $kind => $count) {
                            $rows[$code][$kind] += $count;
                        }
                        $this->option('dry-run') || DB::table('source_pages')->where('id', $page->id)->update(['text' => $text, 'updated_at' => now()]);
                    }
                });
        }
        ksort($rows);
        $rows && $this->table(array_keys(reset($rows)), $rows);
        $this->info("{$changed} pages" . ($this->option('dry-run') ? ' would change. Dry run: nothing is saved.' : ' changed.'));

        return self::SUCCESS;
    }
}
