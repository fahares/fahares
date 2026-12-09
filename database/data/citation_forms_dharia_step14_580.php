<?php
// step 14.580 (backlog item 183): page-text citation forms of al-Dhari'a for the two library catalogues it cites by page
// and volume that the site has with page images: the Majlis catalogue, «(المجلس 365:3»، «WBفهرست المجلس 601:3», and
// that of the Sepahsalar school, «سپهسالار 645:2»، «فهرس مدرسة سپهسالار (ج 2 - ص 415)». Their names also stand for the
// library before «كما في فهرسها» (config page_links.dharia.contextual). Page before volume, read in the one order that is
// a page of the catalogue (pairs_by_fit). A number alone, «(المجلس 1967)», and two joined by «/», «(سپهسالار 684/2)»,
// are shelfmarks and read nothing (shelfmarks). Checked on the page images:
// Majlis 3:7 (Bahr al-nur with Hayat al-qulub), 3:365; Sepahsalar 2:415 (al-Anmudhaj), 2:645 (Unsuri's diwan).
// Left out: «الرضوية» (the Razavi catalogue's old volumes), «دانشگاه 240:2» (volumes 1-7 of the University catalogue
// are not on the site), «الملك»، «الملية» (shelfmarks), Aqa Bozorg's abbreviations («مع»، «مر»، «مجن»، «نر»).
// Run with «php artisan tinker database/data/citation_forms_dharia_step14_580.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.580 (/admin/sources → the cited source).
$forms = [
  'catalogue-af2952129bfd' => ['المجلس', 'مجلس', 'فهرس المجلس', 'فهرس مكتبة المجلس', 'فهرست المجلس'],
  'catalogue-0ebf22c6bcd9' => ['سپهسالار', 'فهرس سپهسالار', 'فهرس مدرسة سپهسالار', 'فهرست سپهسالار'],
];
$citing = DB::table('sources')->where('code', 'dharia')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => (int) $sources[$code]->volumes_count, 'pairs_by_fit' => true, 'shelfmarks' => true],
     'notes' => 'صفحه پیش از جلد، به ترتیبی که صفحه‌ای از فهرست باشد؛ با وارسی تصویر صفحه‌ها (گام ۱۴.۵۸۰)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
