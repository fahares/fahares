<?php
// step 14.728 (backlog item 183): the Malek library's catalogue cites the University of Tehran's catalogue as «دانشگاه ۱۹۵۱:۳»
// (page and volume, the first seven volumes being the Meshkat catalogue's, volumes_in) and a copy there as «دانشگاه ۱/ ۴۵۷۶»
// (a shelfmark, left to the copy reader: shelfmarks). Left out of step 14.607 for the shelfmarks.
// Run with «php artisan tinker database/data/citation_forms_malek_step14_728.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form whose notes name step 14.728 (/admin/sources → the cited source).
$citing = DB::table('sources')->where('code', 'catalogue-7ac531af190e')->value('id');
$cited = DB::table('sources')->where('code', 'catalogue-459301b5ba0f')->first(['id', 'volumes_count']);
if (! $citing || ! $cited || ! DB::table('sources')->where('code', 'catalogue-e745d8f70fe2')->exists()) {
  echo "missing a source\n";
  return;
}
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $cited->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
  ['names' => ['دانشگاه'], 'regex' => null,
   'options' => ['volumes' => max(17, (int) $cited->volumes_count), 'pairs_after_name' => true, 'pairs_by_fit' => true, 'shelfmarks' => true,
     'volumes_in' => ['source' => 'catalogue-e745d8f70fe2', 'to' => 7]],
   'notes' => 'جلد و صفحه پس از نام به ترتیبی که صفحه‌ای از فهرست باشد («دانشگاه ۱۹۵۱:۳»)؛ «۱/ ۴۵۷۶» شمارۀ نسخه است (گام ۱۴.۷۲۸)']);
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo '1 form; ', DB::table('source_citation_forms')->count(), " in all\n";
