<?php
// step 14.607 (backlog item 183): page-text citation forms of the Malek library's catalogue for catalogues it cites by volume
// and page after the name, in either order: «رضوی ۳: ۹۶»، «مجلس۲: ۴۱۶»، «سنا ۱: ۱۸۶»، «سپه ۵: ۴۷۹», but «فیلمها ۶۸۲:۱»،
// «استوری ۴۱۳:۲» (the order that is a page of the catalogue is read). Left out: «دانشگاه ۱/ ۴۵۷۶» (the number past any
// page: a shelfmark), «سزگین» and «بروکلمن» (the German printings, not the site's), «فرهنگ ایران‌زمین» (a journal).
// Run with «php artisan tinker database/data/citation_forms_malek_step14_607.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.607 (/admin/sources → the cited source).
$forms = [
  'catalogue-86c8a806d584' => ['رضوی'],
  'catalogue-af2952129bfd' => ['مجلس'],
  'catalogue-a524cf28e464' => ['سنا'],
  'catalogue-0ebf22c6bcd9' => ['سپه', 'سپهسالار'],
  'catalogue-ae0847c98256' => ['فیلمها', 'فیلم‌ها'],
  'storey' => ['استوری'],
];
$citing = DB::table('sources')->where('code', 'catalogue-7ac531af190e')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $cited->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count), 'pairs_after_name' => true, 'pairs_by_fit' => true],
     'notes' => 'جلد و صفحه پس از نام به ترتیبی که صفحه‌ای از فهرست باشد («رضوی ۳: ۹۶»، «فیلمها ۶۸۲:۱») (گام ۱۴.۶۰۷)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
