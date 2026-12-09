<?php
// step 14.562: Dena's «[عکسی ف: ۱ - ۲]», «[مختصر ف: …]», «[الفبائی: …]», «[مخ ف: …]», «[اهدائی ف: …]» and the like, a
// catalogue of the library its copy line names that the line calls by a name of its own. The keys «series@city|library»
// (tight: without spaces, as the OCR parts words) are added to the option line_library of Dena's citation form for that
// catalogue (made here when Dena has none), read by BibliographyLinks::lineLibraryLink (step 14.559). Measured on the
// local production copy, as in step 14.559: the series and library of each line whose linked copy has its Fankha citation
// at the line's volume and page, by the catalogue that citation is in; a key is listed when one catalogue holds 95% of them
// or more and five or more (counts below). Series the forms already read («نشریه», «سنا ف», «فیلم ها ف» …) are left out,
// and so are Damghan's «مخ ف», two catalogues for each library.
// Run after citation_forms_dena_libraries_step14_559.php, with «php artisan tinker
// database/data/citation_forms_dena_series_step14_562.php < /dev/null»; run again, it changes nothing. Undone by
// running it with $undo = true, which takes these keys away (and the forms it made, whose notes name step 14.562).
$undo = false;
$lines = [
  'catalogue-4598cd487858' => ['عکسیف@قم|مرکزاحیاء'], // 4075 of 4095
  'catalogue-520c926fbc43' => ['الفبائیف@مشهد|رضوی', 'الفبائی@مشهد|رضوی', 'الفباف@مشهد|رضوی'], // 1170 of 1170; 1169 of 1170; 355 of 355
  'catalogue-c799cf2caeda' => ['مختصرف@تهران|مجلس'], // 1541 of 1551
  'catalogue-b54dee88e953' => ['محدثارمویمخف@قم|مرکزاحیاء', 'محدثمخف@قم|مرکزاحیاء', 'محدثارموی-مخف@قم|مرکزاحیاء'], // 833 of 835; 328 of 328; 281 of 281
  'catalogue-56242973f0ee' => ['عکسیف@قم|مرعشی'], // 1271 of 1273
  'catalogue-e1a7c9ee7712' => ['عکسیف@تهران|دائرةالمعارف'], // 916 of 947
  'catalogue-01e73ebe281d' => ['مخف@قم|طبسی', 'فمخ@قم|طبسی'], // 424 of 424; 223 of 223
  'catalogue-280c7b8c9ca4' => ['رشتوهمدانف@همدان|مدرسهغرب', 'رشتوهمدانف@رشت|جمعیتنشرفرهنگ', 'رشتوهمدانف@مشهد|مدرسهخیراتخان', 'رشتوهمدانف@همدان|جواهری،حبیب', 'رشتوهمدانف@همدان|همراه،رضا'], // 345 of 348; 65 of 65; 35 of 35; 11 of 11; 9 of 9
  'catalogue-6b958fb55da0' => ['مخف@آرانکاشان|محمدهلال', 'مخ@آرانکاشان|محمدهلال', 'فمخ@آرانکاشان|محمدهلال'], // 131 of 131; 90 of 90; 42 of 42
  'catalogue-dd830ac80bff' => ['اهدائیف@مشهد|رضوی', 'اهداءف@مشهد|رضوی'], // 224 of 228; 21 of 22
  'catalogue-23c8b63c59a1' => ['آستانهقم@قم|معصومیه'], // 173 of 173
  'catalogue-a22177a37451' => ['چهارکتابخانهف@مشهد|مدرسهسلیمانیه', 'چهارکتابخانهف@مشهد|گوهرشاد', 'چهارکتابخانهف@مشهد|مدرسهمیرزاجعفر', 'چهارکتابخانهمشهدف@مشهد|مدرسهسلیمانیه', 'چهارکتابخانهمشهدف@مشهد|گوهرشاد'], // 31 of 31; 21 of 21; 8 of 8; 8 of 8; 6 of 6
  'catalogue-46bfdab1a286' => ['شخصیمیبدیف@مشهد|میبدی'], // 54 of 54
  'catalogue-8ebe2ad8f35a' => ['فمخ@دامغان|قمربنیهاشم', 'فمخ@دامغان|صادقیه'], // 24 of 24; 19 of 19
  'catalogue-ae0847c98256' => ['فیلمهاف@تهران|دانشگاه'], // 30 of 30
  'catalogue-b6c5efe4811b' => ['کتابخانههایگلپایگانف@گلپایگان|کتابخانهحجةالاسلامگلپایگانی', 'کتابخانههایگلپایگانف@گلپایگان|امامجمعه،محمدحسن'], // 21 of 21; 8 of 8
  'catalogue-54ef008d33d5' => ['احمدروضاتیف@اصفهان|روضاتی،سیداحمد'], // 28 of 28
  'catalogue-87e2efc29ff5' => ['چندنسخهف@قم|مدرسهرضویه'], // 16 of 16
  'catalogue-27dae3a0757a' => ['صدرخواجوف@اصفهان|مدرسهصدرخواجو'], // 15 of 15
  'catalogue-3b1f964b2ffb' => ['مفتیف@قم|مفتیالشیعه'], // 15 of 15
  'catalogue-844bb8bee31a' => ['ارگانیبهبهانیف@قم|ارگانیبهبهانی'], // 13 of 13
  'catalogue-b8b04018f0ee' => ['کتابخانههایقائنف@قائن|مدرسهجعفریه'], // 11 of 11
  'catalogue-7fc247f1c520' => ['حوزهوموزهعبدالعظیمف@تهران|حوزهآستانحضرتعبدالعظیم'], // 9 of 9
  'catalogue-a524cf28e464' => ['سناف@تهران|مجلس'], // 8 of 8
  'catalogue-37ef5a7d7428' => ['نشریه@تهران|مفتاح'], // 8 of 8
  'catalogue-76caa4780724' => ['سهکتابخانهاصفهانف@اصفهان|ابوالبرکات،رضا'], // 7 of 7
  'catalogue-a379aa82523c' => ['نسخهپژوهی@شیراز|علامهطباطبائی'], // 6 of 6
];
$citing = DB::table('sources')->where('code', 'dena')->value('id');
$sources = DB::table('sources')->whereIn('code', array_keys($lines))->get(['id', 'code', 'volumes_count'])->keyBy('code');
if (! $citing || $sources->count() !== count($lines)) {
  echo 'missing: ', implode(', ', array_diff(array_keys($lines), $sources->keys()->all())), "\n";
  return;
}
$made = 0; $added = 0; $gone = 0;
foreach ($lines as $code => $keys) {
  $source = $sources[$code];
  $form = App\Models\SourceCitationForm::where(['cited_source_id' => $source->id, 'citing_source_id' => $citing, 'context' => 'page_text'])->first();
  if ($undo) {
    if ($form && str_contains((string) $form->notes, '۱۴.۵۶۲') && ! str_contains((string) $form->notes, '۱۴.۵۵۹') && ! str_contains((string) $form->notes, '۱۴.۵۴۸')) {
      $form->delete(); $gone++;
    } elseif ($form) {
      $options = $form->options;
      $options['line_library'] = array_values(array_diff((array) ($options['line_library'] ?? []), $keys));
      if (! $options['line_library']) unset($options['line_library']);
      $form->options = $options; $form->save(); $gone++;
    }
    continue;
  }
  if (! $form) {
    $names = DB::table('source_citation_forms')->where('cited_source_id', $source->id)->whereNull('citing_source_id')->pluck('names')
      ->flatMap(fn ($n) => (array) json_decode($n, true))->unique()->values()->all();
    $form = new App\Models\SourceCitationForm(['cited_source_id' => $source->id, 'citing_source_id' => $citing, 'context' => 'page_text',
      'names' => $names, 'regex' => null, 'options' => ['volumes' => max(1, (int) $source->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
      'notes' => 'فهرست کتابخانۀ سطر نسخۀ دنا به نام خودش («[عکسی ف: …]» و مانند آن)، جلد پیش از صفحه (گام ۱۴.۵۶۲)']);
    $made++;
  } elseif (! str_contains((string) $form->notes, '۱۴.۵۶۲')) {
    $form->notes = ($form->notes ? $form->notes . '؛ ' : '') . 'با نام خود فهرست در سطر نسخه (گام ۱۴.۵۶۲)';
  }
  $options = $form->options ?? [];
  $before = (array) ($options['line_library'] ?? []);
  $options['line_library'] = array_values(array_unique([...$before, ...$keys]));
  $added += count($options['line_library']) - count($before);
  $form->options = $options;
  $form->save();
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo $undo ? "$gone forms undone; " : "$made forms made, $added keys added; ", DB::table('source_citation_forms')->count(), " in all\n";
