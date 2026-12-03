<?php

/*
 * Step 14.526: Eton College ECOM 6 (Fihrist, step 14.512) was written «1741ق». Fihrist has «Rajab 1741» as a Hijri
 * date, but 1741 is no Hijri year a copy can have: it is the Gregorian year (Rajab 1154 falls in 1741). The reader now
 * leaves a Hijri year over 1450 out; this writes the date as Gregorian. Only a copy that still has «1741ق» is changed;
 * `$undo = true` puts it back.
 *
 *   php artisan tinker database/data/fihrist_eton_date_step14_526.php < /dev/null
 */

$undo = $undo ?? false;
$library = \App\Models\Library::where('slug', 'uk-windsor-eton-college')->firstOrFail();
$copy = \App\Models\Manuscript::where('library_id', $library->id)->where('shelfmark', 'ECOM 6')->firstOrFail();
[$from, $to] = $undo ? ['1741م', '1741ق'] : ['1741ق', '1741م'];
if ($copy->copy_date_raw === $from) {
    $copy->update(['copy_date_raw' => $to]);
    echo "changed: #{$copy->id} {$from} → {$to}\n";
} else {
    echo "unchanged: #{$copy->id} has «{$copy->copy_date_raw}»\n";
}
