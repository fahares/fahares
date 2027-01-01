<?php

return [
    /*
     * The links sources:link-page-refs makes in a source's page texts (step 13.155, plan docs/plans/page-text-links.md),
     * by the source's code. A source added later uses the same code by giving its own forms here.
     *
     * - copies: a shelfmark right after a mark already linked to a library («(سپهسالار: 404)», «(المجلس 1012)»,
     *   «(إلهيات: 799 د)») links the copy, when the library has one copy of that number whose work is the entry's.
     *   - marks: the Noor kinds whose library links are followed.
     *   - skip_words: words after the number that are the sentence's, not a collection's mark («كتابته»، «و»).
     * - references: a reference to a volume and page of the source itself links the entry it names there, or the page.
     *   - forms: regexes, each with the named groups volume and page. Which of «(161:7)» is the volume is decided as
     *     config('bibliography.sources') decides it for a citation of the source: the order that fits its volumes.
     *   - cues: a regex the words right before a reference must end with, telling it is to the source itself and not to
     *     another book («مر في»، «يأتي في»، «راجع ذ»); a reference right after another one («(199:3) و (311:5)») needs none.
     *   - title_before / title_after: regexes whose group title is the entry's title, the words before the reference
     *     ending with the first, those after it starting with the second («مر بعنوان الدرة النظمية (175:19)»).
     *   - bibliography: the source's key in config('bibliography.sources'), which gives its volumes and pages.
     *   - source: the code of the source referred to, when it is not the page's own (step 14.103); a form may then have
     *     the group number, the entry's number in the volume («ذ 4 رقم 483»), and the cues and titles may be left out.
     *   - order: «fit» reads first and second in the one order that is a page of the source, both orders only with a number.
     *   - chain_forms: forms read only right after another reference, joined by «و» or «،»; the group bare is another
     *     entry number of that reference's volume when it had one, else a page of it.
     * - holdings: a line naming a copy in a library by its catalogue's page and volume or by its number («دانشگاه
     *   2705/12 ش (1) 3701», step 14.34, App\Support\PageLinks\Holdings) links the copy of the entry's work that has them.
     *   - libraries: the forms the source prints => the site's libraries they may be (city, name); a form of two
     *     («الهیات» of Tehran or of Mashhad) is told apart by the copies of the work.
     */
    'dharia' => [
        'headings' => ['author' => 'arabic'], // step 14.982
        'copies' => [
            'marks' => ['OB'],
            'skip_words' => ['و', 'في', 'فی', 'من', 'ضمن', 'كما', 'بخط', 'نسخة', 'ناقص', 'كلها', 'كتابته', 'كتابتها', 'تاريخ',
                'بعنوان', 'أوله', 'ذكر', 'إلى', 'الى', 'عليه', 'المجموعة', 'مع', 'أيضا', 'كتب', 'بتاريخ', 'سنة', 'رأيته', 'عند', 'هو'],
        ],
        'references' => [
            'bibliography' => 'dharia',
            'forms' => [
                '\(\s*(?<first>\d{1,4})\s*:\s*(?<second>\d{1,4})\s*\)',
                '\(\s*ج\s*(?<volume>\d{1,2})\s*[-–،,]?\s*ص\s*(?<page>\d{1,4})\s*\)',
                '(?<![\d(:\/])(?<first>\d{1,4})\s*:\s*(?<second>\d{1,2})(?![\d:\/)])',
                '(?<![(\p{L}])ج\s*(?<volume>\d{1,2})\s*[-–،,]?\s*ص\s*(?<page>\d{1,4})',
                // the later volumes' «ذ 18: 388», volume first
                '(?<=ذ )(?<first>\d{1,2})\s*:\s*(?<second>\d{3,4})(?![\d:\/])',
            ],
            // «مر في»، «يأتي بعنوان … في»، «ذكرناه في»، «راجع ذ»: the cue, then at most a few words of the sentence
            'cues' => '(?:(?<!\p{L})(?:مر|مرّ|يأتي|سيأتي|تأتي|ستأتي|ذكرناه|ذكرناها|ذكرنا|قدمنا|تقدم|ذ)(?!\p{L})'
                . '(?:\s*[:،]?\s*(?:ذكره|ذكرها|ذكرهما|ذكر|له|لها|في|أيضا|آنفا|كما|بعنوان\s+[^().\d\n؛]{1,60}?))*'
                . '|(?<!\p{L})راجع\s*:?\s*(?:ذ\s+)?[^().\d\n؛]{0,60}?)\s*(?:في)?\s*:?\s*\(?\s*$',
            'title_before' => '(?:بعنوان|راجع\s*:?)\s+(?<title>[^().\d؛\n]{2,60}?)\s*(?:في)?\s*$',
            'title_after' => '^\s*\)?\s*،?\s*(?:و\s*)?بعنوان\s+(?<title>[^().\d؛،\n]{2,60}?)\s*(?:[.،؛(]|\sو\s*(?:في|\()|\sكما|\sيأتي|\sمر|$)',
        ],
        // «في مكتبة المجلس كما في فهرسها ج 3 ص 7», «(OBالمجلس) كما في WBفهرسها 692:3», «OBمكتبة (سپهسالار) كما في
        // WBفهرسها (ج 2 - ص 25)» (step 14.580): the catalogue of the library named last before «فهرسها», read as al-Dhari'a's
        // citation forms of the Majlis and Sepahsalar catalogues read their names (citation_forms_dharia_step14_580.php).
        // The patterns are in the reader's spelling (ی، ک، ه for ة، ا for آ/أ/إ); no letter of the Arabic script may come
        // before a library, though a Latin mark may («OBمكتبة»، «WBفهرسها»). Any other library, and any other name in
        // parentheses, maps to '' and reads nothing; the old Sepahsalar school is not the one the site has the catalogue of.
        'contextual' => [
            'names' => '(?:[A-Z]{2})?(?:فهرسها|فهرسهما)',
            'window' => 250,
            'libraries' => [
                '\\(\\s*(?:مکتبه\\s+)?المجلس(?![\\p{L}\\p{M}])|(?<![\\x{0600}-\\x{06FF}])(?:مکتبه|خزانه)\\s+(?:مجلس\\s+الشوری\\s+|مجلس\\s+)?المجلس|(?<![\\x{0600}-\\x{06FF}])مکتبه\\s+مجلس\\s+الشوری|(?<![\\x{0600}-\\x{06FF}])بالمجلس(?![\\p{L}\\p{M}])' => 'المجلس',
                '(?:(?<![\\x{0600}-\\x{06FF}])(?:(?:مکتبه|خزانه)\\s+)?(?:(?:ال)?مدرسه\\s+(?:العالیه\\s+)?)?\\(?\\s*)?(?<![\\x{0600}-\\x{06FF}])سپهسالار(?!\\s*\\)?\\s*(?:ال)?قدیم)' => 'سپهسالار',
                '(?<![\\x{0600}-\\x{06FF}])(?:المکتبه|مکتبه|خزانه|دار\\s+الکتب|کلیه|جامعه|المدرسه|مدرسه|معهد|المتحف|متحف|بریتش|عند)(?![\\p{L}\\p{M}])|\\((?=\\s*[\\x{0600}-\\x{06FF}]{2})(?!\\s*(?:مکتبه\\s+)?(?:المجلس|سپهسالار))' => '',
            ],
        ],
    ],
    'monzavi' => [
        // its entries' titles to their works, by the copies in them or the author named after (step 14.972)
        'headings' => 'entries',
        'holdings' => [
            // the forms Monzavi's holding lines print most of the libraries the site has; a city alone
            // («تهران»، «یزد») is a union catalogue of it, and the film catalogues («فیلم‌ها») are no library's copies
            'libraries' => [
                'دانشگاه' => [['تهران', 'دانشگاه']],
                'آستان قدس' => [['مشهد', 'رضوی']],
                'ملک' => [['تهران', 'ملک']],
                'مجلس' => [['تهران', 'مجلس']],
                'سنا' => [['تهران', 'مجلس سنا']],
                'مرعشی' => [['قم', 'مرعشی']], 'اشکوری' => [['قم', 'مرعشی']],
                'مرعشی - اشکوری' => [['قم', 'مرعشی']], 'اشکوری - مرعشی' => [['قم', 'مرعشی']],
                'ملی' => [['تهران', 'ملی']], 'ملّی' => [['تهران', 'ملی']],
                'سپهسالار' => [['تهران', 'سپهسالار']],
                'الهیات' => [['تهران', 'الهیات'], ['مشهد', 'الهیات']],
                'الهیات تهران' => [['تهران', 'الهیات']], 'الهیات مشهد' => [['مشهد', 'الهیات']],
                'ادبیات' => [['تهران', 'ادبیات'], ['مشهد', 'ادبیات']], 'ادبیات تهران' => [['تهران', 'ادبیات']],
                'دایرة‌المعارف' => [['تهران', 'دائرة المعارف']], 'دایرة المعارف' => [['تهران', 'دائرة المعارف']],
                'گلپایگانی' => [['قم', 'گلپایگانی']],
                'گوهرشاد' => [['مشهد', 'گوهرشاد']],
                'فیضیه' => [['قم', 'فیضیه']],
                'سلطنتی' => [['تهران', 'سلطنتی']],
                'نوربخش' => [['تهران', 'نوربخش']],
                'فاضل' => [['خوانسار', 'فاضل']],
                'شاهچراغ' => [['شیراز', 'شاهچراغ']],
                'مینوی' => [['تهران', 'مینوی']],
                'مفتاح' => [['تهران', 'مفتاح']],
                'وزیری' => [['یزد', 'وزیری']],
                'نمازی' => [['خوی', 'نمازی']],
                'مروی' => [['تهران', 'مروی']],
                'حقوق' => [['تهران', 'حقوق']],
            ],
        ],
    ],
    // Monzavi's copy lines (step 14.962): «21296ـ تهران ، ملی ۲۹۰/۸ ف : نستعلیق … [ف. ملی۱: ۲۸۴] .», read by
    // App\Support\PageLinks\NumberedLines and linked to the copy as Dena's are (UnionLineResolver). The book's name of a
    // library => the site's city and name, and how its number is read (NumberedLines::in)
    'monzavi-nuskhe' => [
        'headings' => 'entries', // step 14.972
        'holdings' => [
            'reader' => 'numbered_lines',
            'libraries' => [
                'مجلس' => ['تهران', 'مجلس'], 'دانشگاه' => ['تهران', 'دانشگاه'], 'ملک' => ['تهران', 'ملک'], 'رضوی' => ['مشهد', 'رضوی', 'general'],
                'سپهسالار' => ['تهران', 'سپهسالار'], 'سنا' => ['تهران', 'مجلس سنا'], 'تهران، سنا' => ['تهران', 'مجلس سنا'],
                'ملی' => ['تهران', 'ملی', 'dash'], 'تهران، ملی' => ['تهران', 'ملی', 'dash'], 'الهیات' => ['تهران', 'الهیات'],
                'ادبیات' => ['تهران', 'ادبیات', 'dash'], 'تهران، ادبیات' => ['تهران', 'ادبیات', 'dash'],
                'حقوق' => ['تهران', 'حقوق', 'dash'], 'تهران، حقوق' => ['تهران', 'حقوق', 'dash'],
                'پزشکی' => ['تهران', 'علوم پزشکی'], 'تهران، پزشکی' => ['تهران', 'علوم پزشکی'],
                'دهخدا' => ['تهران', 'لغت نامه دهخدا'], 'تهران، دهخدا' => ['تهران', 'لغت نامه دهخدا'],
                'اصغر مهدوی' => ['تهران', 'مهدوی'], 'تهران، اصغر مهدوی' => ['تهران', 'مهدوی'], 'تهران، سلطنتی' => ['تهران', 'سلطنتی'],
                'تهران، دکتر مفتاح' => ['تهران', 'مفتاح'], 'تهران، استاد مینوی' => ['تهران', 'مینوی'],
                'تهران، دانشسرایعالی، قریب' => ['تهران', 'دانش‌سرای عالی-کتابخانه میرزا عبدالعظیم خان قریب گرکانی'],
                'تهران، سعید نفیسی' => ['تهران', 'سعید نفیسی'], 'تهران، مهدی بیانی' => ['تهران', 'بیانی، مهدی (دکتر)'],
                'فرهاد معتمد' => ['تهران', 'فرهاد معتمد'], 'تهران، فرهاد معتمد' => ['تهران', 'فرهاد معتمد'],
                'ری، عبدالعظیم' => ['تهران', 'عبدالعظیم'], 'عبدالحسین بیات' => ['اراک', 'بیات، عبدالحسین'],
                'تبریز، ملی' => ['تبریز', 'ملی'], 'تبریز، ادبیات' => ['تبریز', 'ادبیات'], 'مشهد، الهیات' => ['مشهد', 'الهیات'],
                'مشهد، عبدالحمید مولوی' => ['مشهد', 'مولوی'], 'مشهد، عبدالمجید مولوی' => ['مشهد', 'مولوی'],
                'مشهد، کاظم مدیر شانه‌چی' => ['مشهد', 'مدیر شانه چی'], 'آقای کاظم مدیر شانه‌چی' => ['مشهد', 'مدیر شانه چی'],
                'مشهد، ادبیات' => ['مشهد', 'ادبیات'], 'مشهد، گوهرشاد' => ['مشهد', 'گوهرشاد'], 'مشهد، نواب' => ['مشهد', 'نواب'],
                'فاضلیه' => ['مشهد', 'مدرسه فاضلیه'], 'قم، فیضیه' => ['قم', 'فیضیه'], 'قم، سید شهاب‌الدین تبریزی' => ['قم', 'مرعشی'],
                'یزد، جامع کبیر' => ['یزد', 'جامع کبیر'], 'یزد، سریزدی' => ['یزد', 'سریزدی'], 'یزد، وزیری' => ['یزد', 'وزیری'],
                'شیراز، خانقاه احمدیه' => ['شیراز', 'خانقاه احمدیه'], 'شیراز، دکتر خاوری' => ['شیراز', 'خاوری (دکتر)'],
                'همدان، مدرسۀ غرب همدان' => ['همدان', 'مدرسه غرب'], 'همدان، مدرسۀ غرب' => ['همدان', 'مدرسه غرب'],
                'اصفهان، سید محمد علی روضاتی' => ['اصفهان', 'روضاتی، سید محمد علی'], 'اصفهان، عمومی' => ['اصفهان', 'عمومی اصفهان (فرهنگ سابق)'],
                'اصفهان، دانشگاه' => ['اصفهان', 'دانشگاه'], 'نجف، امیرالمؤمنین' => ['نجف', 'مکتبة الإمام أمیر المؤمنین العامة'],
                'فیضیه' => ['قم', 'فیضیه'], 'تهران، موزه' => ['تهران', 'موزه ملی'], 'اصفهان، فرهنگ' => ['اصفهان', 'عمومی اصفهان (فرهنگ سابق)'],
                'نجف، سید محسن حکیم' => ['نجف', 'مکتبة آیة الله الحکیم العامة'],
            ],
        ],
    ],
    // Dena's copy lines (step 14.548): «۶۵۹۹۷. (تهران - ملک ش: ۲۷۳۹) … [ف: ۱ - ۱۱۶]» under «• title /», read by
    // App\Support\PageLinks\UnionLines and linked to the copy by its library, number and catalogue page or title
    'dena' => [
        'holdings' => ['reader' => 'union_lines'],
        // its headings to their works, by the copies under them (step 14.969)
        'headings' => true,
        // its «[ف: ۱ - ۱۱۶]» (step 14.559): the catalogue of the library of the copy line it ends, as the option
        // line_library of Dena's citation forms names it (citation_forms_dena_libraries_step14_559.php); only right after «[»
        'contextual' => [
            'names' => 'ف',
            'after' => '\\[[\\s\\/]*',
            'window' => 1200,
            'line_libraries' => true,
            // the copy line is often on a line before the one «[ف: …]» ends
            'across_lines' => true,
        ],
    ],
    // Fankha's own page texts (step 14.595): the «[ف: ۱۲ - ۸۳]», «[نشریه: ۶ - ۶۹۴]» that end a copy's lines are, as Dena's,
    // pages of the catalogue of the library its line names, «۱۵. تهران؛ مفتاح؛ شماره نسخه: ۲۲/۸», by the option
    // line_library of Fankha's citation forms (citation_forms_fankha_lines_step14_595.php, a copy of Dena's). The line is in
    // the reader's spelling (ی، ک، ه for ة); a copy without a number, «تهران؛ ملی؛ شماره نسخه: عکسی بدون شماره», too.
    'fankha' => [
        'contextual' => [
            'names' => 'ف',
            'after' => '\\[[\\s\\/]*',
            'window' => 2000,
            'line_libraries' => true,
            'across_lines' => true,
            'line' => '(?:^|\\n)[^\\S\\n]*(?:[0-9۰-۹]+[^\\S\\n]*\\.[^\\S\\n]*)?([^؛\\n:]{2,30}?)[^\\S\\n]*؛[^\\S\\n]*([^؛\\n:]{2,80}?)[^\\S\\n]*؛[^\\S\\n]*شماره[^\\S\\n]*نسخه[^\\S\\n]*:',
            // a later copy's numbered line, or a new work («●»), whose library the line pattern did not read
            'next' => '\\n[^\\S\\n]*(?:[0-9۰-۹]+[^\\S\\n]*\\.[^\\S\\n]*[^؛\\n]{2,30}؛|●)',
        ],
    ],
    // the Hadith manuscripts' catalogue (step 14.721): its copy lines «4/12671. قم، مرعشی: 6665، … [فهرست مرعشی: 231/17]»,
    // read by App\Support\PageLinks\LibraryLines and linked to the copy as Dena's are (UnionLineResolver). The libraries:
    // the book's name => the site's name in the line's city, or [city, name] where the site has it in another city.
    'hadith-mss' => [
        'headings' => 'entries', // step 14.972
        'holdings' => [
            'reader' => 'library_lines',
            'libraries' => [
                'آستان قدس رضوی' => 'رضوی', 'مرعشی' => 'مرعشی', 'مجلس شورای اسلامی' => 'مجلس', 'مجلس سنا' => 'مجلس سنا',
                'دانشگاه تهران' => 'دانشگاه', 'گلپایگانی' => 'گلپایگانی', 'ملک' => 'ملک', 'ملی تهران' => 'ملی', 'وزیری' => 'وزیری',
                'مرکز احیاء میراث اسلامی' => 'مرکز احیاء', 'مسجد اعظم' => 'مسجد اعظم', 'سپهسالار' => 'سپهسالار',
                'مدرسۀ فیضیه' => 'فیضیه', 'مدرسه فیضیه' => 'فیضیه', 'گوهرشاد' => 'گوهرشاد', 'گوهر شاد' => 'گوهرشاد',
                'شیخ حیدر علی مؤید' => ['مشهد', 'شیخ علی حیدر'], 'آستان معصومیه (س)' => 'معصومیه',
                'مدرسۀ غرب' => 'مدرسه غرب', 'مدرسه غرب' => 'مدرسه غرب', 'دانشکدۀ الهیات' => 'الهیات', 'دانشکده الهیات' => 'الهیات',
                'طبسی حائری' => 'طبسی', 'مدرسۀ مروی' => 'مروی', 'مدرسه مروی' => 'مروی', 'مدرسۀ نواب' => 'نواب', 'مدرسه نواب' => 'نواب',
                'مدرسۀ نمازی' => 'نمازی', 'مدرسه نمازی' => 'نمازی', 'حسین مفتاح' => 'مفتاح', 'سلطنتی (کاخ گلستان)' => 'سلطنتی',
                'دکتر علی اصغر مهدوی' => 'مهدوی', 'ملی فارس' => 'ملی', 'فاضل خوانساری' => 'فاضل',
                'دانشکده ادبیات' => 'ادبیات', 'دانشکدۀ ادبیات' => 'ادبیات', 'ادبیات مشهد' => 'ادبیات',
                'دار الحدیث' => 'دارالحدیث', 'دارالحدیث' => 'دارالحدیث', 'امام جمعه زنجان' => 'امام جمعه', 'امام جمعۀ زنجان' => 'امام جمعه',
                'خانقاه نور بخش' => 'نوربخش', 'مدرسۀ حجتیه' => 'حجتیه', 'عمومی اصفهان' => 'عمومی اصفهان (فرهنگ سابق)',
                'عمومی. اصفهان' => 'عمومی اصفهان (فرهنگ سابق)', 'شاه چراغ' => 'شاهچراغ', 'مدرسۀ امام صادق علیه السلام' => 'امام صادق',
                'دانشگاه اصفهان' => 'دانشگاه', 'دانشکدۀ حقوق' => 'حقوق', 'دانشکده حقوق' => 'حقوق',
                'آستان عبد العظیم' => ['تهران', 'عبدالعظیم'], 'آستان عبدالعظیم' => ['تهران', 'عبدالعظیم'],
                'دائرة المعارف بزرگ اسلامی' => 'دائرة المعارف', 'مدرسۀ چهل ستون' => 'چهل ستون', 'خانقاه احمدیه' => 'خانقاه احمدیه',
                'کاظم مدیر شانه‌چی' => 'مدیر شانه چی', 'محمود فرهاد معتمد' => 'فرهاد معتمد', 'مدرسۀ باقریه' => 'مدرسه باقریه',
                'مدرسۀ آیة اللّٰه خویی' => 'مدرسه آیة الله خوئی', 'مینوی' => 'مینوی', 'مؤسسۀ لغتنامه دهخدا' => 'لغت نامه دهخدا',
                'مدرسۀ امام عصر (عج)' => 'امام عصر', 'مدرسۀ امام عصر علیه السلام' => 'امام عصر',
                // step 14.771: the site's names of more libraries the lines name otherwise
                'فرهنگ' => 'جمعیت نشر فرهنگ', 'رضا استادی' => 'استادی، رضا', 'مدرسۀ فاضلیه' => 'مدرسه فاضلیه', 'مدرسه فاضلیه' => 'مدرسه فاضلیه',
                'مدرسۀ سلطانی' => 'مدرسه سلطانی', 'مدرسه سلطانی' => 'مدرسه سلطانی', 'سید مرتضی نجومی' => 'نجومی', 'فیض مهدوی' => 'فیض مهدوی (کتابخانه)',
                'مدرسۀ سلیمان خان' => 'مدرسه سلیمانیه', 'مدرسه سلیمان خان' => 'مدرسه سلیمانیه', 'امامزاده هلال بن محمد' => ['آران کاشان', 'محمد هلال'],
                'عبد الحمید مولوی' => 'مولوی', 'عبدالحمید مولوی' => 'مولوی', 'مدرسۀ جعفریه' => 'مدرسه جعفریه', 'مدرسه جعفریه' => 'مدرسه جعفریه',
                'میر حسینا' => 'میر حسینا قزوینی', 'فحول قزوینی' => 'فحول قزوینی', 'عمومی مراغه' => 'کتابخانۀ عمومی مراغه',
                'مدرسۀ فتحعلی بیگ (صادقیه)' => 'صادقیه', 'مدرسه فتحعلی بیگ (صادقیه)' => 'صادقیه', 'حیدری' => 'حیدری',
                'مدرسۀ خیرات خان' => 'مدرسه خیرات خان', 'مدرسه خیرات خان' => 'مدرسه خیرات خان', 'سید محمد علی روضاتی' => 'روضاتی، سید محمد علی',
                'حسینیه قمر بنی هاشم' => 'قمر بنی هاشم', 'جواد مدرسی' => 'مدرسی', 'مدرسۀ میرزا جعفر' => 'مدرسه میرزا جعفر',
                'مدرسه میرزا جعفر' => 'مدرسه میرزا جعفر', 'تربیت' => 'تربیت', 'سید احمد زنجانی' => 'زنجانی (آیة الله)',
                'ثقة الإسلام تبریزی' => 'ثقة الاسلام', 'ثقة الاسلام تبریزی' => 'ثقة الاسلام', 'حسن محمود آبادی' => 'محمود آبادی، میرزا حسن',
                // step 14.972: names of volumes 7 to 12
                'ملی تبریز' => 'ملی', 'دکتر اصغر مهدوی' => 'مهدوی', 'مرکز مطالعات و تحقیقات اسلامی' => 'مرکز مطالعات', 'میرزا محمد کاظمینی' => 'کاظمینی',
                'مدرسه حجتیه' => 'حجتیه', 'سید محمد علی قاضی طباطبایی' => 'قاضی طباطبائی', 'سیّد محمّد علی قاضی طباطبایی' => 'قاضی طباطبائی',
                'مدرسه امام عصر (عج)' => 'امام عصر', 'مدرسه چهل ستون' => 'چهل ستون', 'مدرسه امام صادق علیه السلام' => 'امام صادق', 'مدرسه امام صادق (ع)' => 'امام صادق',
                'امام جمعه زنجان (سید عزالدین)' => 'امام جمعه', 'مرتضوی' => 'مرتضوی', 'حسن عاطفی' => 'عاطفی، حسن', 'جواد شریف' => 'ملا علی خوئی (شریف)',
                'مدرسه آیت الله بروجردی' => 'مدرسه آیة الله بروجردی', 'مدرسه عبد الرحیم خان (سریزدی)' => 'سریزدی', 'علامه محمد حسین طباطبایی' => 'علامة طباطبائی قم (مکتبه)',
                'دکتر علی اکبر فیاض' => 'فیاض', 'فرهنگ و هنر' => 'فرهنگ و هنر', 'خادم حسینی' => 'خادم حسینی', 'سازمان مدارک فرهنگی' => 'مدارک فرهنگی', 'اصغر زاده' => 'اصغر زاده',
                'عبد العظیم قریب گرکانی' => 'دانش‌سرای عالی-کتابخانه میرزا عبدالعظیم خان قریب گرکانی', 'خاندان میبدی (کرمانشاه)' => 'میبدی (خاندان)', 'خاندان میبدی (مشهد)' => 'میبدی',
                'اداره فرهنگ و ارشاد کاشان' => 'فرهنگ و ارشاد', 'موزه خوی' => 'گنجینه (موزه)', 'مفتی الشیعة' => 'مفتی الشیعه', 'جعفری کاشان' => 'جعفری',
                'سیّد احمد زنجانی' => 'زنجانی (آیة الله)', 'مؤسسه امام صادق (ع)' => 'امام صادق', 'جامع کبیر یزد' => 'جامع کبیر', 'مدرسۀ صادقیه' => 'مدرسه صادقیه', 'مدرسه آیة الله خویی' => 'مدرسه آیة الله خوئی',
                'مدرسه امیر المومنین (ع) بشرویه' => 'امیرالمؤمنین', 'سیّد محمّد علی روضاتی' => 'روضاتی، سید محمد علی', 'قاسم برنا' => 'برنا، قاسم', 'حبیب جواهری' => 'جواهری، حبیب',
                'مدرسه حبیبیه' => ['فردوس', 'مدرسه حبیبیه'], 'کاظم مدیر شانه چی' => 'مدیر شانه چی', 'آستان قدس' => 'رضوی', 'موزه ایران باستان' => 'موزه ملی', 'مدرسۀ رضویه' => 'مدرسه رضویه',
                'امامزاده هلال بن محمّد' => ['آران کاشان', 'محمد هلال'],
                'مدرسۀ علوی' => 'مدرسه علوی', 'مدرسه علوی' => 'مدرسه علوی', 'عمومی امام هادی علیه السلام' => 'امام هادی',
            ],
        ],
    ],
    // Mushar's Persian printed books (step 14.726): «(رجوع شود به) شمع و جمع», «رجوع شود به قران النیرین», «(رجوع شود به
    // داستان دوستان)» send to the book's own entry of that title (LinkPageRefsCommand::see)
    // the Malek library's catalogue (step 14.728): «(دانشگاه ۱/ ۴۵۷۶)», «(دانشگاه 3/3370)» a copy at the University of Tehran,
    // its number in either order; «دانشگاه ۱۹۵۱:۳» is a page of its catalogue (citation_forms_malek_step14_728.php)
    'catalogue-7ac531af190e' => [
        'holdings' => [
            'reader' => 'cited_shelfmarks', 'city' => 'تهران', 'library' => 'دانشگاه',
            'pattern' => '/(?<span>دانشگاه[^\S\n]*(?<a>[0-9۰-۹]{1,5})[^\S\n]*\/[^\S\n]*(?<b>[0-9۰-۹]{1,5}))(?![0-9۰-۹\/])/u',
        ],
    ],
    // the catalogue of Sheikh Ali Heidar Mo'ayyed's library (step 14.729): «يراجع النسخة رقم 554/1», «يراجع النسخة 1 /181» under an
    // item's line send to another copy of the same library
    'catalogue-b6b3ae39f183' => [
        'holdings' => [
            'reader' => 'cited_shelfmarks', 'city' => 'مشهد', 'library' => 'شیخ علی حیدر', 'heading' => 'previous_line',
            'pattern' => '/يراجع[^\S\n]+النسخة[^\S\n]+(?:رقم[^\S\n]+)?(?<span>(?<a>[0-9۰-۹٠-٩]{1,5})(?:[^\S\n]*\/[^\S\n]*(?<b>[0-9۰-۹٠-٩]{1,4}))?)(?![0-9۰-۹٠-٩\/])/u',
        ],
    ],
    // al-A'yan (step 14.730): «ياتي بعنوان الحسن بن أبي سعيد هاشم», «مر في ترجمة أحمد بن محمد ابن عمر»: the entry of that
    // name, the whole title or, for three words or more, the start of one title (LinkPageRefsCommand::see)
    'ayan' => [
        'references' => [
            'see' => [
                'pattern' => '/(?<![\p{L}\p{M}])(?:يأتي|ياتي|سيأتي|سياتي|تأتي|تاتي|ستأتي|ستاتي|تقدم|تقدمت|مر|مرت)[^\S\n]+(?:ذكره[^\S\n]+|ذكرها[^\S\n]+|ترجمته[^\S\n]+|ترجمتها[^\S\n]+)?(?:في[^\S\n]+ترجمة|بعنوان)[^\S\n]+(?<title>[^.،؛:\n()«»\[\]]{3,70}?)(?=[^\S\n]*(?:[.،؛:\n()«»\[\]]|$)|[^\S\n]+(?:ان|أن|و[^\S\n]*قال|في|من|و[^\S\n]*هو)(?![\p{L}\p{M}]))/u',
                'prefix_words' => 3,
                'within' => ['min_words' => 3, 'strict' => true, 'honours' => ['الشيخ', 'شيخ', 'السيد', 'سيد', 'المولى', 'مولى', 'ملا', 'الملا', 'ميرزا', 'الميرزا', 'الحاج', 'الامير', 'امير', 'القاضي', 'الحكيم', 'العلامة', 'العلامه', 'اقا', 'الاقا', 'السلطان', 'الشريف']],
            ],
        ],
    ],
    // Rayhanat al-Adab (step 14.733): «بعنوان خطیب خوارزمی نگارش دادیم», «… بعنوان حافظ ابرو خواهد آمد», «بعنوان رضی شاطبی مذکور شد»: the
    // entry of that name (its entries are by the name a man is known by), as al-A'yan's (LinkPageRefsCommand::see)
    'rayhana' => [
        'references' => [
            'see' => [
                'pattern' => '/(?<![\p{L}\p{M}])(?:ب|به[^\S\n]*)عنوان[^\S\n]+(?<title>[^.،؛:\n()«»\[\]\-]{2,60}?)[^\S\n]+(?:خواهد[^\S\n]+آمد|نگارش[^\S\n]+(?:دادیم|یافت|یافته|خواهیم)|مذکور[^\S\n]+(?:شد|گردید|است|میگردد|می‌گردد)|گذشت|ذکر[^\S\n]+(?:شد|کردیم|خواهد))/u',
                'prefix_words' => 3, 'min_words' => 1, 'subject_check' => false,
            ],
        ],
    ],
    // Rawdat al-Jannat (step 14.737): «سيجيء في ترجمة المولى ميرزا محمّد الأسترآبادي», «المتقدّم … في ترجمة أبي الحسين بن الراوندي»: the
    // entry whose long title holds that name
    'rawdat' => ['references' => ['see' => [
        'pattern' => '/(?<![\p{L}\p{M}])(?:سيجيء|سيجي|يجيء|سيأتي|سيأتى|سياتي|يأتي|يأتى|ياتي|تأتي|تأتى|سوف[^\S\n]+(?:تأتى|تأتي|يأتى|يأتي|يجيء)|المتقدم|المتقدّم|تقدم|تقدّم|مر|مرّ|سبق|ذكرنا[هه]?|ذكره|ذكرناه)(?![\p{L}\p{M}])[^\n.]{0,40}?(?:في|فى)[^\S\n]+(?:ترجمة|ترجمه|ذيل[^\S\n]+ترجمة)[^\S\n]+(?<title>[^.،؛:\n()«»\[\]\-!]{3,60}?)(?=[^\S\n]*(?:[.،؛:\n()«»\[\]\-!]|$)|[^\S\n]+(?:أن|ان|أنّه|انه|أنه|كان|إن|إنّ|و|ما|من|الّذي|الذي|المتقدّم|المتقدم|الآتي|الآتى|الاتي|فليراجع|فراجع|إن[^\S\n]+شاء)(?![\p{L}\p{M}]))/u',
        'subject_check' => false,
        'within' => ['min_words' => 2, 'honours' => ['شيخه', 'شيخنا', 'تلميذه', 'ولده', 'جده', 'جدّه', 'جدنا', 'جدّنا', 'سميه', 'سميّه', 'أخيه', 'اخيه', 'أبيه', 'ابيه', 'الشّيخ', 'السيّد', 'الشيخ', 'شيخ', 'السيد', 'سيد', 'المولى', 'مولى', 'مولانا', 'ميرزا', 'الامير', 'امير', 'الحكيم', 'القاضي', 'القاضى', 'الامام', 'الفاضل', 'العلامه', 'العلامة', 'الحاج', 'الاقا', 'اقا', 'السلطان', 'الملا', 'ملا']],
    ]]],
    'mushar-fa' => [
        'headings' => ['author' => 'persian'], // step 14.982
        'references' => [
            'see' => '/\(?[^\S\n]*رجوع[^\S\n]+شود[^\S\n]+به[^\S\n]*\)?[^\S\n]*(?<title>[^\n()]{2,80}?)[^\S\n]*(?=[.)]|\n|$)/u',
        ],
    ],
    // the Masjid-e A'zam catalogue's «به جلد 2 ص 304 رجوع شود», «به ج 1 ص 219 مراجعه شود», «به جلد 2 ص 286 همین فهرست
    // رجوع شود» (step 14.513): a volume and page of itself, between «به» and «رجوع/مراجعه»; bounded by its own volumes'
    // pages, as it has no entry in config('bibliography.sources')
    'masjid-azam-ostadi' => [
        'references' => [
            'forms' => [
                '(?<![\p{L}\p{M}])(?:ج|جلد)\s*(?<volume>\d{1,2})\s*[،,]?\s*ص\s*(?<page>\d{1,4})(?=\s*(?:همین\s*فهرست\s*)?(?:رجوع|مراجعه))',
            ],
            'cues' => '(?<![\p{L}\p{M}])به\s*$',
        ],
    ],
    // Ahl al-Bayt fi al-Maktaba al-Arabiyya's «نسخة … في مكتبة آية الله السيّد المرعشي … رقم ٤٦٣٨ ، ذكرت في فهرسها ١٢ /
    // ٢٠٦» (step 14.525): the catalogue of the library its copy's clause names, read by BibliographyLinks as if that
    // catalogue's name came before the numbers. The patterns are in the reader's spelling (ی، ک، ه for ة، ا for آ/أ/إ);
    // the names are those of ahl-al-bayt's citation forms (citation_forms_ahl_al_bayt_step14_525.php). A library the site
    // has no catalogue of maps to '' and reads nothing, so that an earlier library in the window is not taken for it.
    'ahl-al-bayt' => [
        'headings' => ['author' => 'arabic'], // step 14.982
        // its copies, «نسخة … في مكتبة آية الله السيّد المرعشي … رقم ٤٦٣٨ ، ذكرت في فهرسها ١٢ / ٢٠٦» (step 14.528): the
        // number links the copy of the entry's work in that library, which the catalogue page confirms (HoldingResolver)
        'holdings' => [
            'reader' => 'clauses',
            'clause' => '(?<![\p{L}\p{M}])(?:نسخه|نسخ|مخطوطه|مخطوطتان|(?:و\s*)?(?:ال)?اخری)(?![\p{L}\p{M}])',
            'patterns' => [
                'مکتبه\s+(?:ایه\s+الله\s+)?(?:السید\s+)?(?:شهاب\s+الدین\s+)?المرعشی' => 'مرعشی',
                'المکتبه\s+المرکزیه\s+(?:ل|ب|فی\s+)جامعه\s+طهران' => 'دانشگاه',
                'مکتبه\s+الامام\s+الرضا' => 'آستان قدس',
                'مکتبه\s+ملک' => 'ملک',
                '(?:مکتبه\s+)?المدرسه\s+الفیضیه' => 'فیضیه',
                'مکتبه\s+الوزیری' => 'وزیری',
                '(?:دار\s+الکتب|المکتبه)\s+الوطنیه\s+فی\s+طهران' => 'ملی',
                'مکتبه\s+المجلس(?:\s+فی\s+طهران)?' => 'مجلس',
                '(?:مکتبه\s+)?مدرسه\s+سپهسالار' => 'سپهسالار',
                'کلیه\s+(?:الالهیات|الهیات)\s+(?:و\s*المعارف\s+الاسلامیه\s+)?فی\s+مشهد' => 'الهیات مشهد',
            ],
            // a second library in the clause leaves it unread
            'other' => '(?<![\p{L}\p{M}])(?:المکتبه|مکتبه|خزانه|دار\s+الکتب|کلیه|المدرسه|مدرسه|معهد)(?![\p{L}\p{M}])',
            'libraries' => [
                'مرعشی' => [['قم', 'مرعشی']], 'دانشگاه' => [['تهران', 'دانشگاه']], 'آستان قدس' => [['مشهد', 'رضوی']],
                'ملک' => [['تهران', 'ملک']], 'فیضیه' => [['قم', 'فیضیه']], 'وزیری' => [['یزد', 'وزیری']], 'ملی' => [['تهران', 'ملی']],
                'مجلس' => [['تهران', 'مجلس']], 'سپهسالار' => [['تهران', 'سپهسالار']], 'الهیات مشهد' => [['مشهد', 'الهیات']],
            ],
        ],
        'contextual' => [
            'names' => '(?:فهرسها|فهرسهما)',
            'window' => 250,
            'clause' => '(?<![\p{L}\p{M}])(?:نسخه|نسخ|مخطوطه|(?:و\s*)?(?:ال)?اخری)(?![\p{L}\p{M}])',
            'libraries' => [
                'مکتبه\s+(?:ایه\s+الله\s+)?(?:السید\s+)?(?:شهاب\s+الدین\s+)?المرعشی' => 'فهرس مکتبة المرعشی',
                'المکتبه\s+المرکزیه\s+(?:ل|ب|فی\s+)جامعه\s+طهران' => 'المکتبة المرکزیة لجامعة طهران',
                'مکتبه\s+الامام\s+الرضا' => 'فهرس مکتبة الإمام الرضا',
                'مکتبه\s+ملک' => 'فهرس مکتبة ملک',
                '(?:مکتبه\s+)?المدرسه\s+الفیضیه' => 'فهرس المدرسة الفیضیة',
                'مکتبه\s+الوزیری' => 'فهرس مکتبة الوزیری',
                '(?:دار\s+الکتب|المکتبه)\s+الوطنیه\s+فی\s+طهران' => 'فهرس دار الکتب الوطنیة فی طهران',
                'مکتبه\s+المجلس(?:\s+فی\s+طهران)?' => 'فهرس مکتبة المجلس',
                '(?:مکتبه\s+)?مدرسه\s+سپهسالار' => 'فهرس مدرسة سپهسالار',
                'کلیه\s+(?:الالهیات|الهیات)\s+(?:و\s*المعارف\s+الاسلامیه\s+)?فی\s+مشهد' => 'فهرس کلیة الإلهیات فی مشهد',
                // any other library, school, college or institute («كلية الإلهيّات في مشهد»، «مدرسة سپهسالار»)
                '(?<![\p{L}\p{M}])(?:المکتبه|مکتبه|خزانه|دار\s+الکتب|کلیه|المدرسه|مدرسه|معهد)(?![\p{L}\p{M}])' => '',
            ],
        ],
    ],
    // Kahhala's «أعيان الشيعة 5: 47» (step 14.523): part 5 page 47 of al-A'yan's 56-part first printing; the life of the
    // citing entry's subject is looked for in that part of the ten volumes the site has (PageLinks\EarlierPrinting)
    // and its «روضات الجنات 409», «روضات الجنات 7- 9» (step 14.724): a page of Rawdat's one-volume lithograph, placed in
    // the site's eight volumes by the anchors of config('bibliography.sources.rawdat.earlier.lithograph'); a volume and
    // page, «روضات الجنات 1: 27», is of another printing and is not read
    'kahhala' => [
        'earlier' => [
            [
                'source' => 'ayan',
                'printing' => 'parts',
                'forms' => [
                    '(?<![\p{L}\p{M}])[اأ]ع[يی]ان\s+ال[شس][يی]ع[ةه]\s*[:،,]?\s*(?<part>\d{1,2})\s*:\s*(?<page>\d{1,4})(?![\d:\/])',
                ],
            ],
            [
                'source' => 'rawdat',
                'printing' => 'lithograph',
                'forms' => [
                    '(?<![\p{L}\p{M}])روضات(?:\s+الجنات|\s+الجناب)?\s*[:،,]?\s*(?<page>\d{1,3})(?:\s*-\s*(?<to>\d{1,3}))?(?![\d:\/])',
                ],
            ],
        ],
    ],
    // Sarkis's and Zirikli's «روضات الجنات 219», «روضات الجنات 369- 372»: Rawdat's lithograph, as Kahhala's (step 14.724)
    'sarkis' => ['headings' => ['author' => 'under'], 'earlier' => [[
            'source' => 'rawdat',
            'printing' => 'lithograph',
            'forms' => [
                '(?<![\p{L}\p{M}])روضات(?:\s+الجنات|\s+الجناب)?\s*[:،,]?\s*(?<page>\d{1,3})(?:\s*-\s*(?<to>\d{1,3}))?(?![\d:\/])',
            ],
        ]]],
    // al-Zirikli (step 14.735): «في هامش «بادين بن حيوس»», «اقرأ كلمة … في ترجمة «سليمان بن صرد»», «انظر ترجمة «…»»: the entry of the
    // name in quotes, as al-A'yan's (LinkPageRefsCommand::see)
    'zirikli' => ['references' => ['see' => [
        'pattern' => '/(?:في[^\S\n]+(?:ترجمة|هامش|حاشية)|انظر[^\S\n]+(?:ترجمة[^\S\n]+)?|راجع[^\S\n]+(?:ترجمة[^\S\n]+)?)[^\S\n]*«(?<title>[^«»\n]{3,60})»/u',
        // in the notes, under no name of the man
        'prefix_words' => 3, 'subject_check' => false,
    ]], 'earlier' => [[
            'source' => 'rawdat',
            'printing' => 'lithograph',
            'forms' => [
                '(?<![\p{L}\p{M}])روضات(?:\s+الجنات|\s+الجناب)?\s*[:،,]?\s*(?<page>\d{1,3})(?:\s*-\s*(?<to>\d{1,3}))?(?![\d:\/])',
            ],
        ]]],
    // Tabaqat's «ذ», al-Dhari'a by the same author (step 14.103): «(ذ 243:16)» page and volume (some volume first, read in
    // the order that fits), «(ذ 4 رقم 483)» or «(ذ 150:1 رقم 720)» the entry's number in its volume, which «قم» misprints
    'tabaqat' => [
        'references' => [
            'source' => 'dharia',
            'bibliography' => 'dharia',
            'order' => 'fit',
            'forms' => [
                '(?<![\p{L}\p{M}])ذ\s*(?<first>\d{1,4})\s*:\s*(?<second>\d{1,4})(?:\s*-\s*\d{1,4})?(?:\s*،?\s*ر?قم\s*(?<number>\d{1,5}))?(?![\d:\/])',
                '(?<![\p{L}\p{M}])ذ\s*(?<volume>\d{1,2})\s*،?\s*ر?قم\s*(?<number>\d{1,5})(?!\d)',
            ],
            // right after one of those: «و 221:11», «و 1275», «و 495»
            'chain_forms' => [
                '(?<![\d:\/])(?<first>\d{1,4})\s*:\s*(?<second>\d{1,4})(?:\s*-\s*\d{1,4})?(?:\s*،?\s*ر?قم\s*(?<number>\d{1,5}))?(?![\d:\/])',
                '(?<![\d:\/])(?<bare>\d{1,5})(?:\s*،?\s*ر?قم\s*(?<number>\d{1,5}))?(?![\d:\/])',
            ],
            'cues' => null,
        ],
    ],
    // step 14.982: the titles of the bibliographies' entries to their works, by the author each prints
    // (App\Support\PageLinks\AuthorLine: after the title in Arabic or in Persian, or the heading the book is under)
    'kashf' => ['headings' => ['author' => 'arabic']],
    'idah' => ['headings' => ['author' => 'arabic']],
    'kashf-hujub' => ['headings' => ['author' => 'arabic']],
    'kalam-turath' => ['headings' => ['author' => 'arabic']],
    'zaydiyya' => ['headings' => ['author' => 'arabic']],
    'mushar-ar' => ['headings' => ['author' => 'persian']],
    'tazkira' => ['headings' => ['author' => 'persian']],
    'mushar-authors' => ['headings' => ['author' => 'under']],
];
