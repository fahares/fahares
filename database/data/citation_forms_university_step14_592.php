<?php
// step 14.592 (backlog item 183): page-text citation forms of al-Dhari'a and of the Motahhari school's catalogue for the
// Tehran University catalogue, whose volumes 1-7 (the Meshkat gift) are the site's catalogue-e745d8f70fe2 (volumes_in,
// as the Masjid-e A'zam catalogue's form has it): al-Dhari'a's «(دانشگاه 240:2)», «دانشگاه (ج 2 ص 175», the Motahhari
// catalogue's «فهرست دانشگاه 2: 465», «دانشگاه 3: 58», «دانشگاه 10: 1700». Read in the one order that is a page
// (pairs_by_fit); a number alone or two joined by «/» are shelfmarks, «(دانشگاه 1035/25)» (shelfmarks). Checked on the
// page images: Meshkat 2:240 (the diwan of Jalal-i 'Adud), 2:465 (Atashkada-yi Azar), 3:58 (Adab al-bahth).
// Run with «php artisan tinker database/data/citation_forms_university_step14_592.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.592 (/admin/sources → the cited source).
$forms = [
  'dharia' => ['دانشگاه', 'فهرس دانشگاه', 'فهرس مكتبة جامعة طهران'],
  'sepahsalar-motahhari' => ['دانشگاه', 'فهرست دانشگاه', 'ف دانشگاه', 'ف. دانشگاه'],
];
$university = DB::table('sources')->where('code', 'catalogue-459301b5ba0f')->first(['id', 'volumes_count']);
$citing = DB::table('sources')->whereIn('code', array_keys($forms))->pluck('id', 'code');
if (! $university || $citing->count() !== count($forms) || ! DB::table('sources')->where('code', 'catalogue-e745d8f70fe2')->exists()) {
  echo "missing a source\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $university->id, 'citing_source_id' => $citing[$code], 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => 17, 'pairs_by_fit' => true, 'shelfmarks' => true,
       'volumes_in' => ['source' => 'catalogue-e745d8f70fe2', 'to' => 7]],
     'notes' => 'جلد و صفحه به ترتیبی که صفحه‌ای از فهرست باشد، جلدهای ۱ تا ۷ در فهرست مشکوة؛ با وارسی تصویر صفحه‌ها (گام ۱۴.۵۹۲)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
