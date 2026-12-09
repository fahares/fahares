<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Support\PrintedShelfmarkFix;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Sends the copies whose Fankha shelfmark a printed catalogue gives another way (backlog item 64; list of step 14.546, queue of step 14.554) to the
 * panel's queue «شمارۀ نسخه از روی فهرست چاپی», one item each, from database/data/printed_shelfmarks_step14_546.json.
 * The list was made on the local copy of production (../fahares-sources/item64-shelfmarks/): each copy by its id and
 * the shelfmark it had there, with the printed entries that may be it and a level («high» first).
 *
 * A copy that is gone, or whose shelfmark is no longer the one the list read, is left out; an item already queued
 * stays as it is, whatever its status. Without --apply nothing is written; safe to run again.
 */
class QueuePrintedShelfmarksCommand extends Command
{
    protected $signature = 'reviews:queue-printed-shelfmarks
        {--apply : Write; without it the command only reports}
        {--file= : The list (database/data/printed_shelfmarks_step14_546.json)}';

    protected $description = 'Queue the Fankha shelfmarks the printed catalogues give another way, for review in the panel (step 14.554, backlog item 64)';

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/printed_shelfmarks_step14_546.json');
        $file = File::exists($path) ? json_decode(File::get($path), true) : null;
        if (! $file || ! isset($file['items'])) {
            $this->error("List missing or invalid: {$path}");

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $type = PrintedShelfmarkFix::TYPE;
        $existing = ManuscriptReview::where('type', $type)->pluck('key')->flip();
        $copies = Manuscript::whereIn('id', array_column($file['items'], 'manuscript_id'))->pluck('shelfmark', 'id');
        $counts = [];
        $bump = function (string $k) use (&$counts) {
            $counts[$k] = ($counts[$k] ?? 0) + 1;
        };

        $run = function () use ($file, $existing, $copies, $apply, $type, $bump) {
            foreach ($file['items'] as $item) {
                $id = (int) $item['manuscript_id'];
                $key = 'manuscript:' . $id;
                if (isset($existing[$key])) {
                    $bump('already queued');

                    continue;
                }
                if (! $copies->has($id)) {
                    $bump('copy gone');

                    continue;
                }
                if ((string) $copies[$id] !== (string) $item['shelfmark']) {
                    $bump('shelfmark changed since the list');

                    continue;
                }
                $bump("queued: {$item['level']}");
                if ($apply) {
                    ManuscriptReview::create(['type' => $type, 'key' => $key, 'manuscript_id' => $id, 'status' => 'open',
                        'reason' => (PrintedShelfmarkFix::GROUPS[$item['group']] ?? $item['group']) . ' (گام ۱۴.۵۴۶)',
                        'suggestion' => array_diff_key($item, ['manuscript_id' => 0]) + ['step' => $file['step'] ?? '14.546']]);
                }
            }
        };
        $apply ? DB::transaction($run) : $run();

        ksort($counts);
        foreach ($counts as $what => $n) {
            $this->line("{$what}: {$n}");
        }
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }
}
