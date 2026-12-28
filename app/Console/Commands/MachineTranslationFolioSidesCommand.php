<?php

namespace App\Console\Commands;

use App\Models\MachineTranslation;
use App\Support\MachineTranslations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The side of a folio in the Arabic translations already stored (step 14.862): «53و-111ظ» becomes «53أ-111ب», as
 * the prompt writes it from `fa-ar-4` on. The side is read from the Persian text of the same wording, not from the
 * Arabic letter: a number the Persian text has with «ر» alone becomes «أ» and one with «پ» alone «ب», so a «ر» or «پ»
 * the model left as it was is turned too, and a side it wrote wrong («101ر» as «101ظ») is put right (counted as
 * `corrected`). Where the Persian text has both sides of that folio, the Arabic letter decides. A number the Persian
 * text has with neither is left alone: a «و» after a number may be the Arabic «and». A row a person wrote or
 * reviewed is left alone, and so is one whose Persian text is no longer found.
 *
 * Dry run by default; `--write` changes the rows. It writes only `machine_translations` and
 * `machine_text_translations`, and running it again changes nothing.
 */
class MachineTranslationFolioSidesCommand extends Command
{
    protected $signature = 'mt:folio-sides {--write : change the rows} {--samples=15 : how many of each kind to print}';

    protected $description = 'Rewrite the folio sides «و/ظ» of stored Arabic translations as «أ/ب»';

    private const DIGITS = '0-9٠-٩۰-۹';

    /** A number, then «و», «ظ», «ر» or «پ», then no letter or number: «12ظ», «6و-7ظ», «(44و)», «30ر» */
    private const MARK = '/([' . self::DIGITS . ']+)[\s\x{200C}]?([وظرپ])(?![\p{L}\p{M}' . self::DIGITS . '])/u';

    private const SQL_MARK = '[0-9٠-٩۰-۹] ?(ظ|و|ر|پ)';

    private const SQL_SIDE = '[0-9٠-٩۰-۹][ ‌]?(ر|پ|ب|r|v|a|b)';

    private array $count = ['rows' => 0, 'changed' => 0, 'marks' => 0, 'corrected' => 0, 'unconfirmed' => 0, 'no_source' => 0, 'by_a_person' => 0, 'verso_left' => 0];

    private array $samples = ['changed' => [], 'corrected' => [], 'unconfirmed' => [], 'no_source' => []];

    public function handle(): int
    {
        $write = (bool) $this->option('write');

        // the Persian texts of the typed notes, by the mark of their wording
        $notes = [];
        foreach (DB::table('manuscript_notes')->where('text', 'regexp', self::SQL_SIDE)->orderBy('id')->cursor() as $note) {
            $notes[MachineTranslations::hash((string) $note->text)] ??= (string) $note->text;
        }
        // and of the note lists of the older catalogues, kept in the copy's metadata (step 14.666)
        // (the JSON may keep its letters as \uXXXX, so the texts are not searched for a side in SQL)
        foreach (DB::table('manuscripts')->where('metadata', 'regexp', 'residual_notes|editorial_notes')->orderBy('id')->select('id', 'metadata')->cursor() as $copy) {
            $metadata = json_decode((string) $copy->metadata, true) ?: [];
            foreach (['residual_notes', 'editorial_notes'] as $key) {
                foreach ((array) ($metadata[$key] ?? []) as $text) {
                    if (is_string($text) && trim($text) !== '' && self::sides($text) !== []) {
                        $notes[MachineTranslations::hash($text)] ??= $text;
                    }
                }
            }
        }

        foreach (DB::table('machine_text_translations')->where('locale', 'ar')->where('value', 'regexp', self::SQL_MARK)->orderBy('id')->cursor() as $row) {
            $this->row('machine_text_translations', $row, $notes[$row->source_hash] ?? null, $write);
        }
        foreach (DB::table('machine_translations')->where('locale', 'ar')->where('value', 'regexp', self::SQL_MARK)->orderBy('id')->cursor() as $row) {
            $text = class_exists($row->translatable_type) ? $row->translatable_type::find($row->translatable_id)?->getAttribute($row->field) : null;
            $source = is_string($text) && MachineTranslations::hash($text) === $row->source_hash ? $text : null;
            $this->row('machine_translations', $row, $source, $write);
        }

        $this->table(array_keys($this->count), [$this->count]);
        foreach ($this->samples as $kind => $lines) {
            $this->line("— {$kind}:");
            foreach ($lines as $line) {
                $this->line('  ' . $line);
            }
        }
        $this->info($write ? 'written' : 'dry run: nothing written');

        return self::SUCCESS;
    }

    private function row(string $table, object $row, ?string $source, bool $write): void
    {
        if (! preg_match(self::MARK, $row->value)) {
            return;
        }
        $this->count['rows']++;
        if ($row->origin !== MachineTranslation::ORIGIN_MACHINE || $row->reviewed_by !== null) {
            $this->count['by_a_person']++;

            return;
        }
        if ($source === null) {
            // «ظ» after a number is never a word of its own: such a row is counted, to be read by a person
            $this->count['verso_left'] += preg_match_all('/[' . self::DIGITS . ']\s?ظ(?![\p{L}\p{M}])/u', $row->value);
            $this->count['no_source']++;
            $this->sample('no_source', "{$table} #{$row->id}: " . $this->around($row->value));

            return;
        }
        $sides = self::sides($source);
        $marks = 0;
        $missed = 0;
        $corrected = 0;
        $value = preg_replace_callback(self::MARK, function (array $m) use ($sides, &$marks, &$missed, &$corrected) {
            $number = self::latin($m[1]);
            $written = in_array($m[2], ['و', 'ر'], true) ? 'ر' : 'پ';
            $recto = isset($sides[$number . 'ر']);
            $verso = isset($sides[$number . 'پ']);
            if (! $recto && ! $verso) {
                // «ر» and «پ» are no Arabic words, but without the Persian side nothing says which folio this is
                $missed++;

                return $m[0];
            }
            $side = $recto && $verso ? $written : ($recto ? 'ر' : 'پ');
            if ($side !== $written && $m[2] === 'و' && $m[0] !== $m[1] . $m[2]) {
                // «146 و 147»: a «و» standing apart that the text does not have as a recto is the Arabic «and»
                $missed++;

                return $m[0];
            }
            $corrected += (int) ($side !== $written);
            $marks++;

            return $m[1] . ($side === 'ر' ? 'أ' : 'ب');
        }, $row->value);
        if ($corrected > 0) {
            $this->count['corrected'] += $corrected;
            $this->sample('corrected', "{$table} #{$row->id}: " . $this->around($row->value) . '  ⇐  ' . mb_substr($source, 0, 90));
        }
        $this->count['verso_left'] += preg_match_all('/[' . self::DIGITS . ']\s?ظ(?![\p{L}\p{M}])/u', (string) $value);
        if ($missed > 0) {
            $this->count['unconfirmed'] += $missed;
            $this->sample('unconfirmed', "{$table} #{$row->id}: " . $this->around($row->value) . '  ⇐  ' . mb_substr($source, 0, 90));
        }
        if ($marks === 0) {
            return;
        }
        $this->count['changed']++;
        $this->count['marks'] += $marks;
        $this->sample('changed', "{$table} #{$row->id}: " . $this->around($row->value) . '  ⇒  ' . $this->around($value, '/[' . self::DIGITS . ']+[أب](?![\p{L}])/u'));
        if ($write) {
            DB::table($table)->where('id', $row->id)->where('value', $row->value)->update(['value' => $value, 'updated_at' => now()]);
        }
    }

    /**
     * The folio sides a text of a cataloguer names: «53ر» and «111پ» as keys, digits in Latin. The side is «ر» or «پ»
     * after the number (a space or a half-space may stand between), or, right after the number, «ب» for the verso and
     * the Latin «r», «a» / «v», «b» of a catalogue in English («fol. 241v», «439b»).
     *
     * @return array<string, true>
     */
    public static function sides(string $text): array
    {
        $number = '([' . self::DIGITS . ']+)';
        preg_match_all('/' . $number . '[\s\x{200C}]?([رپ])(?![\p{L}\p{M}])|' . $number . '([بrvab])(?![\p{L}\p{M}])/u', $text, $found, PREG_SET_ORDER);
        $sides = [];
        foreach ($found as $m) {
            $letter = $m[2] !== '' ? $m[2] : $m[4];
            $sides[self::latin($m[2] !== '' ? $m[1] : $m[3]) . (in_array($letter, ['ر', 'r', 'a'], true) ? 'ر' : 'پ')] = true;
        }

        return $sides;
    }

    private static function latin(string $number): string
    {
        return strtr($number, array_combine(
            ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        ));
    }

    private function sample(string $kind, string $line): void
    {
        if (count($this->samples[$kind]) < (int) $this->option('samples')) {
            $this->samples[$kind][] = $line;
        }
    }

    /** The words around the first mark of a text */
    private function around(string $text, string $pattern = self::MARK): string
    {
        if (! preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            return mb_substr($text, 0, 60);
        }
        $at = mb_strlen(substr($text, 0, $m[0][1]));

        return '…' . mb_substr($text, max(0, $at - 25), 60) . '…';
    }
}
