<?php
// step 14.559: Dena's «[ف: ۱ - ۱۱۶]», the catalogue of the library its copy line names («(تهران - ملک ش: ۲۷۳۹)»), read by
// config page_links.dena.contextual (BibliographyLinks::lineLibraryLink). Each catalogue gets a citation form for Dena
// whose option line_library lists the libraries («city|library», without spaces as the OCR parts words) whose «ف» it is,
// or one volume of a library whose series' volumes are separate books («تهران|سلطنتی#7»). Measured on the local
// production copy: of Dena's 180,581 «ف» lines, the 155,859 whose linked copy (step 14.548) has its Fankha citation at
// the line's volume and page, by the catalogue that citation is in; a library is listed when one catalogue holds 97% of
// them or more (counts below). University: one form, volumes 1-7 sent to the Meshkat catalogue by volumes_in (step
// 14.514). Left out, two catalogues for one volume: Khoy Namazi, Da'irat al-Ma'arif volume 1.
// The form keeps the names the general forms give the catalogue, so that a citation by name in Dena reads as before.
// Run with «php artisan tinker database/data/citation_forms_dena_libraries_step14_559.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.559 (/admin/sources → the cited source).
$lines = [
  'catalogue-4c7c0fc2e037' => ['قم|مرعشی'], // قم|مرعشی 21187 of 21201
  'catalogue-86c8a806d584' => ['مشهد|رضوی'], // مشهد|رضوی 16358 of 16359
  'catalogue-af2952129bfd' => ['تهران|مجلس'], // تهران|مجلس 15349 of 15349
  'catalogue-459301b5ba0f' => ['تهران|دانشگاه'], // تهران|دانشگاه 13681 (with volumes 1-7 the Meshkat catalogue's, 2536) of 16221
  'catalogue-7ac531af190e' => ['تهران|ملک'], // تهران|ملک 11999 of 11999
  'catalogue-b9897ff5222f' => ['تهران|ملی'], // تهران|ملی 9964 of 9964
  'catalogue-20097e616c1d' => ['قم|مسجداعظم'], // قم|مسجداعظم 5446 of 5447
  'catalogue-d0b9646d3e36' => ['قم|گلپایگانی'], // قم|گلپایگانی 5205 of 5205
  'catalogue-0ebf22c6bcd9' => ['تهران|سپهسالار'], // تهران|سپهسالار 5187 of 5187
  'catalogue-0f74587b2c7c' => ['یزد|وزیری'], // یزد|وزیری 5077 of 5077
  'catalogue-253dd9a6aff3' => ['مشهد|الهیات'], // مشهد|الهیات 3278 of 3278
  'catalogue-585773391c0a' => ['قم|فیضیه'], // قم|فیضیه 2515 of 2515
  'catalogue-7006195fe18b' => ['تهران|الهیات'], // تهران|الهیات 2322 of 2322
  'catalogue-1f3ad1a2f1e5' => ['مشهد|گوهرشاد'], // مشهد|گوهرشاد 2294 of 2294
  'catalogue-0fc97a930b14' => ['قم|مرکزاحیاء'], // قم|مرکزاحیاء 1985 of 1988
  'catalogue-cd2ea8948ede' => ['تهران|ادبیات'], // تهران|ادبیات 1725 of 1725
  'catalogue-86df5c630b29' => ['قم|مرکزمطالعات'], // قم|مرکزمطالعات 1621 of 1621
  'catalogue-c9846fb18444' => ['شیراز|شاهچراغ'], // شیراز|شاهچراغ 1428 of 1428
  'catalogue-6eea1e909060' => ['تبریز|ملی'], // تبریز|ملی 1171 of 1171
  'catalogue-b6b3ae39f183' => ['مشهد|شیخعلیحیدر'], // مشهد|شیخعلیحیدر 1156 of 1156
  'catalogue-50ed622d9559' => ['اصفهان|مدرسهصدربازار'], // اصفهان|مدرسهصدربازار 1155 of 1155
  'catalogue-b89f67efe34f' => ['تهران|عبدالعظیم'], // تهران|عبدالعظیم 959 of 959
  'catalogue-4ae9dc5de46a' => ['تهران|مروی'], // تهران|مروی 920 of 920
  'catalogue-33a15e7808c5' => ['تهران|دائرةالمعارف#2'], // تهران|دائرةالمعارف#2 919 of 919
  'catalogue-c55fd6cf6ef1' => ['خوانسار|فاضل'], // خوانسار|فاضل 918 of 918
  'catalogue-b4863b9bbedf' => ['قم|معصومیه'], // قم|معصومیه 905 of 905
  'catalogue-ed0e9f9b74ef' => ['چالوس|امامصادق'], // چالوس|امامصادق 875 of 875
  'catalogue-453325e3aca1' => ['تهران|نوربخش'], // تهران|نوربخش 850 of 850
  'catalogue-2153c3d5f1cc' => ['تهران|حقوق'], // تهران|حقوق 815 of 815
  'catalogue-b2a058869779' => ['شیراز|ملی'], // شیراز|ملی 794 of 794
  'catalogue-fc87bea439f2' => ['قم|مؤسسهآیةاللهبروجردی'], // قم|مؤسسهآیةاللهبروجردی 758 of 758
  'catalogue-1e2c83348aa3' => ['قم|حجتیه'], // قم|حجتیه 691 of 691
  'catalogue-98c7ad4119a1' => ['تهران|سلطنتی#3', 'تهران|سلطنتی#4'], // تهران|سلطنتی#3 495 of 495; تهران|سلطنتی#4 145 of 145
  'catalogue-0305e021af80' => ['قزوین|امامصادق'], // قزوین|امامصادق 594 of 594
  'catalogue-508df9df7cd6' => ['کرمانشاه|جلیلی'], // کرمانشاه|جلیلی 575 of 575
  'catalogue-f6c46c30eab7' => ['اردکانیزد|امامصادق'], // اردکانیزد|امامصادق 534 of 534
  'catalogue-592e28657948' => ['یزد|کاظمینی'], // یزد|کاظمینی 483 of 483
  'catalogue-0c672e372d8f' => ['شیراز|امامعصر'], // شیراز|امامعصر 445 of 445
  'catalogue-42a263db2f70' => ['قم|دارالحدیث'], // قم|دارالحدیث 434 of 434
  'catalogue-27335f850012' => ['اراک|دهگان'], // اراک|دهگان 423 of 423
  'catalogue-9bb48a077513' => ['تهران|سلطنتی#1'], // تهران|سلطنتی#1 421 of 421
  'catalogue-a8c7f6758b61' => ['یزد|سریزدی'], // یزد|سریزدی 361 of 361
  'catalogue-7da93f513bb5' => ['بابل|خاتمالانبیاء'], // بابل|خاتمالانبیاء 358 of 358
  'catalogue-2ee83570b913' => ['همدان|دانشگاهبوعلی'], // همدان|دانشگاهبوعلی 329 of 329
  'catalogue-a9b6316e8d90' => ['تهران|سلطنتی#7'], // تهران|سلطنتی#7 287 of 287
  'catalogue-01e73ebe281d' => ['قم|طبسی'], // قم|طبسی 219 of 219
  'catalogue-02e89c1a967a' => ['مشهد|مدرسهآیةاللهخوئی'], // مشهد|مدرسهآیةاللهخوئی 215 of 215
  'catalogue-fd11531ce079' => ['تهران|سلطنتی#5'], // تهران|سلطنتی#5 214 of 214
  'catalogue-7c24e45b2710' => ['اصفهان|مکتبةالزهراء'], // اصفهان|مکتبةالزهراء 209 of 209
  'catalogue-8ebe2ad8f35a' => ['دامغان|قمربنیهاشم', 'دامغان|صادقیه'], // دامغان|قمربنیهاشم 44 of 45; دامغان|صادقیه 129 of 129
  'catalogue-93f8607f4777' => ['تهران|مدارکفرهنگی'], // تهران|مدارکفرهنگی 170 of 170
  'catalogue-0050f7e2e051' => ['تهران|سلطنتی#2'], // تهران|سلطنتی#2 169 of 169
  'catalogue-ef3644264710' => ['بیرجند|دیانی'], // بیرجند|دیانی 168 of 168
  'catalogue-f84ee318004c' => ['تهران|موزهملی'], // تهران|موزهملی 167 of 167
  'catalogue-f4133bef59ed' => ['کرمانشاه|مدرسهآیةاللهبروجردی'], // کرمانشاه|مدرسهآیةاللهبروجردی 165 of 165
  'catalogue-2f4f3a695e19' => ['نجفآباد|حججی'], // نجفآباد|حججی 165 of 165
  'catalogue-9ab7be3eb08e' => ['یزد|صدوقییزدی'], // یزد|صدوقییزدی 148 of 148
  'catalogue-e7d86dcabee8' => ['اصفهان|مهدوی،مصلحالدین'], // اصفهان|مهدوی،مصلحالدین 143 of 143
  'catalogue-b0dcb76aac69' => ['یزد|مدرسهخان'], // یزد|مدرسهخان 131 of 131
  'catalogue-b67f83c0af8b' => ['مراغه|عمومی'], // مراغه|عمومی 131 of 134
  'catalogue-6da8a2815c6e' => ['کاشان|عاطفی،افشین'], // کاشان|عاطفی،افشین 130 of 130
  'catalogue-c0239bdf8fce' => ['تهران|مدرسهمعمارباشی'], // تهران|مدرسهمعمارباشی 128 of 128
  'catalogue-8c0430acd8f4' => ['تبریز|تربیت'], // تبریز|تربیت 127 of 127
  'catalogue-8823be1275c5' => ['قم|امامصادق'], // قم|امامصادق 122 of 122
  'catalogue-9ee33a9158f5' => ['شیراز|بنیادفارسشناسی'], // شیراز|بنیادفارسشناسی 117 of 117
  'catalogue-2a6bc0a5cedd' => ['شاهرود|مدرسهاسماعیلیه'], // شاهرود|مدرسهاسماعیلیه 112 of 112
  'catalogue-3b1f964b2ffb' => ['قم|مفتیالشیعه'], // قم|مفتیالشیعه 107 of 107
  'catalogue-844de2c2cca6' => ['مشهد|امامهادی'], // مشهد|امامهادی 99 of 99
  'catalogue-844bb8bee31a' => ['قم|ارگانیبهبهانی'], // قم|ارگانیبهبهانی 98 of 98
  'catalogue-f72ec3ba3fbc' => ['مشهد|فرهنگوهنر'], // مشهد|فرهنگوهنر 97 of 97
  'catalogue-a52de603bcba' => ['تهران|مؤسسهمطالعاتاسلامی'], // تهران|مؤسسهمطالعاتاسلامی 96 of 96
  'catalogue-ea9ab4a2be68' => ['کاشان|فرهنگوارشاد'], // کاشان|فرهنگوارشاد 91 of 91
  'catalogue-cddbca845888' => ['آشتیان|حوزهعلمیه'], // آشتیان|حوزهعلمیه 75 of 75
  'catalogue-5abc00e43057' => ['قم|حجتکوهکمری'], // قم|حجتکوهکمری 72 of 72
  'catalogue-27dae3a0757a' => ['اصفهان|مدرسهصدرخواجو'], // اصفهان|مدرسهصدرخواجو 66 of 66
  'catalogue-638c105f25ec' => ['بیدگل|مجتهدالزمانبیدگلی'], // بیدگل|مجتهدالزمانبیدگلی 57 of 57
  'catalogue-46bfdab1a286' => ['مشهد|میبدی'], // مشهد|میبدی 52 of 52
  'catalogue-0ebd9778cea8' => ['قائن|حسینیقهستانی'], // قائن|حسینیقهستانی 42 of 42
  'catalogue-9dc991b94e6e' => ['تهران|وزارتامورخارجه'], // تهران|وزارتامورخارجه 37 of 37
  'catalogue-7fc247f1c520' => ['تهران|حوزهآستانحضرتعبدالعظیم', 'تهران|موزهآستانحضرتعبدالعظیم'], // تهران|حوزهآستانحضرتعبدالعظیم 23 of 23; تهران|موزهآستانحضرتعبدالعظیم 9 of 9
  'catalogue-54ef008d33d5' => ['اصفهان|روضاتی،سیداحمد'], // اصفهان|روضاتی،سیداحمد 32 of 32
];
$citing = DB::table('sources')->where('code', 'dena')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($lines))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($lines)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($lines), $sources->keys()->all())), "\n";
  return;
}
$made = 0;
foreach ($lines as $code => $keys) {
  $source = $sources[$code];
  $names = DB::table('source_citation_forms')->where('cited_source_id', $source->id)->whereNull('citing_source_id')->pluck('names')
    ->flatMap(fn ($n) => (array) json_decode($n, true))->unique()->values()->all();
  $options = ['volumes' => max(1, (int) $source->volumes_count), 'pairs_after_name' => true, 'volume_first' => true, 'line_library' => $keys];
  if ($code === 'catalogue-459301b5ba0f') {
    $options['volumes'] = 17;
    $options['volumes_in'] = ['source' => 'catalogue-e745d8f70fe2', 'to' => 7];
  }
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $source->id, 'citing_source_id' => $citing, 'context' => 'page_text'],
    ['names' => $names, 'regex' => null, 'options' => $options,
     'notes' => '«ف» سطر نسخۀ دنا برای کتابخانه‌های ' . implode('، ', $keys) . '، جلد پیش از صفحه (گام ۱۴.۵۵۹)']);
  $made++;
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo "$made forms; ", DB::table('source_citation_forms')->count(), " in all\n";
