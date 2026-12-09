<?php
// step 14.571 (backlog item 183): page-text citation forms for the library catalogues the site has that Dar al-Hadith's
// union catalogue (hadith-mss) and the Mu'jam al-turath al-kalami (kalam-turath) name and no form read yet. Measured on
// the local production copy with sources:fit-citation-form (the order whose page holds a copy of the citing entry's work):
//   hadith-mss, «فهرست مؤید: 374/1», page/volume: Mu'ayyad 76 to 0, Tehran University microfilms 44 to 0, Marashi
//     photocopies 22 to 0, Shahcheragh 16 to 0, Tehran Literature faculty 74 to 0, Ihya' photocopies 30 to 2, Fars
//     national 20 to 0, Nurbakhsh 20 to 0, Tabriz national 20 to 0, Da'irat al-Ma'arif 8 to 0, Isfahan public 18 to 0,
//     Fazel Khansari 14 to 0.
//   kalam-turath, «الخوانساري 1:23», volume:page, as its other forms: Fazel Khansari 16 to 0, Mashhad Ilahiyat 2 to 0;
//     Monzavi's Persian manuscripts «منزوي فارسي 2:869» (no copies on its pages) 368 of 376 in the page range of the
//     volume, the Pakistan union catalogue «منزوي پاكستان» read once its volumes get images.
// Left out: «فهرست الهیات تهران» and «فهرست نمازی» (neither of the catalogues of that name fits), «گلپایگانی: 18/134»
// and «مدرسه حجازیها: 8500/57» (shelfmarks, not citations), «الگلپايگاني» (no fit).
// Run with «php artisan tinker database/data/citation_forms_hadith_kalam_step14_571.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.571 (/admin/sources → the cited source).
$forms = [
  'hadith-mss' => [false, [
    'catalogue-b6b3ae39f183' => ['فهرست مؤید'],
    'catalogue-ae0847c98256' => ['فهرست میکروفیلمهای دانشگاه تهران', 'فهرست میکروفیلم‌های دانشگاه تهران'],
    'catalogue-56242973f0ee' => ['فهرست عکسی مرعشی'],
    'catalogue-c9846fb18444' => ['فهرست شاه چراغ', 'فهرست شاهچراغ'],
    'catalogue-cd2ea8948ede' => ['فهرست ادبیات تهران'],
    'catalogue-4598cd487858' => ['فهرست عکسی مرکز احیاء'],
    'catalogue-b2a058869779' => ['فهرست ملی فارس'],
    'catalogue-453325e3aca1' => ['فهرست خانقاه نوربخش'],
    'catalogue-6eea1e909060' => ['فهرست ملی تبریز'],
    'catalogue-33a15e7808c5' => ['فهرست دائرة المعارف'],
    'catalogue-cff766d92282' => ['فهرست کتاب‌خانۀ عمومی اصفهان', 'فهرست کتابخانه عمومی اصفهان'],
    'catalogue-c55fd6cf6ef1' => ['فهرست کتابخانه فاضل خوانساری', 'فهرست کتاب‌خانۀ فاضل خوانساری'],
  ]],
  'kalam-turath' => [true, [
    'catalogue-c55fd6cf6ef1' => ['الخوانساري'],
    'catalogue-253dd9a6aff3' => ['الهيات مشهد'],
    'monzavi-nuskhe' => ['منزوي فارسي'],
    'mushtarak-pakistan' => ['منزوي پاكستان'],
  ]],
];
$codes = array_merge(array_keys($forms), ...array_map(fn ($f) => array_keys($f[1]), array_values($forms)));
$sources = DB::table('sources')->whereIn('code', $codes)->get(['id', 'code', 'volumes_count'])->keyBy('code');
if ($sources->count() !== count(array_unique($codes))) {
  echo 'missing: ', implode(', ', array_diff($codes, $sources->keys()->all())), "\n";
  return;
}
$made = 0;
foreach ($forms as $citing => [$volumeFirst, $cited]) {
  foreach ($cited as $code => $names) {
    $options = ['volumes' => max(1, (int) $sources[$code]->volumes_count)] + ($volumeFirst ? ['pairs_after_name' => true, 'volume_first' => true] : []);
    App\Models\SourceCitationForm::updateOrCreate(
      ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $sources[$citing]->id, 'context' => 'page_text'],
      ['names' => $names, 'regex' => null, 'options' => $options,
       'notes' => ($volumeFirst ? 'جلد پیش از صفحه' : 'صفحه پیش از جلد') . '، با سنجش برازش بر نسخۀ همان اثر (گام ۱۴.۵۷۱)']);
    $made++;
  }
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
