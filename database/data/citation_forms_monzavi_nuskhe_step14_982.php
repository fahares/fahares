<?php
// step 14.982: the catalogues Monzavi's Persian manuscripts (monzavi-nuskhe) cites at the end of its copy lines,
// «[ف . دانشگاه ۱۳ : ۳۱۵۰]», «[نسخه‌ها ۴ : ۴۵۹]», «[ف. حقوق : ۱۷]», volume before page. Each name was matched on the local
// production copy with the citations the site has of the copy its line links (step 14.962), at the same volume and page
// (counts below, of the lines whose copy is linked); the rest are mostly copies also catalogued elsewhere. «ف. ملک،
// فارسی» and «ف. ملک» without a volume are volume 2 of the Malek catalogue, «ف. ملک، مجموعه‌ها» volume 5.
// Left out, no such catalogue on the site: «مخطوطات», «ف. بنگال», «ف. آصفیه», «ف. عبدالله», «ف. دکتر بیانی».
// Run with «php artisan tinker database/data/citation_forms_monzavi_nuskhe_step14_982.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.982 (/admin/sources → the cited source).
$f = 'ف\s*[.،]?\s*';
$forms = [
  'catalogue-459301b5ba0f' => [$f . 'دانشگ\s?اه', ['volumes' => 17, 'volumes_in' => ['source' => 'catalogue-e745d8f70fe2', 'to' => 7]]], // 2783 of 2915
  'catalogue-af2952129bfd' => [$f . 'مجلس'], // 1489 of 1722
  'catalogue-37ef5a7d7428' => ['(?:(?:ترجمه\s*)?(?:ایرج\s*)?افشار\s*،?\s*)?نسخه\s?ها'], // 855 of 1214
  'catalogue-0ebf22c6bcd9' => [$f . 'سپهسالار'], // 657 of 737
  'catalogue-86c8a806d584' => [$f . 'رضوی', ['first_pages' => [7 => 1]]], // volume 7 is registered from page 529, its second part; 591 of 634
  'catalogue-b9897ff5222f' => [$f . 'ملی(?:\s*،?\s*فارسی)?'], // 469 of 491
  'catalogue-cd2ea8948ede' => [$f . 'ادبیات'], // 439 of 477
  // volume 2 is registered by itself, volume 1 under the catalogue of volumes_in (its citations have no volume number)
  'catalogue-390be0eedcbf' => [$f . 'الهیات', ['volumes' => 2, 'volumes_in' => ['source' => 'catalogue-7006195fe18b', 'to' => 1]]],
  'catalogue-2153c3d5f1cc' => [$f . 'حقوق'], // 167 of 174
  'catalogue-7ac531af190e' => [$f . '(?:ملک(?:\s*،?\s*(?:فارسی|مجموعه\s?ها))?|فارسی\s*ملک)', ['bare_volumes' => ['ملک' => 2, 'فارسی' => 2, 'مجموعه ها' => 5]]], // 287 of 298
  'catalogue-6eea1e909060' => [$f . 'ملی\s*تبریز'], // 22 of 22
  'catalogue-ae0847c98256' => ['فیلم\s?ها', ['bare_volumes' => ['فیلمها' => 1]]], // 25 of 35
  'catalogue-585773391c0a' => [$f . 'فیضیه'],
  'catalogue-54ef008d33d5' => [$f . 'روضاتی'],
  'farhangnameha' => ['فرهنگنامه\s?ها'],
];
$sources = DB::table('sources')->whereIn('code', [...array_keys($forms), 'monzavi-nuskhe'])->get(['id', 'code', 'volumes_count'])->keyBy('code');
if ($sources->count() !== count($forms) + 1) {
  echo 'missing: ', implode(', ', array_diff([...array_keys($forms), 'monzavi-nuskhe'], $sources->keys()->all())), "\n";
  return;
}
foreach ($forms as $code => $form) {
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $sources[$code]->id, 'citing_source_id' => $sources['monzavi-nuskhe']->id, 'context' => 'page_text'],
    ['names' => [], 'regex' => $form[0],
     'options' => ($form[1] ?? []) + ['volumes' => max(1, (int) $sources[$code]->volumes_count), 'pairs_after_name' => true, 'volume_first' => true],
     'notes' => 'جلد پیش از صفحه، سنجیده با نسخه‌های پیوندخوردۀ همان سطرها (گام ۱۴.۹۸۲)']);
}
App\Sources\CitationForms::forget();
App\Support\BibliographyLinks::forget();
echo count($forms), ' forms; ', DB::table('source_citation_forms')->count(), " in all\n";
