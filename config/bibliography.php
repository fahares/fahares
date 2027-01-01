<?php

return [
    /*
     * Reference works cited in a work's bibliography (مآخذ کتاب‌شناسی) that have an online edition
     * whose pages can be linked directly. Fankha cites them as «page/volume», e.g. «الذریعة 243/6».
     *
     * - pattern: regex for the source name, matched after normalization (ی/ک, ة→ه, أ/إ/آ→ا, no ZWNJ).
     * - volumes: number of volumes; used to tell «page/volume» from the occasional «volume/page».
     * - series_volumes (optional): other volume numbers Fankha uses for the book, mapped to its own.
     * - url (optional with a viewer): link template with {volume} and {page}. The edition's page numbers must match
     *   the ones Fankha cites. Without a url only the citations the viewer can show are linked.
     * - url_volumes (optional): the url's edition has only this many volumes; later ones are linked through the viewer.
     * - viewer (optional): page images in storage/app/public/catalogs/{catalog}, shown in the site's page viewer
     *   instead of following the url. last_pages is the last printed page of each volume, first_pages the first
     *   where it is not 1, and missing the pages the scan lacks; those citations keep the url
     *   (scripts/facsimile/dharia_page_mapping.json, kashf_page_mapping.json).
     * - text (optional, instead of url and viewer): the site has the source's page texts and entries but no page
     *   images; catalog is the volumes' facsimile_code, first_pages and last_pages bound the pages a citation can
     *   name, and runs lists the volumes whose page numbers run on, so a citation naming the wrong one of them is
     *   placed by its page. Its citations are not links; the work page shows the entry matched to them. bare false:
     *   a column cited without its volume is not taken, since Fankha took those from another printing. openings true:
     *   a book of lives headed by their subjects' nisbas, whose names come at their openings (ItemMatcher::matchLife).
     * - kind, compiler, publisher, edition_label (optional): the source's registry row (sources:backfill --only=registry);
     *   the last three only fill what is empty there, a change here does not replace what the registry holds.
     * - language, description (optional): written when the source is made, and left to the panel after that.
     */
    'sources' => [
        'dharia' => [
            'label' => 'الذریعة الی تصانیف الشیعة',
            'pattern' => '(?:ال)?ذریعه(?: الی تصانیف الشیعه)?',
            'volumes' => 26,
            'url' => 'https://lib.eshia.ir/71602/{volume}/{page}',
            // volume 26 (the author's Mustadrakat, Dar al-Adwa' 1406) is not on eshia; its scan is noorlib's
            'url_volumes' => 25,
            'site' => 'کتابخانۀ مدرسۀ فقاهت',
            'viewer' => [
                'catalog' => 'dharia',
                'name' => 'الذریعة',
                'last_pages' => [
                    1 => 536, 2 => 519, 3 => 491, 4 => 518, 5 => 318, 6 => 404, 7 => 294, 8 => 299, 9 => 1539,
                    10 => 261, 11 => 343, 12 => 293, 13 => 398, 14 => 276, 15 => 389, 16 => 440, 17 => 329,
                    18 => 433, 19 => 407, 20 => 427, 21 => 447, 22 => 443, 23 => 362, 24 => 487, 25 => 496, 26 => 407,
                ],
                'missing' => [
                    9 => [98, 99, 202, 203, 336, 640, 641, 658, 659, 670, 671, 716, 717, 866, 867, 900, 901, 1028, 1029,
                        1036, 1037, 1038, 1039, 1062, 1063, 1152, 1153, 1176, 1177, 1192, 1193, 1208, 1209, 1224, 1225,
                        1240, 1241, 1340, 1341, 1370, 1371, 1372, 1373, 1388, 1389, 1400, 1401, 1404, 1405, 1440, 1441,
                        1456, 1457, 1524, 1525],
                    18 => [48, 49, 126, 127, 156, 157, 250, 251, 352, 353],
                ],
            ],
        ],
        'rayhana' => [
            'label' => 'ریحانة الادب',
            'pattern' => 'ریحانه(?: الادب)?',
            'volumes' => 8,
            'url' => 'https://lib.eshia.ir/10984/{volume}/{page}',
            'site' => 'کتابخانۀ مدرسۀ فقاهت',
            // Khayyam edition (scripts/facsimile/rayhana_page_mapping.json); the scan ends one page early in
            // volumes 2 and 6, whose last pages keep the url.
            'viewer' => [
                'catalog' => 'rayhana',
                'name' => 'ریحانة الادب',
                'last_pages' => [1 => 452, 2 => 455, 3 => 484, 4 => 501, 5 => 398, 6 => 403, 7 => 590, 8 => 486],
                'missing' => [6 => [3, 4]],
            ],
        ],
        // Istanbul 1941-43 edition: numbered by column, counted on across both volumes (vol. 2 starts at 945).
        'kashf' => [
            'label' => 'کشف الظنون',
            'pattern' => 'کشف الظنون(?: عن اسامی الکتب و ?الفنون)?',
            'volumes' => 2,
            'unit' => 'ستون',
            'viewer' => [
                'catalog' => 'kashf',
                'name' => 'کشف الظنون',
                'first_pages' => [2 => 945],
                'last_pages' => [1 => 940, 2 => 2056],
            ],
        ],
        // Istanbul 1945-47 edition, numbered by column in each volume. Fankha also cites it as the supplement
        // (ذیل) of Kashf al-Zunun or of Chalabi (scripts/facsimile/idah_page_mapping.json).
        'idah' => [
            'label' => 'ایضاح المکنون',
            'pattern' => '(?:ایضاح ?المکنون(?: فی الذیل علی کشف الظنون)?|ذیل کشف الظنون|ذیل چلبی)',
            'volumes' => 2,
            // the Beirut reprint numbers the Istanbul set on: Kashf 1-2, Idah 3-4, Hadiyya 5-6
            'series_volumes' => [3 => 1, 4 => 2],
            'unit' => 'ستون',
            'viewer' => [
                'catalog' => 'idah',
                'name' => 'ایضاح المکنون',
                'last_pages' => [1 => 622, 2 => 732],
            ],
        ],
        // Istanbul 1951-55 edition, numbered by column in each volume; Fankha also writes «بغدادی، هدیه»
        // (scripts/facsimile/hadiyya_page_mapping.json).
        'hadiyya' => [
            'label' => 'هدیة العارفین',
            'pattern' => 'هدیه(?: ?العارفین)?',
            'volumes' => 2,
            'series_volumes' => [5 => 1, 6 => 2],
            'unit' => 'ستون',
            'viewer' => [
                'catalog' => 'hadiyya',
                'name' => 'هدیة العارفین',
                'last_pages' => [1 => 842, 2 => 574],
            ],
        ],
        // Kahhala's Mu'jam al-Mu'allifin, Damascus 1957-61 edition (al-Muthanna / Dar Ihya' al-Turath), parts 1-13;
        // 14-15 are the indexes (scripts/facsimile/kahhala_page_mapping.json). Fankha also writes «معجم المؤلفین 9: 15»
        // and «11-314» (volume-page); «(چاپ جدید)» is the four-volume Risala edition, which is not linked.
        'kahhala' => [
            'label' => 'معجم المؤلفین',
            'pattern' => '(?:معجم ال?م[ؤو]لفین(?: (?:عمر ?رضا )?کحاله)?|(?:عمر ?رضا )?کحاله)',
            'volumes' => 13,
            'pairs_after_name' => true,
            'other_edition' => 'چاپ جدید',
            'viewer' => [
                'catalog' => 'kahhala',
                'name' => 'معجم المؤلفین',
                'last_pages' => [
                    1 => 320, 2 => 320, 3 => 320, 4 => 320, 5 => 320, 6 => 295, 7 => 320, 8 => 320, 9 => 320, 10 => 320,
                    11 => 320, 12 => 320, 13 => 421,
                ],
            ],
        ],
        // Zirikli's al-A'lam, eight-volume Dar al-'Ilm li-l-Malayin edition (15th printing 2002, scanned page = printed
        // page; scripts/facsimile/zirikli_page_mapping.json). Fankha writes «الاعلام», «اعلام زرکلی», «زرکلی اعلام» or
        // «زرکلی» alone, mostly «page/volume», sometimes «الاعلام 6: 279». «اعلام» alone, without the article and
        // Zirikli's name, is another book numbered past page 1,000 and is not linked; nor are the titles that contain
        // the word (اعلام الشیعه, قاموس الاعلام, سیر اعلام النبلاء), nor volumes 9-10 of the ten-volume second edition.
        'zirikli' => [
            'label' => 'الأعلام زرکلی',
            'pattern' => '(?:(?:ال)?اعلام (?:لل)?زرکلی|زرکلی(?: (?:ال)?اعلام)?|للزرکلی|الاعلام)',
            'volumes' => 8,
            'pairs_after_name' => true,
            'viewer' => [
                'catalog' => 'zirikli',
                'name' => 'الأعلام',
                'last_pages' => [1 => 336, 2 => 341, 3 => 355, 4 => 334, 5 => 336, 6 => 335, 7 => 352, 8 => 373],
            ],
        ],
        // Monzavi's «فهرستواره کتاب‌های فارسی», the Center for the Great Islamic Encyclopaedia's ten volumes, as text
        // from Noor (item 86, scripts/sources/noor_monzavi.py). Fankha writes «فهرستواره منزوی 3366/5», «فهرستواره
        // 128/1», «فهرستواره کتابهای فارسی: 56/6» or «فهرستواره منزوی 4: 2761»; not «فهرستواره مینوی» or «فهرستواره
        // فقه …», other books, nor «منزوی» alone, mostly his «نسخه‌های خطی فارسی». Volumes 1-5 and 7-8 are numbered
        // on; each volume's front matter, numbered apart, is left out of first_pages.
        'monzavi' => [
            'label' => 'فهرستواره کتاب‌های فارسی',
            'pattern' => 'فهرستواره(?: ?(?:منزوی|کتابهای فارسی|کتاب های فارسی|فارسی))?',
            'volumes' => 10,
            'pairs_after_name' => true,
            'kind' => 'bibliography',
            'compiler' => 'احمد منزوی',
            'publisher' => 'مرکز دائرة‌المعارف بزرگ اسلامی',
            // volume 1's scan (step 14.840): the first printing (1374 Sh), leaf = page + 3; the text is the second
            // printing's, the same page by page from p. 63 on (and pp. 7-18), its front matter and list of sources
            // not. Volumes 2-10 have text only: their source_volumes rows have no facsimile_code
            'viewer' => [
                'catalog' => 'monzavi',
                'name' => 'فهرستواره منزوی',
                'last_pages' => [1 => 795],
                'runs' => [[1, 2, 3, 4, 5]],
            ],
            'text' => [
                'catalog' => 'monzavi',
                'name' => 'فهرستواره منزوی',
                'first_pages' => [2 => 805, 3 => 1527, 4 => 2591, 5 => 3255, 8 => 816],
                'last_pages' => [1 => 795, 2 => 1518, 3 => 2571, 4 => 3244, 5 => 4173, 6 => 910, 7 => 817, 8 => 1498, 9 => 765, 10 => 931],
                'runs' => [[1, 2, 3, 4, 5], [7, 8]],
            ],
            // Monzavi's earlier «فهرست نسخه‌های خطی فارسی» (six volumes, pages numbered on), which Fankha cites as
            // «نسخه‌های منزوی 490/1» or «نسخه‌های منزوی 4369»; the فهرستواره names its pages as «نسخه‌ها 490/1»
            // (sources:link-earlier-edition monzavi nuskhe, item 116). Patterns read text after
            // MatchCatalogEditionCommand::digits.
            'earlier' => [
                'nuskhe' => [
                    'label' => 'فهرست نسخه‌های خطی فارسی',
                    'like' => ['%نسخه%منزوی%', '%نسخه%منزوي%'],
                    'pattern' => 'نسخه(?:\x{200C}|\s)?های منزوی',
                    'cited_as' => 'نسخه(?:\x{200C}|\s)?ها',
                ],
            ],
        ],
        // Monzavi's earlier «فهرست نسخه‌های خطی فارسی» itself (RCD, Tehran 1348-53 Sh), as page images (step 14.135,
        // scripts/facsimile/monzavi_nuskhe_page_mapping.json). Its six volumes number their pages on, and Fankha's volume
        // is often wrong («نسخه‌های منزوی 3298/2» is in volume 4), so the page tells the volume (runs), and a bare page
        // («نسخه‌های منزوی 4369») is linked. Fankha writes «نسخه‌های منزوی 1902/3», «نسخه‌های فارسی منزوی 1287/2»,
        // «نسخه‌های خطی فارسی، منزوی 461/1», «نسخه‌ها منزوی», «نسخه‌های منزوی ص 1697» or «… ج 4305/6»; and «منزوی»
        // alone or «فهرست منزوی» (backlog item 123: of 129 such references, 4 found their work on the فهرستواره's page,
        // and two of those were misspelt «فهرستواره»). Not «گنج بخش منزوی» (his Ganjbakhsh catalogue), «علی نقی منزوی»
        // or «فهرستواره فارسی، منزوی», where a word before «منزوی» says whose book it is (bare_name), nor «نسخه‌های
        // منزوی موزه ملی پاکستان».
        'monzavi-nuskhe' => [
            'label' => 'فهرست نسخه‌های خطی فارسی',
            'pattern' => '(?:(?:فهرست )?نسخه(?: ?ها ?ی?)?(?: خطی)?(?: فارسی)? ?منزوی|فهرست (?:فارسی )?منزوی|(?<![\\p{L}\\p{M}][\\s،,])(?<![\\p{L}\\p{M}][،,]\\s)منزوی)',
            'bare_name' => 'منزوی',
            'volumes' => 6,
            'pairs_after_name' => true,
            'kind' => 'union_catalogue',
            'compiler' => 'احمد منزوی',
            'publisher' => 'مؤسسۀ فرهنگی منطقه‌ای',
            'edition_label' => 'تهران، ۱۳۴۸–۱۳۵۳ش',
            'viewer' => [
                'catalog' => 'monzavi-nuskhe',
                'name' => 'نسخه‌های منزوی',
                'first_pages' => [2 => 721, 3 => 1845, 4 => 2617, 5 => 3441, 6 => 3930],
                'last_pages' => [1 => 717, 2 => 1841, 3 => 2615, 4 => 3439, 5 => 3929, 6 => 4726],
                'runs' => [[1, 2, 3, 4, 5, 6]],
            ],
        ],
        // Mushar's catalogues of printed books and Sarkis's Mu'jam al-Matbu'at, as text from Noor (item 86, step
        // 14.18, scripts/sources/noor_reference_books.py). The Persian catalogue's five volumes (Tehran 1350-55 Sh) number
        // their columns on; Fankha writes «مشار فارسی 2558/2», «فهرست فارسی مشار 4954/4», «مشار 3098/2» or «مشار،
        // فارسی 184/1». A column without its volume, «مشار 591», or with a volume that does not hold it, «مشار 724/2»,
        // is of an earlier printing and does not match this one (bare, and no runs). The Arabic catalogue is one volume
        // (1344 Sh): «مشار عربی 989», «فهرست عربی مشار», «مشار، عربی». «مؤلفین مشار» is another of his books.
        'mushar-fa' => [
            'label' => 'فهرست کتاب‌های چاپی فارسی',
            'pattern' => '(?:فهرست )?(?:فارسی ?)?مشار(?: ?فارسی)?',
            'volumes' => 5,
            'pairs_after_name' => true,
            'unit' => 'ستون',
            'kind' => 'bibliography',
            'compiler' => 'خانبابا مشار',
            'edition_label' => 'تهران، ۱۳۵۰–۱۳۵۵ش',
            'text' => [
                'catalog' => 'mushar-fa',
                'name' => 'مشار فارسی',
                'first_pages' => [2 => 1473, 3 => 2861, 4 => 3977, 5 => 5101],
                'last_pages' => [1 => 1464, 2 => 2858, 3 => 3976, 4 => 5100, 5 => 5614],
                'bare' => false,
            ],
            // The earlier printing's columns, «مشار 591» or «مشار 724/2» (step 14.18), placed by the work's heading;
            // a heading that only sends to another («طاقدیس: رجوع شود به «لسان الغیب …»») is followed to it (item 116).
            'earlier' => [
                'old' => [
                    'label' => 'چاپ پیشین',
                    'like' => ['%مشار%'],
                    'pattern' => '(?:فهرست )?(?:فارسی ?)?مشار(?: ?فارسی)?[^0-9]{0,15}\\d',
                    'except' => 'عربی|مؤلفین|مولفین',
                    'places' => 'title',
                    'see' => 'رجوع شود(?: به)?\\)?\\s*:?\\s*«([^»]+)»',
                ],
            ],
        ],
        'mushar-ar' => [
            'label' => 'فهرست کتاب‌های چاپی عربی',
            'pattern' => '(?:فهرست )?(?:عربی ?مشار|مشار ?(?:چاپی )?عربی(?: صص)?|مشارع عربی)',
            'volumes' => 1,
            'unit' => 'ستون',
            'kind' => 'bibliography',
            'compiler' => 'خانبابا مشار',
            'edition_label' => 'تهران، ۱۳۴۴ش',
            'text' => [
                'catalog' => 'mushar-ar',
                'name' => 'مشار عربی',
                'last_pages' => [1 => 1014],
            ],
        ],
        // Mushar's «مؤلفین کتب چاپی فارسی و عربی» (six volumes, Tehran 1340-44 Sh, each numbering its own pages), as
        // text from Noor (step 14.47): an author and his printed books after him, so a work is tied to its author's
        // entry as Fankha cites it, «مشار، مؤلفین 37/5: رشتی، کارهای چاپیش …». Fankha writes «مؤلفین مشار 89/1»,
        // «مشار مؤلفین 736/5», «مشار، مؤلفین، 257/5», «مؤلفین کتب چاپی مشار 849/3-850» or «مؤلفین کتب چاپی فارسی و
        // عربی: 636/6»; not a bare «مؤلفین», nor «معجم المؤلفین», Kahhala's.
        'mushar-authors' => [
            'label' => 'مؤلفین کتب چاپی فارسی و عربی',
            'pattern' => '(?:مشار،? ?م[ؤو]لفین(?: کتب چاپی)?|م[ؤو]لفین(?: کتب چاپی(?: فارسی و عربی)?)? ?مشار|م[ؤو]لفین کتب چاپی(?: فارسی و عربی)?)',
            'volumes' => 6,
            'kind' => 'biographical',
            'compiler' => 'خانبابا مشار',
            'edition_label' => 'تهران، ۱۳۴۰–۱۳۴۴ش',
            'text' => [
                'catalog' => 'mushar-authors',
                'name' => 'مؤلفین کتب چاپی',
                'last_pages' => [1 => 932, 2 => 986, 3 => 1012, 4 => 936, 5 => 908, 6 => 910],
                'bare' => false,
            ],
        ],
        // Sarkis's two volumes (Cairo 1928, the Marashi library's offset, Qom 1410 AH), their columns numbered on (volume
        // 2 from 1145). Fankha writes «معجم المطبوعات 663/1», «معجم المطبوعات العربیة 128/1», «سرکیس 72/1», «معجم
        // المطبوعات سرکیس ج2ص1897» and a bare column, «معجم المطبوعات 1611»; not «معجم المطبوعات العربیة فی ایران» or
        // «… النجفیة», other books.
        'sarkis' => [
            'label' => 'معجم المطبوعات العربیة و المعربة',
            'pattern' => '(?:معجم )?(?:(?:یوسف )?(?:الیان |الیاس )?سر ?کیس(?: معجم(?: المطبوعات(?: العربیه)?(?: و)?(?: المعربه)?)?)?'
                . '|معجم المطبوعات(?: العربیه)?(?: و)?(?: المعربه)?(?: سر ?کیس)?)',
            'volumes' => 2,
            'pairs_after_name' => true,
            'unit' => 'ستون',
            'kind' => 'bibliography',
            'compiler' => 'یوسف الیان سرکیس',
            'edition_label' => 'افست قم، ۱۴۱۰ق',
            // column images (step 14.787): archive.org's scan of the Cairo 1928 printing (SAR1928ARAR), whose numbered
            // columns are the text's; two columns a leaf, cut at the gutter, leaf = ceil(column / 2) + 8 in volume 1
            // and (column - 1145) div 2 + 3 in volume 2, one more from 1849 to 1974, the scan having the leaf of 1847-48
            // twice (../fahares-sources/sarkis/v0N.map.json); the print skips 1975-76, its column after 1974 is 1977
            'viewer' => [
                'catalog' => 'sarkis',
                'name' => 'معجم المطبوعات',
                'first_pages' => [2 => 1145],
                'last_pages' => [1 => 1144, 2 => 2024],
                'runs' => [[1, 2]],
                'missing' => [2 => [1975, 1976]],
            ],
            'text' => [
                'catalog' => 'sarkis',
                'name' => 'معجم المطبوعات',
                'first_pages' => [2 => 1145],
                'last_pages' => [1 => 1144, 2 => 2024],
                'runs' => [[1, 2]],
            ],
        ],
        // Two bibliographies with numbered entries, as text from Noor's Tarajim3 (step 14.64, scripts/sources/
        // noor_tarajim3.py). Kantouri's Kashf al-Hujub (the Marashi offset, Qom 1409 AH, one volume of 607 pages): «کشف
        // الحجب 263», «کشف الحجب ص 263», «کشف الحجب: 263», «کشف الحجب و الاستار 508»; not «کشف الظنون».
        'kashf-hujub' => [
            'label' => 'کشف الحجب و الأستار',
            'pattern' => 'کشف الحجب(?:\s*و?\s*الاستار)?(?: عن اسماء الکتب\s*و?\s*الاسفار)?',
            'volumes' => 1,
            'kind' => 'bibliography',
            'compiler' => 'اعجاز حسین کنتوری',
            'edition_label' => 'افست قم، ۱۴۰۹ق',
            'text' => [
                'catalog' => 'kashf-hujub',
                'name' => 'کشف الحجب',
                'last_pages' => [1 => 607],
            ],
        ],
        // Husayni Ashkevari's Mu'allafat al-Zaydiyya (Qom 1413 AH, three volumes, its only edition): «مؤلفات الزیدیة
        // 245/1», «مؤلفات الزيدية: 108/2».
        'zaydiyya' => [
            'label' => 'مؤلفات الزیدیة',
            'pattern' => 'م[ؤو]لفات الزیدیه',
            'volumes' => 3,
            'kind' => 'bibliography',
            'compiler' => 'سید احمد حسینی اشکوری',
            'edition_label' => 'قم، ۱۴۱۳ق',
            // page images (step 14.86): the three volumes' scans on archive.org (scripts/facsimile/zaydiyya_page_mapping.json)
            'viewer' => [
                'catalog' => 'zaydiyya',
                'name' => 'مؤلفات الزیدیة',
                'first_pages' => [3 => 2],
                'last_pages' => [
                    1 => 504, 2 => 463, 3 => 358,
                ],
            ],
            'text' => [
                'catalog' => 'zaydiyya',
                'name' => 'مؤلفات الزیدیة',
                'last_pages' => [1 => 504, 2 => 463, 3 => 358],
                'bare' => false,
            ],
        ],
        // Abd al-Aziz Tabataba'i's Ahl al-Bayt fi al-Maktaba al-Arabiyya (Mu'assasat Al al-Bayt, Qom 1417 AH, one volume,
        // 856 numbered works), made by sources:import-bibliography-names (step 14.494); step 14.515 gave it the Qaimiyeh
        // scan (book 335754) and eshia's text with its headings (book 10399), the print Fankha cites: «… ص 526 رقم 689».
        // Fankha's names for it are the citation form of step 14.494.
        'ahl-al-bayt' => [
            'label' => 'أهل البیت فی المکتبة العربیة',
            'pattern' => 'اهل البیت(?: علیهم السلام)? فی المکتبه العربیه',
            'volumes' => 1,
            'kind' => 'bibliography',
            'compiler' => 'سید عبدالعزیز طباطبائی',
            'publisher' => 'مؤسسة آل البیت علیهم السلام لإحیاء التراث',
            'edition_label' => 'قم، ۱۴۱۷ق',
            'url' => 'https://lib.eshia.ir/10399/{volume}/{page}',
            'site' => 'کتابخانۀ مدرسۀ فقاهت',
            // the scan (leaf = page + 2) ends at p. 668, the last entry; the indexes after it keep eshia's url
            'viewer' => [
                'catalog' => 'ahl-al-bayt',
                'name' => 'اهل البیت فی المکتبة العربیة',
                'last_pages' => [1 => 668],
            ],
            'text' => [
                'catalog' => 'ahl-al-bayt',
                'name' => 'اهل البیت فی المکتبة العربیة',
                'last_pages' => [1 => 728],
            ],
        ],
        // From here to al-Hilli: sources made by sources:import-bibliography-names (step 14.494) that get page images in
        // step 14.519; Fankha's names for them stay their citation forms of that step. Rieu's and the Iraqi Academy's
        // volumes are library catalogue volumes too, and take their images from database/data/catalog_facsimiles.json.
        // Rieu's catalogue (British Museum, 1879-83), pages numbered on through its three volumes: archive.org's scan
        // with its English text layer (docibox 1277750, 1287294, 1287295; leaf = page + 8, page - 420 and page - 844,
        // read off every leaf's header). Fankha sometimes names the wrong volume, which the page then places.
        'rieu' => [
            'label' => 'Catalogue of the Persian Manuscripts in the British Museum',
            'pattern' => 'ریو',
            'volumes' => 3,
            'kind' => 'library_catalogue',
            'compiler' => 'چارلز ریو',
            'edition_label' => 'لندن: موزۀ بریتانیا، ۱۸۷۹–۱۸۸۳م',
            'viewer' => [
                'catalog' => 'rieu',
                'name' => 'ریو',
                'first_pages' => [2 => 433, 3 => 881],
                'last_pages' => [1 => 432, 2 => 877, 3 => 1229],
                'runs' => [[1, 2, 3]],
            ],
        ],
        // The Iraqi Academy's manuscripts (Baghdad 1979-83): volumes 1-3 from docibox (1115993, 1115994, 1115992;
        // leaf = page + 1 in all three, read on pp. 7-451). Volume 4 (one citation) is not in hand.
        'majma-iraq' => [
            'label' => 'فهرس مخطوطات مکتبة المجمع العلمی العراقی',
            'pattern' => 'مجمع العلمی العراقی',
            'volumes' => 4,
            'kind' => 'library_catalogue',
            'edition_label' => 'بغداد: المجمع العلمی العراقی، ۱۹۷۹–۱۹۸۳م',
            'viewer' => [
                'catalog' => 'majma-iraq',
                'name' => 'مجمع العلمی العراقی',
                'last_pages' => [1 => 312, 2 => 452, 3 => 388],
            ],
        ],
        // al-Fihris al-Shamil, al-Hadith (Mu'assasat Al al-Bayt, Amman 1991-92), pages numbered on through three
        // volumes: docibox 1325618, 1325617, 1282952. The scans skip pages, so each volume has a page map
        // (../fahares-sources/shamil-hadith/make_maps.py); the pages no leaf was placed on are missing.
        'shamil-hadith' => [
            'label' => 'الفهرس الشامل للتراث العربی الإسلامی المخطوط: الحدیث النبوی الشریف و علومه و رجاله',
            'pattern' => 'الفهرس الشامل الحدیث النبوی و علومه',
            'volumes' => 3,
            'kind' => 'bibliography',
            'compiler' => 'مؤسسة آل البیت',
            'edition_label' => 'عمّان: مؤسسة آل البیت، ۱۹۹۱–۱۹۹۲م',
            'viewer' => [
                'catalog' => 'shamil-hadith',
                'name' => 'الفهرس الشامل، الحدیث',
                'first_pages' => [1 => 3, 2 => 679, 3 => 1345],
                'last_pages' => [1 => 675, 2 => 1341, 3 => 1971],
                'missing' => [
                    1 => [13, 14, 271, 272, 319, 320, 456, 457, 458, 674],
                    2 => [680, 752, 753, 754, 766, 767, 768, 789, 790, 791, 792, 799, 800, 870, 871, 872, 873, 883, 884, 885,
                        886, 887, 945, 946, 947, 1041, 1042, 1043, 1044, 1045, 1053, 1054, 1056, 1057, 1059, 1060, 1061, 1062,
                        1063, 1069, 1070, 1072, 1073, 1074, 1075, 1121, 1122, 1123, 1124, 1136, 1137, 1138, 1236, 1237, 1238,
                        1239, 1253, 1254, 1255, 1256, 1257, 1327, 1328],
                    3 => [1346, 1654, 1655, 1656, 1657, 1719, 1720, 1721, 1722, 1723, 1729, 1730, 1731, 1732, 1733, 1734, 1735,
                        1753, 1754, 1755, 1756, 1757, 1759, 1760, 1886, 1887, 1888, 1889, 1957, 1958, 1966, 1967, 1970],
                ],
                'runs' => [[1, 2, 3]],
            ],
        ],
        // Monzavi's union catalogue of Persian manuscripts in Pakistan (14 volumes): volume 3 (mysticism, pp. 1210-2133)
        // is in hand as photographs of open spreads (khazaneha 2673; page map ../fahares-sources/mushtarak-pakistan/
        // make_map.py: pp. 1264-1265 and 1764-1765 were not photographed). Volume 5 (letter writing, pp. 1-921 after a
        // 24-page preface) is noorlib.ir book 31661 (step 14.565): leaf = page + 26, but leaves 633-778 hold pp. 752 down
        // to 607 (leaf = 1385 - page); map ../fahares-sources/mushtarak-pakistan/noorlib/v05.map.json.
        'mushtarak-pakistan' => [
            'label' => 'فهرست مشترک نسخه‌های خطی فارسی پاکستان',
            'pattern' => 'مشترک پاکستان',
            'volumes' => 14,
            'kind' => 'union_catalogue',
            'compiler' => 'احمد منزوی',
            'edition_label' => 'اسلام‌آباد: مرکز تحقیقات فارسی ایران و پاکستان، ۱۳۶۲–۱۳۷۶ش',
            'viewer' => [
                'catalog' => 'mushtarak-pakistan',
                'name' => 'مشترک پاکستان',
                'first_pages' => [3 => 1210],
                'last_pages' => [3 => 2133, 5 => 921],
                'missing' => [3 => [1264, 1265, 1764, 1765]],
            ],
        ],
        // Qara Balut's Mu'jam al-tarikh (Kayseri): khazaneha 5069 holds vols. 1-5 in one scan, pages numbered on through
        // them; 1553 is vol. 6, the indexes, numbered from 1. A volume starts mid-page, so its first page is also the last
        // of the one before (783, 1608, 2413, 3050). Leaf = page + 41 in vol. 1, + 43 in vols. 2-3, + 44 in vols. 4-5;
        // 13 of 16 citations tested name their work on the page.
        'mujam-tarikh' => [
            'label' => 'معجم التاریخ التراث الإسلامی فی مکتبات العالم',
            'pattern' => 'معجم التاریخ التراث الاسلامی',
            'volumes' => 6,
            'kind' => 'bibliography',
            'compiler' => 'علی رضا قره بلوط، احمد طوران قره بلوط',
            'edition_label' => 'قیصری (ترکیه)',
            'viewer' => [
                'catalog' => 'mujam-tarikh',
                'name' => 'معجم التاریخ التراث الاسلامی',
                'first_pages' => [2 => 783, 3 => 1608, 4 => 2413, 5 => 3050],
                'last_pages' => [1 => 783, 2 => 1608, 3 => 2413, 4 => 3050, 5 => 4069, 6 => 963],
                'runs' => [[1, 2, 3, 4, 5]],
            ],
        ],
        // Abu al-Qasim Ibrahimi Kermani's Fihrist-e kotob-e mashayekh-e 'ezam: khazaneha 3213, Tehran University central
        // library's scan of open spreads. Volume 2 (84 of Fankha's 89 citations; ../fahares-sources/shaykhi/make_map.py) is
        // mapped; five leaves photograph the spread before them again. Volume 1 (pp. 2-270, leaves 18-152, step 14.572): the
        // right page of leaf L is 2L - 34 throughout (shaykhi/v01.map.json).
        'shaykhi' => [
            'label' => 'فهرست کتب مشایخ عظام',
            'pattern' => 'فهرست کتب مشایخ',
            'volumes' => 2,
            'kind' => 'bibliography',
            'compiler' => 'ابوالقاسم ابراهیمی کرمانی',
            'edition_label' => 'کرمان: چاپخانۀ سعادت',
            'viewer' => [
                'catalog' => 'shaykhi',
                'name' => 'فهرست کتب مشایخ',
                'first_pages' => [1 => 2, 2 => 2],
                'last_pages' => [1 => 270, 2 => 465],
            ],
        ],
        // Bregel's Persian Storey (Mo'assese-ye motale'at va tahqiqat-e farhangi): khazaneha 8552 (vol. 1, Quran, pp. 1-424,
        // all 8 citations tested on the page) and 8553 (vol. 2, history, pp. 425-1041; pp. 593-608 and 879-1014 are not in
        // the scan; ../fahares-sources/bregel/make_map.py). Fankha sometimes writes «/1» for a page of vol. 2.
        'bregel' => [
            'label' => 'ادبیات فارسی بر مبنای تألیف استوری',
            'pattern' => 'برگل',
            'volumes' => 2,
            'kind' => 'bibliography',
            'compiler' => 'یوری برگل',
            'edition_label' => 'تهران: مؤسسۀ مطالعات و تحقیقات فرهنگی',
            'viewer' => [
                'catalog' => 'bregel',
                'name' => 'برگل',
                'first_pages' => [2 => 425],
                'last_pages' => [1 => 424, 2 => 1041],
                'missing' => [2 => [...range(593, 608), ...range(879, 1014)]],
                'runs' => [[1, 2]],
            ],
        ],
        // Fuat Sezgin's Tarikh al-turath al-'arabi, the Arabic translation of GAS (khazaneha 121, ../fahares-sources/sezgin/):
        // vols. 1 and 2 (Imam University 1991, in four and five parts each paged from 1: catalogs sezgin, sezgin-p2 …),
        // 4, 5, 6 (King Saud University 1986-2008) and 8 (Imam University 1988); vol. 3 from khazaneha 1799 (step 14.549, a
        // scan without its title page); vols. 7, 9 and 10 are not in hand.
        // Fankha cites the volume of GAS and nearly always the German page, which the Arabic edition prints in its
        // margin, so a citation opens the Arabic page the map gives (database/data/sezgin_pages.json, made by
        // scripts/sources/sezgin_page_map.py from the margins read in step 14.527); last_pages bound the cited pages.
        'sezgin' => [
            'label' => 'تاریخ التراث العربی',
            'pattern' => '(?:سزگین|تاریخ التراث العربی)',
            'volumes' => 10,
            'kind' => 'bibliography',
            'compiler' => 'فؤاد سزگین',
            'edition_label' => 'ترجمۀ عربی، ریاض: جامعة الإمام محمد بن سعود الإسلامیة (ج ۱، ۲ و ۸) و جامعة الملک سعود (ج ۴ تا ۶)، ۱۴۰۶–۱۴۲۹ق',
            'viewer' => [
                'catalog' => 'sezgin',
                'name' => 'سزگین',
                'last_pages' => [1 => 676, 2 => 705, 3 => 844, 4 => 601, 5 => 618, 6 => 778, 8 => 728],
                'map' => 'sezgin_pages.json',
                'parted' => [1, 2],
            ],
        ],
        // DENA, Derayati's Fehrestvare-ye dastneveshtha-ye Iran (first printing, Majlis 1389), 12 volumes, each numbered from
        // 1 (vol. 11 its authors, vol. 12 its scribes): the publisher's typeset PDFs, which the user gave (step 14.529). Leaf
        // = page + 6 in vols. 1-10, = page in 11-12; vol. 5 lacks pp. 1137-1192 (../fahares-sources/dena/make_map.py).
        // 321 of 345 tested citations name their work on the very page. Page texts come from the PDFs' word boxes
        // (scripts/sources/pdf_text_pages.py --columns 2); vol. 5 is set in a Zar font with no Unicode, so its
        // text is OCR (scripts/sources/dena_ocr_pages.py, step 14.965).
        'dena' => [
            'label' => 'فهرستوارۀ دست‌نوشته‌های ایران (دنا)',
            'pattern' => 'دنا',
            'volumes' => 12,
            'kind' => 'union_catalogue',
            'compiler' => 'مصطفی درایتی',
            'edition_label' => 'تهران: کتابخانه، موزه و مرکز اسناد مجلس شورای اسلامی، ۱۳۸۹ش',
            'viewer' => [
                'catalog' => 'dena',
                'name' => 'دنا',
                'last_pages' => [1 => 1149, 2 => 1210, 3 => 1151, 4 => 1289, 5 => 1296, 6 => 1287, 7 => 1272, 8 => 1293,
                    9 => 1266, 10 => 1260, 11 => 1380, 12 => 1143],
                'missing' => [5 => range(1137, 1192)],
            ],
            'text' => [
                'catalog' => 'dena',
                'name' => 'دنا',
                'last_pages' => [1 => 1149, 2 => 1210, 3 => 1151, 4 => 1289, 5 => 1296, 6 => 1287, 7 => 1272, 8 => 1293,
                    9 => 1266, 10 => 1260, 11 => 1380, 12 => 1143],
                'missing' => [5 => [...range(1137, 1192), 1244, 1245, 1295]],
            ],
        ],
        // Downloaded from archive.org in step 14.529 and read on the cited pages (maps in ../fahares-sources/{code}/
        // and ../fahares-sources/_maps_step14_529*.py); only the volumes whose cited pages hold the cited works.
        // The Mosul Awqaf catalogue (Salim Abd al-Razzaq, Baghdad 1982, waq44213): vols. 2, 3 (step 14.549), 4 and 5. Its
        // vol. 1 in this printing ends with its index on p. 386, and Fankha's vol. 1 (pp. 384-405) and 7 citations are not
        // on these pages.
        'mosul-awqaf' => [
            'label' => 'فهرس مخطوطات مکتبة الأوقاف العامة فی الموصل',
            'pattern' => 'الاوقاف العامه موصل',
            'volumes' => 7,
            'kind' => 'library_catalogue',
            'compiler' => 'سالم عبدالرزاق احمد',
            'edition_label' => 'بغداد: وزارة الأوقاف، ۱۹۸۲م',
            'viewer' => [
                'catalog' => 'mosul-awqaf',
                'name' => 'الاوقاف العامة موصل',
                'last_pages' => [2 => 487, 3 => 356, 4 => 352, 5 => 452],
                'missing' => [5 => [381, 382, 383, 384, 385, 386]],
            ],
        ],
        // Al-Jubouri's Baghdad Awqaf catalogue (Baghdad 1973, Awqaf-baghdad): vols. 1, 2 and 4; vol. 3 of this printing is
        // poetry, where Fankha's three vol. 3 citations are not.
        'baghdad-awqaf' => [
            'label' => 'فهرس المخطوطات العربیة فی مکتبة الأوقاف العامة فی بغداد',
            'pattern' => 'الاوقاف العامه بغداد',
            'volumes' => 4,
            'kind' => 'library_catalogue',
            'compiler' => 'عبدالله الجبوری',
            'edition_label' => 'بغداد: مطبعة الإرشاد، ۱۹۷۳م',
            'viewer' => [
                'catalog' => 'baghdad-awqaf',
                'name' => 'الاوقاف العامة بغداد',
                'last_pages' => [1 => 798, 2 => 655, 4 => 604],
                'missing' => [4 => [369, 370]],
            ],
        ],
        // Dhakha'ir al-turath al-arabi al-islami (FP155367, both volumes, pages numbered on; vol. 2 from p. 636).
        'dhakhair' => [
            'label' => 'ذخائر التراث العربی الإسلامی',
            'pattern' => 'ذخائر التراث',
            'volumes' => 2,
            'kind' => 'bibliography',
            'compiler' => 'عبدالجبار عبدالرحمن',
            'edition_label' => 'بصره، ۱۴۰۳ق',
            'viewer' => [
                'catalog' => 'dhakhair',
                'name' => 'ذخائر التراث',
                'first_pages' => [1 => 5, 2 => 636],
                'last_pages' => [1 => 631, 2 => 1086],
                'runs' => [[1, 2]],
            ],
        ],
        // Danishnama-yi adab-i farsi (ed. Hasan Anusha): vol. 1, Central Asia (pp. 1-1042), and vol. 4 part 1, the
        // Subcontinent (pp. 1-921), from archive.org scans (step 14.765; leaf = page + 14 and + 16). The source was made
        // from Fankha's table of names, and its other volumes and pages are still read, unlinked («plain»), so their
        // citations keep their entries.
        'dabf' => [
            'label' => 'دانشنامۀ ادب فارسی',
            'pattern' => 'دانشنامه(?:\x{200C}|\s)?(?:ی|ۀ)? ادب فارسی(?: [اآ]سیای مرکزی)?',
            'volumes' => 6,
            'viewer' => [
                'catalog' => 'dabf',
                'name' => 'دانشنامۀ ادب فارسی',
                'last_pages' => [1 => 1042, 4 => 921],
            ],
            'plain' => ['first_pages' => [], 'last_pages' => []],
        ],
        // Fu'ad Sayyid's Fihris al-makhtutat al-musawwara, vol. 1 part 1 (Cairo, Ma'had al-makhtutat; 1-0538): pp. 15-567.
        'musawwara' => [
            'label' => 'فهرس المخطوطات المصورة',
            'pattern' => 'فهرس المخطوطات المصوره',
            'volumes' => 3,
            'kind' => 'bibliography',
            'compiler' => 'فؤاد سید',
            'edition_label' => 'قاهره: معهد المخطوطات العربیة',
            'viewer' => [
                'catalog' => 'musawwara',
                'name' => 'فهرس المخطوطات المصورة',
                'first_pages' => [1 => 15],
                'last_pages' => [1 => 567],
            ],
        ],
        // Brockelmann's GAL, 1st edition (Weimar/Berlin 1898-1902; Google scans): vol. 1 lacks pp. 41 and 127. Its pages
        // are those of the 2nd edition too. Fankha sometimes gives a Supplement II page as «/2» (466/2, 492/2).
        'brockelmann' => [
            'label' => 'Geschichte der arabischen Litteratur',
            'pattern' => 'بروکلمان',
            'volumes' => 2,
            'kind' => 'bibliography',
            'compiler' => 'کارل بروکلمان',
            'edition_label' => 'وایمار و برلین، ۱۸۹۸–۱۹۰۲م',
            'viewer' => [
                'catalog' => 'brockelmann',
                'name' => 'بروکلمان',
                'last_pages' => [1 => 527, 2 => 714],
                'missing' => [1 => [41, 127]],
            ],
        ],
        // GAL Supplementband I-III (Leiden 1937-42; Digital Library of India scans); each scan ends a page short (976, 1048, 1330).
        'brockelmann-suppl' => [
            'label' => 'Geschichte der arabischen Litteratur، ذیل (Supplementband)',
            'pattern' => 'بروکلمان ذیل',
            'volumes' => 3,
            'kind' => 'bibliography',
            'compiler' => 'کارل بروکلمان',
            'edition_label' => 'لیدن: بریل، ۱۹۳۷–۱۹۴۲م',
            'viewer' => [
                'catalog' => 'brockelmann-suppl',
                'name' => 'بروکلمان، ذیل',
                'last_pages' => [1 => 975, 2 => 1047, 3 => 1329],
            ],
        ],
        // Storey's Persian Literature, vol. 1 (pages numbered on through its sections and fascicles): pp. 1-58 (Section I,
        // 1927, truncated scan), 61-235 (Section II fasc. 1, 1935, DLI 282580), 237-432 (fasc. 2, 1936, DLI 282579; step
        // 14.549) and 433-780 (fasc. 3, 1939; its p. 781 not scanned) are in hand; pp. 59, 60, 236 and Part 2 not. Of vol. 2
        // only Part 2, E. Medicine (1971, pp. 193-347, archive.org StoreyPersianLiteratureMedicine, step 14.572) is in hand:
        // one spread a leaf, the left page of leaf L is 2L + 184 (storey/medicine/v02.map.json).
        'storey' => [
            'label' => 'Persian Literature: A Bio-Bibliographical Survey',
            'pattern' => 'استوری',
            'volumes' => 3,
            'kind' => 'bibliography',
            'compiler' => 'چارلز امبروز استوری',
            'edition_label' => 'لندن: لوزاک، ۱۹۲۷–۱۹۵۳م',
            'viewer' => [
                'catalog' => 'storey',
                'name' => 'استوری',
                'first_pages' => [2 => 193],
                'last_pages' => [1 => 780, 2 => 347],
                'missing' => [1 => [59, 60, 236]],
            ],
        ],
        // Abd al-Aziz Tabataba'i's Maktabat al-Allama al-Hilli (Mu'assasat Al al-Bayt, Qom, published after his death):
        // khazaneha 1131, a typeset PDF with a text layer, leaf = page; 22 of Fankha's 26 citations name their work on
        // the very page. That layer spaces letters apart and drops ligatures («اء الدین» for «بهاء الدین»), so the site
        // has its page images only.
        'hilli' => [
            'label' => 'مکتبة العلامة الحلی',
            'pattern' => 'مکتبه العلامه الحلی',
            'volumes' => 1,
            'kind' => 'bibliography',
            'compiler' => 'سید عبدالعزیز طباطبائی',
            'edition_label' => 'قم: مؤسسة آل البیت لإحیاء التراث',
            'viewer' => [
                'catalog' => 'hilli',
                'name' => 'مکتبة العلامة الحلی',
                'last_pages' => [1 => 264],
            ],
        ],
        // Golchin-Ma'ani's Tarikh-e tazkereh-ha-ye farsi (two volumes) from Noor's History database, and Aqa Bozorg's
        // Mosaffa al-maqal (one volume, his authors of rijal books) from its Aqa Bozorg database (step 14.68,
        // scripts/sources/noor_reference_books.py): «تاریخ تذکره‌های فارسی 136/1», «مصفی المقال 245», «مصفی المقال ص 245».
        'tazkira' => [
            'label' => 'تاریخ تذکره‌های فارسی',
            'pattern' => 'تاریخ تذکره(?:\x{200C}|\s)?های فارسی',
            'volumes' => 2,
            'kind' => 'bibliography',
            'compiler' => 'احمد گلچین معانی',
            'edition_label' => 'چاپ دوم، تهران، ۱۳۶۳ش',
            // volume 1's scan (step 14.780): archive.org's copy of this printing, leaf = page + 18; volume 2 has text
            // only, its source_volumes row without a facsimile_code, so its citations open the page text
            'viewer' => [
                'catalog' => 'tazkira',
                'name' => 'تاریخ تذکره‌های فارسی',
                'last_pages' => [1 => 765],
            ],
            'text' => [
                'catalog' => 'tazkira',
                'name' => 'تاریخ تذکره‌های فارسی',
                'last_pages' => [1 => 765, 2 => 867],
                'bare' => false,
            ],
        ],
        'mosaffa' => [
            'label' => 'مصفی المقال فی مصنفی علم الرجال',
            'pattern' => 'مصفی المقال(?: فی مصنفی علم الرجال)?',
            'volumes' => 1,
            'kind' => 'biographical',
            'compiler' => 'آقابزرگ تهرانی',
            'edition_label' => 'تهران، ۱۳۳۷ش',
            'text' => [
                'catalog' => 'mosaffa',
                'name' => 'مصفی المقال',
                'last_pages' => [1 => 619],
            ],
        ],
        // Aqa Bozorg's Tabaqat A'lam al-Shi'a in Dar Ihya' al-Turath's seventeen volumes (Beirut 1430 AH), as text from
        // Noor (step 14.81): a century a volume, the 13th (الکرام البررة) in volumes 10-12 and the 14th (نقباء البشر) in
        // 13-17, keeping the old printing's pages. Fankha cites the old printing only, by its parts' names and pages
        // («نقباء البشر 245/1», «الکرام البررة: 310/2») or the century («طبقات اعلام الشیعه قرن 13: 245»), so no citation
        // reads as a page of this one (the pattern matches nothing) and sources:link-earlier-edition tabaqat old ties
        // a work to its author's life: on the cited page of the century's volumes, else anywhere in them; a citation
        // without its century takes the author's death year's. A citation that names its century opens the page all
        // the same (step 14.239): BibliographyLinks::centurySpans reads it by «earlier.old» below, apart from the pattern.
        'tabaqat' => [
            'label' => 'طبقات أعلام الشیعة',
            'pattern' => '(?!)',
            'volumes' => 17,
            'kind' => 'biographical',
            'compiler' => 'آقابزرگ تهرانی',
            'edition_label' => 'دار إحیاء التراث العربی، بیروت، ۱۴۳۰ق',
            // page images (step 14.86): the seventeen volumes' scans on archive.org (scripts/facsimile/tabaqat_page_mapping.json)
            'viewer' => [
                'catalog' => 'tabaqat',
                'name' => 'طبقات أعلام الشیعة',
                'first_pages' => [11 => 488, 14 => 488, 15 => 928, 16 => 1290],
                'last_pages' => [
                    1 => 334, 2 => 207, 3 => 342, 4 => 209, 5 => 242, 6 => 225, 7 => 278, 8 => 648, 9 => 838, 10 => 461,
                    11 => 834, 12 => 650, 13 => 465, 14 => 901, 15 => 1278, 16 => 1661, 17 => 608,
                ],
            ],
            'text' => [
                'catalog' => 'tabaqat',
                'name' => 'طبقات أعلام الشیعة',
                'last_pages' => [1 => 334, 2 => 207, 3 => 342, 4 => 209, 5 => 242, 6 => 225, 7 => 278, 8 => 648, 9 => 838,
                    10 => 461, 11 => 834, 12 => 650, 13 => 465, 14 => 901, 15 => 1278, 16 => 1661, 17 => 608],
                'bare' => false,
            ],
            'earlier' => [
                'old' => [
                    'label' => 'چاپ کهنه (جزءها و سده‌ها)',
                    'like' => ['%طبقات%علام%', '%نقباء البشر%', '%البررة%', '%البرره%', '%المنتشرة%', '%النضرة%', '%الداثر%',
                        '%اللامع%', '%الراهنة%', '%الساطعة%', '%الثقات العيون%', '%الثقات العیون%', '%النابس%', '%نوابغ الروا%'],
                    'pattern' => 'طبقات [اأ]علام الش[یي]ع[هة]|نقباء البشر|[کك]رام البرر[هة]|ال[کك]وا[کك]ب المنتشر[هة]|الروض[هة] النضر[هة]'
                        . '|[اإ]ح[یي]اء الداثر|الض[یي]اء اللامع|الحقائق الراهن[هة]|الانوار الساطع[هة]|الأنوار الساطع[هة]|الثقات الع[یي]ون'
                        . '|النابس|نوابغ الروا[ةه]',
                    'places' => 'centuries',
                    'names' => [
                        'نقباء البشر' => 14, '[کك]رام البرر[هة]' => 13, 'ال[کك]وا[کك]ب المنتشر[هة]' => 12, 'الروض[هة] النضر[هة]' => 11,
                        '[اإ]ح[یي]اء الداثر' => 10, 'الض[یي]اء اللامع' => 9, 'الحقائق الراهن[هة]' => 8, 'ال[اأ]نوار الساطع[هة]' => 7,
                        'الثقات الع[یي]ون' => 6, 'النابس' => 5, 'نوابغ الروا[ةه]' => 4,
                    ],
                    'centuries' => [4 => [1], 5 => [2], 6 => [3], 7 => [4], 8 => [5], 9 => [6], 10 => [7], 11 => [8], 12 => [9],
                        13 => [10, 11, 12], 14 => [13, 14, 15, 16, 17]],
                ],
            ],
        ],
        // Dar al-Hadith's union catalogue of the manuscripts of hadith and its sciences (twelve volumes, Qom 1382 Sh), as text
        // from Noor (step 14.87): a work a numbered entry with its copies. Fankha writes «فهرستگان حدیث 461/1-462»,
        // «فهرستگان نسخه‌های خطی حدیث 245/3», «فهرستگان نسخه‌های خطی حدیث و علوم حدیث شیعه 12/2» or «… ج 2، ص 12».
        'hadith-mss' => [
            'label' => 'فهرستگان نسخه‌های خطی حدیث و علوم حدیث شیعه',
            'pattern' => 'فهرستگان(?: نسخه(?:\x{200C}|\s)?های)?(?: خطی)? حدیث(?:\s*و?\s*علوم حدیث شیعه)?',
            'volumes' => 12,
            'kind' => 'bibliography',
            'compiler' => 'علی صدرایی خویی',
            'publisher' => 'دار الحدیث',
            'edition_label' => 'قم، ۱۳۸۲ش',
            // page images (steps 14.860 and 14.865): maps in ../fahares-sources/hadith-mss-scan/vNN.map.json. The indexes
            // and lists of sources at the end of volumes 1, 7, 10 and 12 are in the images and not in the text; the blank
            // pp. 2 and 4 of volume 7 in neither
            'viewer' => [
                'catalog' => 'hadith-mss',
                'name' => 'فهرستگان حدیث',
                'last_pages' => [1 => 554, 2 => 468, 3 => 488, 4 => 536, 5 => 543, 6 => 576, 7 => 536, 8 => 657, 9 => 659, 10 => 624,
                    11 => 597, 12 => 635],
                'missing' => [7 => [2, 4]],
            ],
            'text' => [
                'catalog' => 'hadith-mss',
                'name' => 'فهرستگان حدیث',
                'last_pages' => [1 => 492, 2 => 468, 3 => 488, 4 => 536, 5 => 543, 6 => 576, 7 => 172, 8 => 657, 9 => 659, 10 => 410,
                    11 => 597, 12 => 134],
                'bare' => false,
            ],
        ],
        // Two books of lives, as text from Noor (item 86, step 14.20); an entry is a person, and Fankha cites the page of
        // a work's author, so a work is tied to its author's life as a mention (ItemMatcher::matchLife). A'yan al-Shi'a in
        // Dar al-Ta'aruf's ten volumes (Beirut 1403 AH): «اعیان الشیعة 408/9»; not «طبقات اعیان الشیعه» or «مستدرکات
        // اعیان الشیعه», other books, nor «223/45», a part of the old printing in 56 parts, which has no volume here.
        'ayan' => [
            'label' => 'أعیان الشیعة',
            'pattern' => 'اعیان الشیعه(?: چ(?:اپ)? (?:بیروت|جدید))?',
            'volumes' => 10,
            'kind' => 'biographical',
            'compiler' => 'سید محسن امین',
            'edition_label' => 'دار التعارف، بیروت، ۱۴۰۳ق',
            'text' => [
                'catalog' => 'ayan',
                'name' => 'اعیان الشیعة',
                'last_pages' => [1 => 677, 2 => 625, 3 => 671, 4 => 634, 5 => 498, 6 => 474, 7 => 471, 8 => 475, 9 => 450, 10 => 447],
                'bare' => false,
            ],
            // The 56-part first printing, «اعیان الشیعة 223/45» or «اعیان الشیعه 30: 111» (item 116): where each part
            // begins in the ten volumes, read from the index volume's table (Noor 03265_011, «بداية الجزء …»); parts
            // 1 and 15 read by hand. The work is looked for in its author's life in that part.
            'earlier' => [
                'parts' => [
                    'label' => 'چاپ ۵۶ جزئی',
                    'like' => ['%عیان%', '%عيان%'],
                    'pattern' => 'اعیان الشیعه',
                    'except' => 'مستدرک|طبقات اعیان',
                    'places' => 'parts',
                    'parts' => [
                    1 => [1, 1], 2 => [1, 218], 3 => [1, 323], 4 => [1, 563], 5 => [2, 85], 6 => [2, 251],
                    7 => [2, 373], 8 => [2, 495], 9 => [3, 5], 10 => [3, 128], 11 => [3, 251], 12 => [3, 377],
                    13 => [3, 482], 14 => [3, 569], 15 => [4, 5], 16 => [4, 118], 17 => [4, 225], 18 => [4, 300],
                    19 => [4, 389], 20 => [4, 538], 21 => [5, 5], 22 => [5, 114], 23 => [5, 221], 24 => [5, 331],
                    25 => [5, 409], 26 => [6, 5], 27 => [6, 110], 28 => [6, 207], 29 => [6, 263], 30 => [6, 326],
                    31 => [6, 429], 32 => [7, 5], 33 => [7, 100], 34 => [7, 188], 35 => [7, 237], 36 => [7, 326],
                    37 => [7, 405], 38 => [8, 5], 39 => [8, 60], 40 => [8, 144], 41 => [8, 294], 42 => [8, 442],
                    43 => [9, 149], 44 => [9, 290], 45 => [9, 414], 46 => [10, 46], 47 => [10, 105], 48 => [10, 163],
                    49 => [10, 219], 50 => [10, 248], 51 => [10, 280], 52 => [10, 323],
                    ],
                ],
            ],
        ],
        // Rawdat al-Jannat in Isma'iliyan's eight volumes (Qom 1390 AH): «روضات الجنات 106/7», «روضات 88/4». A page without
        // its volume, «روضات الجنات 409», is of the one-volume lithograph (bare).
        'rawdat' => [
            'label' => 'روضات الجنات فی احوال العلماء و السادات',
            'pattern' => 'روضات(?: الجنات| الجناب)?',
            'volumes' => 8,
            'kind' => 'biographical',
            'compiler' => 'محمدباقر موسوی خوانساری',
            'edition_label' => 'اسماعیلیان، قم، ۱۳۹۰ق',
            'text' => [
                'catalog' => 'rawdat',
                'name' => 'روضات الجنات',
                'last_pages' => [1 => 440, 2 => 442, 3 => 456, 4 => 479, 5 => 466, 6 => 398, 7 => 404, 8 => 286],
                'bare' => false,
            ],
            // The one-volume lithograph, «روضات الجنات 552» (item 116): both printings keep one order, so its pages
            // fall between these, read in the page texts ([lithograph page, volume, page]); the work is looked for in
            // its author's life within «window» pages of the place.
            'earlier' => [
                'lithograph' => [
                    'label' => 'چاپ سنگی',
                    'like' => ['%روضات%'],
                    'pattern' => 'روضات(?: الجنات| الجناب)?',
                    'except' => 'روضاتی|روضات الجنان',
                    'places' => 'anchors',
                    'anchors' => [[1, 1, 1], [139, 2, 157], [145, 2, 175], [147, 2, 183], [171, 2, 273], [180, 2, 300], [301, 4, 8],
                        [401, 4, 404], [552, 6, 209], [602, 6, 292]],
                    'window' => 100,
                ],
            ],
        ],
        // Mu'jam al-Turath al-Kalami (Qom 1423 AH, five volumes) and Mawsu'at Tabaqat al-Fuqaha (Qom 1418 AH, fourteen
        // volumes and an introduction), as text from Noor (item 86, step 14.35); both number their entries, a work in
        // the first and a jurist in the second. Fankha writes «معجم التراث الکلامی 126/1» and «… 1/79»; and «موسوعة
        // طبقات الفقهاء 861/14», never «طبقات الفقهاء» alone, which is al-Shirazi's or another's book.
        'kalam-turath' => [
            'label' => 'معجم التراث الکلامی',
            'pattern' => 'معجم التراث ال?کلامی',
            'volumes' => 5,
            'kind' => 'bibliography',
            'compiler' => 'مؤسسه امام صادق (ع)',
            'edition_label' => 'قم، ۱۴۲۳ق',
            // page images (step 14.840): the five volumes' scans, leaf = page + 1, in volume 5 leaf = page from p. 7 on
            // (its blank p. 6 is not scanned); maps in ../fahares-sources/kalam-turath-scan/v0N.map.json
            'viewer' => [
                'catalog' => 'kalam-turath',
                'name' => 'معجم التراث الکلامی',
                'last_pages' => [1 => 568, 2 => 493, 3 => 570, 4 => 576, 5 => 540],
                'missing' => [5 => [6]],
            ],
            'text' => [
                'catalog' => 'kalam-turath',
                'name' => 'معجم التراث الکلامی',
                'last_pages' => [1 => 568, 2 => 493, 3 => 570, 4 => 576, 5 => 540],
                'bare' => false,
            ],
        ],
        'fuqaha' => [
            'label' => 'موسوعة طبقات الفقهاء',
            'pattern' => 'موسوعه طبقات الفقهاء',
            'volumes' => 14,
            'kind' => 'biographical',
            'compiler' => 'مؤسسه امام صادق (ع)',
            'edition_label' => 'قم، ۱۴۱۸ق',
            // page images (step 14.86): the fourteen volumes' scans on archive.org (scripts/facsimile/fuqaha_page_mapping.json)
            'viewer' => [
                'catalog' => 'fuqaha',
                'name' => 'موسوعة طبقات الفقهاء',
                'last_pages' => [
                    1 => 556, 2 => 654, 3 => 639, 4 => 508, 5 => 380, 6 => 372, 7 => 356, 8 => 271, 9 => 328, 10 => 357,
                    11 => 461, 12 => 502, 13 => 762, 14 => 1111,
                ],
            ],
            'text' => [
                'catalog' => 'fuqaha',
                'name' => 'موسوعة طبقات الفقهاء',
                // a life is headed by its subject's nisba or title; his name comes at its opening
                'openings' => true,
                'last_pages' => [1 => 556, 2 => 654, 3 => 639, 4 => 508, 5 => 380, 6 => 372, 7 => 356, 8 => 271, 9 => 328, 10 => 357,
                    11 => 461, 12 => 502, 13 => 762, 14 => 1111],
                'bare' => false,
            ],
        ],
        // Mohammad-Hosein Amini's Aghaz-nameh, an index of manuscripts by their incipits (Mar'ashi Library, Qom 1385 Sh,
        // four volumes: Arabic alef to al-hamd, Arabic al-hamd to ya, Persian, Turkish), made by
        // sources:import-bibliography-names (step 14.681, backlog item 199). Page images from the Telegram channel
        // khazaneha (2111-2114), no text layer; every leaf's printed number read into
        // ../fahares-sources/aghaznameh/maps/vNN.map.json. Fankha writes «آغازنامه 184/2» (page/volume); the name has no
        // space, as «آغاز نامه 13 بیت اول …» in Fankha is the opening of a letter, not this book.
        'aghaznameh' => [
            'label' => 'آغازنامه',
            'pattern' => 'اغازنامه',
            'volumes' => 4,
            'kind' => 'bibliography',
            'compiler' => 'محمدحسین امینی',
            'publisher' => 'کتابخانۀ بزرگ حضرت آیت‌الله العظمی مرعشی نجفی',
            'edition_label' => 'قم، ۱۳۸۵ش',
            'viewer' => [
                'catalog' => 'aghaznameh',
                'name' => 'آغازنامه',
                'last_pages' => [1 => 800, 2 => 800, 3 => 1056, 4 => 264],
                // not in the scan: the leaves after p. 725, p. 749 (vol. 3) and p. 229 (vol. 4) are a page pair further on
                'missing' => [3 => [726, 727, 750, 751], 4 => [230, 231]],
            ],
        ],
        // Eight reference books useful to those who work with manuscripts (step 14.823), images and, for Mottaqi's, page texts;
        // they are made by sources:backfill --only=registry alone. Leaf maps in ../fahares-sources/{code}/vNN.map.json.
        // Only the first two are cited by Fankha; the pattern (?!) of a book matches nothing.
        //
        // The index of names of the Dharia (University of Tehran 1377 Sh), its pages running on through three volumes:
        // «فهرست اعلام الذریعه 390/1». The name must not be read as the Dharia itself.
        'dharia-alam' => [
            'label' => 'فهرس أعلام الذریعة إلی تصانیف الشیعة',
            'pattern' => 'فهر(?:س|ست) اعلام (?:ال)?ذریعه(?: الی تصانیف الشیعه)?',
            'volumes' => 3,
            'kind' => 'bibliography',
            'language' => 'ar',
            'compiler' => 'علی‌نقی منزوی و فرزندان و نوادگان مؤلف الذریعة',
            'publisher' => 'انتشارات دانشگاه تهران',
            'edition_label' => 'تهران، ۱۳۷۷ش',
            'description' => 'نمایۀ نام‌های الذریعة در سه جلد با شماره‌گذاری پیوسته: برای هر شخص، جلد و صفحه‌های الذریعة که نامش در آن‌ها آمده است. ج ۱: آ تا الرئیس محمد، ج ۲: ز تا ف، ج ۳: ق تا ی.',
            'viewer' => [
                'catalog' => 'dharia-alam',
                'name' => 'فهرس أعلام الذریعة',
                // no runs: Fankha's one «200/3» is on no p. 200 of the book, and must not open volume 1
                'first_pages' => [2 => 917, 3 => 1809],
                'last_pages' => [1 => 916, 2 => 1808, 3 => 2692],
                // blank leaves in the scan
                'missing' => [1 => [840, 841, 844, 845, 848, 849, 852, 853]],
            ],
        ],
        // Anjum Hamid's index of the titles and persons of Ahmad Munzavi's Union Catalogue of Persian Manuscripts in Pakistan
        'pakistan-rahnama' => [
            'label' => 'راهنمای فهرست مشترک نسخه‌های خطی فارسی پاکستان',
            'pattern' => 'راهنمای فهرست مشترک(?: نسخه ?های خطی فارسی)? پاکستان',
            'volumes' => 1,
            'kind' => 'other',
            'compiler' => 'انجم حمید',
            'publisher' => 'مرکز تحقیقات فارسی ایران و پاکستان',
            'edition_label' => 'اسلام‌آباد، ۱۳۷۷ش',
            'description' => 'نمایۀ کتاب‌ها و کسان فهرست مشترک نسخه‌های خطی فارسی پاکستان، تألیف احمد منزوی، با شمارۀ جلد و صفحۀ آن.',
            'viewer' => [
                'catalog' => 'pakistan-rahnama',
                'name' => 'راهنمای مشترک پاکستان',
                'last_pages' => [1 => 936],
                'missing' => [1 => [356]],
            ],
        ],
        // The lists of libraries and collections of the first volume of Sezgin's Geschichte, translated by Changiz Pahlavan:
        // a book of its own, not a volume of sezgin-fa (Khane-ye Ketab)
        'sezgin-ketabkhaneha' => [
            'label' => 'تاریخ نگارش‌های عربی ۱: کتابخانه‌ها و مجموعه‌های نسخه‌های خطی عربی در جهان',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'bibliography',
            'compiler' => 'فؤاد سزگین، ترجمۀ چنگیز پهلوان',
            'publisher' => 'انتشارات معارف',
            'edition_label' => '۱۳۶۶ش',
            'description' => 'کتابخانه‌ها و مجموعه‌های دارای نسخۀ خطی عربی به ترتیب کشور و شهر، با فهرست‌های چاپ‌شدۀ هر یک، همراه با کتاب‌شناسی علوم قرآنی، حدیث، تاریخ‌نگاری، فقه، کلام و تصوف.',
            'viewer' => [
                'catalog' => 'sezgin-ketabkhaneha',
                'name' => 'کتابخانه‌های سزگین',
                'last_pages' => [1 => 543],
            ],
        ],
        'dalil-maktabat' => [
            'label' => 'دلیل مکتبات المخطوطات فی الوطن العربی',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'other',
            'language' => 'ar',
            'compiler' => 'محمد محمد عارف، با مقدمۀ فیصل الحفیان',
            'publisher' => 'معهد المخطوطات العربیة',
            'edition_label' => 'القاهرة، ۱۴۲۲ق/۲۰۰۱م',
            'description' => 'راهنمای کتابخانه‌های دارای نسخۀ خطی در کشورهای عربی: نشانی، شمار نسخه‌ها، فهرست‌ها و خدمات هر کتابخانه.',
            'viewer' => [
                'catalog' => 'dalil-maktabat',
                'name' => 'دلیل مکتبات المخطوطات',
                'last_pages' => [1 => 294],
            ],
        ],
        // The fourth edition, in one volume; Fankha cites an earlier one in two («فهرس التراث 298/1»), whose pages are others,
        // so the name is not read
        'fihris-turath' => [
            'label' => 'فهرس التراث',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'bibliography',
            'language' => 'ar',
            'compiler' => 'السید محمد حسین الحسینی الجلالی',
            'publisher' => 'دار الولاء',
            'edition_label' => 'بیروت، الطبعة الرابعة، ۱۴۳۶ق/۲۰۱۵م',
            'description' => 'مؤلفان شیعه به ترتیب سده‌ها، با آثار هر یک و نسخه‌های خطی و چاپ‌های آن‌ها. چاپ چهارم، در یک جلد.',
            'viewer' => [
                'catalog' => 'fihris-turath',
                'name' => 'فهرس التراث',
                'last_pages' => [1 => 1080],
                'missing' => [1 => [8]],
            ],
        ],
        'aqdam-makhtutat' => [
            'label' => 'أقدم المخطوطات العربیة فی مکتبات العالم',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'bibliography',
            'language' => 'ar',
            'compiler' => 'کورکیس عواد',
            'publisher' => 'وزارة الثقافة والإعلام، دار الرشید للنشر',
            'edition_label' => 'بغداد، ۱۹۸۲م',
            'description' => 'نسخه‌های خطی عربی نوشته‌شده از صدر اسلام تا سال ۵۰۰ هجری در کتابخانه‌های جهان: مصحف‌ها، کتاب مقدس، پاپیروس‌ها و کتاب‌ها.',
            'viewer' => [
                'catalog' => 'aqdam-makhtutat',
                'name' => 'أقدم المخطوطات',
                'last_pages' => [1 => 247],
            ],
        ],
        // The text ends on p. 64; the plates after it bear no number and stand as pp. 65-84
        'bayani-ketabshenasi' => [
            'label' => 'کتاب‌شناسی کتاب‌های خطی',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'other',
            'compiler' => 'مهدی بیانی، به کوشش حسین محبوبی اردکانی',
            'publisher' => 'انجمن آثار ملی',
            'edition_label' => 'تهران، ۱۳۵۳ش',
            'description' => 'راهنمای شناختن و فهرست کردن نسخۀ خطی: تقسیم‌بندی مطالب، کاغذ، خط، آرایش، جلد و توصیف نسخه، با بیست تصویر در پایان.',
            'viewer' => [
                'catalog' => 'bayani-ketabshenasi',
                'name' => 'کتاب‌شناسی کتاب‌های خطی',
                'last_pages' => [1 => 84],
            ],
        ],
        // The author's own typeset file: the pages left blank in it (the forewords and the empty backs) are not on the site.
        // Page texts by scripts/sources/pdf_glyph_pages.py.
        'fehrestname-iran' => [
            'label' => 'فهرست‌نامۀ ایران: کتاب‌شناسی فهرست‌های دست‌نویس‌های اسلامی در کتابخانه‌های ایران',
            'pattern' => '(?!)',
            'volumes' => 1,
            'kind' => 'bibliography',
            'compiler' => 'حسین متقی',
            'edition_label' => 'تهران، ۱۳۹۰ش',
            'description' => 'فهرستِ فهرست‌های نسخه‌های خطی ایران به ترتیب شهر و کتابخانه: فهرست‌های مستقل، مقاله‌ها و فهرست‌های منتشرنشده، با شمار نسخه‌های هر یک و نمایه‌های پدیدآوران، عنوان‌ها، کتابخانه‌ها و شهرها.',
            'viewer' => [
                'catalog' => 'fehrestname-iran',
                'name' => 'فهرست‌نامۀ ایران',
                'first_pages' => [1 => 3],
                'last_pages' => [1 => 648],
                'missing' => [1 => [4, 6, 7, 8, 36, 54, 462, 636, 640]],
            ],
        ],
    ],
];
