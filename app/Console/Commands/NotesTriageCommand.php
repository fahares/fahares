<?php

namespace App\Console\Commands;

use App\Models\Note;
use App\Suggestions\Triage\NoteTriage;
use Illuminate\Console\Command;

/**
 * Readers' published notes on a source's text, read by a language model (step 14.760, backlog item 205 part C):
 * each says whether the note shows a mistake in a field of the records on that text, and a proposal it is sure of
 * becomes a pending suggestion by the note's writer (NoteTriage). Nothing is applied: reviewers decide.
 *
 *   notes:triage [--write] [--limit=20] [--note=ID] [--queue-existing]
 *
 * A note waits once it is published or edited while it is. --queue-existing --write puts in the queue the published
 * notes never read (those published before step 14.760), for the hourly run to read; it asks nothing of the API.
 * Without --write nothing is asked of the API: it lists the notes that wait and what one of them would send (with
 * --note, that note). --note reads that note again even if it was read before. Without a key (ANTHROPIC_API_KEY) a
 * run with --write does nothing. It writes `notes.triage*` and `field_suggestions`, never `manuscripts`, `works` or
 * `people`.
 */
class NotesTriageCommand extends Command
{
    protected $signature = 'notes:triage {--write} {--limit=20} {--note=} {--queue-existing}';

    protected $description = 'Readers\' notes on source texts: a language model drafts suggestions from them (step 14.760)';

    public function handle(): int
    {
        if ($this->option('queue-existing')) {
            $existing = Note::where('public_status', 'published')->whereNull('triage');
            $this->info('published notes never read: ' . $existing->count());
            if ($this->option('write')) {
                $this->info('queued: ' . $existing->toBase()->update(['triage' => 'pending']));
            }

            return self::SUCCESS;
        }
        $query = $this->option('note')
            ? Note::whereKey((int) $this->option('note'))->where('public_status', 'published')
            : Note::where('triage', 'pending')->where('public_status', 'published')->orderBy('published_at');
        $notes = $query->limit(max(1, (int) $this->option('limit')))->get();
        $this->info(sprintf('notes to read: %d (waiting in all: %d)', $notes->count(), Note::where('triage', 'pending')->count()));
        if (! $this->option('write')) {
            if ($note = $notes->first()) {
                $this->line(json_encode(NoteTriage::context($note), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            }
            $this->comment('dry run: nothing asked, nothing written (--write to run)');

            return self::SUCCESS;
        }
        if (! filled(config('services.anthropic.key'))) {
            $this->warn('no ANTHROPIC_API_KEY: nothing done');

            return self::SUCCESS;
        }
        $triage = app(NoteTriage::class);
        $counts = [];
        foreach ($notes as $note) {
            $outcome = $triage->run($note);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            $this->line("note {$note->id}: {$outcome}" . ($outcome === 'suggested' ? ' → ' . implode(', ', $note->triage_result['suggestions']) : ''));
        }
        ksort($counts);
        $this->info('done: ' . (urldecode(http_build_query($counts, '', ', ')) ?: 'nothing'));

        return ($counts['failed'] ?? 0) > 0 && count($counts) === 1 ? self::FAILURE : self::SUCCESS;
    }
}
