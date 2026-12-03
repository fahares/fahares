<?php
// step 14.515: citation forms in the page texts of أهل البيت في المكتبة العربية (ahl-al-bayt), which writes volume before
// page, «إيضاح المكنون ١ / ٣٨», «الذريعة ٢١ / ٥», where Fankha's forms read page before volume: «الذريعة ٢١ / ٥»
// was read as page 21 of volume 5 (a pair whose second number is past the volumes was turned, so most fell right).
// The names are those sources:link-coverage ahl-al-bayt read before a pair on the local production copy, with counts:
// هدية العارفين 120, إيضاح المكنون 55, معجم المؤلفين 56, الذريعة 47, الأعلام (الزركلي) 35, روضات الجنات 10,
// أعيان الشيعة 4, كشف الظنون 9. Each is a source the site has.
// Run with «php artisan tinker database/data/citation_forms_ahl_al_bayt_step14_515.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.515 (/admin/sources → the cited source).
$cited = [
  'hadiyya' => ['هدیة العارفین'],
  'idah' => ['إیضاح المکنون'],
  'kahhala' => ['معجم المؤلفین'],
  'dharia' => ['الذریعة', 'الذریعة إلى تصانیف الشیعة'],
  'zirikli' => ['الأعلام', 'الأعلام للزرکلی', 'أعلام الزرکلی'],
  'rawdat' => ['روضات الجنات'],
  'ayan' => ['أعیان الشیعة'],
  'kashf' => ['کشف الظنون'],
];
$codes = array_merge(['ahl-al-bayt'], array_keys($cited));
$ids = DB::table('sources')->whereIn('code', $codes)->pluck('id', 'code');
$volumes = DB::table('sources')->whereIn('code', $codes)->pluck('volumes_count', 'code');
$made = 0;
foreach ($cited as $code => $names) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids['ahl-al-bayt'], 'context' => 'page_text'],
    ['names' => $names, 'regex' => null,
     'options' => ['volumes' => max(1, (int) $volumes[$code]), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه، «إيضاح المكنون ١ / ٣٨» (گام ۱۴.۵۱۵)']);
  $made++;
}
App\Sources\CitationForms::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
