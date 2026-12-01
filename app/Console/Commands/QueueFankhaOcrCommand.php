<?php

namespace App\Console\Commands;

use App\Models\Manuscript;
use App\Models\ManuscriptReview;
use App\Support\FankhaOcrFix;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Sends the leftovers of the Fankha OCR check (backlog item 124, step 14.487) to the panel's queue «خطاهای OCR فنخا»,
 * one item each, from database/data/fankha_ocr_review_step14_487.json (the corpus script
 * scripts/fankha_pdf_ocr_step14_449/review_queue.py made it):
 *
 * - fankha_word: the 2,251 «unsure» words of step 14.449, and its 139 heading words grouped by their pair (49);
 * - fankha_name: the names step 14.451 left untouched (123, without the five it settled with the page image);
 * - fankha_shelfmark: the 121 shelfmarks step 14.452 did not write because another copy of the library holds them.
 *
 * An item already queued stays as it is, whatever its status. A name whose record has gone, or a shelfmark that
 * already reads as printed, is not queued. Without --apply nothing is written; safe to run again.
 *
 * --export=<file> writes the decisions taken so far as a TSV for the corpus instead.
 */
class QueueFankhaOcrCommand extends Command
{
    protected $signature = 'reviews:queue-fankha-ocr
        {--apply : Write; without it the command only reports}
        {--file= : The list (database/data/fankha_ocr_review_step14_487.json)}
        {--export= : Write the decisions taken so far to this TSV file and stop}';

    protected $description = 'Queue the Fankha OCR words, names and shelfmarks left for review in the panel (step 14.487, backlog item 124)';

    public const TYPES = ['fankha_word', 'fankha_name', 'fankha_shelfmark'];

    private array $counts = [];

    public function handle(): int
    {
        if ($this->option('export')) {
            return $this->export((string) $this->option('export'));
        }
        $path = $this->option('file') ?: database_path('data/fankha_ocr_review_step14_487.json');
        $file = File::exists($path) ? json_decode(File::get($path), true) : null;
        if (! $file || ! isset($file['words'])) {
            $this->error("List missing or invalid: {$path}");

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $this->counts = [];
        $existing = ManuscriptReview::whereIn('type', self::TYPES)->get(['type', 'key'])->map(fn ($r) => "{$r->type}|{$r->key}")->flip();
        $rows = [];

        foreach ($file['words'] as $w) {
            $rows[] = ['fankha_word', 'word:' . $w['id'], null, $w['why'] === 'judge' ? 'داور ماشینی نامطمئن بود' : 'شکل چاپی جای دیگری از فنخا نیامده است', [
                'list' => 'unsure', 'text' => $w['text'], 'print' => $w['print'], 'print_raw' => $w['print_raw'], 'id' => $w['id'],
                'places' => [['vol' => $w['vol'], 'page' => $w['page'], 'left' => $w['left'], 'right' => $w['right']]],
            ]];
        }
        foreach ($file['headings'] as $h) {
            $places = array_map(function ($p) use ($h) {
                $at = mb_strpos($p['line'], $h['text']);

                return ['vol' => $p['vol'], 'page' => $p['page'], 'line' => $p['line'],
                    'left' => $at === false ? '' : mb_substr(mb_substr($p['line'], 0, $at), -30),
                    'right' => $at === false ? '' : mb_substr($p['line'], $at + mb_strlen($h['text']), 30)];
            }, $h['places']);
            $rows[] = ['fankha_word', 'heading:' . $h['text'] . ':' . $h['print'], null, 'در سطر سرعنوان (●)، که عنوان و موضوع اثر از آن خوانده شده است', [
                'list' => 'heading', 'text' => $h['text'], 'print' => $h['print'], 'places' => $places,
            ]];
        }
        foreach ($file['names'] as $n) {
            $record = $n['record'] === 'copy' ? Manuscript::class : \App\Models\Work::class;
            if (! $record::whereKey($n['site_id'])->exists()) {
                $this->bump('fankha_name: record gone');

                continue;
            }
            $rows[] = ['fankha_name', "name:{$n['record']}:{$n['site_id']}:{$n['old']}", $n['record'] === 'copy' ? $n['site_id'] : null,
                ['TYPO' => 'شاید غلط چاپ', 'UNSURE' => 'نامطمئن', 'OTHER' => 'شکل چاپی نام شخص دیگری است'][$n['verdict']] ?? $n['verdict'],
                ['record' => $n['record'], 'site_id' => $n['site_id'], 'site_value' => $n['site_value'], 'old' => $n['old'], 'new' => $n['new'],
                    'person_id' => $n['person_id'], 'person_name' => $n['person_name'], 'verdict' => $n['verdict'], 'note' => $n['note']]];
        }
        foreach ($file['shelfmarks'] as $s) {
            $copy = Manuscript::find($s['site_id'], ['id', 'shelfmark']);
            if (! $copy) {
                $this->bump('fankha_shelfmark: copy gone');

                continue;
            }
            if ($copy->shelfmark === $s['printed_shelfmark']) {
                $this->bump('fankha_shelfmark: already as printed');

                continue;
            }
            $rows[] = ['fankha_shelfmark', 'manuscript:' . $s['site_id'], $s['site_id'], 'شمارۀ چاپی از آنِ نسخۀ دیگری از همین کتابخانه است', [
                'shelfmark' => $s['shelfmark_on_site'], 'printed' => $s['printed_shelfmark'], 'other_id' => $s['other_site_id'],
                'other_title' => $s['other_title'], 'city' => $s['city'], 'library' => $s['library'], 'title' => $s['title'],
            ]];
        }

        $run = function () use ($rows, $existing, $apply) {
            foreach ($rows as [$type, $key, $manuscript, $reason, $suggestion]) {
                if (isset($existing["{$type}|{$key}"])) {
                    $this->bump("{$type}: already queued");

                    continue;
                }
                $this->bump("{$type}: queued" . ($type === 'fankha_word' ? " ({$suggestion['list']})" : ''));
                if ($type === 'fankha_word' && ! $this->output->isQuiet()) {
                    $probe = new ManuscriptReview(['type' => $type, 'suggestion' => $suggestion]);
                    $this->bump('fankha_word: ' . (FankhaOcrFix::places($probe) ? 'found on the site' : 'not found on the site'));
                }
                if ($apply) {
                    ManuscriptReview::create(['type' => $type, 'key' => mb_substr($key, 0, 191), 'manuscript_id' => $manuscript, 'status' => 'open',
                        'reason' => $reason . ' (گام ۱۴.۴۸۷)', 'suggestion' => $suggestion + ['source' => 'step 14.487']]);
                }
            }
        };
        $apply ? DB::transaction($run) : $run();

        ksort($this->counts);
        foreach ($this->counts as $what => $n) {
            $this->line("{$what}: {$n}");
        }
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }

    private function bump(string $key): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + 1;
    }

    /** The decisions as rows the corpus can take: one per word place, name or shelfmark. */
    private function export(string $path): int
    {
        $out = [implode("\t", ['type', 'key', 'status', 'vol', 'page', 'text', 'reading', 'left', 'right', 'record', 'id', 'decided_at'])];
        $clean = fn ($v) => str_replace(["\t", "\n", "\r"], ' ', (string) $v);
        $n = 0;
        foreach (ManuscriptReview::whereIn('type', self::TYPES)->whereIn('status', ['fixed', 'kept'])->orderBy('id')->cursor() as $r) {
            $s = $r->suggestion;
            $reading = $r->status === 'kept' ? ($s['text'] ?? $s['old'] ?? $s['shelfmark'] ?? '') : ($r->decision['reading'] ?? '');
            $n++;
            if ($r->type === 'fankha_word') {
                foreach ((array) $s['places'] as $p) {
                    $out[] = implode("\t", array_map($clean, [$r->type, $r->key, $r->status, $p['vol'], $p['page'], $s['text'], $reading, $p['left'] ?? '', $p['right'] ?? '', '', '', $r->decided_at]));
                }
            } elseif ($r->type === 'fankha_name') {
                $out[] = implode("\t", array_map($clean, [$r->type, $r->key, $r->status, '', '', $s['old'], $reading, '', '', $s['record'], $s['site_id'], $r->decided_at]));
            } else {
                $out[] = implode("\t", array_map($clean, [$r->type, $r->key, $r->status, '', '', $s['shelfmark'], $reading, '', '', 'copy', $r->manuscript_id, $r->decided_at]));
            }
        }
        File::put($path, implode("\n", $out) . "\n");
        $this->info("{$n} decisions written to {$path}");

        return self::SUCCESS;
    }
}
