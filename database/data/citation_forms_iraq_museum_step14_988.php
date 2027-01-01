<?php
// step 14.988: page-text citation forms of two Iraqi Museum catalogues, which write Kashf al-zunun as «كشف 2/1942» and the
// arithmetic catalogue its supplement (Idah al-maknun) as «ذه كشف 2/715», volume first.
// Run with «php artisan tinker database/data/citation_forms_iraq_museum_step14_988.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.988 (/admin/sources → the cited source).
$forms = [
  ['kashf', 'hisab-iraq', ['كشف']],
  ['idah', 'hisab-iraq', ['ذه كشف', 'ذه الكشف']],
  ['kashf', 'umariyya-iraq', ['كشف']],
];
$ids = DB::table('sources')->whereIn('code', array_merge(array_column($forms, 0), array_column($forms, 1)))->pluck('id', 'code');
if ($ids->count() !== 4) {
  echo 'missing sources; found ', $ids->keys()->implode(', '), "\n";
  return;
}
foreach ($forms as [$cited, $citing, $names]) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $ids[$cited], 'citing_source_id' => $ids[$citing], 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => 2, 'pairs_after_name' => true],
     'notes' => 'جلد و صفحه پس از نام («كشف 2/1942») در فهرست‌های موزۀ عراق (گام ۱۴.۹۸۸)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
