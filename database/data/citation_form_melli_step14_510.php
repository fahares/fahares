<?php
// step 14.510: the Masjid-e A'zam catalogue's citation form in its page texts for فهرست نسخه‌های خطی کتابخانۀ ملی ایران
// (catalogue-b9897ff5222f), volume first: «ملی تهران 9-183»، «ملی تهران 2/ 463». The site has the page images of 20 of
// its volumes and no page texts: a citation opens the cited page in the viewer, with a tag for the copy of the citing
// entry's work that the catalogue's entries put on that page. Only «ملی تهران» is read: «ملی» alone is also the end of
// «آملی», «عاملی», and «ملی تبریز»، «ملی فارس» are other libraries; «ملک تهران» is the Malek catalogue. Run with
// «php artisan tinker database/data/citation_form_melli_step14_510.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form in the panel (/admin/sources → the cited source).
$ids = DB::table('sources')->whereIn('code', ['masjid-azam-ostadi', 'catalogue-b9897ff5222f'])->pluck('id', 'code');
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $ids['catalogue-b9897ff5222f'], 'citing_source_id' => $ids['masjid-azam-ostadi'], 'context' => 'page_text'],
  ['names' => ['ملی تهران', 'فهرست ملی تهران'], 'regex' => null, 'options' => ['volumes' => 30, 'pairs_after_name' => true, 'volume_first' => true],
   'notes' => 'فهرست مسجد اعظم: جلد پیش از صفحه، با «-» و «/»؛ پیوند به صفحۀ تصویر و نسخۀ همان اثر (گام ۱۴.۵۱۰)']);
App\Sources\CitationForms::forget();
echo DB::table('source_citation_forms')->where('citing_source_id', $ids['masjid-azam-ostadi'])->count(), " forms\n";
