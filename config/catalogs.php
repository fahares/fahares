<?php

return [
    /*
     * Sources printed in more than one column, by source code: their page text (/sources/{code}/{volume}/page/{page}) is
     * set in as many columns, without following the print's own column break; a narrow screen has one, a middling one
     * at most two (backlog item 129). A number is the whole source's. An array gives the source's own number in `all`
     * (1 when left out) and, by volume number, the volume's number or its page ranges [from, to, columns] that differ:
     * an index in two columns at the end of a book in one, a preface in one before entries in two.
     *
     * Counted on every page image of the sources with page text (steps 14.623 and 14.832,
     * scripts/sources/page_columns.py), the edges seen by eye. A page of a source counted by column (Kashf, Sarkis,
     * Mushar, Mosaffa) is one column of the print and stays one; tables and lists of a title and its number are not
     * columns. Monzavi's volumes 2-10 have no page images to tell.
     */
    'columns' => [
        'fankha' => 2,
        'dena' => 2,
        'kahhala' => 2,
        'zirikli' => 3,
        'ayan' => 2,
        'rieu' => 2,
        'catalogue-af2952129bfd' => ['all' => 2, 20 => [[1, 8, 1]], 29 => [[919, 1046, 1]]], // Majlis
        'fehrestname-iran' => ['all' => 2, 1 => [[3, 54, 1]]],
        'monzavi' => [1 => [[63, 795, 2]]],
        // indexes
        'azhar' => [25 => [[7, 528, 2]], 26 => [[7, 671, 2]], 27 => [[7, 512, 2]], 28 => [[9, 527, 2]]],
        'brockelmann' => [2 => [[512, 688, 2]]],
        'brockelmann-suppl' => [3 => [[502, 1190, 2]]],
        'mujam-iraq' => [17 => [[5, 967, 2]], 18 => [[3, 771, 2]], 19 => [[5, 914, 2]], 20 => [[5, 855, 2]]],
        'storey' => [2 => [[341, 346, 2]]],
        'dharia' => [26 => [[319, 406, 2]]],
        'tabaqat' => [6 => [[195, 212, 2], [215, 222, 2]]],
        'zaydiyya' => [3 => [[177, 272, 2]]],
        'catalogue-8ebe2ad8f35a' => [1 => [[385, 410, 2]]], // Damghan
        'catalogue-8d53a4d57b75' => [1 => [[465, 474, 2]]], // Sadeq Ashkevari
        'catalogue-f0fe05d4ca84' => [2 => [[609, 619, 2]], 3 => [[947, 960, 2]], 4 => [[83, 258, 2]]], // Isfahan University
        'catalogue-b6b3ae39f183' => [1 => [[443, 456, 2]]], // al-Mu'ayyad
        'catalogue-b9897ff5222f' => [ // the National Library
            11 => [[761, 817, 2]], 12 => [[564, 577, 2]], 15 => [[311, 335, 2]], 16 => [[469, 491, 2]],
            17 => [[452, 483, 2]], 18 => [[383, 410, 2]], 19 => [[375, 410, 2]],
        ],
        // the articles and news of Turathuna set in two columns
        'catalogue-cddd31891851' => [
            7 => [[172, 218, 2], [386, 400, 2]], 9 => [[225, 239, 2]], 20 => [[106, 124, 2], [226, 238, 2]],
            22 => [[128, 166, 2], [205, 230, 2]], 23 => [[125, 148, 2], [221, 238, 2]], 24 => [[127, 153, 2], [238, 254, 2]],
            25 => [[103, 113, 2], [243, 254, 2]], 49 => [[231, 246, 2]], 50 => [[273, 313, 2], [457, 478, 2]],
            52 => [[243, 262, 2]], 68 => [[251, 271, 2]], 69 => [[403, 422, 2]], 71 => [[419, 438, 2]],
        ],
    ],

    /*
     * Page ranges inside a catalog that hold its addenda (استدراکات) rather than regular entries.
     * Records whose primary entry falls in one of these ranges are shown as addendum entries.
     */
    'addenda' => [
        'fankha' => [
            ['volume' => 34, 'from' => 969, 'to' => 985],
        ],
    ],

    /*
     * Printed catalogues of copies that introduce the work itself (step 14.378): its author with dates, its subject,
     * contents or chapters, its references in the bibliographies. A work's page shows the page of its first entry in
     * each of them, where the work is usually introduced, with links to its other pages (App\Support\WorkCatalogues).
     * Judged from sample pages of the 64 catalogues with page images; catalogues that give only the title and author
     * (Malek, Vaziri, Senate, Turathuna …) or only the copy (microfilm lists, albums) are left out.
     */
    'describe_works' => [
        'catalogue-4c7c0fc2e037', // فهرست نسخه‌های خطی کتابخانه عمومی آیت‌الله العظمی مرعشی نجفی
        'catalogue-56242973f0ee', // فهرست نسخه‌های عکسی کتابخانه مرعشی
        'catalogue-d0b9646d3e36', // فهرست نسخ خطی کتابخانه عمومی آیت‌الله گلپایگانی
        'catalogue-253dd9a6aff3', // فهرست نسخه‌های خطی کتابخانه دانشکده الهیات مشهد
        'catalogue-86c8a806d584', // فهرست کتب خطی کتابخانه مرکزی آستان قدس رضوی
        'catalogue-af2952129bfd', // فهرست کتابخانه مجلس شورای اسلامی
        'catalogue-459301b5ba0f', // فهرست کتب خطی کتابخانه مرکزی دانشگاه تهران
        'catalogue-b9897ff5222f', // فهرست نسخه‌های خطی کتابخانه ملی ایران
        'catalogue-0ebf22c6bcd9', // فهرست کتابخانه مدرسه عالی سپهسالار
        'catalogue-0158c1b6a580', // فهرست نسخه های خطی کتابخانه مرکزی و مرکز اسناد دانشگاه تهران
        'catalogue-e745d8f70fe2', // فهرست کتابخانه دانشگاه تهران (اهدایی مشکوه)
        'catalogue-2153c3d5f1cc', // فهرست کتب خطی کتابخانه دانشکده حقوق
        'catalogue-1f3ad1a2f1e5', // فهرست نسخه‌های خطی کتابخانه جامع گوهرشاد مشهد
        'catalogue-50ed622d9559', // فهرست نسخه‌های خطی کتابخانه مدرسه صدر بازار
        'catalogue-c9846fb18444', // فهرست کتابهای خطی کتابخانه حضرت شاهچراغ
        'catalogue-e3209510dc45', // فهرست کتب خطی کتابخانه‌های اصفهان (نفایس مخطوطات)
        'catalogue-87e2efc29ff5', // آشنایی با چند نسخه خطی (مدارس و کتابخانه‌های قم)
        'catalogue-37ef5a7d7428', // نشریه نسخه‌های خطی کتابخانه مرکزی دانشگاه تهران
        'catalogue-33a15e7808c5', // فهرست نسخه‌های خطی مرکز دائرةالمعارف بزرگ اسلامی
        'catalogue-e1a7c9ee7712', // فهرست نسخه‌های عکسی مرکز دائرةالمعارف بزرگ اسلامی
        'catalogue-0305e021af80', // فهرست نسخه‌های خطی کتابخانه امام صادق قزوین
        'catalogue-4ae9dc5de46a', // فهرست نسخه‌های خطی کتابخانه مدرسه مروی تهران
        'catalogue-508df9df7cd6', // فهرست کتب خطی کتابخانه آیت الله جلیلی (کرمانشاه)
        'catalogue-f6c46c30eab7', // فهرست نسخه‌های خطی کتابخانه حوزه علمیه امام صادق (ع) اردکان
        'catalogue-ed0e9f9b74ef', // فهرست نسخه‌های خطی مدرسه امام صادق (ع) چالوس
        'catalogue-42a263db2f70', // فهرست نسخه های خطی کتابخانه تخصصی مرکز تحقیقات دار الحدیث
        'catalogue-0c672e372d8f', // فهرست نسخه های خطی مدرسه امام عصر (عج) شیراز
        'catalogue-8c0430acd8f4', // فهرست کتابخانه دولتی تربیت تبریز،کتب خطی
        'catalogue-a9b6316e8d90', // فهرست کتب ادبی عرفانی خطی کاخ گلستان
        'catalogue-b6b3ae39f183', // فهرست مخطوطات مکتبة الخطیب الشیخ علی حیدر المؤید
        'catalogue-b2a058869779', // فهرست کتب خطی کتابخانه ملی فارس
        'catalogue-f0fe05d4ca84', // فهرست نسخه های خطی کتابخانه مرکزی و مرکز اسناد دانشگاه اصفهان
        'catalogue-7da93f513bb5', // فهرست نسخه‌های خطی مدرسه خاتم الانبیاء (صدر) بابل
        'catalogue-c0239bdf8fce', // فهرست نسخه های خطی کتابخانه مدرسه معمار باشی (تهران
        'catalogue-c55fd6cf6ef1', // فهرست نسخه های خطی کتابخانه حضرت آیة الله فاضل خوانساری
        'masjid-azam-ostadi', // فهرست نسخه‌های خطی کتابخانه مسجد اعظم قم
        'catalogue-a22177a37451', // فهرست نسخه‌های خطی چهار کتابخانه مشهد
        'catalogue-76caa4780724', // فهرست نسخه‌های خطی سه کتابخانه اصفهان
        'sepahsalar-motahhari', // فهرست نسخه‌های خطی مدرسۀ عالی شهید مطهری (سپهسالار سابق)
    ],
];
