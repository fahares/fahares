<?php
// step 14.567 (backlog item 183): Monzavi's page-text citations of the sources the site has, by the abbreviations its own
// list in volume 1 gives them («*نسخه‌ها: فهرست نسخه‌های خطی فارسی، از احمد منزوی …»), page before volume («نسخه‌ها
// 2622/4», «مجلس 38/11», as step 14.509 found for its other catalogues). Measured on the local production copy:
//   the catalogues, with sources:fit-citation-form (the order whose page holds a copy of the citing entry's work):
//     Senate «سنا» 448 to 0, Tehran University microfilms «فیلم‌ها» 1590 to 0, Marashi «مرعشی» 464 to 0, Literature
//     faculty «ادبیات» 190 to 0, Nurbakhsh «نوربخش» 250 to 0, Feyziyeh «فیضیه» 94 to 0.
//   the books with no copies on their pages, by the page falling in its volume's page range (they number their pages
//   on through the volumes): Monzavi's Persian manuscripts «نسخه‌ها» 8499 of 8633, Rieu «ریو» 1139 of 1177, Bregel
//   «برگل» 1008 of 1079, the Pakistan union catalogue «مشترک» 2048 of 2077 (volume 3, the one with images), Storey
//   «استوری» 594 of 696 (the site's volume 1 ends at page 780).
//   Tabaqat «طبقات 488/12»: the second number is the century, not the volume (Monzavi's list: «اعلام شیعه است برحسب
//     طبقات، از سدۀ چهارم تا چهاردهم»), with the old printing's pages, which the site's printing keeps: Feyz Kashani's
//     488/12 is on the site's volume 9, page 488, and so were five of five others checked by a word of the entry. The
//     form's option volume_map gives each century its volumes (config bibliography.tabaqat.earlier.old.centuries); of a
//     century in several volumes (13, 14) the one whose pages hold the page, else nothing.
// Left out: «اعلام» (the index of al-Dhari'a's names, which the site has not), «تبریز» (46 of 240 fit; several libraries),
// «الفبایی» (no copies to judge by, and not in Monzavi's list).
// Run with «php artisan tinker database/data/citation_forms_monzavi_step14_567.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.567 (/admin/sources → the cited source).
$forms = [
  'monzavi-nuskhe' => ['نسخه‌ها', 'نسخه ها'],
  'mushtarak-pakistan' => ['مشترک'],
  'catalogue-ae0847c98256' => ['فیلم‌ها', 'فیلم ها', 'فیلمها', 'فیلم'],
  'tabaqat' => ['طبقات'],
  'rieu' => ['ریو'],
  'bregel' => ['برگل'],
  'storey' => ['استوری'],
  'catalogue-a524cf28e464' => ['سنا'],
  'catalogue-4c7c0fc2e037' => ['مرعشی'],
  'catalogue-453325e3aca1' => ['نوربخش'],
  'catalogue-cd2ea8948ede' => ['ادبیات'],
  'catalogue-585773391c0a' => ['فیضیه'],
];
$citing = DB::table('sources')->where('code', 'monzavi')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
$centuries = config('bibliography.sources.tabaqat.earlier.old.centuries');
foreach ($forms as $code => $names) {
  $options = ['volumes' => max(1, (int) $sources[$code]->volumes_count)] + ($code === 'tabaqat' ? ['volume_map' => $centuries] : []);
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => $options,
     'notes' => 'نام کوتاه فهرست اختصارهای منزوی، صفحه پیش از جلد (گام ۱۴.۵۶۷)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
