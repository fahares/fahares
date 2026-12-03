<?php
// step 14.524: more books the page texts cite often that the site has no page of (stage 2 of
// docs/plans/page-text-linking-all-sources.md), handed over by the Ahl al-Bayt session (step 14.515): a registry row for
// each one not yet registered (SourceRegistrar, as step 14.520), and a citation form of the citing sources for them.
// Their citations are then read (plain) and not linked until the book's pages come; the printing they cite is not
// known (docs/SOURCE_PROTOCOL.md, step 5: checked by the citing entry's name on the cited page when a book comes).
//   أهل البيت في المكتبة العربية (ahl-al-bayt) writes volume / page, «البداية والنهاية ١٢ / ٣٣٢»: volume_first, as its
//     own forms (step 14.515). Counts of the coverage report: البداية والنهاية 22 and «ابن كثير في تاريخه» 11, المنتظم 16,
//     مجمع الزوائد 12, نزهة الخواطر 11, لسان الميزان 17, تذكرة الحفّاظ 10, شرح نهج البلاغة 10, سلك الدرر 9, خلاصة
//     الأثر 8, مناقب آل أبي طالب 8, تهذيب الكمال 8, ميزان الاعتدال 7, إنباه الرواة 7, ذيل طبقات الحنابلة 7, التاريخ
//     الكبير 7, المستدرك على الصحيحين 6, كنز العمّال 6; and of books registered before: الضوء اللامع 6.
//   طبقات الفقهاء (fuqaha) writes volume-page with a dash, «البداية و النهاية 8-107» (step 14.520's measure): البداية
//     والنهاية 583, تهذيب الكمال 508, التأريخ الكبير 446, مجمع الرجال 648, رجال النجاشي 638, الجرح و التعديل 532,
//     بهجة الآمال 534, تقريب التهذيب 486, رياض العلماء 513, أمل الآمل 405.
//     And after a first run: الكامل في التأريخ 361, الطبقات الكبرى لابن سعد 351, طبقات الشافعية لابن قاضي شهبة 339, وسائل
//     الشيعة 336, رجال الفكر و الأدب 467 («349/1», page/volume), طبقات الشافعية الكبرى للسبكي 362 (a row of step 14.520).
//   روضات الجنات (rawdat) writes page:volume, «البداية و النهاية 299:1»: 98; أمل الآمل 161, إنباه الرواة 74, لسان الميزان 50.
// Left out: «بروكلمن» and «تاريخ التراث العربي» (translations and printings of their own), «ابن كثير» alone (his
// tafsir too), and «ذكرت في فهرسها», a library's catalogue named before it (to be read with that library).
// Run with «php artisan tinker database/data/absent_sources_step14_524.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.524 and the sources made by it (metadata made_by).
$books = [
  // code => [title, short name, compiler, kind, volumes]
  'bidaya' => ['البدایة و النهایة', 'البدایة و النهایة', 'ابن کثیر', 'other', 14],
  'muntazam' => ['المنتظم فی تاریخ الملوک و الأمم', 'المنتظم', 'ابن الجوزی', 'other', 19],
  'lisan-mizan' => ['لسان المیزان', 'لسان المیزان', 'ابن حجر العسقلانی', 'biographical', 10],
  'tadhkirat-huffaz' => ['تذکرة الحفاظ', 'تذکرة الحفاظ', 'شمس الدین الذهبی', 'biographical', 4],
  'majma-zawaid' => ['مجمع الزوائد و منبع الفوائد', 'مجمع الزوائد', 'نورالدین الهیثمی', 'other', 10],
  'nuzhat-khawatir' => ['نزهة الخواطر', 'نزهة الخواطر', 'عبدالحی الحسنی', 'biographical', 8],
  'tahdhib-kamal' => ['تهذیب الکمال فی أسماء الرجال', 'تهذیب الکمال', 'جمال الدین المزی', 'biographical', 35],
  'khulasat-athar' => ['خلاصة الأثر فی أعیان القرن الحادی عشر', 'خلاصة الأثر', 'محمد امین المحبی', 'biographical', 4],
  'silk-durar' => ['سلک الدرر فی أعیان القرن الثانی عشر', 'سلک الدرر', 'محمد خلیل المرادی', 'biographical', 4],
  'manaqib-shahrashub' => ['مناقب آل أبی طالب', 'مناقب آل أبی طالب', 'ابن شهرآشوب', 'other', 4],
  'sharh-nahj-hadid' => ['شرح نهج البلاغة (ابن أبی الحدید)', 'شرح نهج البلاغة', 'ابن أبی الحدید', 'other', 20],
  'mizan-itidal' => ['میزان الاعتدال فی نقد الرجال', 'میزان الاعتدال', 'شمس الدین الذهبی', 'biographical', 4],
  'inbah-ruwat' => ['إنباه الرواة علی أنباه النحاة', 'إنباه الرواة', 'جمال الدین القفطی', 'biographical', 4],
  'dhayl-hanabila' => ['ذیل طبقات الحنابلة', 'ذیل طبقات الحنابلة', 'ابن رجب', 'biographical', 5],
  'tarikh-kabir' => ['التاریخ الکبیر (البخاری)', 'التاریخ الکبیر', 'محمد بن اسماعیل البخاری', 'biographical', 9],
  'mustadrak-hakim' => ['المستدرک علی الصحیحین', 'المستدرک علی الصحیحین', 'الحاکم النیسابوری', 'other', 4],
  'kanz-ummal' => ['کنز العمال', 'کنز العمال', 'المتقی الهندی', 'other', 18],
  'majma-rijal' => ['مجمع الرجال', 'مجمع الرجال', 'عنایة الله قهپائی', 'biographical', 7],
  'rijal-najashi' => ['رجال النجاشی', 'رجال النجاشی', 'احمد بن علی النجاشی', 'biographical', 2],
  'jarh-tadil' => ['الجرح و التعدیل', 'الجرح و التعدیل', 'ابن أبی حاتم الرازی', 'biographical', 9],
  'bahjat-amal' => ['بهجة الآمال فی شرح زبدة المقال', 'بهجة الآمال', 'علی علیاری تبریزی', 'biographical', 7],
  'taqrib-tahdhib' => ['تقریب التهذیب', 'تقریب التهذیب', 'ابن حجر العسقلانی', 'biographical', 2],
  'kamil-athir' => ['الکامل فی التاریخ', 'الکامل فی التاریخ', 'ابن الأثیر', 'other', 13],
  'tabaqat-ibn-saad' => ['الطبقات الکبرى (ابن سعد)', 'الطبقات الکبرى', 'محمد بن سعد', 'biographical', 9],
  'tabaqat-shafiiyya-shuhba' => ['طبقات الشافعیة (ابن قاضی شهبة)', 'طبقات الشافعیة لابن قاضی شهبة', 'ابن قاضی شهبة', 'biographical', 4],
  'wasail' => ['وسائل الشیعة', 'وسائل الشیعة', 'شیخ حر عاملی', 'other', 30],
  'rijal-fikr' => ['رجال الفکر و الأدب فی النجف', 'رجال الفکر و الأدب', 'محمدهادی امینی', 'biographical', 4],
];
$names = [
  'bidaya' => ['البدایة و النهایة', 'ابن کثیر فی تاریخه'], 'muntazam' => ['المنتظم'], 'lisan-mizan' => ['لسان المیزان'],
  'tadhkirat-huffaz' => ['تذکرة الحفاظ'], 'majma-zawaid' => ['مجمع الزوائد'], 'nuzhat-khawatir' => ['نزهة الخواطر'],
  'tahdhib-kamal' => ['تهذیب الکمال'], 'khulasat-athar' => ['خلاصة الأثر'], 'silk-durar' => ['سلک الدرر'],
  'manaqib-shahrashub' => ['مناقب آل أبی طالب'], 'sharh-nahj-hadid' => ['شرح نهج البلاغة'], 'mizan-itidal' => ['میزان الاعتدال'],
  'inbah-ruwat' => ['إنباه الرواة'], 'dhayl-hanabila' => ['ذیل طبقات الحنابلة'], 'tarikh-kabir' => ['التاریخ الکبیر', 'التأریخ الکبیر'],
  'mustadrak-hakim' => ['المستدرک علی الصحیحین'], 'kanz-ummal' => ['کنز العمال'], 'majma-rijal' => ['مجمع الرجال'],
  'rijal-najashi' => ['رجال النجاشی'], 'jarh-tadil' => ['الجرح و التعدیل'], 'bahjat-amal' => ['بهجة الآمال'],
  'taqrib-tahdhib' => ['تقریب التهذیب'], 'riyad' => ['ریاض العلماء'], 'amal' => ['أمل الآمل', 'امل الامل'], 'daw-lami' => ['الضوء اللامع'],
  'kamil-athir' => ['الکامل فی التأریخ', 'الکامل فی التاریخ'], 'tabaqat-ibn-saad' => ['الطبقات الکبرى لابن سعد'],
  'tabaqat-shafiiyya-shuhba' => ['طبقات الشافعیة لابن قاضی شهبة'], 'wasail' => ['وسائل الشیعة'], 'rijal-fikr' => ['رجال الفکر و الأدب'],
  'tabaqat-shafiiyya' => ['طبقات الشافعیة الکبرى للسبکی', 'طبقات الشافعیة الکبرى'],
];
$citing = [
  'ahl-al-bayt' => ['volume_first', ['bidaya', 'muntazam', 'lisan-mizan', 'tadhkirat-huffaz', 'majma-zawaid', 'nuzhat-khawatir', 'tahdhib-kamal',
    'khulasat-athar', 'silk-durar', 'manaqib-shahrashub', 'sharh-nahj-hadid', 'mizan-itidal', 'inbah-ruwat', 'dhayl-hanabila', 'tarikh-kabir',
    'mustadrak-hakim', 'kanz-ummal', 'daw-lami']],
  'fuqaha' => ['pairs', ['bidaya', 'tahdhib-kamal', 'tarikh-kabir', 'majma-rijal', 'rijal-najashi', 'jarh-tadil', 'bahjat-amal', 'taqrib-tahdhib',
    'riyad', 'amal', 'kamil-athir', 'tabaqat-ibn-saad', 'tabaqat-shafiiyya-shuhba', 'wasail', 'rijal-fikr', 'tabaqat-shafiiyya']],
  'rawdat' => ['pairs', ['bidaya', 'amal', 'inbah-ruwat', 'lisan-mizan']],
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
    'compiler' => $compiler, 'volumes' => $volumes, 'unit' => 'صفحه'], metadata: ['made_by' => 'absent_sources_step14_524', 'images' => false]));
  $made++;
}
$ids = DB::table('sources')->whereIn('code', array_merge(array_keys($citing), array_keys($names)))->pluck('id', 'code');
$count = DB::table('sources')->whereIn('code', array_keys($names))->pluck('volumes_count', 'code');
$forms = 0;
foreach ($citing as $from => [$order, $cited]) {
  foreach ($cited as $code) {
    if (! isset($ids[$code], $ids[$from])) {
      echo "$from → $code: not registered, left out\n";
      continue;
    }
    // ahl-al-bayt: volume / page only; fuqaha's «8-107» and rawdat's «299:1» as step 14.520 reads them
    $options = ['volumes' => max(1, (int) $count[$code]), 'pairs_after_name' => true] + ($order === 'volume_first' ? ['volume_first' => true] : []);
    App\Models\SourceCitationForm::updateOrCreate(
      ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids[$from], 'context' => 'page_text'],
      ['names' => $names[$code], 'regex' => null, 'options' => $options,
       'notes' => 'منبعی که سایت صفحه‌ای از آن ندارد: ارجاع خوانده می‌شود و تا آمدن منبع پیوند نمی‌گیرد؛ چاپ ارجاع‌شده ناشناخته (گام ۱۴.۵۲۴)']);
    $forms++;
  }
}
App\Sources\CitationForms::forget();
echo "$made sources made, $similar left as like another; $forms forms; ", DB::table('source_citation_forms')->count(), " in all\n";
