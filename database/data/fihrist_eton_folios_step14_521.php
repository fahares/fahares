<?php

/*
 * Step 14.521: the leaves of 21 Eton College copies (Fihrist, step 14.512), which the reader missed then: Eton writes
 * «120 ff.», with the number before «ff.», and the reader looked for it after. Only a copy whose `folios` is still
 * empty is written; `$undo = true` empties again those that have these very counts.
 *
 *   php artisan tinker database/data/fihrist_eton_folios_step14_521.php < /dev/null
 */

$undo = $undo ?? false;
$folios = [
    'ECOM 1' => 120, 'ECOM 2' => 23, 'ECOM 3' => 36, 'ECOM 4' => 41, 'ECOM 5' => 47, 'ECOM 12' => 28,
    'ECOM 14/1' => 201, 'ECOM 14/2' => 201, 'ECOM 15' => 134, 'ECOM 16' => 94, 'ECOM 17' => 29, 'ECOM 19' => 445,
    'ECOM 20' => 308, 'ECOM 21' => 322, 'ECOM 22' => 260, 'ECOM 23' => 145, 'ECOM 24' => 53, 'ECOM 25' => 208,
    'ECOM 26' => 162, 'ECOM 35' => 37, 'ECOM 36' => 75,
];

$library = \App\Models\Library::where('slug', 'uk-windsor-eton-college')->firstOrFail();
$changed = 0;
foreach ($folios as $shelfmark => $count) {
    $copy = \App\Models\Manuscript::where('library_id', $library->id)->where('shelfmark', $shelfmark)->first();
    if (! $copy) {
        echo "missing: {$shelfmark}\n";

        continue;
    }
    if ($undo ? (int) $copy->folios === $count : $copy->folios === null) {
        $copy->update(['folios' => $undo ? null : $count]);
        $changed++;
    }
}
echo ($undo ? 'emptied' : 'written') . ": {$changed} of " . count($folios) . "\n";
