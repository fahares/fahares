<?php

namespace App\Support\PageLinks;

use App\Models\Manuscript;
use App\Models\SourceEntry;
use Illuminate\Support\Facades\DB;

/**
 * The copy a union catalogue's copy line names (Dena, step 14.548, UnionLines): of the copies of the line's library
 * whose number is the line's, the one its catalogue page confirms (the copy's Fankha citation, source_entries of origin
 * fankha_citation, at the line's volume and page) or whose work's title is the entry heading's.
 *
 * Methods, the first that names one copy:
 *  - exact+page / exact+title: the number as the site writes it («5109/3») and the page or the title;
 *  - base+page+title, base+page, base+title: copies filed under the number's main part («5109»), by page and title;
 *  - exact-alone: one copy of that exact number, neither page nor title agreeing.
 * A hand check of 50 of each (step 14.548) found the first four right (the heading a line is read under is sometimes an
 * earlier entry's, so a disagreeing title alone is no error of exact+page); exact-alone and base+page mostly another work.
 *  - page+title: a line with no number of the site's, the one copy of its library on its catalogue page with its title.
 * Else «exact:several», «number:none», «no-library» or «unresolved». Every index is loaded once a run: two plain
 * queries over manuscripts and source_entries, as in HoldingResolver.
 */
class UnionLineResolver
{
    /**
     * Libraries a union catalogue names otherwise than the site (step 14.772): Dena's «شورا» is the Majlis library («شورا»
     * and «مجلس شورا» were merged into it in step 12.41; «سنا ف» still marks the Senate's copies), «انجمن آثارملی» the
     * society the site names by its later name, «مفتاح، محمد حسین» and «نجومی، سید مرتضی» the libraries of those men. A name
     * may stand for more than one library: «روضاتی» is the library of either Rawdati, and the copy's number decides.
     */
    public const ALIASES = [
        'تهران|شورا' => ['تهران|مجلس'], 'تهران|انجمن آثارملی' => ['تهران|انجمن آثار و مفاخر فرهنگی'],
        'تهران|مفتاح، محمد حسین' => ['تهران|مفتاح'], 'تهران|مینوی، مجتبی' => ['تهران|مینوی'], 'تهران|مطالعات اسلامی' => ['تهران|مؤسسه مطالعات اسلامی'],
        'تهران|حوزه حضرت عبدالعظیم' => ['تهران|حوزه آستان حضرت عبدالعظیم'], 'تهران|مدرسه مروی' => ['تهران|مروی'],
        'اصفهان|دانشگاه اصفهان' => ['اصفهان|دانشگاه'], 'اصفهان|دانشکده ادبیات' => ['اصفهان|ادبیات'], 'اصفهان|دانشکده ادبیات اصفهان' => ['اصفهان|ادبیات'],
        'اصفهان|صارم الدوله' => ['اصفهان|صارم الدوله (کتابخانه فرهنگ اصفهان)', 'اصفهان|صارم الدوله (کتابخانه فرهنگ)'],
        'اصفهان|روضاتی' => ['اصفهان|روضاتی، سید احمد', 'اصفهان|روضاتی، سید محمد علی'], 'اصفهان|ضیاءالدین علامه' => ['اصفهان|علامه فانی (ضیاء الدین)'],
        'مشهد|مدرسه نواب' => ['مشهد|نواب'], 'مشهد|مولوی، عبدالمجید' => ['مشهد|مولوی'], 'اراک|دهگان، ابراهیم' => ['اراک|دهگان'],
        'زهان|مدرسه جعفریه' => ['زهان|مدرسه جعفریه زهان'], 'زنجان|امام جمعه زنجان' => ['زنجان|امام جمعه'], 'قم|مدرسه حجتیه' => ['قم|حجتیه'],
        'قم|طبسی حائری' => ['قم|طبسی'], 'قم|مدرسه فیضیه' => ['قم|فیضیه'], 'قم|مؤسسه امام صادق' => ['قم|امام صادق'],
        'یزد|کاظمینی، میرزا محمد' => ['یزد|کاظمینی'], 'تبریز|قاضی طباطبائی، محمد علی' => ['تبریز|قاضی طباطبائی'],
        'تبریز|دانشکده ادبیات تبریز' => ['تبریز|ادبیات'], 'خوی|شریف' => ['خوی|ملا علی خوئی (شریف)'], 'مراغه|عمومی مراغه' => ['مراغه|عمومی', 'مراغه|کتابخانۀ عمومی مراغه'],
        'مراغه|مسجد جامع' => ['مراغه|مسجد جامع مراغه'], 'بیرجند|دیانی، شیخ محمد علی' => ['بیرجند|دیانی'], 'ساری|عمومی ساری' => ['ساری|عمومی'],
        'سمنان|عمومی سمنان' => ['سمنان|عمومی'], 'سمنان|میراث فرهنگی' => ['سمنان|میراث فرهنگی سمنان'], 'اهواز|دانشگاه اهواز' => ['اهواز|دانشگاه'],
        'رشت|ملی رشت' => ['رشت|ملی'], 'کرمانشاه|نجومی، سید مرتضی' => ['کرمانشاه|نجومی'], 'کرمانشاه|نجومی، سیدمرتضی' => ['کرمانشاه|نجومی'],
        'دامغان|فتحعلی بیگ' => ['دامغان|صادقیه'], 'قائن|فرهنگ و ارشاد اسلامی قائن' => ['قائن|فرهنگ و ارشاد'],
        'کاشان|فرهنگ و ارشاد اسلامی کاشان' => ['کاشان|فرهنگ و ارشاد'], 'اخوان زنجانی|جلیل' => ['زنجان|اخوان زنجانی-جلیل'],
        // the fuller names of Dena's vol. 5 (step 14.965)
        'تهران|مهدوی، اصغر (دکتر)' => ['تهران|مهدوی'], 'تهران|فیاض، علی اکبر (دکتر)' => ['تهران|فیاض'],
        'بابل|مدرسه خاتم الانبیاء (صدر)' => ['بابل|خاتم الانبیاء'], 'یزد|مدرسی، سید محمد (کتابخانه)' => ['یزد|مدرسی'],
        'مراغه|عمومی مراغه (کتابخانه)' => ['مراغه|عمومی', 'مراغه|کتابخانۀ عمومی مراغه'], 'ساری|عمومی ساری (کتابخانه)' => ['ساری|عمومی'],
        'سمنان|عمومی سمنان (کتابخانه)' => ['سمنان|عمومی'], 'مشهد|اصغر زاده (مجموعه)' => ['مشهد|اصغر زاده'],
        'مشهد|اصغرزاده، سید علی اصغر' => ['مشهد|اصغر زاده'],
        'اصفهان|علامه روضاتی (کتابخانه)' => ['اصفهان|روضاتی، سید احمد', 'اصفهان|روضاتی، سید محمد علی'],
        'اصفهان|علامه روضاتی' => ['اصفهان|روضاتی، سید احمد', 'اصفهان|روضاتی، سید محمد علی'],
    ];

    /** @var array<string, list<int>> library ids by «city|name» without spaces */
    private array $libraries = [];

    /** @var array<string, list<int>> copy ids by «library|number as the site writes it» */
    private array $exact = [];

    /** @var array<string, list<int>> copy ids by «library|main number» */
    private array $byMain = [];

    /** @var array<int, int> work id by copy id */
    private array $workOf = [];

    /** @var array<int, list<array{0: int, 1: int, 2: int}>> by copy: Fankha citation's volume, first and last page */
    private array $cited = [];

    /** @var array<string, array<string, array<int, int>>> by libraries: copy ids by «volume:page» of the Fankha citation */
    private array $byPage = [];

    /** @var array<int, list<string>> the titles of each work looked at */
    private array $titles = [];

    public function __construct()
    {
        // the indexes of every copy take about a gigabyte
        \App\Support\MemoryLimit::raiseTo('2048M');
        foreach (DB::table('libraries')->get(['id', 'city', 'name']) as $l) {
            $this->libraries[self::tight($l->city) . '|' . self::tight($l->name)][] = (int) $l->id;
        }
        foreach (self::ALIASES as $name => $sites) {
            $key = self::tightKey($name);
            if (! isset($this->libraries[$key])) {
                $this->libraries[$key] = array_values(array_unique(array_merge(...array_map(fn ($s) => $this->libraries[self::tightKey($s)] ?? [], $sites))));
            }
        }
        DB::table('manuscripts')->select('id', 'library_id', 'shelfmark', 'work_id')->orderBy('id')->chunk(50000, function ($rows) {
            foreach ($rows as $r) {
                $this->workOf[$r->id] = (int) $r->work_id;
                $shelf = preg_replace('/\s+/u', '', Holdings::ascii((string) $r->shelfmark));
                $this->exact[$r->library_id . '|' . $shelf][] = (int) $r->id;
                if (($main = UnionLines::main($shelf)) !== null) {
                    $this->byMain[$r->library_id . '|' . $main][] = (int) $r->id;
                }
            }
        });
        DB::table('source_entries')->where('citable_type', Manuscript::class)->where('origin', SourceEntry::ORIGIN_FANKHA_CITATION)
            ->where('status', '!=', SourceEntry::STATUS_REJECTED)->whereNotNull('page_start')
            ->select('id', 'citable_id', 'volume_number', 'page_start', 'page_end')->orderBy('id')
            ->chunk(50000, function ($rows) {
                foreach ($rows as $r) {
                    $this->cited[$r->citable_id][] = [(int) $r->volume_number, (int) $r->page_start, (int) ($r->page_end ?? $r->page_start)];
                }
            });
    }

    /**
     * @param  array{city: string, library: string, shelfmark: string, series: ?string, volume: ?int, page: ?int}  $line
     * @return array{0: ?int, 1: string}  the copy's id and how, or null and why not
     */
    public function resolve(array $line, ?string $heading): array
    {
        $key = self::tight($line['city']) . '|' . self::tight($line['library']);
        // «(تهران - مجلس ش: 1198) … [سنا ف: 2 - 166]»: the Senate's library, which Dena names «مجلس»
        if (in_array($key, ['تهران|مجلس', 'تهران|شورا'], true) && $line['series'] !== null && str_starts_with(self::tight($line['series']), 'سنا')) {
            $key = 'تهران|مجلسسنا';
        }
        $libraries = $this->libraries[$key] ?? [];
        if (! $libraries) {
            return [null, 'no-library'];
        }
        // a line with no number of the site's (Monzavi's Razavi copies by their section, «رضوی ۴۹ ریاضی», step 14.962): its
        // catalogue page and the title
        if ($line['shelfmark'] === '') {
            $named = $line['page'] === null || $heading === null ? [] : array_values(array_filter($this->onPage($libraries, $line),
                fn ($id) => $this->agrees($this->workOf[$id] ?? 0, $heading)));

            return count($named) === 1 ? [$named[0], 'page+title'] : [null, 'no-number'];
        }
        // a line that prints the number as the site writes it (LibraryLines), not right to left as Dena does
        $shelf = ($line['site_order'] ?? false) ? preg_replace('/\s+/u', '', $line['shelfmark']) : UnionLines::shelfmark($line['shelfmark']);
        $main = UnionLines::main($line['shelfmark']);
        $exact = $base = [];
        foreach ($libraries as $l) {
            array_push($exact, ...($this->exact["{$l}|{$shelf}"] ?? []));
            if ($main !== null) {
                array_push($base, ...($this->byMain["{$l}|{$main}"] ?? []));
            }
        }
        $base = array_values(array_unique($base));
        if (! $base && ! $exact) {
            return [null, 'number:none'];
        }
        $onPage = fn (array $ids) => $line['page'] === null ? [] : array_values(array_filter($ids, function ($id) use ($line) {
            foreach ($this->cited[$id] ?? [] as [$v, $a, $b]) {
                if (($line['volume'] === null || $v === $line['volume']) && $line['page'] >= $a && $line['page'] <= $b) {
                    return true;
                }
            }

            return false;
        }));
        $titled = fn (array $ids) => $heading === null ? [] : array_values(array_filter($ids, fn ($id) => $this->agrees($this->workOf[$id] ?? 0, $heading)));

        if (count($exact) === 1) {
            if (count($onPage($exact)) === 1) {
                return [$exact[0], 'exact+page'];
            }
            if (count($titled($exact)) === 1) {
                return [$exact[0], 'exact+title'];
            }
        }
        $paged = $onPage($base);
        if (count($paged) === 1) {
            return [$paged[0], count($titled($paged)) === 1 ? 'base+page+title' : 'base+page'];
        }
        // a title alone does not tell a copy of no number («بدون شماره / ۱») from the library's other such ones
        $named = $titled($base);
        if (count($named) === 1) {
            return [$named[0], str_contains($line['shelfmark'], 'بدون') ? 'base+title:no-number' : 'base+title'];
        }

        return match (true) {
            count($exact) === 1 => [$exact[0], 'exact-alone'],
            count($exact) > 1 => [null, 'exact:several'],
            default => [null, 'unresolved'],
        };
    }

    /**
     * The copies of the libraries that Fankha cites at the line's volume and page of the catalogue.
     *
     * @param  list<int>  $libraries
     * @return list<int>
     */
    private function onPage(array $libraries, array $line): array
    {
        $key = implode(',', $libraries);
        if (! isset($this->byPage[$key])) {
            $this->byPage[$key] = [];
            foreach (DB::table('manuscripts')->whereIn('library_id', $libraries)->orderBy('id')->pluck('id') as $id) {
                foreach ($this->cited[$id] ?? [] as [$v, $a, $b]) {
                    // an address of many pages is no place of one copy
                    for ($p = $a; $p <= min($b, $a + 3); $p++) {
                        $this->byPage[$key]["{$v}:{$p}"][$id] = (int) $id;
                    }
                }
            }
        }

        return $line['volume'] === null ? [] : array_values($this->byPage[$key]["{$line['volume']}:{$line['page']}"] ?? []);
    }

    /** Whether one of the work's titles is the heading's, or one of its names around «=» («آتشکده = فرهنگ ادویه»). */
    private function agrees(int $work, string $heading): bool
    {
        if (! $work) {
            return false;
        }
        $this->titles[$work] ??= (function () use ($work) {
            $w = DB::table('works')->where('id', $work)->first(['primary_title', 'clean_title', 'alternative_titles']);
            $titles = $w ? [$w->primary_title, $w->clean_title] : [];
            foreach ((array) json_decode((string) ($w->alternative_titles ?? ''), true) as $alt) {
                $titles[] = is_array($alt) ? ($alt['title'] ?? null) : $alt;
            }

            return array_values(array_unique(array_filter($titles, fn ($t) => is_string($t) && trim($t) !== '')));
        })();
        foreach (preg_split('/\s+=\s+/u', $heading) as $name) {
            foreach ($this->titles[$work] as $title) {
                if (Titles::agree($title, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** A «city|name» key without spaces (tight). */
    private static function tightKey(string $key): string
    {
        [$city, $name] = explode('|', $key, 2);

        return self::tight($city) . '|' . self::tight($name);
    }

    /** Letters made one and no spaces, as the OCR splits words («م جلس»، «مسجداعظم»). */
    private static function tight(string $s): string
    {
        return preg_replace('/[\s\x{200C}]+/u', '', strtr($s, ['ي' => 'ی', 'ك' => 'ک']));
    }
}
