<?php
// step 14.595 (backlog item 183): Fankha's own page texts end each copy's lines with the page of the catalogue that
// describes it, «[ف: ۱۲ - ۸۳]», «[نشریه: ۶ - ۶۹۴]», as Dena's do; the catalogue is that of the library the copy's line
// names, «۱۵. تهران؛ مفتاح؛ شماره نسخه: ۲۲/۸» (config page_links.fankha.contextual). Dena's map of the libraries to their
// catalogues (steps 14.559 and 14.562) was made from Fankha's own citations, so each of Dena's citation forms that has the
// option line_library is copied to Fankha, names and options as they are.
// Run with «php artisan tinker database/data/citation_forms_fankha_lines_step14_595.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.595 (/admin/sources → the cited source).
$dena = DB::table('sources')->where('code', 'dena')->value('id');
$fankha = DB::table('sources')->where('code', 'fankha')->value('id');
if (! $dena || ! $fankha) {
  echo "missing dena or fankha\n";
  return;
}
$made = 0;
foreach (App\Models\SourceCitationForm::where('citing_source_id', $dena)->where('context', 'page_text')->get() as $form) {
  if (empty($form->options['line_library'])) {
    continue;
  }
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $form->cited_source_id, 'citing_source_id' => $fankha, 'context' => 'page_text'],
    ['names' => $form->names, 'regex' => $form->regex, 'options' => $form->options,
     'notes' => 'رونوشت شکل دنا: فهرست کتابخانۀ سطر نسخه در «[ف: …]» متن صفحه‌های فنخا (گام ۱۴.۵۹۵)']);
  $made++;
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
