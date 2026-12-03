<?php
// step 14.510: in the Masjid-e A'zam catalogue's page texts (taken from its Word files) about 90 pages have square brackets
// set the wrong way round: «]الذریعة 7-211 … 17[.», «[...[و», «شماره ]592 ]ضمیمه». Shown right to left they face away from
// their text, and a closing bracket stored as «[» may be wrapped to the next line on its own. A page whose brackets do
// not pair is read again bracket by bracket: one after a space or a line's start and before a letter opens, one after a
// letter and before a space or a stop closes, one between two letters or two spaces follows the pairing; the brackets of
// a gap («[....]») are read from its dots and do not open or close a reference; a bracket beside another one, or one that
// would open twice or close what is not open, is left as it is. The same rule fixed the Word texts in
// ../fahares-sources/masjid-azam-ostadi/*_pages.jsonl.gz. Pages whose brackets already pair are not touched.
// Run with «php artisan tinker database/data/masjid_azam_brackets_step14_510.php < /dev/null»; run again, it changes
// nothing. Undone from the backup taken before the run.

$normalize = function (string $t): string {
    $t = preg_replace('/[\[\]](\d+) [\[\]](?=\S)/u', '[$1] ', $t);
    $chars = mb_str_split($t);
    $n = count($chars);
    $inside = false;
    for ($i = 0; $i < $n; $i++) {
        if ($chars[$i] !== '[' && $chars[$i] !== ']') {
            continue;
        }
        $p = $i > 0 ? $chars[$i - 1] : "\n";
        $q = $i + 1 < $n ? $chars[$i + 1] : "\n";
        if (in_array($p, ['[', ']'], true) || in_array($q, ['[', ']'], true)) {
            continue;
        }
        if ($i >= 2 && $chars[$i - 2] === '.' && $p === '.') {
            $chars[$i] = ']';
            continue;
        }
        if ($q === '.' && ($chars[$i + 2] ?? '') === '.' && ! $inside) {
            $chars[$i] = '[';
            continue;
        }
        $ps = in_array($p, [' ', "\t", "\n", '«', '('], true);
        $qs = in_array($q, [' ', "\t", "\n", '.', '،', '؛', ':', ')', '»'], true);
        $open = $ps && ! $qs ? true : ($qs && ! $ps ? false : ! $inside);
        if ($open === $inside) {
            continue;
        }
        $chars[$i] = $open ? '[' : ']';
        $inside = $open;
    }

    return implode('', $chars);
};
$pairs = fn (string $t) => (bool) preg_match('/^(\[\])*$/', preg_replace('/[^\[\]]/u', '', $t));

$volumes = DB::table('source_volumes')->join('sources', 'sources.id', '=', 'source_volumes.source_id')
    ->where('sources.code', 'masjid-azam-ostadi')->pluck('source_volumes.volume_number', 'source_volumes.id');
$changed = [];
DB::table('source_pages')->whereIn('source_volume_id', $volumes->keys())->where(fn ($q) => $q->where('text', 'like', '%[%')->orWhere('text', 'like', '%]%'))
    ->orderBy('id')->select('id', 'source_volume_id', 'page', 'text')->each(function ($row) use ($normalize, $pairs, $volumes, &$changed) {
        if ($pairs($row->text)) {
            return;
        }
        $text = $normalize($row->text);
        if ($text !== $row->text) {
            DB::table('source_pages')->where('id', $row->id)->update(['text' => $text, 'updated_at' => now()]);
            $changed[] = $volumes[$row->source_volume_id] . '/' . $row->page;
        }
    });
echo count($changed), " pages changed\n", implode(' ', $changed), "\n";
