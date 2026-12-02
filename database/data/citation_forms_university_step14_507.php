<?php
// step 14.507: the Masjid-e A'zam catalogue's citation forms in its page texts for the University of Tehran catalogues,
// volume first: «دانشگاه 10-1764»، «دانشگاه تهران 3-973» for فهرست کتب خطی کتابخانۀ مرکزی دانشگاه تهران
// (catalogue-459301b5ba0f, volumes 8-17 on the site) and «نشریه دانشگاه 4-459» for نشریۀ نسخه‌های خطی کتابخانۀ مرکزی
// دانشگاه تهران (catalogue-37ef5a7d7428, 13 volumes). Of 430 such citations in the entries on the local production copy,
// 198 land on a page of the first holding a copy of the citing entry's work, and 15 on a page of the second. Volumes 1-7
// of the series are the Meshkat catalogue (catalogue-e745d8f70fe2), whose volume 3 in five parts runs its pages on
// through the site's volumes 3-7: its 71 matching citations are left for later (docs/BACKLOG.md). Run with
// «php artisan tinker database/data/citation_forms_university_step14_507.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the two forms in the panel (/admin/sources → the cited source).
$ids = DB::table('sources')->whereIn('code', ['masjid-azam-ostadi', 'catalogue-459301b5ba0f', 'catalogue-37ef5a7d7428'])->pluck('id', 'code');
$forms = [
  'catalogue-459301b5ba0f' => [['دانشگاه', 'دانشگاه تهران', 'فهرست دانشگاه', 'فهرست دانشگاه تهران'], ['volumes' => 17, 'pairs_after_name' => true, 'volume_first' => true]],
  'catalogue-37ef5a7d7428' => [['نشریه دانشگاه', 'نشریه دانشگاه تهران'], ['volumes' => 13, 'pairs_after_name' => true, 'volume_first' => true]],
];
foreach ($forms as $code => [$names, $options]) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids['masjid-azam-ostadi'], 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => $options, 'notes' => 'فهرست مسجد اعظم: جلد پیش از صفحه، با «-» و «/»؛ پیوند به نسخۀ همان اثر (گام ۱۴.۵۰۷)']);
}
App\Sources\CitationForms::forget();
echo DB::table('source_citation_forms')->where('citing_source_id', $ids['masjid-azam-ostadi'])->count(), " forms\n";
