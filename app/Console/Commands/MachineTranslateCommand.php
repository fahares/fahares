<?php

namespace App\Console\Commands;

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

/**
 * The nightly Arabic translation of long texts (step 14.709, backlog item 138, docs/plans/i18n-machine-translation.md):
 * what `mt:export` would export, sent to the language model one text to a request, checked as scripts/dev/mt-translate
 * checks it, and stored as `mt:import` stores it (origin `machine`, prompt `fa-ar-2`).
 *
 *   mt:translate [--limit=200] [--write]
 *
 * At most --limit texts a run; if more wait, the admins are told once (system.mt_backlog). A text whose answer fails
 * a check, is refused or is cut off is counted in `machine_translation_failures`; after MAX_TRIES it is held and not
 * sent again until its wording changes. A failure that would meet every text (sign-in, connection, limits) stops the
 * run with exit code 1 and holds nothing back. Without --write nothing is sent and nothing is written. Without a key
 * (ANTHROPIC_API_KEY) a run with --write does nothing. It writes the two translation tables and the failures table,
 * never `manuscripts`, `works` or `people`.
 */
class MachineTranslateCommand extends Command
{
    private const LOCALE = 'ar';

    protected $signature = 'mt:translate {--limit= : at most this many texts (default services.anthropic.mt_limit)} {--write}';

    protected $description = 'Translate the long texts that wait for an Arabic translation, with a language model';

    public function handle(): int
    {
        $write = (bool) $this->option('write');
        if ($write && blank(config('services.anthropic.key'))) {
            $this->line('no ANTHROPIC_API_KEY: nothing sent');

            return self::SUCCESS;
        }
        $limit = max(0, $this->option('limit') !== null ? (int) $this->option('limit') : (int) config('services.anthropic.mt_limit', 200));

        $pending = [];
        foreach (MachineTranslations::TYPES as $name => $type) {
            foreach ($type['fields'] as $field) {
                $pending += MachineTranslationQueue::pending($name, $field, self::LOCALE)['lines'];
            }
        }
        $tries = MachineTranslationFailure::where('locale', self::LOCALE)->whereIn('source_hash', array_keys($pending))
            ->where('tries', '>=', MachineTranslationFailure::MAX_TRIES)->pluck('source_hash')->flip();
        $ready = array_filter($pending, fn ($line) => ! isset($tries[$line['hash']]));
        $batch = array_slice($ready, 0, $limit);
        $counts = ['pending' => count($pending), 'sent' => 0, 'stored' => 0, 'faulty' => 0, 'held' => count($tries), 'stale' => 0, 'over_cap' => count($ready) - count($batch)];
        $usage = ['input' => 0, 'cache_read' => 0, 'cache_write' => 0, 'output' => 0];

        $exit = self::SUCCESS;
        if ($write && $batch !== []) {
            $translator = app(Translator::class);
            foreach ($batch as $line) {
                try {
                    $result = $translator->translate($line);
                } catch (TranslatorUnavailable $e) {
                    $this->error('stopped: ' . $e->getMessage());
                    $exit = self::FAILURE;
                    break;
                }
                $counts['sent']++;
                foreach ($usage as $key => $n) {
                    $usage[$key] += (int) ($result->usage[$key] ?? 0);
                }
                $why = $result->error !== null ? [$result->error] : ($result->stopReason !== 'end_turn' ? ["stop:{$result->stopReason}"]
                    : TranslationCheck::faults($line['text'], $result->value, $result->stopReason));
                if ($why !== []) {
                    $counts['faulty']++;
                    $this->noteFailure($line['hash'], implode('; ', $why));

                    continue;
                }
                $done = MachineTranslationWriter::write(
                    ['type' => $line['type'], 'field' => $line['field'], 'locale' => $line['locale'], 'hash' => $line['hash'], 'ids' => $line['ids'],
                        'value' => $result->value, 'model' => ClaudeTranslator::MODEL, 'prompt' => ClaudeTranslator::PROMPT],
                    true,
                );
                $counts['stored'] += $done['new'] + $done['changed'];
                $counts['stale'] += $done['stale'] + $done['gone'];
                MachineTranslationFailure::where(['source_hash' => $line['hash'], 'locale' => self::LOCALE])->delete();
            }
        }

        $this->table(array_keys($counts), [$counts]);
        $this->table(array_keys($usage), [$usage]);
        $this->line($write ? 'done' : 'dry run: nothing sent');
        if ($write && $counts['over_cap'] > 0) {
            SystemNotices::machineTranslationBacklog($counts['over_cap'], $limit);
        }

        return $exit;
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
