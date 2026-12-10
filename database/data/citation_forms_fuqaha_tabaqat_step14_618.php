<?php
// step 14.618 (backlog item 183): Fuqaha (موسوعة طبقات الفقهاء) cites two parts of the Tabaqat by their own titles and parts,
// page first: «الكرام البررة 590/2» (the thirteenth century, the site's volumes 10-12) and «نقباء البشر 1097/3» (the
// fourteenth, volumes 13-17). A volume_map keyed by name reads each (BibliographyLinks::mapOfName).
// Checked: the words of Fuqaha's entry heading are on the page cited (or the one before or after) for 85% of the
// Kiram's 165 citations measured and 89% of the Nuqaba's 310, against 24% and 21% forty pages on; «نقباء البشر 39/1»
// is «أبو الحسن الكشميري» on volume 13, page 39. Left out: Fuqaha's «طبقات أعلام الشيعة 3-200», another printing.
// Run with «php artisan tinker database/data/citation_forms_fuqaha_tabaqat_step14_618.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form whose notes name step 14.618 (/admin/sources → the Tabaqat).
$citing = DB::table('sources')->where('code', 'fuqaha')->value('id');
$tabaqat = DB::table('sources')->where('code', 'tabaqat')->value('id');
if (! $citing || ! $tabaqat) {
  echo "a source is missing\n";
  return;
}
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $tabaqat, 'citing_source_id' => $citing, 'context' => 'page_text'],
  ['names' => ['الكرام البررة', 'نقباء البشر'], 'regex' => null,
   'options' => ['volumes' => 17, 'volume_map' => [
     'الكرام البررة' => [1 => [10], 2 => [11], 3 => [12]],
     'نقباء البشر' => [1 => [13], 2 => [14], 3 => [15], 4 => [16], 5 => [17]],
   ]],
   'notes' => 'الکرام البررة و نقباء البشر، صفحه پیش از جزء («نقباء البشر 1097/3»)، در طبقات الفقهاء (گام ۱۴.۶۱۸)']);
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "1 form; ", DB::table('source_citation_forms')->count(), " in all\n";
