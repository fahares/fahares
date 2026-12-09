<?php
// step 14.578 (backlog item 183): page-text citation forms of the Golpaygani catalogue (catalogue-d0b9646d3e36) for
// four sources it names that no form of it read, page before volume («امام صادق قزوین ۳۵۹/۱»). Measured on the local
// production copy: Qazvin Imam Sadeq, with sources:fit-citation-form, 2299 to 51; Tehran Melli 194 to 0; Monzavi's
// Persian manuscripts «نسخه های خطی فارسی ۴۶۰/۱» (no copies on its pages) 147 of 148 in the page range of the volume;
// the Pakistan union catalogue «فهرست مشترک پاکستان ۳۹/۵», «مشترک پاکستان ۷۴۷/۱۱», read where its volumes have images.
// Left out: «التراث العربی ۲۲/۱» (Sezgin: no copies on its pages, and every volume's range is too wide to tell).
// A form of the citing source wins over the general one (CitationForms::sources), so each keeps the general form's
// names and pattern («منزوی ۱۵۱۶/۲» is still read) and adds these.
// Run with «php artisan tinker database/data/citation_forms_golpaygani_step14_578.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.578 (/admin/sources → the cited source).
$forms = [
  'catalogue-0305e021af80' => ['امام صادق قزوین'],
  'catalogue-b9897ff5222f' => ['ملی تهران'],
  'monzavi-nuskhe' => ['نسخه های خطی فارسی', 'نسخه‌های خطی فارسی'],
  'mushtarak-pakistan' => ['فهرست مشترک پاکستان', 'مشترک پاکستان'],
];
$citing = DB::table('sources')->where('code', 'catalogue-d0b9646d3e36')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  $general = DB::table('source_citation_forms')->where('cited_source_id', $sources[$code]->id)->whereNull('citing_source_id')->get();
  $all = $general->flatMap(fn ($f) => (array) json_decode($f->names ?? '[]', true))->merge($names)->unique()->values()->all();
  $regex = $general->pluck('regex')->filter()->first();
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $all, 'regex' => $regex, 'options' => ['volumes' => max(1, (int) $sources[$code]->volumes_count)],
     'notes' => 'صفحه پیش از جلد، با سنجش برازش یا بازۀ صفحه‌های جلد (گام ۱۴.۵۷۸)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
