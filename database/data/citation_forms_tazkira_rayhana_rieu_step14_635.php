<?php
// step 14.635 (backlog item 183): three books the site shows, read where they are cited.
// - Monzavi's Fehrestvareh cites Golchin-Ma'ani's Tarikh-i tazkiraha-yi farsi, «تاریخ تذکره‌ها 303/1» (page before volume;
//   «تاریخ تذکره‌ها» in its list of abbreviations, Tehran, two volumes: the printing the site has), 733 times. Checked by the
//   entry's title on the page cited: found on 71 of the 99 whose title the check could take; most of the others cite the
//   wrong volume («646/1» for 2:646), a slip of the Fehrestvareh itself.
// - The Kalam heritage cites Rayhanat al-adab volume first, «ريحانة الادب 4:210» (38 times): the entry's author is named on
//   the page read for 29, and the other 9 entries name no author.
// - Tarikh-i tazkiraha cites Rieu's Persian catalogue «ریو، ج 3 ص 1022» (24 times). Its Storey («استوری 887:1») stays
//   unread: those pages, past 780 of volume 1, are not among the site's images.
// Run with «php artisan tinker database/data/citation_forms_tazkira_rayhana_rieu_step14_635.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.635.
$id = fn (string $code) => DB::table('sources')->where('code', $code)->value('id');
$forms = [
  ['tazkira', 'monzavi', ['تاریخ تذکره‌ها', 'تاریخ تذکره ها', 'تاریخ تذکره'], ['volumes' => 2], 'تاریخ تذکره‌های فارسی گلچین معانی، صفحه پیش از جلد'],
  ['rayhana', 'kalam-turath', ['ريحانة الادب', 'ريحانة الأدب'], ['volumes' => 8, 'pairs_after_name' => true, 'volume_first' => true], 'ریحانة الادب، جلد پیش از صفحه'],
  ['rieu', 'tazkira', ['ریو'], ['volumes' => 3], 'فهرست نسخه‌های فارسی موزۀ بریتانیا، «ج N ص N»'],
];
foreach ($forms as [$cited, $citing, $names, $options, $note]) {
  if (! $id($cited) || ! $id($citing)) {
    echo "missing: $cited or $citing\n";
    return;
  }
}
foreach ($forms as [$cited, $citing, $names, $options, $note]) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $id($cited), 'citing_source_id' => $id($citing), 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => $options, 'notes' => "$note (گام ۱۴.۶۳۵)"]);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), " forms; ", DB::table('source_citation_forms')->count(), " in all\n";
