<?php
// step 14.505: the Masjid-e A'zam catalogue's citation form in its page texts for the old Sepahsalar catalogue
// (فهرست کتابخانۀ مدرسۀ عالی سپهسالار, catalogue-0ebf22c6bcd9, 5 volumes), volume first («سپهسالار 1-162»). Of 96 such
// citations on the local production copy, 64 land on a page holding a copy of the citing entry's work in this catalogue
// and none in the Motahhari catalogue (sepahsalar-motahhari). Run with
// «php artisan tinker database/data/citation_form_sepahsalar_step14_505.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the form in the panel (/admin/sources → the cited source).
$ids = DB::table('sources')->whereIn('code', ['masjid-azam-ostadi', 'catalogue-0ebf22c6bcd9'])->pluck('id', 'code');
App\Models\SourceCitationForm::updateOrCreate(
  ['cited_source_id' => $ids['catalogue-0ebf22c6bcd9'], 'citing_source_id' => $ids['masjid-azam-ostadi'], 'context' => 'page_text'],
  ['names' => ['سپهسالار', 'فهرست سپهسالار'], 'regex' => null, 'options' => ['volumes' => 5, 'pairs_after_name' => true, 'volume_first' => true],
   'notes' => 'فهرست مسجد اعظم: جلد پیش از صفحه، با «-» و «/»؛ فهرست قدیم سپهسالار، نه فهرست مطهری (گام ۱۴.۵۰۵)']);
App\Sources\CitationForms::forget();
echo DB::table('source_citation_forms')->where('citing_source_id', $ids['masjid-azam-ostadi'])->count(), " forms\n";
