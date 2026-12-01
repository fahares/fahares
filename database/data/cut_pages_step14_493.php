<?php
// step 14.493: references to a library catalogue whose page lost its last digits on import, though Fankha's citation
// has it whole: «[ف: 10-2040]» kept as p. 204, «[رشت و همدان: ف: -1680]» as p. 168. The page becomes the cited one
// when the citation names exactly one place of the entry's volume whose page begins with the stored page and is
// longer, no place with the stored page itself («3 - 1 و 18» is two places), and that page lies within the volume's
// pages (or the volume has none recorded). Each change is an «update» in the audit log, so it rolls back.
// Run with «php artisan tinker database/data/cut_pages_step14_493.php < /dev/null»; with PREVIEW=1 it only reports.
// Run again, it changes nothing.
use App\Models\AuditLog;
use App\Models\SourceEntry;

$preview = (bool) getenv('PREVIEW');
$rows = DB::table('source_entries as e')->join('source_volumes as v', 'v.id', '=', 'e.source_volume_id')
    ->whereNotNull('e.page_start')->whereNotNull('e.source_id')
    ->whereRaw("e.citation_text REGEXP CONCAT('[-: ]', e.page_start, '[0-9]+ *\\\\]')")
    ->get(['e.id', 'e.source_id', 'e.volume_number', 'e.page_start', 'e.page_end', 'e.text_status', 'e.citation_text', 'v.volume_number as vv', 'v.page_first', 'v.page_last']);
$done = $left = 0;
foreach ($rows as $r) {
    $volume = (int) ($r->volume_number ?? $r->vv);
    $old = (string) $r->page_start;
    preg_match_all('/(\d*)\s*-\s*(\d+)/u', $r->citation_text, $m, PREG_SET_ORDER);
    $places = array_values(array_filter($m, fn ($p) => $p[1] === '' || (int) $p[1] === $volume));
    $longer = array_values(array_filter($places, fn ($p) => strlen($p[2]) > strlen($old) && str_starts_with($p[2], $old)));
    $same = array_filter($places, fn ($p) => $p[2] === $old);
    $page = count($longer) === 1 ? (int) $longer[0][2] : null;
    $fits = $page && (! $r->page_first || $page >= $r->page_first) && (! $r->page_last || $page <= $r->page_last);
    if (! $page || $same || ! $fits || $r->text_status !== SourceEntry::TEXT_NONE) {
        $left++;
        echo "  left: #{$r->id} s{$r->source_id} v{$volume} p{$old} {$r->citation_text}\n";

        continue;
    }
    $done++;
    echo "  page: #{$r->id} s{$r->source_id} v{$volume} p{$old} → {$page} {$r->citation_text}\n";
    if ($preview) {
        continue;
    }
    DB::transaction(function () use ($r, $page) {
        DB::table('source_entries')->where('id', $r->id)->update(['page_start' => $page, 'updated_at' => now()]);
        AuditLog::create(['user_id' => null, 'auditable_type' => SourceEntry::class, 'auditable_id' => $r->id, 'action' => 'update',
            'old_values' => ['page_start' => (int) $r->page_start],
            'new_values' => ['page_start' => $page, 'command' => 'cut_pages_step14_493']]);
    });
}
echo ($preview ? 'would set ' : 'set ') . "{$done} pages; left {$left}\n";
