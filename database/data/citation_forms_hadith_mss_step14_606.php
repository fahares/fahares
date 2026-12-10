<?php
// step 14.606 (backlog item 183): page-text citation forms of the union catalogue of Shi'i hadith manuscripts for catalogues it
// cites as «[فهرست الهیات تهران: ۷۳۸/۱]»، «[میراث اسلامی ایران: ۵۹۷/۱۰]»، «[فهرست مدرسه امام صادق علیه السلام: ۲۰۵/۱]»
// (every such line is of Qazvin's Imam Sadiq school), «[فهرست مرکز مطالعات و تحقیقات: ۴۸۴/۱]», page before volume, as its
// other forms read. Left out: «گلپایگانی: ۱۸/۳۹» and «مدرسه حجازیها: ۸۵۰۰/۵۷», a copy line's shelfmarks («قم، گلپایگانی:
// …»), and «فهرست گلپایگانی، قدیم», the old catalogue, not on the site.
// Run with «php artisan tinker database/data/citation_forms_hadith_mss_step14_606.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.606 (/admin/sources → the cited source).
$forms = [
  'catalogue-7006195fe18b' => ['فهرست الهیات تهران', 'فهرست دانشکده الهیات تهران'],
  'catalogue-6501cdd24802' => ['میراث اسلامی ایران'],
  'catalogue-0305e021af80' => ['فهرست مدرسه امام صادق علیه السلام', 'فهرست مدرسه امام صادق (ع)', 'فهرست مدرسه امام صادق'],
  'catalogue-86df5c630b29' => ['فهرست مرکز مطالعات و تحقیقات', 'فهرست مرکز مطالعات و تحقیقات ادیان و مذاهب'],
];
$citing = DB::table('sources')->where('code', 'hadith-mss')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $cited->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count)],
     'notes' => 'صفحه و جلد پس از نام («[میراث اسلامی ایران: ۵۹۷/۱۰]») در فهرستگان حدیث (گام ۱۴.۶۰۶)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
