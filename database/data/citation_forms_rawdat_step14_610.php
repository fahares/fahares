<?php
// step 14.610 (backlog item 183): page-text citation forms of Rawdat al-jannat (its editor's «له ترجمة فى:» notes) for
// «ريحانة الادب 79:5» (page before volume, or «3: 424»), «تذكرة الحفاظ 97:2», «الدرر الكامنة 98:2», as its forms for
// Wafayat or Shadharat read. The volumes cited agree with the site's printings (Rayhana's eight, page 580 at most).
// Checked: Rayhana 5:79 is the entry of al-Kulayni (Rawdat 6:108). Left out: «المنتظم» (ten volumes cited, the site's
// nineteen), «أعيان الشيعة» (the old printing's parts).
// Run with «php artisan tinker database/data/citation_forms_rawdat_step14_610.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.610 (/admin/sources → the cited source).
$forms = [
  'rayhana' => ['ريحانة الادب', 'ريحانة الأدب', 'ریحانة الادب'],
  'tadhkirat-huffaz' => ['تذكرة الحفاظ'],
  'durar-kamina' => ['الدرر الكامنة'],
];
$citing = DB::table('sources')->where('code', 'rawdat')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $cited->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count), 'pairs_after_name' => true],
     'notes' => 'صفحه و جلد پس از نام («ريحانة الادب 79:5») در روضات الجنات (گام ۱۴.۶۱۰)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
