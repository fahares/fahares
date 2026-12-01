<?php
/*
 * Fankha's cataloger text in Persian letters (step 14.496): the stretches the corpus script
 * scripts/fankha_yk_step14_496/yk_persian.py changed («ي/ك» → «ی/ک»), patched into the site's text fields of the
 * records made from those pages. Writes a decision file for fahares:patch-text-words.
 *
 *   php scripts/sources/fankha_yk_patches.php <changes.json> <out.json>     (run where the app's .env reaches the data)
 *
 * A stretch is patched in a field where it stands exactly once; one inside another stretch patched there is left to
 * the longer. The page texts are rebuilt apart (scripts/sources/fankha_pages.py), and names (a work's author, a
 * copy's scribe) are counted, not patched.
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\FankhaOcrFix;

[$in, $out] = [$argv[1], $argv[2]];
$tables = [App\Models\SourceEntry::class => 'entry', App\Models\Work::class => 'work', App\Models\Manuscript::class => 'copy', App\Models\ManuscriptNote::class => 'note'];
$fields = [];
$counts = ['stretches' => 0, 'stretches found' => 0, 'names left' => 0, 'twice in a field' => 0];
foreach (json_decode(file_get_contents($in), true) as $change) {
    $seen = [];
    foreach ($change['pages'] as $page) {
        foreach (FankhaOcrFix::fieldsOf((int) $change['vol'], (int) $page) as $f) {
            $key = $f['model'] . ':' . $f['id'] . ':' . $f['column'];
            if (isset($seen[$key]) || ! isset($tables[$f['model']])) {
                continue;
            }
            $seen[$key] = $f;
        }
    }
    foreach ($change['stretches'] as [$old, $new]) {
        $counts['stretches']++;
        $hit = false;
        foreach ($seen as $key => $f) {
            $n = substr_count($f['value'], $old);
            if ($n === 0) {
                continue;
            }
            $hit = true;
            if (in_array($f['column'], ['author_name', 'scribe_name'], true)) {
                $counts['names left']++;

                continue;
            }
            if ($n > 1) {
                $counts['twice in a field']++;

                continue;
            }
            $fields[$key] ??= ['table' => $tables[$f['model']], 'id' => $f['id'], 'column' => $f['column'], 'value' => $f['value'], 'patches' => []];
            $fields[$key]['patches'][$old] = $new;
        }
        $hit && $counts['stretches found']++;
    }
}
$rows = [];
foreach ($fields as $f) {
    // the longer stretches first; one inside another is done by it
    $patches = $f['patches'];
    uksort($patches, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $kept = [];
    foreach ($patches as $old => $new) {
        foreach ($kept as $p) {
            if (str_contains($p['old'], $old)) {
                continue 2;
            }
        }
        $kept[] = ['old' => $old, 'new' => $new];
    }
    $rows[] = ['table' => $f['table'], 'id' => $f['id'], 'column' => $f['column'], 'patches' => $kept];
}
file_put_contents($out, json_encode(['step' => '14.496', 'patches' => $rows], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
$counts['fields'] = count($rows);
foreach ($counts as $k => $n) {
    echo "$k: $n\n";
}
