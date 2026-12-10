<?php
// step 14.625 (backlog item 183): page-text citation forms of the Kalam heritage (kalam-turath) for the Malek catalogue,
// «ملك - طهران 1:56(1292، …)» (474 times), and the National Library's, «الوطنية - طهران 7:79(82/2 ع، …)» (221),
// volume first, as its forms for Marashi and Majlis read them. A dash between two words parts them as a comma does
// (BibliographyLinks::namedRightBefore, step 14.625), so the regex takes the dash or none.
// Checked with the images: Malek 3:595 «قضاء و قدر», 6:14 «جبر و اختیار» (2436/10, ff. 95b-99a); National Library 2:306
// «ناصریه» (1837/س), 5:462 «رسالۀ قاضی زاده کرهرودی» (2344/2 ف).
// Run with «php artisan tinker database/data/citation_forms_kalam_tehran_step14_625.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.625 (/admin/sources → the cited source).
$forms = ['catalogue-7ac531af190e' => 'ملک\s*-?\s*طهران', 'catalogue-b9897ff5222f' => 'الوطنیه\s*-?\s*طهران'];
$citing = DB::table('sources')->where('code', 'kalam-turath')->value('id');
$cited = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $cited->count() !== count($forms)) {
  echo "a source is missing\n";
  return;
}
foreach ($forms as $code => $regex) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $cited[$code]->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => null, 'regex' => $regex, 'options' => ['volumes' => max(1, (int) $cited[$code]->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه («ملك - طهران 1:56») در معجم التراث الکلامی (گام ۱۴.۶۲۵)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
