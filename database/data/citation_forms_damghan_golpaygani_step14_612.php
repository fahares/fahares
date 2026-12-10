<?php
// step 14.612 (backlog item 183): page-text citation forms
// - of the Damghan catalogue (catalogue-8ebe2ad8f35a) for «مرعشی٧٦/١» / «فهرست مرعشی ١٧٠ /٢» (Marashi) and
//   «امام صادق قزوین٤٦ /١», page before volume. Checked with the images: Marashi 1:76 «الاربعون» of Shaykh Baha'i,
//   2:170 «ابواب الجنان», Qazvin 1:46 «البهجة المرضية». Left out: «مجلس٢٧/٢٥» (Majlis 25:27 is another work, and
//   «٢٠١/٢١٤» is no volume), «التراث العربی» (not on the site).
// - of the Golpaygani catalogue (catalogue-d0b9646d3e36): its Monzavi form also takes «نسخه های خطی فارسی، منزوی ۹۳۷/۲»,
//   the comma between the title and the name. «فهرستواره کتابهای فارسی، منزوی ۸۹۱/۲» stays unread: the site's
//   Fehrestvareh restarts its pages in volume 6, so a page number does not tell the volume.
// Run with «php artisan tinker database/data/citation_forms_damghan_golpaygani_step14_612.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the two Damghan forms whose notes name step 14.612 and the four names added to Golpaygani's
// Monzavi form (/admin/sources → the cited source).
$id = fn ($code) => DB::table('sources')->where('code', $code)->value('id');
$damghan = $id('catalogue-8ebe2ad8f35a');
$golpaygani = $id('catalogue-d0b9646d3e36');
$forms = ['catalogue-4c7c0fc2e037' => ['مرعشی', 'فهرست مرعشی'], 'catalogue-0305e021af80' => ['امام صادق قزوین']];
if (! $damghan || ! $golpaygani || ! $id('monzavi-nuskhe') || in_array(null, array_map($id, array_keys($forms)), true)) {
  echo "a source is missing\n";
  return;
}
foreach ($forms as $code => $names) {
  $count = (int) DB::table('sources')->where('code', $code)->value('volumes_count');
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $id($code), 'citing_source_id' => $damghan, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, $count), 'pairs_after_name' => true, 'pairs_by_fit' => true],
     'notes' => 'صفحه پیش از جلد («مرعشی٧٦/١») در فهرست دامغان (گام ۱۴.۶۱۲)']);
}
$monzavi = App\Models\SourceCitationForm::where('cited_source_id', $id('monzavi-nuskhe'))->where('citing_source_id', $golpaygani)->where('context', 'page_text')->first();
if (! $monzavi) {
  echo "Golpaygani has no Monzavi form\n";
  return;
}
$names = array_values(array_unique([...$monzavi->names, 'نسخه های خطی فارسی، منزوی', 'نسخه های خطی فارسی ، منزوی', 'فهرست نسخه های خطی فارسی، منزوی', 'فهرست نسخه های خطی فارسی ، منزوی']));
$added = count($names) - count($monzavi->names);
$monzavi->names = $names;
$monzavi->save();
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), " forms; {$added} names added; ", DB::table('source_citation_forms')->count(), " in all\n";
