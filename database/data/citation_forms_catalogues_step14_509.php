<?php
// step 14.509: citation forms in their page texts for the library catalogues the site has, for three citing sources
// (stage 2 of docs/plans/page-text-linking-all-sources.md). The order of volume and page was measured with
// sources:fit-citation-form on the local production copy: the order whose page holds a copy of the citing entry's work.
//   Golpaygani (catalogue-d0b9646d3e36), «مرعشی۱۰۲/۱», page/volume: Astan Quds 5462 to 112, Sepahsalar 5147 to 84,
//     Malek 4287 to 129, Majlis 4124 to 46, Ilahiyat 5208 to 36, Goharshad 4557 to 56, Fazel Khansari 1845 to 36,
//     Marashi 4681 to 38, University 628 to 2.
//   the Majlis catalogue (catalogue-af2952129bfd), «مرعشی، ۲۳/ ۲۵۸», volume/page: Marashi 436 to 4, Malek 157 to 1,
//     Astan Quds 170 to 0, Majlis 135 to 0, Sepahsalar 91 to 1, University 184 to 0, Melli 114 to 1, Nashriyya 61 to 0.
//   Monzavi (monzavi), «مجلس 38/11», page/volume: Majlis 1772 to 2, Malek 1734 to 6, Astan Quds 714 to 0, University
//     1742 to 2, Sepahsalar 862 to 2, Melli 626 to 0, Nashriyya 1040 to 10.
// Al-Dhari'a's «دانشگاه 240:2», the Malek and Motahhari catalogues' «دانشگاه» fit neither order and get no form.
// Run with «php artisan tinker database/data/citation_forms_catalogues_step14_509.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.509 (/admin/sources → the cited source).
$codes = ['catalogue-d0b9646d3e36', 'catalogue-af2952129bfd', 'monzavi', 'catalogue-4c7c0fc2e037', 'catalogue-86c8a806d584', 'catalogue-0ebf22c6bcd9',
  'catalogue-7ac531af190e', 'catalogue-253dd9a6aff3', 'catalogue-1f3ad1a2f1e5', 'catalogue-c55fd6cf6ef1', 'catalogue-459301b5ba0f', 'catalogue-b9897ff5222f',
  'catalogue-37ef5a7d7428'];
$ids = DB::table('sources')->whereIn('code', $codes)->pluck('id', 'code');
$volumes = DB::table('sources')->whereIn('code', $codes)->pluck('volumes_count', 'code');
$pageFirst = fn (int $n) => ['volumes' => $n];
$volumeFirst = fn (int $n) => ['volumes' => $n, 'pairs_after_name' => true, 'volume_first' => true];
$forms = [
  'catalogue-d0b9646d3e36' => ['page/volume', [
    'catalogue-4c7c0fc2e037' => ['مرعشی', 'فهرست مرعشی'],
    'catalogue-86c8a806d584' => ['آستان قدس', 'فهرست آستان قدس'],
    'catalogue-0ebf22c6bcd9' => ['سپهسالار', 'فهرست سپهسالار'],
    'catalogue-7ac531af190e' => ['کتابخانه ملک'],
    'catalogue-af2952129bfd' => ['مجلس', 'فهرست مجلس'],
    'catalogue-253dd9a6aff3' => ['الهیات مشهد'],
    'catalogue-1f3ad1a2f1e5' => ['کتابخانه جامع گوهرشاد'],
    'catalogue-c55fd6cf6ef1' => ['آیة الله فاضل خوانساری'],
    'catalogue-459301b5ba0f' => ['دانشگاه', 'دانشگاه تهران', 'فهرست دانشگاه', 'فهرست دانشگاه تهران'],
  ]],
  'catalogue-af2952129bfd' => ['volume/page', [
    'catalogue-4c7c0fc2e037' => ['مرعشی'],
    'catalogue-7ac531af190e' => ['ملک'],
    'catalogue-86c8a806d584' => ['آستان قدس'],
    'catalogue-af2952129bfd' => ['مجلس'],
    'catalogue-0ebf22c6bcd9' => ['سپهسالار'],
    'catalogue-459301b5ba0f' => ['دانشگاه', 'دانشگاه تهران'],
    'catalogue-b9897ff5222f' => ['ملی', 'ملی تهران'],
    'catalogue-37ef5a7d7428' => ['نشریه', 'نشریه نسخه های خطی'],
  ]],
  'monzavi' => ['page/volume', [
    'catalogue-af2952129bfd' => ['مجلس'],
    'catalogue-7ac531af190e' => ['ملک'],
    'catalogue-86c8a806d584' => ['آستان قدس'],
    'catalogue-459301b5ba0f' => ['دانشگاه'],
    'catalogue-0ebf22c6bcd9' => ['سپهسالار'],
    'catalogue-b9897ff5222f' => ['ملی'],
    'catalogue-37ef5a7d7428' => ['نشریه'],
  ]],
];
$made = 0;
foreach ($forms as $citing => [$order, $cited]) {
  foreach ($cited as $code => $names) {
    // the University catalogue's series runs to volume 17 (volumes 1-7 are the Meshkat catalogue, backlog item 182)
    $n = $code === 'catalogue-459301b5ba0f' ? 17 : max(1, (int) $volumes[$code]);
    App\Models\SourceCitationForm::updateOrCreate(
      ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids[$citing], 'context' => 'page_text'],
      ['names' => $names, 'regex' => null, 'options' => $order === 'volume/page' ? $volumeFirst($n) : $pageFirst($n),
       'notes' => ($order === 'volume/page' ? 'جلد پیش از صفحه' : 'صفحه پیش از جلد') . '، با سنجش برازش بر نسخۀ همان اثر (گام ۱۴.۵۰۹)']);
    $made++;
  }
}
App\Sources\CitationForms::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
