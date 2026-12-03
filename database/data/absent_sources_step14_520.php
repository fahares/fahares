<?php
// step 14.520: the books four sources' page texts cite most that the site has no page of (stage 2 of
// docs/plans/page-text-linking-all-sources.md): a registry row for each one not yet registered (SourceRegistrar, with
// its volumes, as the panel's «منبع تازه» makes one), and a citation form of each citing source for its names. Their
// citations are then read (plain) and not linked, until the book's pages come; then they link by themselves. The
// printing each source cites is not known: when a book is added, the sources citing it are checked by the name of the
// citing entry on the cited page (step 14.517) before its links go out (docs/SOURCE_PROTOCOL.md, step 5).
// The order of volume and page, measured on the local production copy as how often the first number is the smaller:
//   کحاله and زرکلی «شذرات الذهب 3: 86» volume first (96-100%), «/» page first; طبقات الفقهاء «1-63» volume first
//   (93-100%), «/» page first; روضات «بغية الوعاة 491:1» page first (93-100%). The reading rule pairs_after_name reads
//   all of them: a dash puts the volume first, and of «A:B» or «A/B» the number within the book's volumes is the volume.
// Run with «php artisan tinker database/data/absent_sources_step14_520.php < /dev/null»; run again, it changes nothing.
// Undone by deleting the forms whose notes name step 14.520 and the sources made by it (metadata made_by).
$books = [
  // code => [title, short name, compiler, kind, volumes]
  'wafayat' => ['وفیات الأعیان', 'وفیات الأعیان', 'ابن خلکان', 'biographical', 8],
  'nujum-zahira' => ['النجوم الزاهرة فی ملوک مصر و القاهرة', 'النجوم الزاهرة', 'ابن تغری بردی', 'other', 16],
  'tarikh-baghdad' => ['تاریخ بغداد', 'تاریخ بغداد', 'الخطیب البغدادی', 'biographical', 14],
  'daw-lami' => ['الضوء اللامع لأهل القرن التاسع', 'الضوء اللامع', 'شمس الدین السخاوی', 'biographical', 12],
  'bughya' => ['بغیة الوعاة فی طبقات اللغویین و النحاة', 'بغیة الوعاة', 'جلال الدین السیوطی', 'biographical', 2],
  'mirat-jinan' => ['مرآة الجنان و عبرة الیقظان', 'مرآة الجنان', 'عبدالله بن اسعد الیافعی', 'other', 4],
  'durar-kamina' => ['الدرر الکامنة فی أعیان المائة الثامنة', 'الدرر الکامنة', 'ابن حجر العسقلانی', 'biographical', 6],
  'ibar' => ['العبر فی خبر من غبر', 'العبر', 'شمس الدین الذهبی', 'other', 5],
  'tahdhib-tahdhib' => ['تهذیب التهذیب', 'تهذیب التهذیب', 'ابن حجر العسقلانی', 'biographical', 12],
  'kuna-alqab' => ['الکنى و الألقاب', 'الکنى و الألقاب', 'شیخ عباس قمی', 'biographical', 3],
  'mujam-udaba' => ['معجم الأدباء', 'معجم الأدباء', 'یاقوت حموی', 'biographical', 20],
  'tabaqat-shafiiyya' => ['طبقات الشافعیة الکبرى', 'طبقات الشافعیة', 'تاج الدین السبکی', 'biographical', 10],
  'mujam-rijal-hadith' => ['معجم رجال الحدیث', 'معجم رجال الحدیث', 'سید ابوالقاسم خویی', 'biographical', 24],
  'tanqih-maqal' => ['تنقیح المقال فی علم الرجال', 'تنقیح المقال', 'عبدالله مامقانی', 'biographical', 3],
  'jami-ruwat' => ['جامع الرواة', 'جامع الرواة', 'محمد بن علی اردبیلی', 'biographical', 2],
  'qamus-rijal' => ['قاموس الرجال', 'قاموس الرجال', 'محمدتقی شوشتری', 'biographical', 12],
];
// the names each citing source writes them with
$names = [
  'shadharat' => ['شذرات الذهب'], 'siyar' => ['سیر أعلام النبلاء', 'سیر النبلاء'], 'wafi' => ['الوافی بالوفیات', 'الوافی'],
  'wafayat' => ['وفیات الأعیان'], 'nujum-zahira' => ['النجوم الزاهرة'], 'tarikh-baghdad' => ['تاریخ بغداد'], 'daw-lami' => ['الضوء اللامع'],
  'bughya' => ['بغیة الوعاة'], 'mirat-jinan' => ['مرآة الجنان'], 'durar-kamina' => ['الدرر الکامنة'], 'ibar' => ['العبر'],
  'tahdhib-tahdhib' => ['تهذیب التهذیب'], 'kuna-alqab' => ['الکنى و الألقاب', 'الکنی و الالقاب'], 'mujam-udaba' => ['معجم الأدباء'],
  'tabaqat-shafiiyya' => ['طبقات الشافعیة الکبرى', 'طبقات الشافعیة'], 'mujam-rijal-hadith' => ['معجم رجال الحدیث'],
  'tanqih-maqal' => ['تنقیح المقال'], 'jami-ruwat' => ['جامع الرواة'], 'qamus-rijal' => ['قاموس الرجال'],
];
// which books each citing source cites often enough (30 or more) for a form
$citing = [
  'kahhala' => ['shadharat', 'wafi', 'siyar', 'mirat-jinan', 'mujam-udaba', 'daw-lami', 'nujum-zahira', 'durar-kamina', 'tabaqat-shafiiyya',
    'wafayat', 'tarikh-baghdad', 'tanqih-maqal', 'tahdhib-tahdhib'],
  'zirikli' => ['nujum-zahira', 'shadharat', 'wafayat', 'tarikh-baghdad', 'durar-kamina', 'daw-lami', 'tahdhib-tahdhib', 'wafi', 'mirat-jinan',
    'ibar', 'tabaqat-shafiiyya', 'mujam-udaba'],
  'fuqaha' => ['mujam-rijal-hadith', 'siyar', 'shadharat', 'tanqih-maqal', 'jami-ruwat', 'wafi', 'qamus-rijal', 'ibar', 'tahdhib-tahdhib',
    'nujum-zahira', 'mirat-jinan', 'tarikh-baghdad', 'wafayat', 'daw-lami', 'durar-kamina', 'bughya', 'kuna-alqab', 'mujam-udaba'],
  'rawdat' => ['bughya', 'wafayat', 'shadharat', 'kuna-alqab', 'mujam-udaba', 'mirat-jinan', 'nujum-zahira', 'ibar', 'tarikh-baghdad',
    'tanqih-maqal', 'jami-ruwat', 'wafi', 'tabaqat-shafiiyya', 'tahdhib-tahdhib'],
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
    'compiler' => $compiler, 'volumes' => $volumes, 'unit' => 'صفحه'], metadata: ['made_by' => 'absent_sources_step14_520', 'images' => false]));
  $made++;
}
$ids = DB::table('sources')->whereIn('code', array_merge(array_keys($citing), array_keys($names)))->pluck('id', 'code');
$count = DB::table('sources')->whereIn('code', array_keys($names))->pluck('volumes_count', 'code');
$forms = 0;
foreach ($citing as $from => $cited) {
  foreach ($cited as $code) {
    if (! isset($ids[$code])) {
      continue;
    }
    App\Models\SourceCitationForm::updateOrCreate(
      ['cited_source_id' => $ids[$code], 'citing_source_id' => $ids[$from], 'context' => 'page_text'],
      ['names' => $names[$code], 'regex' => null, 'options' => ['volumes' => max(1, (int) $count[$code]), 'pairs_after_name' => true],
       'notes' => 'منبعی که سایت صفحه‌ای از آن ندارد: ارجاع خوانده می‌شود و تا آمدن منبع پیوند نمی‌گیرد؛ چاپ ارجاع‌شده ناشناخته (گام ۱۴.۵۲۰)']);
    $forms++;
  }
}
App\Sources\CitationForms::forget();
echo "$made sources made, $similar left as like another; $forms forms; ", DB::table('source_citation_forms')->count(), " in all\n";
