<?php

namespace Tests\Unit;

use App\Support\CopyDateRange;
use PHPUnit\Framework\TestCase;

/**
 * A copy's date as a range of Hijri years, with the catalogue's hedge word (backlog item 96)
 */
class CopyDateRangeTest extends TestCase
{
    private function range(string $raw): array
    {
        $r = CopyDateRange::parse($raw);

        return [$r['from'], $r['to']];
    }

    public function test_centuries_and_their_parts()
    {
        $this->assertSame([1201, 1300], $this->range('قرن 13'));
        $this->assertSame([1101, 1300], $this->range('قرن 12 و 13'));
        $this->assertSame([1101, 1300], $this->range('قرن 12-13'));
        $this->assertSame([1201, 1233], $this->range('اوایل قرن 13'));
        $this->assertSame([1234, 1266], $this->range('اواسط قرن 13'));
        $this->assertSame([1167, 1200], $this->range('اواخر قرن 12'));
        $this->assertSame([1051, 1100], $this->range('نیمه دوم قرن 11'));
        $this->assertSame([1201, 1300], $this->range('قرن ۱۳'));
    }

    public function test_years_spans_and_open_ends()
    {
        $this->assertSame([1246, 1246], $this->range('3 رمضان 1246ق'));
        $this->assertSame([1082, 1083], $this->range('1082 و 1083ق'));
        $this->assertSame([1034, 1052], $this->range('1034 تا 1052ق'));
        $this->assertSame([1081, 1091], $this->range('حدود 1086ق'));
        $this->assertSame([null, 1100], $this->range('پیش از 1100'));
        $this->assertSame([1100, null], $this->range('پس از 1100'));
    }

    public function test_the_date_is_the_first_clause_with_a_year_and_other_calendars_are_left_out()
    {
        // The year after a «،» inside the date, and not the year of the copy it was made from
        $this->assertSame([1268, 1268], $this->range('18 ربیع الثانی، 1268'));
        $this->assertSame([1122, 1122], $this->range('1122، از روی نسخه‌ای در 616'));
        $this->assertSame([647, 648], $this->range('1250م'));
        $this->assertSame([null, null], $this->range('نزدیک عصر مؤلف'));
    }

    public function test_hedge_words_and_their_certainty()
    {
        $this->assertSame(['probable', 'محتملاً'], array_values(array_intersect_key(CopyDateRange::parse('محتملاً قرن 11'), ['hedge' => 0, 'certainty' => 0])));
        $this->assertSame(['doubtful', '؟'], array_values(array_intersect_key(CopyDateRange::parse('1000 (؟)'), ['hedge' => 0, 'certainty' => 0])));
        $this->assertSame([null, null], array_values(array_intersect_key(CopyDateRange::parse('قرن 13'), ['hedge' => 0, 'certainty' => 0])));
    }

    public function test_a_hedge_word_glued_to_the_date_is_still_a_hedge()
    {
        // 291 copies wrote the word with no space and were taken as certain (backlog item 18, step 14.756)
        $hedge = fn (string $raw) => array_values(array_intersect_key(CopyDateRange::parse($raw), ['from' => 0, 'to' => 0, 'certainty' => 0, 'hedge' => 0]));
        $this->assertSame([1101, 1200, 'probable', 'محتملاً'], $hedge('محتملاًقرن12'));
        $this->assertSame([1101, 1200, 'probable', 'محتملا'], $hedge('محتملاقرن 12'));
        $this->assertSame([801, 900, 'probable', 'گویا'], $hedge('گویاقرن9'));
        $this->assertSame([1250, 1250, 'probable', 'احتمالاً'], $hedge('احتمالاً1250'));
        // a word that only starts like one is no hedge
        $this->assertNull(CopyDateRange::parse('شایدی 1250')['hedge']);
    }

    public function test_a_date_that_names_the_authors_time_is_ranged_from_the_authors_death()
    {
        $r = fn (string $raw) => array_slice(array_values(CopyDateRange::relative($raw, 1050) ?? []), 0, 4);
        $this->assertSame([1000, 1050, null, 'در حیات مؤلف'], $r('در حیات مؤلف'));
        $this->assertSame([1000, 1050, null, 'در زمان حیات مؤلف'], $r('در زمان حیات مؤلف'));
        $this->assertSame([1000, 1050, null, 'عصر تألیف'], $r('در عصر تألیف'));
        $this->assertSame([1000, 1075, null, 'در عصر مؤلف'], $r('در عصر مؤلف'));
        $this->assertSame([1000, 1075, null, 'از عصر مؤلف'], $r('از عصر مؤلف و به خط وی تصحیح شده'));
        $this->assertSame([1000, 1075, null, 'عصر مولف'], $r('عصر مولف'));
        $this->assertSame([1050, 1125, null, 'نزدیک عصر مؤلف'], $r('نزدیک عصر مؤلف'));
        $this->assertSame([1050, 1125, null, 'نزدیک به زمان ناظم'], $r('نزدیک به زمان ناظم'));
        $this->assertSame([1000, 1075, 'probable', 'ظاهراً در عصر مؤلف'], $r('ظاهراً در عصر مؤلف'));
        $this->assertSame([1000, 1075, 'doubtful', 'شاید از عصر مؤلف'], $r('شاید از عصر مؤلف'));
        // A year of its own, another person's time, or no death year: not relative
        $this->assertNull(CopyDateRange::relative('1080، در عصر مؤلف', 1050));
        $this->assertNull(CopyDateRange::relative('قرن 11، عصر مؤلف', 1050));
        $this->assertNull(CopyDateRange::relative('عصر مترجم', 1050));
        $this->assertNull(CopyDateRange::relative('دوره صفوی', 1050));
        $this->assertNull(CopyDateRange::relative('نزدیک عصر مؤلف', null));
    }

    /** Step 14.73: «ق 10», two bare centuries, and a later century first. */
    public function test_a_century_written_short_bare_or_backwards()
    {
        $this->assertSame([901, 1100], $this->range('احتمالا ق 10 و 11'));
        $this->assertSame([1201, 1300], $this->range('ق. 13'));
        $this->assertSame([901, 1100], $this->range('10 و 11'));
        $this->assertSame([1201, 1400], $this->range('احتمالاً 13-14'));
        $this->assertSame([1267, 1333], $this->range('ظاهراً در اواخر 13 یا اوایل 14'));
        $this->assertSame([1001, 1200], $this->range('قرن 12-11'));
        $this->assertSame([601, 800], $this->range('ق 7 یا قرن 8'));
        $this->assertSame([901, 1100], $this->range('ق 10 یا11'));
        $this->assertSame([901, 1100], $this->range('احتمالاً ق 10 یا قرن 11'));
        $this->assertSame([1101, 1233], $this->range('ق 12 یا اوائل قرن 13'));
        $this->assertSame([1167, 1233], $this->range('اواخر قرن 12 تا اوایل قرن 13'));
        $this->assertSame([1251, 1333], $this->range('نیمه دوم قرن 13 یا اوایل قرن 14 ق'));
        $this->assertSame([901, 1100], $this->range('قرن 10 یا 11'));
        $this->assertSame('probable', CopyDateRange::parse('احتمالاً 13-14')['certainty']);
        // not centuries: a year, two days of a month, one bare number, numbers too far apart or too large
        $this->assertSame([1268, 1268], $this->range('1268ق'));
        $this->assertSame([null, null], $this->range('رمضان 10 و 11'));
        $this->assertSame([null, null], $this->range('13'));
        $this->assertSame([null, null], $this->range('10 و 14'));
        $this->assertSame([null, null], $this->range('15 و 16'));
    }

    public function test_a_short_year_a_day_a_stray_number_or_a_reference_is_no_year()
    {
        // a year written short beside its full form (step 14.175)
        $this->assertSame([1012, 1012], $this->range('یک‌شنبه 12 صفر 1012=112ق'));
        $this->assertSame([1126, 1126], $this->range('7 ربیع الاول 126 (گویا 1126)'));
        $this->assertSame([1045, 1045], $this->range('4 رمضان 1045ق (145)'));
        $this->assertSame([1280, 1280], $this->range('ذیقعده 1280=128ق'));
        // a three-digit day before a month, and a number far before the clause's year
        $this->assertSame([839, 839], $this->range('232 صفر 839ق'));
        $this->assertSame([1294, 1294], $this->range('104 (کذ) شوال 1294ق'));
        $this->assertSame([1309, 1309], $this->range('138-1309ق'));
        $this->assertSame([1264, 1264], $this->range('یک‌شنبه 17 شعبان ... 126 و پنج‌شنبه ... ذیقعده 1264ق'));
        // a page or a volume reference, and a solar date with slashes
        $this->assertSame([1058, 1066], $this->range('4 ربیع الاول 1066 (ص 103) و ربیع الثانی 1058 (ص 115)'));
        $this->assertSame([1157, 1157], $this->range('تاریخ تألیف آن در الذریعة (186/25) شعبان 1157ق آمده'));
        $this->assertSame([null, null], $this->range('317/11/7ش'));
        // what stays: two years of one date, a span of a century, a three-digit year alone
        $this->assertSame([990, 1001], $this->range('990 و 1001ق'));
        $this->assertSame([850, 920], $this->range('850 و 920ق'));
        $this->assertSame([990, 990], $this->range('رجب 990'));
        $this->assertSame([1256, 1256], $this->range('10 ج1256ق'));
        $this->assertSame([967, 1207], $this->range('1116 و 1019 و 1181 و 1124 و 1207 و 967ق'));
        $this->assertSame([859, 1236], $this->range('859ق و 1236ق'));
        $this->assertSame([845, 1098], $this->range('845-1098ق'));
        $this->assertSame(1207, \App\Support\HijriYear::parse('127 (=1207ق)'));
        $this->assertSame(1126, \App\Support\HijriYear::parse('7 ربیع الاول 126 (گویا 1126)'));
    }

    public function test_a_second_number_that_is_no_date_of_the_copy_is_left_out()
    {
        // a year of another era beside the Hijri one (step 14.186)
        $this->assertSame([1036, 1036], $this->range('11 بهمن ماه الهی 996 یزدجرد بن شهریار سنه 1036ق'));
        $this->assertSame([1298, 1298], $this->range('1250 یزدگردی = 1298ق'));
        $this->assertSame([1248, 1248], $this->range('16 شوال 1240 فصلی مطابق1248ق'));
        $this->assertSame([1363, 1363], $this->range('22 تیر 1323 خ / 21 رجب 1363ق'));
        $this->assertSame([null, null], $this->range('1240 یزدگردی'));
        // a solar date beside the Hijri one, with no «ش»
        $this->assertSame([1371, 1371], $this->range('12 تیر 1331 مطابق با 10 شوال 1371'));
        $this->assertSame([1358, 1358], $this->range('جمعه 10 جمادی الثانی 1358 (= 4 اسد 1318)'));
        $this->assertSame([1429, 1429], $this->range('فروردین 1378 مطابق با 12 ربیع الاول 1429ق'));
        $this->assertSame(1371, \App\Support\HijriYear::parse('12 تیر 1331 مطابق با 10 شوال 1371'));
        // ... but a solar month alone, or beside a year that is not its Hijri one, stays
        $this->assertSame([1323, 1328], $this->range('1323 تا مرداد ماه 1328'));
        $this->assertSame([1331, 1331], $this->range('12 تیر 1331'));
        $this->assertSame([1255, 1255], $this->range('جمادی 1255'));
        // an owner's year, and the year of the copy it was made from
        $this->assertSame([1076, 1076], $this->range('1076ق تملک: محمد بن ابراهیم در 1205'));
        $this->assertSame([1098, 1098], $this->range('شنبه 29 ذیقعده 1098 از روی خط شهید ثانی که در پنج‌شنبه 15 ذیحجه 941 تحریر نموده است'));
        $this->assertSame([1205, 1205], $this->range('تملک در 1205'));
        $this->assertSame([1146, 1157], $this->range('شعبان 1157ق آمده و در برخی از نسخه ها تألیف کتاب در 1146ق ثبت شده است'));
        // the year the catalogue corrects, and a reference with words before it
        $this->assertSame([1299, 1299], $this->range('1099 که صحیح آن1299ق است'));
        $this->assertSame(1299, \App\Support\HijriYear::parse('1099 که صحیح آن1299ق است'));
        $this->assertSame([1271, 1271], $this->range('چهارشنبه 7 رجب 1271ق(در نسخه 1071 سهو القلم است)'));
        $this->assertSame([1110, 1110], $this->range('1110ق (تاریخ نوشتن شعبان 1011 این تاریخ اشتباه از کاتب است و باید 1110 باشد)'));
        $this->assertSame([695, 695], $this->range('جمعه 5 ربیع الاول 695ق (فهرست عربی طوپ قاپی 455/3)'));
        // two readings of one date stay a range: the bracket corrects the year before it
        $this->assertSame([705, 905], $this->range('15 شعبان 705ق (این تاریخ قطعاً اشتباه و احتمالاً 905 صحیح باشد)'));
        $this->assertSame([1206, 1260], $this->range('27 شوال 1206ق (1260ظ)'));
    }

    public function test_the_kind_of_a_range_is_a_duration_one_event_at_an_unknown_time_or_unsettled()
    {
        $kind = fn (string $raw) => CopyDateRange::parse($raw)['kind'];
        // one year, and no date: no kind
        $this->assertNull($kind('رجب 990'));
        $this->assertNull($kind('بی‌تا'));
        // one event at an unknown time
        foreach (['قرن 13', 'اواخر قرن 12', '10 و 11', 'حدود 1086', 'پیش از 1100', 'پس از 1100', '1370ش',
            '1065 یا 1085ق', '1006ق ( یا 1060 ق)', 'بین 1063 تا 1141ق', 'بین 1063-1141ق', 'حدود سال‌های 560 تا 590ق', 'میان سال های 709 و 710ق',
            '27 شوال 1206ق (1260؟)', 'شاید 1211-1212ق'] as $raw) {
            $this->assertSame('between', $kind($raw), $raw);
        }
        // a duration
        foreach (['1052-1057ق', '1267-1268ق', '1236-1234ق', '1281 - 6 جمادی الثانی 1283', '903 و 904ق', '19 صفر 1221ق و1223ق',
            'از ذیقعده 1260 تا 12 صفر 1262ق', '1273 تا 1280ق', 'جمادی الاول 1225 تا 10 ربیع الثانی 1255ق', '1064 الی 1096ق',
            'آغاز 1054ق و پایان 1055ق', 'شروع 13 ذیحجه 1027 و پایان دوشنبه 15 رجب 1029ق', 'آغاز 1025ق و انجام 1038ق'] as $raw) {
            $this->assertSame('span', $kind($raw), $raw);
        }
        // the text does not settle it: a wide dash or «و», «تا» over 40 years, three years, a slash, a bracket
        foreach (['1084-1107ق', '1024 و 1172', 'از سال 1226 تا 1327ق', '1267 و 1287 و 1381ق', '974/977ق', '1234(1243ق)'] as $raw) {
            $this->assertNull($kind($raw), $raw);
        }
        // the author's time and a re-read year are estimates
        $this->assertSame('between', CopyDateRange::relative('نزدیک عصر مؤلف', 1100)['kind']);
        $this->assertSame('between', CopyDateRange::reread('سال 125؟', 1106)['kind']);
    }

    public function test_a_solar_or_gregorian_date_spans_the_hijri_years_it_falls_in()
    {
        // step 14.181: the catalogue's own pairs («1383ش = 1425ق», «1359ش = 1400ق», «1254ش = 1292ق») agree
        $this->assertSame([1425, 1426], $this->range('1383ش'));
        $this->assertSame([1400, 1401], $this->range('1359ش'));
        $this->assertSame([1292, 1293], $this->range('1254ش'));
        $this->assertSame([1303, 1304], $this->range('1886م'));
        $this->assertSame([1353, 1354], $this->range('1314/8/12ش'));
        $this->assertSame(1411, \App\Support\HijriYear::parse('1370ش'));
        // a Hijri year in the text wins
        $this->assertSame([1400, 1400], $this->range('1359ش = 1400ق'));
        $this->assertSame([1304, 1304], $this->range('1886م؛ تاریخ ترجمه: 1304ق'));
        // the Yazdegerdi era is not converted, and its year is no Hijri one (step 14.189)
        $this->assertSame([1036, 1036], $this->range('9 آذر 916 یزدجردی برابر با 1036هجری'));
        $this->assertSame([1036, 1036], $this->range('11 بهمن ماه الهی 996 یزدجرد بن شهریار 1036ق'));
        $this->assertSame(1304, \App\Support\HijriYear::parse('1886م؛ تاریخ ترجمه: 1304ق'));
    }

    /** Step 14.446: a span whose calendar mark stands after its last year only is a span of that calendar. */
    public function test_a_christian_century_is_ranged_in_the_hijri_years_it_spans()
    {
        // 1601-1700, not the 17th Hijri century, and never a Hijri century of the same number (step 14.916)
        $this->assertSame([1009, 1112], $this->range('سدۀ 17م'));
        $this->assertSame([1009, 1112], $this->range('سدۀ ۱۷م'));
        $this->assertSame([494, 597], $this->range('سدۀ 12م'));
        $this->assertSame([494, 597], $this->range('قرن 12 میلادی'));
        $this->assertSame([1215, 1318], $this->range("سده\u{0654} 19 م"));
        // a list or a span, from the first to the last
        $this->assertSame([1112, 1318], $this->range('سدۀ 18 و 19م'));
        $this->assertSame([906, 1215], $this->range('سدۀ 16 و 17 و 18م'));
        $this->assertSame([1112, 1421], $this->range('سدۀ 18 و 19 و 20م'));
        $this->assertSame([1112, 1421], $this->range('سدۀ 18 و 20م'));
        $this->assertSame([1009, 1318], $this->range('سدۀ 17 تا 19م'));
        $this->assertSame([1112, 1318], $this->range('سدۀ 18م و سدۀ 19م'));
        $this->assertSame([1112, 1318], $this->range('سده‌های 18 و 19م'));
        // the parts of the Christian century
        $this->assertSame([1215, 1249], $this->range('اوایل سدۀ 19م'));
        $this->assertSame([1180, 1249], $this->range('اواخر سدۀ 18 و اوایل سدۀ 19م'));
        // before Islam, partly before it, and past the last year the site knows
        $this->assertSame([null, null], $this->range('سدۀ 5م'));
        $this->assertSame([1, 81], $this->range('سدۀ 7م'));
        $this->assertSame([1421, 1500], $this->range('سدۀ 21م'));
        // one event at an unknown time; the hedge is kept
        $this->assertSame(\App\Support\DateSpan::BETWEEN, CopyDateRange::parse('سدۀ 17م')['kind']);
        $this->assertSame('probable', CopyDateRange::parse('احتمالاً سدۀ 17م')['certainty']);
        $this->assertNull(CopyDateRange::parse('سدۀ 17م')['certainty']);
        // no year to sort by, no reading as a short year, and no «far too old» for the 8th century (82-184)
        $this->assertNull(\App\Support\HijriYear::parse('سدۀ 17م'));
        $this->assertNull(CopyDateRange::shortYear('سدۀ 17م'));
        $this->assertNull(CopyDateRange::early('سدۀ 8م'));
    }

    public function test_a_hijri_date_or_a_year_comes_before_a_christian_century()
    {
        $this->assertSame([1201, 1300], $this->range('سدۀ 13ق (سدۀ 19م)'));
        $this->assertSame([1201, 1300], $this->range('سدۀ 19م، قرن 13'));
        $this->assertSame([1236, 1236], $this->range('سدۀ 19م؛ 1236ق'));
        $this->assertSame([1235, 1236], $this->range('سدۀ 19م (1820م)'));
        // «م» that opens a word is no mark
        $this->assertSame([1101, 1200], $this->range('سدۀ 12 محرم'));
        $this->assertSame([1201, 1300], $this->range('سدۀ ۱۳ ق'));
    }

    public function test_a_span_marked_after_its_last_year_is_of_that_calendar()
    {
        $this->assertSame([1352, 1354], $this->range('1313-1314ش'));
        $this->assertSame([1352, 1354], $this->range('1313 و 1314ش'));
        $this->assertSame([1352, 1354], $this->range('1313ش و 1314ش'));
        $this->assertSame([1352, 1358], $this->range('1313-1317ش'));
        $this->assertSame([1387, 1390], $this->range('1347-1348 شمسی'));
        $this->assertSame([1249, 1254], $this->range('1834-1838م'));
        $this->assertSame(1352, \App\Support\HijriYear::parse('1313-1314ش'));
        $this->assertSame([], \App\Support\HijriYear::all('1313-1314ش'));
        // a Hijri span stays one, and a Hijri year beside a solar span wins
        $this->assertSame([1267, 1268], $this->range('1267-1268ق'));
        $this->assertSame([1418, 1419], $this->range('1418-1419ق (1376-1377ش)'));
    }

    public function test_a_three_digit_year_far_before_its_work_is_read_again_as_a_year_that_lost_a_digit()
    {
        $reread = fn (string $raw, ?int $floor) => ($r = CopyDateRange::reread($raw, $floor)) ? [$r['from'], $r['to'], $r['certainty'], $r['hedge']] : null;
        // 1125, 1205 and 1250 are after 1106; 1025 is not
        $this->assertSame([1125, 1250, 'doubtful', 'بازخوانی 125'], $reread('سال 125؟', 1106));
        // only 1260 is after 1258
        $this->assertSame([1260, 1260, 'doubtful', 'بازخوانی 126'], $reread('با تاریخ 126', 1258));
        $this->assertSame([1010, 1110, 'doubtful', 'بازخوانی 110'], $reread('4 جمادی الاول 110ق', 281));
        // no reading is after the floor, or none is before 1400: the date stands
        $this->assertNull($reread('850ق', 1106));
        $this->assertNull($reread('محرم 125', 1300));
        // a copy near its work or after it, a work with no floor, a four-digit year, a century, a span
        $this->assertNull($reread('محرم 279ق', 176));
        $this->assertNull($reread('396ق', 350));
        $this->assertNull($reread('سال 225؟', null));
        $this->assertNull($reread('396ق', null));
        $this->assertNull($reread('1125ق', 1106));
        $this->assertNull($reread('قرن 3', 1106));
        $this->assertNull($reread('91-119', 1106));
        $this->assertNull($reread('رجب 73 و 196', 1106));
        $this->assertSame([1006, 1106, 'doubtful', 'بازخوانی 106'], $reread('12 رمضان 106؟', 832));
        // a weekday, day and month keep the readings that fall on that day, or a day from it
        // 18 Dhu al-Hijja is a Thursday in 1019 and a Friday in 1109, a Sunday in 1119 and a Tuesday in 1190
        $this->assertSame([1019, 1109, 'doubtful', 'بازخوانی 119'], $reread('جمعه 18 ذیحجه 119؟', 964));
        $this->assertSame([1109, 1109, 'doubtful', 'بازخوانی 119'], $reread('جمعه 18 ذیحجه 119؟', 1064));
        $this->assertSame([1125, 1250, 'doubtful', 'بازخوانی 125'], $reread('جمعه 13 ذیقعده 125 (؟)', 971));
        $this->assertSame([1006, 1060, 'doubtful', 'بازخوانی 106'], $reread('جمعه 12 رمضان 106؟', 832));
        // no reading falls on the day: the weekday says nothing, and all of them stay
        $this->assertSame([1017, 1170, 'doubtful', 'بازخوانی 117'], $reread('یک‌شنبه 29 رمضان سال 31 جلوس (117)', 1000));
        // a year before 200 is read again whatever the floor, and from 200 at least (step 14.432)
        $this->assertSame([1001, 1101, 'doubtful', 'بازخوانی 101'], $reread('101ق', null));
        $this->assertSame([1083, 1183, 'doubtful', 'بازخوانی 183'], $reread('183 ؟', null));
        $this->assertSame([1007, 1107, 'doubtful', 'بازخوانی 107'], $reread('رجب 107ق', 201));
        $this->assertSame([1088, 1188, 'doubtful', 'بازخوانی 188'], $reread('20 شعبان 188 (کذا)', 38));
        $this->assertSame([1029, 1290, 'doubtful', 'بازخوانی 129'], $reread('129ق', null));
        $this->assertNull($reread('سه‌شنبه 19 ربیع الاول 142', 1231));
        // no lost digit fits: the digits in another order, when another treatise of the volume is dated in it (step 14.443)
        $swap = fn (string $raw, int $floor, array $years) => ($r = CopyDateRange::reread($raw, $floor, fn () => $years)) ? [$r['from'], $r['to'], $r['hedge']] : null;
        $this->assertSame([967, 967, 'جابه‌جایی 697'], $swap('17 شوال 697ق', 911, [967]));
        $this->assertSame([907, 907, 'جابه‌جایی 709'], $swap('با تاریخ 709ق', 825, [907, 904]));
        // no treatise of the volume has it, or it is before the floor, or a lost digit fits first
        $this->assertNull($swap('669ق', 849, []));
        $this->assertNull($swap('639 ق', 926, [1241, 1242]));
        $this->assertNull($swap('709ق', 980, [907]));
        $this->assertSame([1125, 1250, 'بازخوانی 125'], $swap('سال 125؟', 1106, [512]));
        $this->assertSame(697, CopyDateRange::rereadYear('جابه‌جایی 697'));
        $this->assertSame(125, CopyDateRange::rereadYear('بازخوانی 125'));
        $this->assertNull(CopyDateRange::rereadYear('؟'));
        $this->assertNull(CopyDateRange::rereadYear('نزدیک عصر مؤلف'));
    }

    public function test_a_date_whose_years_are_all_before_200_and_that_no_reading_fits_has_no_range()
    {
        $none = ['from' => null, 'to' => null, 'certainty' => null, 'hedge' => CopyDateRange::UNREAD, 'kind' => null];
        $this->assertSame($none, CopyDateRange::early('سه‌شنبه 19 ربیع الاول 142'));
        $this->assertSame($none, CopyDateRange::early('91-119'));
        $this->assertSame($none, CopyDateRange::early('رجب 73 و 196'));
        // a century, a year from 200, a later year, no year
        $this->assertNull(CopyDateRange::early('اوایل قرن 2ق'));
        $this->assertNull(CopyDateRange::early('قرن 1 و 2'));
        $this->assertNull(CopyDateRange::early('258 ؟'));
        $this->assertNull(CopyDateRange::early('1125ق'));
        $this->assertNull(CopyDateRange::early('در حیات مؤلف'));
        $this->assertNull(CopyDateRange::early(null));

        // the columns: a re-read year first, then no range, and no sortable year
        $cols = \App\Models\Manuscript::copyDateColumns('سه‌شنبه 19 ربیع الاول 142', null, 1231);
        $this->assertSame([null, null, null, CopyDateRange::UNREAD], [$cols['copy_date_from'], $cols['copy_date_to'], $cols['copy_date_certainty'], $cols['copy_date_hedge_raw']]);
        $this->assertSame(['copy_date_hijri_year' => null], \App\Models\Manuscript::rereadSortYear($cols));
        $cols = \App\Models\Manuscript::copyDateColumns('101ق');
        $this->assertSame([1001, 1101, 'بازخوانی 101'], [$cols['copy_date_from'], $cols['copy_date_to'], $cols['copy_date_hedge_raw']]);
        $this->assertSame([], \App\Models\Manuscript::rereadSortYear(\App\Models\Manuscript::copyDateColumns('1125ق')));
    }

    public function test_the_weekday_of_a_hijri_date_and_the_date_a_text_states()
    {
        // 1 Muharram 1 was a Friday (16 July 622), 1 Muharram 1447 a Friday (27 June 2025), 17 Safar 1233 a Saturday
        $this->assertSame(4, \App\Support\HijriWeekday::of(1, 1, 1));
        $this->assertSame(4, \App\Support\HijriWeekday::of(1447, 1, 1));
        $this->assertSame(5, \App\Support\HijriWeekday::of(1233, 2, 17));
        $stated = fn (string $raw) => ($s = \App\Support\HijriWeekday::stated($raw)) ? [$s['weekday'], $s['day'], $s['month']] : null;
        $this->assertSame([4, 18, 12], $stated('جمعه 18 ذیحجه 119؟'));
        $this->assertSame([1, 19, 3], $stated('سه‌شنبه 19 ربیع الاول 142'));
        $this->assertSame([6, 29, 9], $stated('یک‌شنبه 29 رمضان سال 31 جلوس (117)'));
        $this->assertSame([5, 13, 6], $stated('شنبه 13 جمادی الثانی 396ق'));
        $this->assertSame([3, 1, 4], $stated('پنجشنبه غره ربیع الثانی 125'));
        // no day, or no weekday
        $this->assertNull($stated('پنج‌شنبه شوال 119؟'));
        $this->assertNull($stated('شنبه سلخ ربیع اول 108ق'));
        $this->assertNull($stated('17 ذیحجه 166 ؟'));
    }
}
