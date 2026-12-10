<?php
// step 14.628 (backlog item 183): the Tabaqat's editors cite its own thirteenth and fourteenth centuries by the old parts,
// page first, «الكرام البررة 743/2 برقم 1271», «"نقباء البشر" 1597/4 برقم 2132» (364 times): the site's volumes 10-12 and
// 13-17, read with a volume_map by name (step 14.618). The name may close a guillemet, so the form is a regex.
// Checked: the entry number cited («برقم 1271») begins an entry on the page read for 320 of the 364, and on the page
// next to it for one more; most of the 43 others have the number misread or a page past the volume's last.
// Run with «php artisan tinker database/data/citation_forms_tabaqat_self_step14_628.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form whose notes name step 14.628 (/admin/sources → the Tabaqat).
$tabaqat = DB::table('sources')->where('code', 'tabaqat')->value('id');
if (! $tabaqat) {
  echo "the Tabaqat is missing\n";
  return;
}
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $tabaqat, 'citing_source_id' => $tabaqat, 'context' => 'page_text'],
  ['names' => null, 'regex' => '(?:الکرام\s?البرره|نقباء\s?البشر)»?',
   'options' => ['volumes' => 17, 'volume_map' => [
     'الكرام البررة' => [1 => [10], 2 => [11], 3 => [12]],
     'نقباء البشر' => [1 => [13], 2 => [14], 3 => [15], 4 => [16], 5 => [17]],
   ]],
   'notes' => 'الکرام البررة و نقباء البشر به جزءهای چاپ قدیم، صفحه پیش از جزء، در پانوشت‌های خود طبقات (گام ۱۴.۶۲۸)']);
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "1 form; ", DB::table('source_citation_forms')->count(), " in all\n";
