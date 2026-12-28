<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\User;
use App\Models\Work;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carries out a reviewer's decision on the machine matches judged one by one outside the site (step 14.855): each
 * line of the file is one match with its verdict, {"id", "q": "W|P|M", "record", "item", "page", "role", "v":
 * "yes|mention|no"}. «yes» is verified, one batch for each queue (SourceEntry::bulkVerify); «mention», a match made as
 * the work's own entry whose printed entry is about something else and names the work, becomes a mention and is
 * verified (moveToItem); «no» is rejected (review). The last two are logged one by one.
 *
 * A match reviewed already, or one that no longer ties what was judged (another record, printed entry, page or role),
 * is not touched, so a second run writes nothing. --undo takes the mentions and rejections of the file back while they
 * are still as this command left them; a batch goes back with catalogs:revert-bulk-verify <batch>.
 */
class ApplyLinkVerdictsCommand extends Command
{
    private const TYPES = ['M' => Manuscript::class, 'W' => Work::class, 'P' => Person::class];

    /** The «queue» a batch names, as the panel's own bulk verifications (the catalogue references' name none). */
    private const BATCH_QUEUE = ['M' => [], 'W' => ['queue' => 'source-links'], 'P' => ['queue' => 'person-lives']];

    protected $signature = 'sources:apply-link-verdicts
        {file : JSON lines, one judged match each}
        {--user= : The reviewer\'s id, whose decision this is (needed with --apply)}
        {--undo : Take the file\'s mentions and rejections back to review}
        {--apply : Write; without it the command only counts}';

    protected $description = 'Verify, reject or turn into mentions the machine matches judged in a file';

    public function handle(): int
    {
        $user = $this->option('user') ? User::find($this->option('user')) : null;
        if (($this->option('apply') || $this->option('undo')) && ! $user?->can('catalog_refs.review')) {
            $this->error('--apply and --undo need --user, a reviewer of the matches.');

            return self::FAILURE;
        }
        $verdicts = $this->verdicts($this->argument('file'));
        if ($verdicts === null) {
            return self::FAILURE;
        }
        $this->option('undo') ? $this->takeBack($verdicts, $user) : $this->carryOut($verdicts, $user);
        if (! $this->option('apply')) {
            $this->warn('Dry run: nothing is written.');
        }

        return self::SUCCESS;
    }

    /** @return ?array<int, object> by the match's id; null when a line cannot be read, for then nothing is written */
    private function verdicts(string $file): ?array
    {
        $verdicts = [];
        foreach (is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $n => $line) {
            $row = json_decode($line);
            if (! isset($row->id, $row->record, $row->role, self::TYPES[$row->q ?? '']) || ! in_array($row->v ?? null, ['yes', 'mention', 'no'], true)
                || isset($verdicts[$row->id]) || ($row->v === 'mention' && ($row->q !== 'W' || $row->role !== SourceEntry::ROLE_ENTRY || empty($row->item)))) {
                $this->error('Line ' . ($n + 1) . ' is not a verdict, or repeats a match.');

                return null;
            }
            $verdicts[$row->id] = $row;
        }
        if (! $verdicts) {
            $this->error('No verdicts in the file.');

            return null;
        }

        return $verdicts;
    }

    private function carryOut(array $verdicts, ?User $user): void
    {
        $found = [];
        $counts = array_fill_keys(['reviewed already or gone', 'no longer what was judged', 'a mention already tied'], 0);
        foreach (array_chunk($verdicts, 1000) as $chunk) {
            $entries = SourceEntry::awaitingReview()->whereIn('id', array_column($chunk, 'id'))->get()->keyBy('id');
            foreach ($chunk as $row) {
                $entry = $entries[$row->id] ?? null;
                if (! $entry) {
                    $counts['reviewed already or gone']++;
                } elseif (! $this->isJudged($entry, $row)) {
                    $counts['no longer what was judged']++;
                } elseif ($row->v === 'mention' && $this->tiedAsMention($entry)) {
                    $counts['a mention already tied']++;
                } else {
                    $found[$row->v][$row->q][] = $entry->id;
                }
            }
        }
        foreach ($found as $verdict => $queues) {
            foreach ($queues as $queue => $ids) {
                $this->line("{$verdict} {$queue}: " . count($ids));
            }
        }
        foreach ($counts as $why => $count) {
            $this->line("skipped, {$why}: {$count}");
        }
        if (! $this->option('apply')) {
            return;
        }

        foreach ($found['yes'] ?? [] as $queue => $ids) {
            $batch = SourceEntry::bulkVerify(SourceEntry::whereIn('id', $ids), $user, self::BATCH_QUEUE[$queue] + ['rule' => 'judged-links', 'step' => '14.855']);
            $this->info("yes {$queue}: verified {$batch->new_values['count']}, batch #{$batch->id}.");
        }
        $done = ['mention' => 0, 'no' => 0];
        foreach ($done as $verdict => $_) {
            foreach (array_merge(...array_values($found[$verdict] ?? [[]])) as $id) {
                // read again: someone may have reviewed it since the list was made
                $entry = SourceEntry::awaitingReview()->with('sourceItem')->find($id);
                if (! $entry) {
                    continue;
                }
                $verdict === 'no' ? $entry->review($user, SourceEntry::STATUS_REJECTED) : $entry->moveToItem($entry->sourceItem, SourceEntry::ROLE_MENTION, $user);
                $done[$verdict]++;
            }
        }
        $this->info("mentions: {$done['mention']}; rejected: {$done['no']}.");
    }

    private function takeBack(array $verdicts, User $user): void
    {
        $done = ['mention' => 0, 'no' => 0, 'kept' => 0];
        foreach ($verdicts as $row) {
            if ($row->v === 'yes') {
                continue;
            }
            $entry = SourceEntry::find($row->id);
            $mine = $entry && (int) $entry->reviewed_by === $user->id && ($row->v === 'no' ? $entry->status === SourceEntry::STATUS_REJECTED
                : $entry->status === SourceEntry::STATUS_VERIFIED && $entry->role === SourceEntry::ROLE_MENTION);
            $log = $mine && $row->v === 'mention' ? $this->lastMove($entry) : null;
            if (! $mine || ($row->v === 'mention' && ! $log)) {
                $done['kept']++;

                continue;
            }
            if ($this->option('apply')) {
                $row->v === 'no' ? $entry->reopen($user, SourceEntry::STATUS_REJECTED) : $this->undoMove($entry, $log, $user);
            }
            $done[$row->v]++;
        }
        $this->info("back to review: {$done['mention']} mentions, {$done['no']} rejections; kept {$done['kept']} not as this command left them.");
    }

    /** The match is still the tie that was judged. */
    private function isJudged(SourceEntry $entry, object $row): bool
    {
        return $entry->citable_type === self::TYPES[$row->q] && (int) $entry->citable_id === (int) $row->record && $entry->role === $row->role
            && (int) $entry->source_item_id === (int) ($row->item ?? 0) && (int) $entry->page_start === (int) ($row->page ?? 0);
    }

    private function tiedAsMention(SourceEntry $entry): bool
    {
        return SourceEntry::where('citable_type', $entry->citable_type)->where('citable_id', $entry->citable_id)->where('source_item_id', $entry->source_item_id)
            ->where('role', SourceEntry::ROLE_MENTION)->whereKeyNot($entry->id)->where('status', '!=', SourceEntry::STATUS_REJECTED)->exists();
    }

    /** The log that made the match a mention, if its review is still the one of that log. */
    private function lastMove(SourceEntry $entry): ?AuditLog
    {
        $log = AuditLog::where('auditable_type', SourceEntry::class)->where('auditable_id', $entry->id)->latest('id')->first();

        return $log?->action === SourceEntry::ACTION_MOVE_ITEM && ($log->old_values['role'] ?? null) === SourceEntry::ROLE_ENTRY
            && ($log->new_values['reviewed_at'] ?? null) === $entry->reviewed_at?->format('Y-m-d H:i:s') ? $log : null;
    }

    private function undoMove(SourceEntry $entry, AuditLog $log, User $user): void
    {
        DB::transaction(function () use ($entry, $log, $user) {
            $now = $entry->only(['status', 'reviewed_by', 'role']);
            $entry->update(array_intersect_key($log->old_values, array_flip(SourceEntry::ITEM_COLUMNS)));
            AuditLog::create(['user_id' => $user->id, 'auditable_type' => SourceEntry::class, 'auditable_id' => $entry->id, 'action' => SourceEntry::ACTION_REOPEN,
                'old_values' => $now + ['rolled_back_log_id' => $log->id], 'new_values' => $entry->only(['status', 'reviewed_by', 'role']), 'created_at' => now()]);
        });
    }
}
