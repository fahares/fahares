<?php
// step 14.586 (backlog item 183): page-text citation forms of the Motahhari school's catalogue (sepahsalar-motahhari, the
// former Sepahsalar) for the old Sepahsalar catalogue, «سپه 2: 452»، «سپه 583: 1»، «فهرست سپهسالار 1: 187», and the
// Majlis catalogue, «مجلس 3: 144»، «فهرست مجلس 3: 148». Its volumes write the pair either way, so each is read in the one
// order that is a page of the catalogue (pairs_by_fit); «سپه 3: 2», a page of both orders, reads nothing. Checked on the
// page images: Sepahsalar 1:583 (Mulayyin al-hadid), 1:187 (Risala dar qira'at), 2:459 (Anjuman-i Khaqan), 2:378.
// Left out: «دانشگاه 3: 58» (volumes 1-7 of the University catalogue are not on the site), «استورى 1: 1190» (the site
// has 780 pages of Storey's first volume).
// Run with «php artisan tinker database/data/citation_forms_motahhari_step14_586.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.586 (/admin/sources → the cited source).
$forms = [
  'catalogue-0ebf22c6bcd9' => ['سپه', 'سپهسالار', 'فهرست سپهسالار', 'فهرست سپه'],
  'catalogue-af2952129bfd' => ['مجلس', 'فهرست مجلس', 'ف. مجلس'],
];
$citing = DB::table('sources')->where('code', 'sepahsalar-motahhari')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => (int) $sources[$code]->volumes_count, 'pairs_by_fit' => true],
     'notes' => 'جلد و صفحه به ترتیبی که صفحه‌ای از فهرست باشد؛ با وارسی تصویر صفحه‌ها (گام ۱۴.۵۸۶)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
