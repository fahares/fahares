<?php
// step 14.987: small errors in the catalogue references of copies, each corrected from the print itself.
//  1. Tehran University: six copies Fankha cites on a wrong page («10725» on p. 228, printed on p. 238).
//  2. The Great Islamic Encyclopaedia: copies numbered «N-عکسی» that were on its manuscripts catalogue, though their
//     «[ف: 1 - 21]» is the photocopies catalogue's: moved where that catalogue prints the copy's number on the cited page
//     or one beside it.
//  3. Majlis: 31 shelfmarks misprinted in Fankha (two, 1250 and 1223, in the catalogue itself, between 1289 and 1291 and
//     between 1322 and 1324). Each was proposed by sources:shelfmark-claims or found on the page, and read against the
//     print: title, leaves, scribe and date agree. Those the command proposed and the print refuted are not here.
//  4. Majlis 4013 (vol. 11, pp. 16-21): the print numbers the treatises twice over, so twelve had the whole volume's text
//     or a wrong one; each gets its own paragraph, matched by its opening, leaves and date in Fankha. So do fifteen
//     other Majlis copies whose printed heading the page reader cannot place: a number left out (5015), misprinted (3136
//     for 4136) or on a page not there (14501), or one Fankha corrected on purpose (the «خوئی» ones, whose number stays).
// An entry a reviewer wrote on is left. Each change is an «update» in the audit log, so it rolls back.
// Run with «php artisan tinker database/data/small_corrections_step14_987.php < /dev/null»; with PREVIEW=1 it only
// reports. Run again, it changes nothing. After it: sources:retext --changed --volume=3 for the Majlis
// (its reader gave each copy of vol. 3 the work before its own), then sources:take-texts for the four sources.
use App\Models\AuditLog;
use App\Models\Claim;
use App\Models\Manuscript;
use App\Models\SourceEntry;
use App\Sources\SourceEntrySync;
use App\Suggestions\ProtectedColumns;

(function () {
    $preview = (bool) getenv('PREVIEW');
    $count = ['page' => 0, 'moved' => 0, 'text' => 0, 'number' => 0, 'left' => 0];
    $digits = fn ($t) => strtr((string) $t, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), range(0, 9)));
    $entries = fn (string $code) => DB::table('source_entries as e')->join('sources as s', 's.id', '=', 'e.source_id')
        ->join('manuscripts as m', 'm.id', '=', 'e.citable_id')->where('e.citable_type', Manuscript::class)->where('s.code', $code)
        ->select(['e.*', 'm.shelfmark']);
    $left = function (string $why) use (&$count) {
        $count['left']++;
        echo "  left: {$why}\n";
    };
    $set = function (object $e, array $new, string $kind) use (&$count, $preview) {
        $old = array_intersect_key((array) $e, $new);
        if ($old == $new) {
            return;
        }
        $count[$kind]++;
        if ($kind !== 'text') {
            echo "  {$kind}: #{$e->id} {$e->shelfmark} " . json_encode($old) . ' → ' . json_encode($new) . "\n";
        }
        if ($preview) {
            return;
        }
        DB::transaction(function () use ($e, $old, $new) {
            DB::table('source_entries')->where('id', $e->id)->update($new + ['updated_at' => now()]);
            AuditLog::create(['user_id' => null, 'auditable_type' => SourceEntry::class, 'auditable_id' => $e->id, 'action' => 'update',
                'old_values' => $old, 'new_values' => $new + ['command' => 'small_corrections_step14_987']]);
        });
    };

    // 1. [source, shelfmark, the page cited, the page printed]
    foreach ([
        ['catalogue-459301b5ba0f', '2909/6', 1759, 1756],
        ['catalogue-459301b5ba0f', '2950/13', 1825, 1835],
        ['catalogue-0158c1b6a580', '10725', 228, 238],
        ['catalogue-0158c1b6a580', '10742', 10742, 268],
        ['catalogue-0158c1b6a580', '10945', 521, 531],
        ['catalogue-0158c1b6a580', '11021', 58, 581],
    ] as [$code, $shelfmark, $cited, $printed]) {
        $found = $entries($code)->where('m.shelfmark', $shelfmark)->whereIn('e.page_start', [$cited, $printed])->get();
        $e = $found->first();
        if ($found->count() !== 1 || $e->reviewed_by) {
            $left("{$code} {$shelfmark}: {$found->count()} entries");
        } elseif ((int) $e->page_start === $cited) {
            $set($e, ['page_start' => $printed], 'page');
        }
    }

    // 2. the photocopies
    $photo = DB::table('sources')->where('code', 'catalogue-e1a7c9ee7712')->value('id');
    $volumes = DB::table('source_volumes')->where('source_id', $photo)->pluck('id', 'volume_number');
    $pages = [];
    foreach (DB::table('source_pages')->whereIn('source_volume_id', $volumes)->get(['source_volume_id', 'page', 'text']) as $p) {
        $pages[$p->source_volume_id][$p->page] = $digits($p->text);
    }
    // cited without a page; found by title and number
    $unpaged = ['124/2-عکسی' => [2, 44], '486/17-عکسی' => [2, 45]];
    foreach ($entries('catalogue-33a15e7808c5')->where('m.shelfmark', 'like', '%عکسی%')->orderBy('e.legacy_index')->orderBy('e.id')->get() as $e) {
        [$volume, $page] = $e->page_start ? [$e->volume_number, $e->page_start] : ($unpaged[$e->shelfmark] ?? [null, null]);
        $to = $volumes[$volume] ?? null;
        $number = preg_match('/^\d+/', $digits($e->shelfmark), $m) ? $m[0] : null;
        $seen = $to && $number && collect([0, 1, -1])->contains(fn ($k) => preg_match('/(?<!\d)' . $number . '(?!\d)/', $pages[$to][$page + $k] ?? ''));
        if (! $seen || $e->reviewed_by || $e->text_status !== SourceEntry::TEXT_NONE) {
            $left("photocopy {$e->shelfmark} #{$e->id}");

            continue;
        }
        if (! $preview && $e->legacy_type === 'fankha_citation') {
            // the copy's catalogue volume, and what goes with it
            SourceEntrySync::setCatalogue([$e->citable_id], ['catalog_volume_id' => $to]);
        }
        $set($e, ['source_id' => $photo, 'source_volume_id' => $to, 'volume_number' => $volume, 'page_start' => $page], 'moved');
    }

    $majlis = DB::table('sources')->where('code', 'catalogue-af2952129bfd')->value('id');
    // the copies cited on the pages of parts 3 and 4, read once: by shelfmark the join takes seconds each
    $printed = [13, 14, 15, ...range(16, 22), 29, 31, 32, 44, 64, 67, 77, 94, 111, 112, 121, 122, 130, 132, 133, 134, 135, 150, 172, 182, 183, 184, 185, 186,
        213, 220, 231, 236, 275, 315, 320, 321, 340, 441, 444, 501, 522, 816, 1339, 1407];
    $cited = DB::table('source_entries')->where('source_id', $majlis)->where('citable_type', Manuscript::class)->whereIn('page_start', $printed)
        ->get(['id', 'volume_number', 'page_start', 'citable_id']);
    $copies = DB::table('manuscripts as m')->leftJoin('works as w', 'w.id', '=', 'm.work_id')->whereIn('m.id', $cited->pluck('citable_id'))
        ->get(['m.id', 'm.shelfmark', 'w.primary_title'])->keyBy('id');
    $find = function (int $number, string $shelfmark, callable $like) use ($cited, $copies) {
        $hits = $cited->filter(fn ($r) => (int) $r->volume_number === $number && ($copies[$r->citable_id] ?? null)?->shelfmark === $shelfmark && $like($r, $copies[$r->citable_id]));

        return DB::table('source_entries')->whereIn('id', $hits->pluck('id'))->orderBy('id')->get()->each(fn ($e) => $e->shelfmark = $shelfmark);
    };

    // 3. [entry's volume, Fankha's number, the page, the number printed]
    $numbers = [
        [3, '195/2', 340, '1095/2'], [3, '833/5', 122, '883/5'],
        [4, '1223', 94, '1323'], [4, '1250', 64, '1290'],
        [6, '21600', 130, '2160'], [8, '2645/1', 441, '2675/22'], [9, '183/6', 501, '1837/6'],
        [10, '3227/1', 816, '3237/1'], [10, '34455/36', 1339, '3455/36'], [10, '3452/108', 1407, '3457/108'],
        [19, '6362/7', 444, '6367/7'],
        [21, '12/5-فیروز', 182, '17/5-فیروز'], [21, '12/8-فیروز', 184, '17/8-فیروز'], [21, '12/9-فیروز', 184, '17/9-فیروز'],
        [21, '12/11-فیروز', 185, '17/11-فیروز'], [21, '12/12-فیروز', 186, '17/12-فیروز'],
        [22, '901/10ط', 18, '10/90/1-طباطبائی'],
        [25, '2037/1', 44, '7037/1'], [33, '10965/10', 172, '10695/10'], [34, '1784', 67, '11784'],
        [37, '1371/2', 236, '13711/2'], [37, '1377/7', 315, '13777/7'], [37, '13568/23', 77, '13569/23'],
        [37, '138741/39', 275, '13741/39'], [37, '213934/1', 522, '13934/21'], [38, '214199/1', 275, '14199/21'],
        [44, '15723/3', 31, '15733/3'], [44, '15872/4', 111, '15877/4'], [44, '15964', 150, '15946'],
        [45, '16229/10', 231, '16429/10'],
    ];
    $held = DB::table('manuscripts')->where('library_id', DB::table('sources')->where('id', $majlis)->value('library_id'))->whereIn('shelfmark', array_column($numbers, 3))
        ->get(['id', 'shelfmark']);
    foreach ($numbers as [$number, $wrong, $page, $right]) {
        // «833/5» is two records of Fankha for one treatise
        $found = $find($number, $wrong, fn ($r) => (int) $r->page_start === $page);
        // done already, and sources:take-texts may have set the page where the description begins
        if ($found->isEmpty() && $held->contains('shelfmark', $right)) {
            continue;
        }
        if ($found->count() !== ($wrong === '833/5' ? 2 : 1)) {
            $left("Majlis {$wrong}: {$found->count()} entries");

            continue;
        }
        $guard = ProtectedColumns::for(Manuscript::class, $found->pluck('citable_id')->all());
        foreach ($found as $e) {
            $copy = Manuscript::find($e->citable_id);
            $others = $held->where('shelfmark', $right)->whereNotIn('id', $found->pluck('citable_id'))->count();
            if ($others || $e->reviewed_by || $guard->strip($copy->id, ['shelfmark' => $right]) === []) {
                $left("Majlis {$wrong} #{$copy->id}: " . ($others ? "{$right} is another record's" : 'reviewed'));

                continue;
            }
            $count['number']++;
            $copies[$copy->id]->shelfmark = $right;
            echo "  number: #{$copy->id} {$wrong} → {$right}\n";
            if ($preview) {
                continue;
            }
            DB::transaction(function () use ($copy, $e, $wrong, $right) {
                Claim::where('source_entry_id', $e->id)->where('field', 'shelfmark')->where('method', Claim::METHOD_RULE)->candidate()->delete();
                Claim::create(['subject_type' => Manuscript::class, 'subject_id' => $copy->id, 'field' => 'shelfmark', 'value_text' => $right,
                    'current_text' => $wrong, 'raw_text' => $right, 'source_entry_id' => $e->id, 'method' => Claim::METHOD_RULE, 'certainty' => 80,
                    'status' => Claim::STATUS_ACCEPTED, 'reviewed_at' => now()]);
                $copy->shelfmark = $right;
                $copy->save();
                AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $copy->id, 'action' => 'update',
                    'old_values' => ['shelfmark' => $wrong],
                    'new_values' => ['shelfmark' => $right, 'command' => 'small_corrections_step14_987', 'source_entry_id' => $e->id]]);
            });
        }
    }

    // 4. a treatise's own paragraph: [volume, pages read, heading, [shelfmark, the work's title, where its paragraph
    // begins, where the next begins (null: the end of the last page)]...]
    foreach ([
        [11, 16, 22, '۴۰۱۳ - مجموعه', [
            ['4013/7', 'الاعتقادات', '۸- رساله‌ای در کلام', 'سخنان فلسفی :'],
            ['4013/8', 'گفتارهای بابا افضل', 'سخنان فلسفی :', '۱۰ - شعر فارسی'],
            ['4013/10', 'اشعار', '۱۰ - شعر فارسی', '۱۲ - چند بیت فارسی'],
            ['4013/11', 'ذات و حقیقت مبدأ هستیها', '۱۲ و ۱۳ دو فایده', '۱۴ - الامامة'],
            ['4013/12', 'الامامة', '۱۴ - الامامة', '۱۵- اوصاف الاشراف'],
            ['4013/13', 'بقای نفس عاقله', '۱۲ و ۱۳ دو فایده', '۱۴ - الامامة'],
            ['4013/13', 'اوصاف الاشراف', '۱۵- اوصاف الاشراف', '۱۴ در بیان حال نفس'],
            ['4013/14', 'نفس دراک بعد از مرگ تن', '۱۴ در بیان حال نفس', '۱۵ - مقاله‌ای در اخلاق'],
            ['4013/15', 'شناخت حق و نفس', '۱۵ - مقاله‌ای در اخلاق', '۱۶- ایمنی'],
            ['4013/16', 'ایمنی از بطلان نفس در پناه خرد', '۱۶- ایمنی', '۱۷ - نامه'],
            ['4013/17', 'نامه‌ها (1)', '۱۷ - نامه', '۱۸ - مسئلۀ جبر'],
            ['4013/18', 'جبر و اختیار', '۱۸ - مسئلۀ جبر', '۴۰۱۴ - حاشیه'],
            ['4013/20', 'نامه‌ها (5)', '۱۷ - نامه', '۱۸ - مسئلۀ جبر'],
        ]],
        [11, 133, 135, 'مجموعه', [
            ['4136/1', 'کشف الحقایق', '۱ - کشف الحقایق', '۲ - بیان التنزیل'],
            ['4136/2', 'بیان التنزیل', '۲ - بیان التنزیل', '۳ - تنسوق نامۀ'],
            ['4136/3', 'تنسوقنامه ایلخانی', '۳ - تنسوق نامۀ', '۴۱۳۷ - مجموعه'],
        ]],
        [3, 122, 123, null, [['883/5', 'معما (رساله در فن)', '۵ـ رساله ایست', '۶ـ معمیات']]],
        [14, 320, 321, 'مجموعه', [
            ['5015/1', 'سيف الامة و برهان الملة', '۱ - سیف‌الامة', '۲ - فرهنگ سیف‌الامة'],
            ['5015/2', 'فرهنگ سیف الامة', '۲ - فرهنگ سیف‌الامة', '۵۰۱۶- دیوان'],
        ]],
        [41, 18, 18, 'مجموعه', [
            ['14501/4', 'فصوص الحكمة', '۴. فصوص الحکم', '۵. [مذاهب الحکماء'],
            ['14501/5', 'مذاهب الحکماء فی تحقیق ماهية العلم و بیان ما هو الحق فیه', '۵. [مذاهب الحکماء', '۱۴۵۰۲'],
        ]],
        [22, 112, 112, 'مجموعۀ دوکتاب در ریاضیات', [
            ['320/1-طباطبائی', 'شرح خلاصة الحساب', '۱- شرح خلاصةالحساب', '۲- عیون‌الحساب'],
            ['320/2-طباطبائی', 'عيون الحساب', '۲- عیون‌الحساب', '۳۲۰ این دفتری'],
        ]],
        [21, 220, 220, 'مجموعه', [['65/2-فیروز', 'مناسک العاشقین', '۲ مناسك العاشقین', null]]],
        [21, 183, 184, null, [['17/7-فیروز', 'کیمیای سعادت (منتخب)', 'انتخاب از کیمیای سعادت', '۸ - مرآت التائبین']]],
        [7, 29, 29, null, [['15/1 خوئی', 'البوارق الملكوتية', 'البوارق (عربی)', 'بیان من کنت مولاه']]],
        [7, 32, 32, null, [['34/2 خوئی', 'تحریر اصول اقلیدس', 'تحریر اقلیدس (عربی)', 'تحریر مجسطی (عربی)']]],
        [7, 213, 213, null, [['32/1 خوئی', 'القرائة', 'قرائت (رساله در', 'قرعة ( رسالة']]],
    ] as [$number, $firstPage, $lastPage, $heading, $rows]) {
        $volume = DB::table('source_volumes as v')->join('sources as s', 's.id', '=', 'v.source_id')->where('s.id', $majlis)->where('v.volume_number', $number)->value('v.id');
        $text = '';
        $starts = [];
        foreach (DB::table('source_pages')->where('source_volume_id', $volume)->whereBetween('page', [$firstPage, $lastPage])->orderBy('page')->get(['page', 'text']) as $p) {
            $starts[$p->page] = strlen($text);
            $text .= rtrim($p->text) . "\n";
        }
        $pageAt = fn (int $at) => collect($starts)->filter(fn ($s) => $s <= $at)->keys()->last();
        foreach ($rows as [$shelfmark, $title, $from, $until]) {
            $found = $find($number, $shelfmark, fn ($r, $copy) => $copy->primary_title === $title);
            $e = $found->first();
            if ($e && $e->text_status === SourceEntry::TEXT_EDITED) {
                continue;
            }
            $at = strpos($text, $from);
            $end = $at === false ? false : ($until === null ? strlen($text) : strpos($text, $until, $at));
            if ($found->count() !== 1 || $e->reviewed_by || $at === false || ! $end) {
                $left("Majlis {$shelfmark} {$title}: {$found->count()} entries");

                continue;
            }
            $own = trim(substr($text, $at, $end - $at));
            $first = $pageAt($at);
            $last = $pageAt($at + strlen($own) - 1);
            echo "  text: {$shelfmark} {$title}: pp. {$first}-{$last}, " . mb_strlen($own) . " letters\n";
            $set($e, ['entry_text' => ($heading ? "{$heading}\n" : '') . $own, 'page_start' => $first, 'page_end' => $last === $first ? null : $last,
                'shelfmark_page' => $first, 'text_page' => $first, 'text_status' => SourceEntry::TEXT_EDITED], 'text');
        }
    }

    Cache::forget('sources:shelf');
    foreach (['catalogue-33a15e7808c5', 'catalogue-e1a7c9ee7712'] as $code) {
        Cache::forget('sources:copies:' . DB::table('sources')->where('code', $code)->value('id'));
    }
    echo ($preview ? 'PREVIEW ' : 'DONE ') . "pages {$count['page']}; moved {$count['moved']}; texts {$count['text']}; numbers {$count['number']}; left {$count['left']}\n";
})();
