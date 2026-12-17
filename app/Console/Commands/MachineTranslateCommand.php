<?php

namespace App\Console\Commands;

use App\Models\MachineTranslationBatch;
use App\Models\MachineTranslationFailure;
use App\Notifications\SystemNotices;
use App\Support\MachineTranslation\ClaudeTranslator;
use App\Support\MachineTranslation\TranslationCheck;
use App\Support\MachineTranslation\Translator;
use App\Support\MachineTranslation\TranslatorUnavailable;
use App\Support\MachineTranslationQueue;
use App\Support\MachineTranslations;
use App\Support\MachineTranslationWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The nightly Arabic translation of long texts (step 14.709, backlog item 138, docs/plans/i18n-machine-translation.md):
 * what `mt:export` would export, sent to the language model as a Message Batch (half the price of single requests;
 * nothing is urgent at night), checked as scripts/dev/mt-translate checks it, and stored as `mt:import` stores it
 * (origin `machine`, prompt `fa-ar-2`).
 *
 *   mt:translate [--limit=200] [--write] [--collect-only]
 *
 * With --write it does two things in order. Collect: each `open` batch (machine_translation_batches) is asked for its
 * status; one that has ended has its answers read, and for each the text is read again from its records: a text that
 * has changed since is stale and skipped; an answer that is an error, was cut off or refused, or fails a check counts a
 * failed try (`machine_translation_failures`), and a text with MAX_TRIES of them is held, not sent again until its
 * wording changes; any other is stored. A request with no answer, or one that expired or was cancelled, counts no try:
 * its text is simply pending again. A batch the API no longer knows is `lost`. Submit: only when no batch is open, the
 * pending texts that are not held, at most --limit of them (default services.anthropic.mt_limit), go as one batch; if
 * more wait, the admins are told once (system.mt_backlog). --collect-only does the first part only (the hourly run).
 *
 * A failure that would meet every text (sign-in, connection, limits) stops the run with exit code 1, counts no try and
 * leaves the batch rows as they were. Without --write nothing is asked of the API and nothing is written: the run
 * counts what it would send and lists the open batches; it needs no key. Without a key (ANTHROPIC_API_KEY) a run with
 * --write does nothing. It writes the two translation tables and its own two (failures, batches), never `manuscripts`,
 * `works` or `people`.
 */
class MachineTranslateCommand extends Command
{
    private const LOCALE = 'ar';

    protected $signature = 'mt:translate {--limit= : at most this many texts (default services.anthropic.mt_limit)} {--write} {--collect-only : only read the answers of batches that have ended}';

    protected $description = 'Translate the long texts that wait for an Arabic translation, with a language model, as Message Batches';

    /** @var array{input: int, cache_read: int, cache_write: int, output: int} */
    private array $usage = ['input' => 0, 'cache_read' => 0, 'cache_write' => 0, 'output' => 0];

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        $limit = max(0, $this->option('limit') !== null ? (int) $this->option('limit') : (int) config('services.anthropic.mt_limit', 200));
        if (! $write) {
            return $this->dryRun($limit);
        }
        if (blank(config('services.anthropic.key'))) {
            $this->line('no ANTHROPIC_API_KEY: nothing sent');

            return self::SUCCESS;
        }

        $translator = app(Translator::class);
        try {
            $this->collect($translator);
            if (! $this->option('collect-only') && ! MachineTranslationBatch::where('status', MachineTranslationBatch::OPEN)->exists()) {
                $this->submit($translator, $limit);
            }
        } catch (TranslatorUnavailable $e) {
            $this->error('stopped: ' . $e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array{pending: array<string, array<string, mixed>>, ready: array<string, array<string, mixed>>, held: int} */
    private function pending(): array
    {
        $pending = [];
        foreach (MachineTranslations::TYPES as $name => $type) {
            foreach ($type['fields'] as $field) {
                $pending += MachineTranslationQueue::pending($name, $field, self::LOCALE)['lines'];
            }
        }
        $held = MachineTranslationFailure::where('locale', self::LOCALE)->whereIn('source_hash', array_keys($pending))
            ->where('tries', '>=', MachineTranslationFailure::MAX_TRIES)->pluck('source_hash')->flip();

        return ['pending' => $pending, 'ready' => array_filter($pending, fn ($line) => ! isset($held[$line['hash']])), 'held' => count($held)];
    }

    private function dryRun(int $limit): int
    {
        $found = $this->pending();
        $open = MachineTranslationBatch::where('status', MachineTranslationBatch::OPEN)->get();
        $send = $open->isEmpty() ? min($limit, count($found['ready'])) : 0;
        $this->table(['pending', 'held', 'would_send', 'over_cap'], [[count($found['pending']), $found['held'], $send, $open->isEmpty() ? count($found['ready']) - $send : 0]]);
        foreach ($open as $batch) {
            $this->line("open batch {$batch->batch_id}: {$batch->requests} texts, sent " . $batch->submitted_at->diffForHumans(null, true) . ' ago');
        }
        $this->line('dry run: nothing sent, the API not asked');

        return self::SUCCESS;
    }

    /** Reads the answers of the batches that have ended */
    private function collect(Translator $translator): void
    {
        $counts = ['batches' => 0, 'running' => 0, 'stored' => 0, 'faulty' => 0, 'stale' => 0, 'unanswered' => 0, 'lost' => 0];
        foreach (MachineTranslationBatch::where('status', MachineTranslationBatch::OPEN)->orderBy('id')->get() as $batch) {
            $counts['batches']++;
            $status = $translator->status($batch->batch_id);
            if ($status === Translator::IN_PROGRESS) {
                $counts['running']++;

                continue;
            }
            if ($status === Translator::GONE) {
                $counts['lost']++;
                $batch->update(['status' => MachineTranslationBatch::LOST, 'collected_at' => now()]);

                continue;
            }
            $this->collectBatch($batch, iterator_to_array($translator->results($batch->batch_id)), $counts);
        }
        if ($counts['batches'] > 0) {
            $this->table(array_keys($counts), [$counts]);
            $this->table(array_keys($this->usage), [$this->usage]);
        }
    }

    /** @param  array<string, \App\Support\MachineTranslation\TranslationResult>  $results */
    private function collectBatch(MachineTranslationBatch $batch, array $results, array &$counts): void
    {
        $mine = ['stored' => 0, 'faulty' => 0, 'stale' => 0, 'unanswered' => 0];
        $usage = ['input' => 0, 'cache_read' => 0, 'cache_write' => 0, 'output' => 0];
        foreach ($batch->lines as $customId => $line) {
            $result = $results[$customId] ?? null;
            if ($result === null || $result->hasNoAnswer()) {
                $mine['unanswered']++;

                continue;
            }
            foreach ($usage as $key => $n) {
                $usage[$key] += (int) ($result->usage[$key] ?? 0);
            }
            $text = $this->currentText($line);
            if ($text === null) {
                $mine['stale']++;

                continue;
            }
            $why = $result->error !== null ? [$result->error] : ($result->stopReason !== 'end_turn' ? ["stop:{$result->stopReason}"]
                : TranslationCheck::faults($text, $result->value, $result->stopReason));
            if ($why !== []) {
                $mine['faulty']++;
                $this->noteFailure($line['hash'], implode('; ', $why));

                continue;
            }
            $done = MachineTranslationWriter::write(
                ['type' => $line['type'], 'field' => $line['field'], 'locale' => $batch->locale, 'hash' => $line['hash'], 'ids' => $line['ids'],
                    'value' => $result->value, 'model' => ClaudeTranslator::MODEL, 'prompt' => ClaudeTranslator::PROMPT],
                true,
            );
            $mine['stored'] += $done['new'] + $done['changed'];
            MachineTranslationFailure::where(['source_hash' => $line['hash'], 'locale' => $batch->locale])->delete();
        }
        $batch->update($mine + [
            'status' => MachineTranslationBatch::COLLECTED, 'collected_at' => now(),
            'input_tokens' => $usage['input'], 'cache_read_tokens' => $usage['cache_read'],
            'cache_write_tokens' => $usage['cache_write'], 'output_tokens' => $usage['output'],
        ]);
        foreach ($mine as $key => $n) {
            $counts[$key] += $n;
        }
        foreach ($usage as $key => $n) {
            $this->usage[$key] += $n;
        }
    }

    /** The text of the line as its records hold it now, or null when none of them still has the wording that was sent */
    private function currentText(array $line): ?string
    {
        $type = MachineTranslations::TYPES[$line['type']] ?? null;
        if (! $type) {
            return null;
        }
        $model = $type['model'];
        $texts = DB::table((new $model)->getTable())->whereIn('id', $line['ids'])->pluck($line['field']);
        foreach ($texts as $text) {
            if (is_string($text) && trim($text) !== '' && MachineTranslations::hash($text) === $line['hash']) {
                return trim(str_replace(["\r\n", "\r"], "\n", $text));
            }
        }

        return null;
    }

    /** Sends the pending texts that are not held, at most the cap, as one batch */
    private function submit(Translator $translator, int $limit): void
    {
        $found = $this->pending();
        $batch = array_slice($found['ready'], 0, $limit, true);
        $over = count($found['ready']) - count($batch);
        $sent = null;
        if ($batch !== []) {
            $lines = [];
            $made = [];
            foreach ($batch as $line) {
                $lines[$line['hash']] = $line;
                $made[$line['hash']] = ['type' => $line['type'], 'field' => $line['field'], 'hash' => $line['hash'], 'ids' => $line['ids']];
            }
            $id = $translator->submit($lines);
            MachineTranslationBatch::create(['batch_id' => $id, 'locale' => self::LOCALE, 'status' => MachineTranslationBatch::OPEN,
                'requests' => count($lines), 'lines' => $made, 'submitted_at' => now()]);
            $sent = $id;
        }
        $this->table(['pending', 'held', 'sent', 'over_cap', 'batch'], [[count($found['pending']), $found['held'], count($batch), $over, $sent ?? '-']]);
        if ($over > 0) {
            SystemNotices::machineTranslationBacklog($over, $limit);
        }
    }

    /** One more failed try of a wording */
    private function noteFailure(string $hash, string $reason): void
    {
        $row = MachineTranslationFailure::firstOrNew(['source_hash' => $hash, 'locale' => self::LOCALE]);
        $row->tries = $row->exists ? $row->tries + 1 : 1;
        $row->reason = mb_substr($reason, 0, 255);
        $row->save();
    }
}
