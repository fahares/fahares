<?php

namespace App\Sources;

use App\Models\Manuscript;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Support\Facades\DB;

/**
 * Which order a citing source writes a catalogue's volume and page in (step 14.509, stage 2 of
 * docs/plans/page-text-linking-all-sources.md): each «name A-B» (or «A/B», «A: B», «ج A ص B») in the texts of the
 * citing source's entries is tried both ways against the cited source's entries, and an order fits when its page holds
 * a copy of the citing entry's own work, as PrintedPage::copies() links it. A citation that fits one order only votes
 * for it. The citing entry's text is its entry_text and copy_text, or its source item's text (a bibliography kept by
 * entry); its work is the work of its copy, or the work it cites.
 */
class FormFit
{
    /**
     * @param  list<string>  $names  the names the citing source writes the cited one with, as printed («مرعشی»)
     * @return array{citations: int, volume_first: int, page_first: int, both: int, neither: int, examples: array<string, list<string>>}
     */
    public function measure(Source $citing, Source $cited, array $names): array
    {
        $name = implode('|', array_map(fn ($n) => preg_replace('/\s+/u', '\s*', preg_quote(self::norm($n), '/')), $names));
        // the name not inside a longer one («مجلس» of «فهرست مجلس سنا» is not read: no letter right after it)
        $pattern = '/(?<![\p{L}\p{M}])(?:' . $name . ')(?![\p{L}\p{M}])[\s:،,(]*(?:ج\s*)?(\d{1,4})\s*(?:[-\/:]|[،,]?\s*ص)\s*(\d{1,4})(?!\d)/u';

        $out = ['citations' => 0, 'volume_first' => 0, 'page_first' => 0, 'both' => 0, 'neither' => 0, 'examples' => []];
        SourceEntry::where('source_id', $citing->id)->where('role', SourceEntry::ROLE_ENTRY)->where('status', '!=', SourceEntry::STATUS_REJECTED)
            ->with('sourceItem:id,text')->orderBy('id')
            ->chunk(1000, function ($entries) use ($pattern, $cited, &$out) {
                $works = $this->works($entries);
                $wanted = [];
                foreach ($entries as $e) {
                    $text = self::norm(implode("\n", array_filter([$e->entry_text, $e->copy_text, $e->sourceItem?->text])));
                    if (! ($work = $works[$e->id] ?? null) || ! preg_match_all($pattern, $text, $found, PREG_SET_ORDER)) {
                        continue;
                    }
                    foreach ($found as $m) {
                        $wanted[] = [$work, (int) $m[1], (int) $m[2], trim($m[0])];
                    }
                }
                $held = $this->held($cited, $wanted);
                foreach ($wanted as [$work, $a, $b, $example]) {
                    $out['citations']++;
                    $vf = isset($held["{$work}|{$a}|{$b}"]);
                    $pf = isset($held["{$work}|{$b}|{$a}"]);
                    $key = match (true) { $vf && $pf => 'both', $vf => 'volume_first', $pf => 'page_first', default => 'neither' };
                    $out[$key]++;
                    if (count($out['examples'][$key] ?? []) < 5) {
                        $out['examples'][$key][] = $example;
                    }
                }
            });

        return $out;
    }

    /** @return array<int, int> the work of each entry, by entry id */
    private function works($entries): array
    {
        $copies = Manuscript::whereIn('id', $entries->where('citable_type', Manuscript::class)->pluck('citable_id'))->pluck('work_id', 'id');
        $works = [];
        foreach ($entries as $e) {
            $works[$e->id] = $e->citable_type === Manuscript::class ? $copies[$e->citable_id] ?? null : ($e->citable_type === Work::class ? $e->citable_id : null);
        }

        return array_filter($works);
    }

    /**
     * The «work|volume|page» the cited source holds a copy of, among the ones asked in either order.
     *
     * @param  list<array{0: int, 1: int, 2: int, 3: string}>  $wanted
     * @return array<string, true>
     */
    private function held(Source $cited, array $wanted): array
    {
        if (! $wanted) {
            return [];
        }
        $works = array_unique(array_column($wanted, 0));
        $rows = DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')
            ->where('e.source_id', $cited->id)->where('e.citable_type', Manuscript::class)->where('e.role', SourceEntry::ROLE_ENTRY)
            ->where('e.status', '!=', SourceEntry::STATUS_REJECTED)->whereIn('m.work_id', $works)->whereNotNull('e.page_start')
            ->get(['m.work_id', 'e.volume_number', 'e.page_start', 'e.page_end']);
        $held = [];
        foreach ($rows as $r) {
            for ($page = (int) $r->page_start; $page <= min((int) ($r->page_end ?? $r->page_start), $r->page_start + 30); $page++) {
                $held["{$r->work_id}|{$r->volume_number}|{$page}"] = true;
            }
        }

        return $held;
    }

    /** Persian letters and Western digits, as the pattern reads them. */
    private static function norm(string $s): string
    {
        return strtr($s, ['ي' => 'ی', 'ك' => 'ک', "\u{200C}" => ' ', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5',
            '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6',
            '٧' => '7', '٨' => '8', '٩' => '9']);
    }
}
