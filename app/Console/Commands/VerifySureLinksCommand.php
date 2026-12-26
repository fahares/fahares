<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\SourceEntry;
use App\Models\User;
use App\Support\SureLinks;
use Illuminate\Console\Command;

/**
 * Verifies in bulk the machine matches SureLinks finds sure (step 14.841), in the name of the reviewer who decided it:
 * one batch, with its audit log row, for each queue. A batch is reverted with its queue's button in the panel or with
 * catalogs:revert-bulk-verify <batch>. A match reviewed already is not touched.
 */
class VerifySureLinksCommand extends Command
{
    /** queue => the «queue» its batch names, as the panel's own bulk verifications (the catalogue references' name none) */
    private const BATCH_QUEUE = ['copies' => [], 'works' => ['queue' => 'source-links'], 'lives' => ['queue' => 'person-lives']];

    protected $signature = 'sources:verify-sure-links
        {--queue=* : copies, works or lives (default: all three)}
        {--user= : The reviewer\'s id, whose decision this is (needed with --apply)}
        {--ids : Print the ids found}
        {--apply : Write; without it the command only counts}';

    protected $description = 'Verify the machine matches whose own data confirms them';

    public function handle(): int
    {
        $queues = $this->option('queue') ?: array_keys(SureLinks::QUEUES);
        if ($unknown = array_diff($queues, array_keys(SureLinks::QUEUES))) {
            $this->error('Unknown queue: ' . implode(', ', $unknown));

            return self::FAILURE;
        }
        $user = $this->option('user') ? User::find($this->option('user')) : null;
        if ($this->option('apply') && ! $user?->can('catalog_refs.review')) {
            $this->error('--apply needs --user, a reviewer of the matches.');

            return self::FAILURE;
        }

        foreach ($queues as $queue) {
            $ids = SureLinks::ids($queue);
            $waiting = SourceEntry::awaitingReview()->where('citable_type', SureLinks::QUEUES[$queue])->count();
            $this->line("{$queue}: " . count($ids) . " sure of {$waiting} awaiting review.");
            if ($this->option('ids')) {
                $this->line(implode(' ', $ids));
            }
            if ($this->option('apply') && $ids) {
                $batch = $this->verify($ids, $user, $queue);
                $this->info("{$queue}: verified {$batch->new_values['count']}, batch #{$batch->id}.");
            }
        }
        if (! $this->option('apply')) {
            $this->warn('Dry run: nothing is written.');
        }

        return self::SUCCESS;
    }

    private function verify(array $ids, User $user, string $queue): AuditLog
    {
        return SourceEntry::bulkVerify(SourceEntry::whereIn('id', $ids), $user,
            self::BATCH_QUEUE[$queue] + ['rule' => 'sure-links', 'step' => '14.841']);
    }
}
