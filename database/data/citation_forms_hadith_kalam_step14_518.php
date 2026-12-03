<?php
// step 14.518: citation forms in their page texts for the library catalogues the site has, for two more citing sources,
// and طبقات الفقهاء's for al-A'yan
// (stage 2 of docs/plans/page-text-linking-all-sources.md). The order was measured with sources:fit-citation-form on the
// local production copy (each source has about 150 entries tied to a work, so the counts are of those entries' texts):
//   فهرستگان حدیث (hadith-mss), «فهرست مرعشی: 211/13», page/volume: Marashi 592 to 8, Astan Quds 396 to 6, Majlis 370
//     to 4, University 234 to 0, Malek 224 to 0, Melli 262 to 2, Sepahsalar 128 to 0, Nashriyya 164 to 0, Ilahiyat
//     Mashhad 96 to 0, Goharshad 90 to 0, Vaziri 116 to 2, Feyziyya 78 to 0, Majlis Sena 22 to 0, Ehya 6 to 0.
//   معجم التراث الکلامی (kalam-turath), «المرعشي 8:284», volume:page: Marashi 106 to 0, Majlis 54 to 0, University 38
//     to 0, Nashriyya 20 to 0, Sepahsalar 10 to 0.
// No form: «گلپایگانی: 18/134» and «الگلپایگانی» (no order fits: shelfmarks), «فهرست الهیات تهران» (0 of 106).
// Run with «php artisan tinker database/data/citation_forms_hadith_kalam_step14_518.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.518 (/admin/sources → the cited source).
$forms = [
  'hadith-mss' => ['page/volume', [
    'catalogue-4c7c0fc2e037' => ['فهرست مرعشی'],
    'catalogue-86c8a806d584' => ['فهرست آستان قدس'],
    'catalogue-af2952129bfd' => ['فهرست مجلس'],
    'catalogue-459301b5ba0f' => ['فهرست دانشگاه تهران'],
    'catalogue-7ac531af190e' => ['فهرست ملک'],
    'catalogue-b9897ff5222f' => ['فهرست ملی تهران'],
    'catalogue-0ebf22c6bcd9' => ['فهرست سپهسالار'],
    'catalogue-37ef5a7d7428' => ['نشریۀ نسخه های خطی', 'نشریه نسخه های خطی'],
    'catalogue-253dd9a6aff3' => ['فهرست الهیات مشهد'],
    'catalogue-1f3ad1a2f1e5' => ['فهرست گوهرشاد', 'فهرست گوهر شاد'],
    'catalogue-0f74587b2c7c' => ['فهرست کتابخانه وزیری', 'فهرست کتاب خانۀ وزیری'],
    'catalogue-585773391c0a' => ['فهرست مدرسۀ فیضیه', 'فهرست مدرسه فیضیه'],
    'catalogue-a524cf28e464' => ['فهرست مجلس سنا'],
    'catalogue-0fc97a930b14' => ['فهرست مرکز احیاء'],
  ]],
  // طبقات الفقهاء's «أعيان الشيعة 2-104» volume-page and «104/2» page/volume, of the ten volumes the site has: a page
  // named either way holds the citing entry's name in 698 to 1 (dash) and 746 to 0 (slash) of 1,667 citations
  'fuqaha' => ['dash volume, slash page', [
    'ayan' => ['أعیان الشیعة'],
  ]],
  'kalam-turath' => ['volume/page', [
    'catalogue-4c7c0fc2e037' => ['المرعشی'],
    'catalogue-af2952129bfd' => ['مجلس الشورى'],
    'catalogue-459301b5ba0f' => ['جامعة طهران'],
    'catalogue-37ef5a7d7428' => ['نشریة جامعة طهران'],
    'catalogue-0ebf22c6bcd9' => ['سپهسالار'],
  ]],
];
$codes = array_merge(array_keys($forms), ...array_map(fn ($f) => array_keys($f[1]), array_values($forms)));
$ids = DB::table('sources')->whereIn('code', $codes)->pluck('id', 'code');
$volumes = DB::table('sources')->whereIn('code', $codes)->pluck('volumes_count', 'code');
$made = 0;
foreach ($forms as $citing => [$order, $cited]) {
  foreach ($cited as $code => $names) {
    // the University catalogue's series runs to volume 17 (volumes 1-7 are the Meshkat catalogue, backlog item 182)
    $n = $code === 'catalogue-459301b5ba0f' ? 17 : max(1, (int) $volumes[$code]);
    App\Models\SourceCitationForm::updateOrCreate(
      ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids[$citing], 'context' => 'page_text'],
      ['names' => $names, 'regex' => null,
       'options' => match ($order) {
         'volume/page' => ['volumes' => $n, 'pairs_after_name' => true, 'volume_first' => true],
         'dash volume, slash page' => ['volumes' => $n, 'pairs_after_name' => true],
         default => ['volumes' => $n],
       // step 14.514's rule: volumes 1-7 of «فهرست دانشگاه تهران» are the Meshkat catalogue's; فهرستگان حدیث cites them
       // (128 of its 400 fit there, page/volume), معجم التراث hardly (2 of 102)
       } + ($citing === 'hadith-mss' && $code === 'catalogue-459301b5ba0f' ? ['volumes_in' => ['source' => 'catalogue-e745d8f70fe2', 'to' => 7]] : []),
       'notes' => match ($order) {
         'volume/page' => 'جلد پیش از صفحه، با سنجش برازش بر نسخۀ همان اثر',
         'dash volume, slash page' => 'با خط تیره جلد پیش از صفحه، با «/» صفحه پیش از جلد؛ سنجش با نام صاحب مدخل در صفحۀ ارجاع‌شده',
         default => 'صفحه پیش از جلد، با سنجش برازش بر نسخۀ همان اثر',
       } . ' (گام ۱۴.۵۱۸)']);
    $made++;
  }
}
App\Sources\CitationForms::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
