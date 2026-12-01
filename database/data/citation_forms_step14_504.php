<?php
// step 14.504: the Masjid-e A'zam catalogue's own citation forms in its page texts for the manuscript catalogues of
// Marashi, Majlis and Astan Quds, volume first («مرعشی 3-2»، «مجلس 25/ 318»، «آستان قدس 14-584»). The site has no page
// of these catalogues (Majlis but three volumes); a citation is linked to the copy of the citing entry's work that their
// entries (source_entries) put on the cited page (App\Support\PrintedPage::copies). «مجلس» alone is the Majlis Shura
// catalogue: a name followed by another word («مجلس سنا») is not read. Run with
// «php artisan tinker database/data/citation_forms_step14_504.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the three forms in the panel (/admin/sources → the cited source).
$ids = DB::table('sources')->whereIn('code', ['masjid-azam-ostadi', 'catalogue-4c7c0fc2e037', 'catalogue-af2952129bfd', 'catalogue-86c8a806d584'])->pluck('id', 'code');
$forms = [
  // فهرست نسخه‌های خطی کتابخانۀ عمومی آیت‌الله مرعشی نجفی
  'catalogue-4c7c0fc2e037' => [['مرعشی', 'فهرست مرعشی'], ['volumes' => 38, 'pairs_after_name' => true, 'volume_first' => true]],
  // فهرست کتابخانۀ مجلس شورای اسلامی
  'catalogue-af2952129bfd' => [['مجلس', 'فهرست مجلس'], ['volumes' => 52, 'pairs_after_name' => true, 'volume_first' => true]],
  // فهرست کتب خطی کتابخانۀ مرکزی آستان قدس رضوی
  'catalogue-86c8a806d584' => [['آستان قدس', 'آستان قدس رضوی', 'فهرست آستان قدس', 'فهرست رضوی'], ['volumes' => 30, 'pairs_after_name' => true, 'volume_first' => true]],
];
foreach ($forms as $code => [$names, $options]) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids['masjid-azam-ostadi'], 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => $options, 'notes' => 'فهرست مسجد اعظم: جلد پیش از صفحه، با «-» و «/»؛ پیوند به نسخۀ همان اثر (گام ۱۴.۵۰۴)']);
}
App\Sources\CitationForms::forget();
echo DB::table('source_citation_forms')->where('citing_source_id', $ids['masjid-azam-ostadi'])->count(), " forms\n";
