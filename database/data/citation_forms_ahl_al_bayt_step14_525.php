<?php
// step 14.525: Ahl al-Bayt fi al-Maktaba al-Arabiyya's other ways of citing (ahl-al-bayt, volume / page as all its
// forms, step 14.515), from the coverage report of its 724 pages:
// - «… في مكتبة آية الله السيّد المرعشي … ، ذكرت في فهرسها ١٢ / ٢٠٦»: read by config page_links.ahl-al-bayt.contextual as
//   the catalogue of the library its copy's clause names; the names of that config are these catalogues' forms here
//   (Marashi 17, the Central Library of Tehran University 13, Astan Quds 3, and two each of the others).
// - books registered before (steps 14.520, 14.524) as this book writes them: «طبقات الشافعية للسبكي»، «الكامل لابن
//   الأثير»، «الحاكم في المستدرك»، «بغية الوعاة»، «مرآة الجنان»، «النجوم الزاهرة»، «الجرح والتعديل».
// - a registry row and a form for each book it cites three times or more that is not registered: «البدر الطالع» 9,
//   «المعجم الكبير» 8, «جمع الجوامع» 11, «أحمد في المسند» 5, «فتح الباري» 5, «تلخيص مجمع الآداب» 5, «التدوين» 7, …
//   Their citations are read (plain) until the book comes (docs/SOURCE_PROTOCOL.md, step 5, on the printing).
// Left out: «بروكلمن»، «تاريخ التراث العربي»، «سزكين» (translations and printings of their own); «من تاريخ دمشق» (the
// life of the Imam drawn from it, a book of its own); «في طبعة …» (another printing of the book cited before).
// Run with «php artisan tinker database/data/citation_forms_ahl_al_bayt_step14_525.php < /dev/null»; run again, it
// changes nothing. Undone by deleting the forms whose notes name step 14.525 and the sources made by it (made_by).
$books = [
  // code => [title, short name, compiler, kind, volumes]
  'badr-tali' => ['البدر الطالع بمحاسن من بعد القرن السابع', 'البدر الطالع', 'محمد بن علی الشوکانی', 'biographical', 2],
  'mujam-kabir-tabarani' => ['المعجم الکبیر (الطبرانی)', 'المعجم الکبیر', 'سلیمان بن احمد الطبرانی', 'other', 25],
  'jam-jawami' => ['جمع الجوامع (الجامع الکبیر)', 'جمع الجوامع', 'جلال الدین السیوطی', 'other', 13],
  'musnad-ahmad' => ['مسند احمد بن حنبل', 'المسند', 'احمد بن حنبل', 'other', 6],
  'fath-bari' => ['فتح الباری بشرح صحیح البخاری', 'فتح الباری', 'ابن حجر العسقلانی', 'other', 13],
  'talkhis-majma-adab' => ['تلخیص مجمع الآداب فی معجم الألقاب', 'تلخیص مجمع الآداب', 'ابن الفوطی', 'biographical', 5],
  'faraid-simtayn' => ['فرائد السمطین', 'فرائد السمطین', 'ابراهیم بن محمد الحموئی', 'other', 2],
  'tadwin-rafii' => ['التدوین فی أخبار قزوین', 'التدوین', 'عبدالکریم الرافعی', 'biographical', 4],
  'fawat-wafayat' => ['فوات الوفیات', 'فوات الوفیات', 'ابن شاکر الکتبی', 'biographical', 5],
  'shawahid-tanzil' => ['شواهد التنزیل لقواعد التفضیل', 'شواهد التنزیل', 'الحاکم الحسکانی', 'other', 2],
  'minhaj-sunna' => ['منهاج السنة النبویة', 'منهاج السنة', 'ابن تیمیة', 'other', 8],
  'kawakib-saira' => ['الکواکب السائرة بأعیان المائة العاشرة', 'الکواکب السائرة', 'نجم الدین الغزی', 'biographical', 3],
  'ilal-mutanahiya' => ['العلل المتناهیة فی الأحادیث الواهیة', 'العلل المتناهیة', 'ابن الجوزی', 'other', 2],
  'ajaib-athar' => ['عجائب الآثار فی التراجم و الأخبار', 'عجائب الآثار', 'عبدالرحمن الجبرتی', 'other', 4],
  'ansab-samani' => ['الأنساب (السمعانی)', 'الأنساب', 'عبدالکریم السمعانی', 'biographical', 13],
  'usd-ghaba' => ['أسد الغابة فی معرفة الصحابة', 'أسد الغابة', 'ابن الأثیر', 'biographical', 5],
  'hilyat-awliya' => ['حلیة الأولیاء و طبقات الأصفیاء', 'حلیة الأولیاء', 'أبونعیم الاصفهانی', 'biographical', 10],
  'fihris-faharis' => ['فهرس الفهارس و الأثبات', 'فهرس الفهارس', 'عبدالحی الکتانی', 'bibliography', 3],
  'kamil-ibn-adi' => ['الکامل فی ضعفاء الرجال', 'الکامل (ابن عدی)', 'ابن عدی', 'biographical', 7],
  'tabaqat-qurra' => ['غایة النهایة فی طبقات القراء', 'طبقات القراء', 'ابن الجزری', 'biographical', 2],
  'tabaqat-shafiiyya-asnawi' => ['طبقات الشافعیة (الإسنوی)', 'طبقات الشافعیة للإسنوی', 'جمال الدین الإسنوی', 'biographical', 2],
  'tabaqat-hanabila' => ['طبقات الحنابلة', 'طبقات الحنابلة', 'ابن أبی یعلی', 'biographical', 2],
  'wafa-wafa' => ['وفاء الوفاء بأخبار دار المصطفی', 'وفاء الوفاء', 'نورالدین السمهودی', 'other', 4],
  'marifa-tarikh' => ['المعرفة و التاریخ', 'المعرفة و التاریخ', 'یعقوب بن سفیان الفسوی', 'other', 3],
  'duafa-uqayli' => ['الضعفاء الکبیر', 'الضعفاء الکبیر', 'محمد بن عمرو العقیلی', 'biographical', 4],
  'mushkil-athar' => ['مشکل الآثار', 'مشکل الآثار', 'ابوجعفر الطحاوی', 'other', 4],
  'mudih-awham' => ['موضح أوهام الجمع و التفریق', 'موضح أوهام الجمع و التفریق', 'الخطیب البغدادی', 'other', 2],
];
$names = [
  // the catalogues the contextual names read (config page_links.ahl-al-bayt.contextual.libraries)
  'catalogue-4c7c0fc2e037' => ['فهرس مکتبة المرعشی'],
  'catalogue-459301b5ba0f' => ['المکتبة المرکزیة لجامعة طهران', 'فهرس المکتبة المرکزیة لجامعة طهران'],
  'catalogue-86c8a806d584' => ['فهرس مکتبة الإمام الرضا'],
  'catalogue-7ac531af190e' => ['فهرس مکتبة ملک'],
  'catalogue-585773391c0a' => ['فهرس المدرسة الفیضیة'],
  'catalogue-0f74587b2c7c' => ['فهرس مکتبة الوزیری'],
  'catalogue-b9897ff5222f' => ['فهرس دار الکتب الوطنیة فی طهران'],
  'catalogue-af2952129bfd' => ['فهرس مکتبة المجلس'],
  'catalogue-0ebf22c6bcd9' => ['فهرس مدرسة سپهسالار'],
  'catalogue-253dd9a6aff3' => ['فهرس کلیة الإلهیات فی مشهد'],
  // registered books
  'mirat-jinan' => ['مرآة الجنان'], 'bughya' => ['بغیة الوعاة'], 'nujum-zahira' => ['النجوم الزاهرة'], 'jarh-tadil' => ['الجرح و التعدیل'],
  'tabaqat-shafiiyya' => ['طبقات الشافعیة للسبکی', 'طبقات السبکی', 'طبقات الشافعیة الکبرى', 'السبکی فی طبقات الشافعیة'],
  'tabaqat-shafiiyya-shuhba' => ['الشافعیة لابن قاضی شهبة', 'طبقات الشافعیة لابن قاضی شهبة'],
  'kamil-athir' => ['الکامل لابن الأثیر', 'الکامل فی التاریخ'], 'mustadrak-hakim' => ['المستدرک علی الصحیحین', 'الحاکم فی المستدرک'],
  // new
  'badr-tali' => ['البدر الطالع'], 'mujam-kabir-tabarani' => ['المعجم الکبیر'], 'jam-jawami' => ['جمع الجوامع'],
  'musnad-ahmad' => ['أحمد فی المسند', 'مسند أحمد'], 'fath-bari' => ['فتح الباری'], 'talkhis-majma-adab' => ['تلخیص مجمع الآداب'],
  'faraid-simtayn' => ['فرائد السمطین'], 'tadwin-rafii' => ['الرافعی فی التدوین', 'التدوین فی أخبار قزوین'], 'fawat-wafayat' => ['فوات الوفیات'],
  'shawahid-tanzil' => ['شواهد التنزیل لقواعد التفضیل', 'شواهد التنزیل'], 'minhaj-sunna' => ['منهاج السنة'], 'kawakib-saira' => ['الکواکب السائرة'],
  'ilal-mutanahiya' => ['العلل المتناهیة'], 'ajaib-athar' => ['عجائب الآثار'], 'ansab-samani' => ['أنساب السمعانی', 'السمعانی فی الأنساب'],
  'usd-ghaba' => ['أسد الغابة'], 'hilyat-awliya' => ['حلیة الأولیاء'], 'fihris-faharis' => ['فهرس الفهارس و الأثبات', 'فهرس الفهارس'],
  'kamil-ibn-adi' => ['ابن عدی فی الکامل'], 'tabaqat-qurra' => ['طبقات القراء'], 'tabaqat-shafiiyya-asnawi' => ['طبقات الشافعیة للأسنوی', 'طبقات الشافعیة للإسنوی'],
  'tabaqat-hanabila' => ['طبقات الحنابلة'], 'wafa-wafa' => ['وفاء الوفاء'], 'marifa-tarikh' => ['المعرفة و التاریخ'],
  'duafa-uqayli' => ['الضعفاء الکبیر'], 'mushkil-athar' => ['مشکل الآثار'], 'mudih-awham' => ['موضح أوهام الجمع و التفریق'],
];

$made = $similar = 0;
foreach ($books as $code => [$title, $short, $compiler, $kind, $volumes]) {
  if (App\Models\Source::where('code', $code)->exists()) {
    continue;
  }
  if ($like = App\Sources\SourceRegistrar::similar($title)) {
    echo "$code: like registered " . implode(', ', App\Models\Source::whereIn('id', $like)->pluck('code')->all()) . ", left\n";
    $similar++;
    continue;
  }
  DB::transaction(fn () => App\Sources\SourceRegistrar::create(['code' => $code, 'kind' => $kind, 'title' => $title, 'short_name' => $short,
    'compiler' => $compiler, 'volumes' => $volumes, 'unit' => 'صفحه'], metadata: ['made_by' => 'citation_forms_ahl_al_bayt_step14_525', 'images' => false]));
  $made++;
}
$ids = DB::table('sources')->whereIn('code', array_merge(['ahl-al-bayt'], array_keys($names)))->pluck('id', 'code');
$count = DB::table('sources')->whereIn('code', array_keys($names))->pluck('volumes_count', 'code');
$forms = 0;
foreach ($names as $code => $list) {
  if (! isset($ids[$code])) {
    echo "$code: not registered, left out\n";
    continue;
  }
  $options = ['volumes' => $code === 'catalogue-459301b5ba0f' ? 17 : max(1, (int) $count[$code]), 'pairs_after_name' => true, 'volume_first' => true]
    // step 14.514's rule: volumes 1-7 of the University's catalogue are the Meshkat catalogue's
    + ($code === 'catalogue-459301b5ba0f' ? ['volumes_in' => ['source' => 'catalogue-e745d8f70fe2', 'to' => 7]] : []);
  App\Models\SourceCitationForm::updateOrCreate(
    ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids['ahl-al-bayt'], 'context' => 'page_text'],
    ['names' => $list, 'regex' => null, 'options' => $options, 'notes' => 'جلد پیش از صفحه، «… ١ / ٣٨» (گام ۱۴.۵۲۵)']);
  $forms++;
}
App\Sources\CitationForms::forget();
echo "$made sources made, $similar left as like another; $forms forms; ", DB::table('source_citation_forms')->count(), " in all\n";
