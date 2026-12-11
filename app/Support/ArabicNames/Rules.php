<?php

namespace App\Support\ArabicNames;

/**
 * The Arabic spelling of a person's name by rule (step 14.642, backlog item 138): the draft shown on an Arabic page
 * until a language model or a person writes a better one. Every rule works on whole words from a list, never on a
 * letter wherever it stands: «حمزه» becomes «حمزة», «شاه» and «زاده» stay. The Persian name is only read.
 *
 * draft() gives the Arabic form with the rules that changed something and each change (rule, word, result), or null
 * for a name the rules should not touch (a note in the name, digits, a word of Persian prose).
 */
final class Rules
{
    /** Words that end in alef maqsura in Arabic */
    private const MAQSURA = ['موسی', 'عیسی', 'یحیی', 'مصطفی', 'مرتضی', 'مجتبی', 'مصلی', 'اعلی', 'کبری', 'صغری', 'لیلی', 'سلمی', 'مثنی', 'معلی', 'مرتجی', 'مقتدی', 'مهتدی', 'مکتفی', 'هدی', 'الهدی'];

    /** Words written with a hamza in Arabic */
    private const HAMZA = [
        'احمد' => 'أحمد', 'ابراهیم' => 'إبراهيم', 'اسماعیل' => 'إسماعيل', 'اسمعیل' => 'إسماعيل', 'اسحاق' => 'إسحاق', 'اسحق' => 'إسحاق',
        'ابو' => 'أبو', 'ابی' => 'أبي', 'ابا' => 'أبا', 'اسد' => 'أسد', 'امین' => 'أمين', 'امیر' => 'أمير', 'اسعد' => 'أسعد',
        'اکبر' => 'أكبر', 'اصغر' => 'أصغر', 'اشرف' => 'أشرف', 'افضل' => 'أفضل', 'اکمل' => 'أكمل', 'انور' => 'أنور', 'امجد' => 'أمجد',
        'ادریس' => 'إدريس', 'الیاس' => 'إلياس', 'ایوب' => 'أيوب', 'امام' => 'إمام', 'ادهم' => 'أدهم', 'ارشد' => 'أرشد', 'اویس' => 'أويس',
        'اسامه' => 'أسامة', 'امان' => 'أمان', 'انس' => 'أنس', 'ابان' => 'أبان', 'اسلام' => 'إسلام', 'اسکندر' => 'إسكندر', 'اصیل' => 'أصيل', 'اعلی' => 'أعلى',
        'مومن' => 'مؤمن', 'موید' => 'مؤيد', 'عایشه' => 'عائشة', 'رییس' => 'رئيس', 'رئیس' => 'رئيس', 'قائم' => 'قائم', 'قایم' => 'قائم',
        'اصفهانی' => 'أصفهاني', 'اردبیلی' => 'أردبيلي', 'استرآبادی' => 'أسترآبادي', 'استرابادی' => 'أسترآبادي', 'اردستانی' => 'أردستاني',
        'انصاری' => 'أنصاري', 'اموی' => 'أموي', 'اندلسی' => 'أندلسي', 'ازدی' => 'أزدي', 'اسدی' => 'أسدي', 'ارموی' => 'أرموي', 'اهوازی' => 'أهوازي',
    ];

    /** Words that end in teh marbuta in Arabic; a final «ه» of any other word stays */
    private const MARBUTA = [
        'حمزه', 'طلحه', 'عبیده', 'علامه', 'خلیفه', 'سلمه', 'فاطمه', 'خدیجه', 'رقیه', 'امامه', 'عکرمه', 'علقمه', 'قتاده', 'عطیه', 'معاویه',
        'حنظله', 'ثعلبه', 'خزیمه', 'حارثه', 'عروه', 'ربیعه', 'شعبه', 'قتیبه', 'عماره', 'حذیفه', 'جبله', 'عقبه', 'عتبه', 'شیبه', 'میسره',
        'زراره', 'مغیره', 'حجه', 'ثقه', 'عمده', 'قدوه', 'زبده', 'نخبه', 'صفوه', 'الدوله', 'السلطنه', 'المله', 'الشریعه', 'الخلافه',
        'السلطنه', 'الائمه', 'الامه', 'الحکمه', 'النبوه', 'الولایه', 'مکه', 'کوفه', 'حله', 'بصره', 'مدینه',
    ];

    /** «رحمت الله» is «رحمة الله»: only these words, and only right before «الله» */
    private const TEH_BEFORE_ALLAH = ['رحمت', 'نعمت', 'هبت', 'عنایت', 'هدایت', 'عزت', 'قدرت', 'نصرت', 'برکت', 'حجت', 'آیت', 'حشمت', 'عصمت', 'صفوت', 'خیرت'];

    /** Second halves that Persian writes joined to the first: «نصیرالدین» is «نصير الدين» */
    private const JOINED_TAILS = ['الدین', 'الله', 'الاسلام', 'الملک', 'الدوله', 'السلطنه', 'الزمان', 'الحق', 'العابدین', 'الممالک', 'العلماء', 'الملوک', 'الشریعه', 'الائمه', 'السادات', 'الحکماء', 'الاطباء', 'الذاکرین', 'الواعظین', 'المحققین', 'المتکلمین', 'التجار', 'الرعایا', 'الکتاب', 'الشعراء'];

    /** Titles that take the article in Arabic */
    private const TITLES = ['سید' => 'السيد', 'شیخ' => 'الشيخ', 'حاج' => 'الحاج', 'حاجی' => 'الحاج', 'ملا' => 'الملا', 'آخوند' => 'الآخوند', 'مولی' => 'المولى', 'علامه' => 'العلامة'];

    /** Words with a Persian letter that Arabic writes in a settled way; any other such word outside a nisba stops the rules */
    private const PERSIAN_WORDS = ['بیگ', 'پاشا', 'چلبی'];

    /** Words for «son of» between two names */
    private const SON = ['پسر', 'فرزند', 'ولد'];

    /** Words ending in «ی» that are not a nisba, so take no article */
    private const NOT_NISBA = [
        'علی', 'مهدی', 'هادی', 'تقی', 'نقی', 'رضی', 'ولی', 'نبی', 'صفی', 'زکی', 'باقی', 'غنی', 'قلی', 'ابی', 'بنی', 'ذی', 'فی', 'وصی', 'غازی',
        'راضی', 'شافی', 'کافی', 'وافی', 'صافی', 'لطفی', 'فهمی', 'حلمی', 'شکری', 'صبری', 'فوزی', 'رمزی', 'حسنی', 'شوقی', 'فتحی', 'سامی', 'حقی',
        'وهبی', 'صدقی', 'نوری', 'فکری', 'بدری', 'حمدی', 'رشدی', 'خیری', 'مجدی', 'زینی', 'محیی', 'محی', 'قاضی', 'میرزائی', 'حاجی', 'مولی',
        'بیگی', 'وردی', 'بردی', 'ویردی', 'قوی', 'سخی', 'بهی', 'تقی', 'جدی', 'کی', 'بی', 'بی‌بی', 'بیبی', 'گلی', 'خلیلی', 'شادی', 'بابائی',
        'هندی‌خان', 'ربی', 'عالی', 'والی', 'ثانی', 'هانی', 'عدی', 'قصی', 'لؤی', 'ثابتی', 'صبحی', 'ناجی', 'راجی', 'ساقی', 'داعی', 'راعی',
    ];

    /** A name with one of these is not a plain name: the rules leave it to a person or the model */
    private const PROSE = ['برای', 'تا', 'از', 'در', 'که', 'با', 'یا', 'شاید', 'احتمالا', 'قرن', 'سده', 'سال', 'مشهور', 'معروف', 'ملقب', 'متخلص', 'نامعلوم', 'ناشناس', 'و', 'اخوی', 'برادر', 'داماد', 'نوه', 'نواده', 'شاگرد', 'همشیره', 'زوجه', 'والد', 'بیتا', 'دیگران', 'نامشخص', 'کاتب', 'مؤلف', 'مولف'];

    /** @return array{name: string, rules: string[], changes: list<array{0: string, 1: string, 2: string}>}|null */
    public static function draft(string $name): ?array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 90 || preg_match('/[0-9۰-۹٠-٩()\[\]«»:؛\/?؟=]|[A-Za-z]/u', $name)) {
            return null;
        }
        $words = explode(' ', str_replace('،', ' ، ', $name));
        $words = array_values(array_filter($words, fn ($w) => $w !== ''));
        if (array_intersect($words, self::PROSE)) {
            return null;
        }

        $rules = [];
        $out = [];
        $last = count($words) - 1;
        foreach ($words as $i => $word) {
            if ($word === '،') {
                $out[] = '،';

                continue;
            }
            if (str_contains($word, "\u{200c}")) {
                return null; // a half-space word is Persian morphology: not for a rule
            }
            $next = $words[$i + 1] ?? null;
            $prev = $i > 0 ? $words[$i - 1] : null;

            // «son of» between two names
            if (in_array($word, self::SON, true) && $i > 0 && $i < $last && $prev !== '،' && $next !== '،') {
                $out[] = 'بن';
                $rules[] = ['son', $word, 'بن'];

                continue;
            }
            if (isset(self::TITLES[$word]) && $i < $last && $next !== '،') {
                $out[] = self::TITLES[$word];
                $rules[] = ['title', $word, self::TITLES[$word]];

                continue;
            }
            if (preg_match('/[پچژگ]/u', $word) && ! in_array($word, self::PERSIAN_WORDS, true) && ! self::isNisba($word)) {
                return null; // «شاگرد», «بزرگ», «تلگرافخانه»: a Persian word, to be put into Arabic by someone who reads it
            }
            if ($word === 'ابو' && in_array($prev, ['بن', 'ابن'], true) || preg_match('/^ابو(ال.{2,})$/u', $word) && in_array($prev, ['بن', 'ابن'], true)) {
                $rules[] = ['abi', $word, 'ابی' . mb_substr($word, 3)];
                $word = 'ابی' . mb_substr($word, 3); // «بن ابوالحسن» is «بن أبي الحسن»
            }
            $parts = self::split($word);
            if (count($parts) > 1) {
                $rules[] = ['joined', $word, implode(' ', $parts)];
            }
            foreach ($parts as $n => $part) {
                $out[] = self::word($part, $parts[$n + 1] ?? $next, $rules);
            }
            // «نجف آبادی» is one nisba, «النجف آبادي»: the article goes on the first word
            if ($next === 'آبادی' && count($parts) === 1 && ! str_starts_with($word, 'ال')) {
                $rules[] = ['nisba', $word . ' آبادی', 'ال' . end($out) . ' آبادي'];
                $out[count($out) - 1] = 'ال' . end($out);
            }
        }

        $text = str_replace(' ،', '،', implode(' ', $out));

        return ['name' => $text, 'rules' => array_values(array_unique(array_column($rules, 0))), 'changes' => $rules];
    }

    /** «عبدالله» → «عبد», «الله»; «ابوالقاسم» → «ابو», «القاسم»; «نصیرالدین» → «نصیر», «الدین». */
    private static function split(string $word): array
    {
        if (preg_match('/^(عبد|ابو|ابی|ابا|ذو|ذی)(ال.{2,})$/u', $word, $m)) {
            return [$m[1], $m[2]];
        }
        if (preg_match('/^(ابو)(?!ال)(.{3,})$/u', $word, $m) && ! str_ends_with($word, 'ی') || preg_match('/^(ابی)(طالب)$/u', $word, $m)) {
            return [$m[1], $m[2]]; // «ابوطالب», «ابوعبیده»
        }
        foreach (self::JOINED_TAILS as $tail) {
            if ($word !== $tail && str_ends_with($word, $tail) && mb_strlen($word) - mb_strlen($tail) >= 2 && ! str_starts_with($word, 'ال')) {
                return [mb_substr($word, 0, mb_strlen($word) - mb_strlen($tail)), $tail];
            }
        }

        return [$word];
    }

    private static function word(string $word, ?string $next, array &$rules): string
    {
        if (in_array($word, self::TEH_BEFORE_ALLAH, true) && $next === 'الله') {
            $rules[] = ['teh', $word, self::letters(mb_substr($word, 0, -1)) . 'ة'];

            return self::letters(mb_substr($word, 0, -1)) . 'ة';
        }
        if (in_array($word, self::MAQSURA, true)) {
            $rules[] = ['maqsura', $word, self::letters(mb_substr($word, 0, -1)) . 'ى'];

            return self::letters(mb_substr($word, 0, -1)) . 'ى';
        }
        $article = '';
        $bare = $word;
        if (str_starts_with($word, 'ال') && mb_strlen($word) > 4) {
            $article = 'ال';
            $bare = mb_substr($word, 2);
        }
        $nisba = $article === '' && $word !== 'آبادی' && self::isNisba($word);
        if (preg_match('/^(.+ا)[یئ]ی$/u', $bare, $m)) {
            $bare = $m[1] . 'ئی'; // «کربلایی» is «الكربلائي»
        }
        if (isset(self::HAMZA[$bare])) {
            $rules[] = ['hamza', $bare, self::HAMZA[$bare]];
            $bare = self::HAMZA[$bare];
        } elseif (in_array($word, self::MARBUTA, true) || in_array($bare, self::MARBUTA, true)) {
            $rules[] = ['marbuta', $bare, self::letters(mb_substr($bare, 0, -1)) . 'ة'];
            $bare = mb_substr($bare, 0, -1) . 'ة';
        }
        if ($nisba) {
            $rules[] = ['nisba', $word, 'ال' . self::letters($bare)];
            $article = 'ال';
        }
        if (preg_match('/[پچژگ]/u', $bare)) {
            $rules[] = ['persian-letter', $bare, self::letters($bare)];
        }

        return $article . self::letters($bare);
    }

    /** A word in «ی» that names where someone is from or their family: «مجلسی», «طوسی»; not «علی» or «محمدعلی». */
    public static function isNisba(string $word): bool
    {
        if (mb_strlen($word) < 3 || ! str_ends_with($word, 'ی') || preg_match('/[او]ی$/u', $word) && ! preg_match('/[وا]وی$/u', $word) && str_ends_with($word, 'ای') || in_array($word, self::NOT_NISBA, true) || in_array($word, self::MAQSURA, true)) {
            return false;
        }
        foreach (['علی', 'قلی', 'وردی', 'بردی', 'ویردی'] as $tail) {
            if (str_ends_with($word, $tail)) {
                return false; // «محمدعلی», «حسینقلی», «الله وردی»
            }
        }

        return true;
    }

    /** Persian letters to the Arabic ones, as the Arabic sources of Iraq write Iranian names: «الكلبايكاني», «البهبهاني». */
    private static function letters(string $word): string
    {
        return strtr($word, ['ی' => 'ي', 'ک' => 'ك', 'پ' => 'ب', 'چ' => 'ج', 'ژ' => 'ج', 'گ' => 'ك']);
    }
}
