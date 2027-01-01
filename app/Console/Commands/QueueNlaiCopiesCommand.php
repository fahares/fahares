<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use App\Suggestions\NlaiCopyDecision;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Fills the panel's queue «نسخه‌های ترکیه» (step 14.973, backlog item 167) with the records of «حافظۀ ملی» the imports of
 * steps 14.945, 14.963 and 14.970 left out, from database/data/review_queues/nlai-turkey-questions.json.gz, built outside
 * the app (../fahares-sources/nlai-hafeze-melli/scripts/turkey_build_import.py … review).
 *
 * A record the site has by now is left out of its question, and a work that is gone out of the candidates. A question
 * already queued stays as it is, whatever its status. Without --apply nothing is written; safe to run again.
 */
class QueueNlaiCopiesCommand extends Command
{
    protected $signature = 'reviews:queue-nlai-copies
        {--apply : Write; without it the command only reports}
        {--file= : The questions (database/data/review_queues/nlai-turkey-questions.json.gz)}';

    protected $description = 'Queue the undecided Turkish records of Hafeze-ye Melli for review in the panel (step 14.973, backlog item 167)';

    public function handle(): int
    {
        $path = $this->option('file') ?: database_path('data/review_queues/nlai-turkey-questions.json.gz');
        $json = File::exists($path) ? File::get($path) : '';
        $file = json_decode(str_ends_with($path, '.gz') && $json !== '' ? gzdecode($json) : $json, true);
        if (! isset($file['questions'], $file['libraries'])) {
            $this->error("Questions missing or invalid: {$path}");

            return self::FAILURE;
        }
        $type = NlaiCopyDecision::TYPE;
        $queued = ManuscriptReview::where('type', $type)->pluck('key')->flip();
        $onSite = SourceEntry::where('source_id', Source::where('code', NlaiCopyDecision::SOURCE)->value('id'))->where('citable_type', Manuscript::class)
            ->whereNotNull('url')->pluck('url')->flip();
        $works = Work::whereIn('id', array_merge(...array_column($file['questions'], 'candidates')))->pluck('id')->flip();
        $counts = ['questions queued' => 0, 'copies queued' => 0, 'already queued' => 0, 'records on the site' => 0, 'candidates gone' => 0];

        DB::transaction(function () use ($file, $type, $queued, $onSite, $works, &$counts) {
            foreach ($file['questions'] as $q) {
                if (isset($queued[$q['key']])) {
                    $counts['already queued']++;

                    continue;
                }
                $copies = array_values(array_filter($q['copies'], fn ($c) => ! isset($onSite[$c['source_url']])));
                $candidates = array_values(array_filter($q['candidates'], fn ($id) => isset($works[$id])));
                $counts['records on the site'] += count($q['copies']) - count($copies);
                $counts['candidates gone'] += count($q['candidates']) - count($candidates);
                if (! $copies) {
                    continue;
                }
                $counts['questions queued']++;
                $counts['copies queued'] += count($copies);
                if ($this->option('apply')) {
                    ManuscriptReview::create(['type' => $type, 'key' => $q['key'], 'status' => 'open', 'reason' => mb_substr(implode(' / ', $q['why']), 0, 500) ?: null,
                        'suggestion' => ['copies' => $copies, 'candidates' => $candidates, 'libraries' => array_intersect_key($file['libraries'], array_flip(array_column($copies, 'library'))),
                            'step' => $file['step']] + array_diff_key($q, ['key' => 0, 'why' => 0])]);
                }
            }
        });
        foreach ($counts as $what => $n) {
            $this->line("{$what}: {$n}");
        }
        $this->info($this->option('apply') ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }
}
