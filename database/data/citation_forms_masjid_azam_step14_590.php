<?php
// step 14.590 (backlog item 183): page-text citation forms of the Masjid-e A'zam catalogue (masjid-azam-ostadi) for two
// sources it cites volume first, as its other forms: Monzavi's Persian manuscripts, «نسخه های خطی فارسی 6-4403»،
// «منزوی 2-1017» (pages counted on across the volumes; 484 of 497 in the page range of the volume), the Qazvin Imam Sadeq
// catalogue, «امام صادق قزوین 1-274» (24 of 24). Left out: «فارسی 1- 299» (which Persian catalogue, the name does not
// say), and the Pakistan union catalogue, «مشترک پاکستان 11-747»: most of its volumes have no page range on the site, and
// the reader then takes the first number for a page of a volume that has one.
// Run with «php artisan tinker database/data/citation_forms_masjid_azam_step14_590.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.590 (/admin/sources → the cited source).
$forms = [
  'monzavi-nuskhe' => ['نسخه های خطی فارسی', 'نسخه‌های خطی فارسی', 'نسخههای خطی فارسی', 'منزوی', 'فهرست منزوی'],
  'catalogue-0305e021af80' => ['امام صادق قزوین', 'فهرست امام صادق قزوین'],
];
$citing = DB::table('sources')->where('code', 'masjid-azam-ostadi')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $sources[$code]->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه، چون شکل‌های دیگر این فهرست؛ با سنجش بازۀ صفحه‌های جلد (گام ۱۴.۵۹۰)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
