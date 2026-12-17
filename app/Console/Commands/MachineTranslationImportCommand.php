<?php

namespace App\Console\Commands;

use App\Support\MachineTranslationWriter;
use Illuminate\Console\Command;

/**
 * A language model's translations, read into the site (step 14.664, backlog item 138).
 *
 *   mt:import storage/app/mt/translated.jsonl [--write]
 *
 * One line of JSON for one wording, as scripts/dev/mt-translate writes it: {type, field, locale, hash, ids, value,
 * model, prompt}. Without --write nothing is written: the run says what it would do. A translation is written only
 * for a record whose text still has the wording that was translated (`hash`); a translation a person wrote or read is
 * never replaced; a second run of the same file changes nothing. The records' own texts are only read.
 *
 * The rules live in App\Support\MachineTranslationWriter, which mt:translate shares.
 *
 * A line of the type `manuscript_note` (step 14.666) is the translation of one note text, which many copies share: it
 * is written by the text, into `machine_text_translations` keyed by (`hash`, `locale`); its `ids` are not read. The
 * rules are the same (a row a person wrote or read is kept, the same value is `same`); there is no record whose text
 * could have changed, so `stale` and `gone` stay 0 for these lines.
 */
class MachineTranslationImportCommand extends Command
{
    protected $signature = 'mt:import {file : the JSONL file of translations} {--write}';

    protected $description = 'Read a language model\'s translations of long texts, each checked against the text as it stands';

    public function handle(): int
    {
        $file = $this->argument('file');
        $path = str_starts_with($file, '/') ? $file : base_path($file);
        if (! is_file($path)) {
            $this->error("no such file: {$file}");

            return self::FAILURE;
        }
        $write = (bool) $this->option('write');
        $counts = ['lines' => 0] + MachineTranslationWriter::COUNTS;

        $handle = fopen($path, 'r');
        while (($raw = fgets($handle)) !== false) {
            if (trim($raw) === '') {
                continue;
            }
            $counts['lines']++;
            $line = json_decode($raw, true);
            if (! is_array($line)) {
                $counts['bad_line']++;

                continue;
            }
            foreach (MachineTranslationWriter::write($line, $write) as $key => $n) {
                $counts[$key] += $n;
            }
        }
        fclose($handle);

        $this->table(array_keys($counts), [$counts]);
        $this->line($write ? 'written' : 'dry run: nothing written');

        return self::SUCCESS;
    }
}
