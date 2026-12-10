<?php
// step 14.601 (backlog item 183): page-text citation forms of the Majlis catalogue (its later volumes, «نک:» lists) for
// books it cites by volume and page, «دنا، ج ۹، ص ۱۱۶۰»، «مرکز احیاء، ۴/ ۳۷۳»، «سنا، ۱/ ۱۴۳»: the volume first, a pair
// right after the name. Checked: Dena 9:1160 is the page of «مقدمة الادب» (Majlis 29:36), 4:1191 of «دستور الوزارة»
// (29:444). Left out: «التراث العربی» (not Sezgin: it cites works of the 8th century; the Marashi library's
// «التراث العربی المخطوط», not on the site), «الهیات» alone (Tehran's or Mashhad's), «فرهنگ سخنوران» (the site's
// printing is of one volume), «بروکلمان» (the German or the Arabic). The Pakistan union catalogue reads in its two ranged
// volumes only (BibliographyLinks::place).
// Run with «php artisan tinker database/data/citation_forms_majlis_step14_601.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.601 (/admin/sources → the cited source).
$forms = [
  'dena' => ['دنا', 'فهرستواره دستنوشته های ایران', 'فهرستوارۀ دستنوشته‌های ایران'],
  'mushtarak-pakistan' => ['مشترک پاکستان', 'فهرست مشترک پاکستان', 'مشترک'],
  'sezgin-fa' => ['تاریخ نگارشهای عربی', 'تاریخ نگارش‌های عربی', 'نگارشهای عربی'],
  'mujam-tarikh' => ['معجم التاریخ التراث الاسلامی', 'معجم التاریخ'],
  'catalogue-0fc97a930b14' => ['مرکز احیاء', 'مرکز احیاء میراث', 'مرکز احیاء میراث اسلامی'],
  'catalogue-4598cd487858' => ['عکسی مرکز احیاء', 'عکسی مرکز احیاء میراث'],
  'catalogue-a524cf28e464' => ['سنا', 'مجلس سنا'],
  'catalogue-cd2ea8948ede' => ['ادبیات', 'دانشکده ادبیات'],
  'catalogue-5c2b9b62d4d4' => ['اوراق عتیق'],
  'catalogue-253dd9a6aff3' => ['الهیات مشهد'],
];
$citing = DB::table('sources')->where('code', 'catalogue-af2952129bfd')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $cited->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه، درست پس از نام («دنا، ج ۹، ص ۱۱۶۰»، «مرکز احیاء، ۴/ ۳۷۳») (گام ۱۴.۶۰۱)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
