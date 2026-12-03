<?php
// step 14.514 (backlog item 182): «دانشگاه» volumes 1-7 are the Meshkat catalogue (catalogue-e745d8f70fe2), volumes 8 on
// the Central Library's (catalogue-459301b5ba0f). Each page-text form of the second gets the reading rule volumes_in, which
// sends a citation of volumes 1-7 to the first, and a page of its volume 3 (five parts, the site's volumes 3-7, pages
// numbered on through them) to the part that holds it. Measured with sources:fit-citation-form against the Meshkat
// catalogue on the local production copy, the citations that land on a page holding a copy of the citing entry's work:
// Golpaygani 959 of 2805, Masjid-e A'zam 71 of 430, the Majlis catalogue 176 of 886, Monzavi 488 of 3312.
// Run with «php artisan tinker database/data/citation_forms_meshkat_step14_514.php < /dev/null»; run again, it changes
// nothing. Undone by running it with $undo = true.
$undo = false;
$ids = DB::table('sources')->whereIn('code', ['catalogue-459301b5ba0f', 'catalogue-e745d8f70fe2', 'catalogue-d0b9646d3e36', 'masjid-azam-ostadi',
  'catalogue-af2952129bfd', 'monzavi'])->pluck('id', 'code');
$forms = App\Models\SourceCitationForm::where('cited_source_id', $ids['catalogue-459301b5ba0f'])->where('context', 'page_text')
  ->whereIn('citing_source_id', $ids->only(['catalogue-d0b9646d3e36', 'masjid-azam-ostadi', 'catalogue-af2952129bfd', 'monzavi'])->values())->get();
foreach ($forms as $form) {
  $options = $form->options ?? [];
  if ($undo) {
    unset($options['volumes_in']);
  } else {
    $options['volumes_in'] = ['source' => 'catalogue-e745d8f70fe2', 'to' => 7];
  }
  $form->options = $options;
  $form->save();
}
App\Sources\CitationForms::forget();
echo $forms->count(), " forms ", $undo ? 'without' : 'with', " volumes_in\n";
