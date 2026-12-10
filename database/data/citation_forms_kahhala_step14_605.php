<?php
// step 14.605 (backlog item 183): page-text citation forms of Kahhala's Mu'jam al-mu'allifin for books it cites by volume and
// page after the name, «البداية 14: 29»، «تذكرة الحفاظ 2: 147»، «فهرس المخطوطات المصورة 1: 342», as its forms for
// al-Wafi or al-Durar al-kamina read. Only books whose volumes in Kahhala's citations agree with the site's printing:
// left out are «أعيان الشيعة» (Kahhala cites the old printing's 56 parts, the site's has 10 volumes), «لسان الميزان»
// (6 volumes, the site's 10) and «فهرس الفهارس» (2, the site's 3). The site shows no pages of most of these, so their links
// name the book; the Musawwara catalogue's volume 1 opens the viewer.
// Run with «php artisan tinker database/data/citation_forms_kahhala_step14_605.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.605 (/admin/sources → the cited source).
$forms = [
  'bidaya' => ['البداية', 'البداية والنهاية', 'البداية و النهاية'],
  'tadhkirat-huffaz' => ['تذكرة الحفاظ'],
  'khulasat-athar' => ['خلاصة الأثر', 'خلاصة الاثر'],
  'silk-durar' => ['سلك الدرر'],
  'badr-tali' => ['البدر الطالع'],
  'kawakib-saira' => ['الكواكب السائرة'],
  'musawwara' => ['فهرس المخطوطات المصورة', 'فهرس المخطوطات المصوره'],
];
$citing = DB::table('sources')->where('code', 'kahhala')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $cited->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count), 'pairs_after_name' => true],
     'notes' => 'جلد و صفحه پس از نام («البداية 14: 29») در معجم المؤلفین (گام ۱۴.۶۰۵)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
