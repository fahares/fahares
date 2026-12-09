<?php
// step 14.548: citation forms in Dena's page texts (dena) for the catalogues its copy lines cite after Fankha's own «ف»,
// «[نشریه: ۷ - ۷۰۸]». The order is volume first: of the lines whose copy is linked (sources:link-page-refs dena), the
// copy's own citation entry in that catalogue has the line's volume and page in this order, and not the other way:
//   نشریه 7029 to 0 (65 neither), فیلم ها ف 6836 to 1, سنا ف 1884 to 0, نسخه پژوهی 1291 to 0, محدث ارموی مخ 1132 to 0,
//   محدث مخ 337 to 0, میراث اسلامی 3 to 0 (most of its copies have no entry there).
// Fankha's own «[ف: ۱ - ۱۱۶]», the catalogue of the line's library, and «ف مخ» are left for a later step.
// Run with «php artisan tinker database/data/citation_forms_dena_step14_548.php < /dev/null»; run again, it changes
// nothing. Undone by deleting the forms whose notes name step 14.548 (/admin/sources → the cited source).
$forms = [
  'catalogue-37ef5a7d7428' => ['نشریه'],
  'catalogue-ae0847c98256' => ['فیلم ها ف', 'فیلمها ف', 'فیلم هاف'],
  'catalogue-a524cf28e464' => ['سنا ف', 'سناف'],
  'catalogue-a379aa82523c' => ['نسخه پژوهی'],
  'catalogue-b54dee88e953' => ['محدث ارموی مخ', 'ارموی مخ', 'محدث مخ'],
  'catalogue-6501cdd24802' => ['میراث اسلامی'],
];
$citing = DB::table('sources')->where('code', 'dena')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($forms))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($forms)) {
  echo "missing: dena or one of ", implode(', ', array_diff(array_keys($forms), $sources->keys()->all())), "\n";
  return;
}
$made = 0;
foreach ($forms as $code => $names) {
  $source = $sources[$code];
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $source->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $source->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه، با سنجش بر ارجاع نسخۀ پیوندخوردۀ هر سطر (گام ۱۴.۵۴۸)']);
  $made++;
}
App\Sources\CitationForms::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
