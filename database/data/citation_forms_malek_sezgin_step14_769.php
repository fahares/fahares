<?php
// step 14.769 (backlog item 183): the Malek library's catalogue cites Sezgin's GAS by its German volume and page, in either
// order: «سزگین ۳: ۲۵۱»، «سزگین ۳۸۴:۷»، «سزگین ۸:۱۶۱». It parts them from the Arabic translation it cites beside them
// («سزگین ۱:۴۳۹ و ۴۴۱، ترجمۀ عربی ۲:۸۵», the Cairo printing), so these are the German pages that the site's Sezgin prints in
// its margin and its page map places (config bibliography.sources.sezgin.viewer.map, step 14.527); step 14.607 left them out
// taking them for another printing. The order that is a page of the site's volumes is read (pairs_by_fit); volumes 7, 9 and
// 10 are not on the site, and their citations stay plain.
// Run with «php artisan tinker database/data/citation_forms_malek_sezgin_step14_769.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form whose notes name step 14.769 (/admin/sources → Sezgin).
$citing = DB::table('sources')->where('code', 'catalogue-7ac531af190e')->value('id');
$sezgin = DB::table('sources')->where('code', 'sezgin')->first(['id', 'volumes_count']);
if (! $citing || ! $sezgin) {
  echo "a source is missing\n";
  return;
}
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $sezgin->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
  ['names' => ['سزگین', 'سزگن'], 'regex' => null,
   'options' => ['volumes' => max(10, (int) $sezgin->volumes_count), 'pairs_after_name' => true, 'pairs_by_fit' => true],
   'notes' => 'جلد و صفحۀ چاپ آلمانی GAS پس از نام، به هر دو ترتیب («سزگین ۳: ۲۵۱»، «سزگین ۳۸۴:۷») در فهرست ملک (گام ۱۴.۷۶۹)']);
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "1 form; ", DB::table('source_citation_forms')->count(), " in all\n";
