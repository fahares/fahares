<?php

namespace App\Support;

/**
 * The note under each chart of the insights page (step 14.234): how the chart is read and what it does not say
 * («reading», the second paragraph under its «lead»), and a few examples taken from the chart's own figures («examples»), so a reader sees one bar or one
 * cell put into words. The examples are built from the data of the page, whole or of a scope, so they stay true
 * when the data changes; an example whose figures are missing is left out.
 */
class InsightsNotes
{
    /**
     * The bold words that open the second paragraph of each note (backlog item 155, step 14.268): the question a
     * reader has on seeing the chart, which the paragraph answers, or «احتیاط.» / «منبع.» where the paragraph is one.
     * Labels kept in Persian: `for()` translates each where it is read.
     *
     * @i18n
     */
    private const LEADS = [
        'timeline' => 'چرا ستون سده‌های نخستین کوتاه است؟',
        'dynasties' => 'آیا این یعنی آن حکومت پشتیبان کتابت بوده است؟',
        'authors' => 'مؤلف پرکار چند بار شمرده می‌شود؟',
        'works' => 'چرا ستون‌های متأخر بلندترند؟',
        'copyGap' => 'این فاصله به چه کار می‌آید؟',
        'places' => 'آیا شهری که دایرۀ بزرگ‌تر دارد کانون بزرگ‌تری بوده است؟',
        'movement' => 'نسخه از چه راهی و کی جابه‌جا شده است؟',
        'subjects' => 'شمار را بخوانیم یا سهم را؟',
        'features' => 'احتیاط.',
        'scribes' => 'آیا هر ردیف یک نفر است؟',
        'libraries' => 'آیا نخستین کتابخانۀ «کهن‌ترین گنجینه‌ها» کهن‌ترین نسخه را دارد؟',
        'dedications' => 'تقدیم اثر چه چیزی را نشان می‌دهد؟',
        'patrons' => 'چرا سهم، و نه شمار؟',
        'facsimiles' => 'احتیاط.',
        'sizes' => 'میانه را بخوانیم یا میانگین را؟',
        'languageScripts' => 'زبان و خط هر نسخه از کجا گرفته شده است؟',
        'topWorks' => 'احتیاط.',
        'copiesPerWork' => 'این ناهمسانی چه می‌گوید؟',
        'centuryWorks' => 'از کنار هم خواندن سده‌ها چه برمی‌آید؟',
        'unprinted' => 'آیا این آثار به‌راستی چاپ نشده‌اند؟',
        'collections' => 'چرا دو اثر در یک مجلد کنار هم می‌آیند؟',
        'scripts' => 'احتیاط.',
        'languages' => 'چرا سهم یک زبان در دو شمارش فرق دارد؟',
        'sources' => 'منبع.',
        'sourceOverlap' => 'وصف دو فهرست از یک نسخه چه سودی دارد؟',
        'topAuthors' => 'چرا دو فهرست یکی نیستند؟',
        'lifeCities' => 'این شمارها از کجا آمده و چه‌قدر کامل است؟',
        'formats' => 'آیا این همان قطع‌های رقعی و وزیری و رحلی است؟',
        'autographs' => 'آیا هر نسخۀ این شمار به‌راستی خط مؤلف است؟',
        'anonymous' => 'آیا اثر بی مؤلف یعنی مؤلفش ناشناخته است؟',
        'librarySubjects' => 'آیا موضوع پررنگ، بیشترین نسخه‌های کتابخانه را دارد؟',
        'catalogers' => 'چرا این آمار به کار خوانندۀ ارقام دیگر می‌آید؟',
        'completeness' => 'آیا سهم پایین یعنی فهرست کم‌کاری کرده است؟',
        'derived' => 'احتیاط.',
    ];

    private array $data;

    private int $minCopies;

    private function __construct(array $data)
    {
        $this->data = $data;
        $this->minCopies = (int) config('insights.grid_min_copies');
    }

    /** @return array<string, array{reading: string[], lead: string, examples: string[]}> by the id of the chart's section */
    public static function for(array $data): array
    {
        $notes = new self($data);
        $all = [];
        foreach (['timeline', 'dynasties', 'authors', 'works', 'copyGap', 'places', 'movement', 'subjects', 'features', 'scribes', 'libraries', 'dedications',
            'patrons', 'facsimiles', 'sizes', 'languageScripts', 'topWorks', 'copiesPerWork', 'centuryWorks', 'unprinted', 'collections',
            'scripts', 'languages', 'sources', 'sourceOverlap', 'topAuthors', 'lifeCities', 'formats', 'autographs', 'anonymous', 'librarySubjects', 'catalogers', 'completeness', 'derived'] as $chart) {
            [$reading, $examples] = $notes->$chart();
            $all[$chart] = ['reading' => $reading, 'lead' => __(self::LEADS[$chart]), 'examples' => array_values(array_filter($examples))];
        }

        return $all;
    }

    private static function n(int|float|null $n): string
    {
        return Num::num($n);
    }

    private static function pct(int|float $value): string
    {
        return Num::digits(str_replace('.', '٫', (string) $value)) . '٪';
    }

    private static function share(int|float $part, int|float $whole): string
    {
        return self::pct($whole > 0 ? round($part * 100 / $whole, 1) : 0);
    }

    /** A decimal figure: «۲٫۵» */
    private static function dec(mixed $v): string
    {
        return Num::digits(str_replace('.', '٫', (string) $v));
    }

    private static function century(int $c): string
    {
        return __('سدۀ :n', ['n' => Num::digits($c)]);
    }

    /** «about three times», for a ratio worth saying */
    private static function times(int|float $larger, int|float $smaller): ?string
    {
        if ($smaller <= 0 || $larger / $smaller < 1.5) {
            return null;
        }
        $ratio = $larger / $smaller;

        return __(':n برابر', ['n' => $ratio >= 10 ? Num::num((int) round($ratio)) : self::dec(round($ratio, 1))]);
    }

    /** The row of the largest count */
    private static function top(array $rows, string $key = 'count'): ?array
    {
        $rows = array_filter($rows, fn ($r) => ($r[$key] ?? 0) > 0);
        if (! $rows) {
            return null;
        }
        usort($rows, fn ($a, $b) => $b[$key] <=> $a[$key]);

        return $rows[0];
    }

    private function timeline(): array
    {
        $t = $this->data['timeline'];
        $peak = self::top($t['centuries']);
        $examples = [];
        if ($peak) {
            $examples[] = __('بلندترین ستون :century است، با :n نسخه، یعنی :share همۀ نسخه‌های تاریخ‌دار. از این شمار، :exact نسخه سال معین دارند و :range نسخه تنها با سده یا بخشی از آن آمده‌اند.', [
                'century' => self::century($peak['century']), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $t['shown']),
                'exact' => self::n($peak['exact'] + $peak['exact_doubtful']), 'range' => self::n($peak['range'] + $peak['range_doubtful']),
            ]);
            $earlier = collect($t['centuries'])->firstWhere('century', $peak['century'] - 3);
            if ($earlier && ($times = self::times($peak['count'], $earlier['count']))) {
                $examples[] = __('شمار نسخه‌ها در :earlier برابر :n است؛ پس نسخه‌های :century نزدیک به :times آن است.', [
                    'earlier' => self::century($earlier['century']), 'n' => self::n($earlier['count']), 'century' => self::century($peak['century']), 'times' => $times,
                ]);
            }
            $decades = array_map(fn ($a, $b) => $a + $b, $peak['decades'], $peak['decades_doubtful']);
            if (max($decades) > 0) {
                $i = array_search(max($decades), $decades, true);
                $from = ($peak['century'] - 1) * 100 + $i * 10 + 1;
                $examples[] = __('در نمودار دهه‌ها، پرنسخه‌ترین دهۀ :century سال‌های :from تا :to است، با :n نسخۀ سال‌دار.', [
                    'century' => self::century($peak['century']), 'from' => Num::digits($from), 'to' => Num::digits($from + 9), 'n' => self::n(max($decades)),
                ]);
            }
        }

        return [[
            __('هر ستون یک سدۀ هجری است و بلندی‌اش شمار نسخه‌هایی که در آن سده کتابت شده‌اند. بخش پررنگ ستون نسخه‌هایی است که سال کتابتشان معلوم است، و بخش طلایی نسخه‌هایی که فهرست‌نگار تنها سده‌شان را گفته است. رنگ کم‌رنگ‌تر هر بخش، تاریخ‌هایی است که فهرست با تردید آورده است.'),
            __('این نمودار شمار نسخه‌های بازمانده و فهرست‌شده را نشان می‌دهد، نه شمار همۀ نسخه‌هایی که در آن سده نوشته شده‌اند. نسخۀ کهن‌تر بیشتر از میان رفته است، پس کوتاهی ستون سده‌های نخستین تنها از کمی کتابت نیست. در سدۀ چهاردهم هم با فراگیر شدن چاپ، استنساخ کم شد.'),
        ], $examples];
    }

    private function dynasties(): array
    {
        $dy = $this->data['dynasties'];
        $examples = [];
        if ($first = $dy['items'][0] ?? null) {
            $city = $first['cities'][0];
            $examples[] = __('بیشترین نسخه از روزگار :name است: :n نسخه، یعنی :share نسخه‌های این نمودار، از سال :from تا :to. از این شمار :city_n نسخه در :city کتابت شده است.', [
                'name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'share' => self::share($first['count'], $dy['ruled']),
                'from' => Num::digits($first['from']), 'to' => Num::digits($first['to']), 'city_n' => self::n($city['count']), 'city' => InsightsShown::name($city['name']),
            ]);
        }
        if (($second = $dy['items'][1] ?? null) && ($times = self::times($first['count'], $second['count']))) {
            $examples[] = __('پس از آن :second است با :n نسخه؛ نسخه‌های :first :times آن است.', [
                'second' => InsightsShown::name($second['name']), 'n' => self::n($second['count']), 'first' => InsightsShown::name($first['name']), 'times' => $times,
            ]);
        }
        // The count and the density tell two stories: the densest rule among those with enough copies, when it is not the largest
        $firm = array_filter($dy['items'], fn ($row) => $row['count'] >= (int) config('insights.min_sample'));
        if ($first && ($dense = self::top($firm, 'density')) && $dense['name'] !== $first['name']) {
            $examples[] = __('ولی به نسبت سال‌های حکومت، :dense پیش است: در :years سال حکومتش :n نسخه کتابت شده، یعنی :density نسخه در هر ده سال؛ برای :first این عدد :first_density است.', [
                'dense' => InsightsShown::name($dense['name']), 'years' => self::n($dense['years']), 'n' => self::n($dense['count']), 'density' => self::n($dense['density']),
                'first' => InsightsShown::name($first['name']), 'first_density' => self::n($first['density']),
            ]);
        } elseif ($first && $second) {
            $examples[] = __('به نسبت سال‌های حکومت هم :first پیش است: :density نسخه در هر ده سال، در برابر :second_density برای :second.', [
                'first' => InsightsShown::name($first['name']), 'density' => self::n($first['density']), 'second_density' => self::n($second['density']), 'second' => InsightsShown::name($second['name']),
            ]);
        }
        if ($first) {
            $examples[] = __('از همۀ نسخه‌های سال‌دار و شهردار که در سال‌های :name در هر جا کتابت شده‌اند، :pct در قلمرو آن بوده است.', ['name' => InsightsShown::name($first['name']), 'pct' => self::pct($first['share'])]);
        }
        if (($composed = $dy['works']['items'][0] ?? null) && $dy['works']['ruled'] >= (int) config('insights.min_sample')) {
            $examples[] = __('با دکمۀ «آثار (تألیف)»، همین سه سنجه برای آثاری می‌آید که در قلمرو و روزگار هر سلسله تألیف شده‌اند: بیشترینشان از روزگار :name است، :n اثر از :ruled اثری که سال و شهر تألیف دارند.', [
                'name' => InsightsShown::name($composed['name']), 'n' => self::n($composed['count']), 'ruled' => self::n($dy['works']['ruled']),
            ]);
        }
        // A dynasty whose copies come mostly from one city
        foreach ($dy['items'] as $row) {
            if ($row['count'] >= 50 && $row['cities'][0]['count'] * 2 > $row['count'] && $row !== $first) {
                $examples[] = __('نسخه‌های روزگار :name بیشتر از یک شهر است: :n نسخه از :total نسخه در :city کتابت شده است.', [
                    'name' => InsightsShown::name($row['name']), 'n' => self::n($row['cities'][0]['count']), 'total' => self::n($row['count']), 'city' => InsightsShown::name($row['cities'][0]['name']),
                ]);
                break;
            }
        }
        $examples[] = __('نمونۀ شمارش: نسخه‌ای که در سال ۱۰۴۰ در اصفهان کتابت شده به صفویان می‌رسد، و نسخه‌ای که همان سال در لاهور کتابت شده به گورکانیان هند.');

        return [[
            __('در نمودار ردیفی، هر نوار یک سلسله است از آغاز تا پایان حکومتش، و در فهرست زیر آن هر ردیف یک سلسله با نسخه‌هایی که در قلمرو آن و در روزگار آن کتابت شده‌اند. فهرست سه چینش دارد: نسخه در هر ده سال حکومت، شمار نسخه‌ها، و سهم سلسله از نسخه‌های همان سال‌ها. برای این شمارش، هم سال کتابت نسخه باید معلوم باشد و هم شهر کتابتش؛ سپس نقشۀ تاریخی می‌گوید آن شهر در آن دهه در دست کدام حکومت بوده است.'),
            __('نه؛ نمودار از پشتیبانی یک حکومت از کتابت چیزی نمی‌گوید و تنها می‌گوید نسخه در قلمرو و روزگار آن نوشته شده است. شهری مانند نجف که چند بار میان صفویان و عثمانیان دست‌به‌دست شده، نسخه‌هایش میان آن دو بخش می‌شود. سلسلۀ دیرپا با شمار خام بزرگ‌تر دیده می‌شود، پس «نسخه در هر ده سال» را بخوانید؛ و چون از سده‌های نزدیک‌تر نسخۀ بیشتری مانده است، «سهم از نسخه‌های همان سال‌ها» سلسله‌های کهن و نو را سنجیدنی می‌کند.'),
        ], $examples];
    }

    private function authors(): array
    {
        $a = $this->data['authors'];
        $peak = self::top($a['centuries']);
        $examples = [];
        if ($peak) {
            $examples[] = __('پرشمارترین ستون :century است: :n مؤلف در این سده درگذشته‌اند، یعنی :share مؤلفانی که در نمودار آمده‌اند.', [
                'century' => self::century($peak['century']), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $a['shown']),
            ]);
            if ($peak['range'] + $peak['range_doubtful'] > 0) {
                $examples[] = __('از همین ستون، وفات :n مؤلف تنها با سده ثبت شده است (بخش طلایی) و سال دقیقش دانسته نیست.', ['n' => self::n($peak['range'] + $peak['range_doubtful'])]);
            }
        }
        $examples[] = __('از :total مؤلف این آمار، تاریخ وفات :n نفر (:pct) ثبت است؛ بقیه در هیچ ستونی نیستند.', [
            'total' => self::n($a['total']), 'n' => self::n($a['counted']), 'pct' => self::pct($a['coverage']),
        ]);

        return [[
            __('هر مؤلف در سده‌ای شمرده می‌شود که در آن درگذشته است، نه سده‌ای که در آن زیسته یا نوشته است. پس کسی که بیشتر عمرش در سدۀ دوازدهم گذشته و در سال ۱۲۰۵ درگذشته، در ستون سدۀ سیزدهم است.'),
            __('یک بار. «مؤلف» در اینجا هر کسی است که دست‌کم یک اثر از او در فهارس آمده باشد. مؤلفی که آثار بسیار دارد و مؤلفی که یک رساله دارد، هر کدام یک بار شمرده می‌شوند.'),
        ], $examples];
    }

    private function works(): array
    {
        $w = $this->data['compositions'];
        $peak = self::top($w['centuries']);
        $examples = [];
        if ($peak) {
            $examples[] = __('بیشترین آثارِ تاریخ‌دار از :century است: :n اثر، یعنی :share آثاری که در نمودار آمده‌اند.', [
                'century' => self::century($peak['century']), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $w['shown']),
            ]);
        }
        $examples[] = __('تنها :pct آثار (:n اثر) تاریخ تألیف دارند، پس این نمودار نمونه‌ای از آثار است، نه همۀ آن‌ها.', ['pct' => self::pct($w['coverage']), 'n' => self::n($w['counted'])]);
        $reading = [];
        if (($w['estimated_shown'] ?? 0) > 0) {
            $with = array_map(fn ($c) => ['count' => $c['count'] + $c['estimated']] + $c, $w['centuries']);
            $top = self::top($with);
            $examples[] = __('با لایۀ «تخمینی» :n اثر دیگر به نمودار می‌آید و بلندترین ستون :century می‌شود: :top اثر، که :estimated اثر آن تخمینی است.', [
                'n' => self::n($w['estimated']), 'century' => self::century($top['century']), 'top' => self::n($top['count']), 'estimated' => self::n($top['estimated']),
            ]);
            $reading[] = __('لایۀ هاشورخوردۀ «تخمینی» آثاری است که فهرست‌ها تاریخ تألیفشان را نیاورده‌اند، ولی فهارس زمانشان را از نشانه‌های دیگر برآورد کرده است: مانند اینکه اثر پیش از وفات مؤلفش و پیش از کهن‌ترین نسخه‌اش نوشته شده است، و شرح پس از متن خود. این برآورد یک بازه است، نه یک سال («میان ۱۱۸۵ و ۱۲۴۰ ق» در صفحۀ اثر)، و اثری که بازه‌اش دو سده را می‌پوشاند میان آن دو پخش می‌شود. پس عددهای این لایه را تقریبی بخوانید. با برداشتن نشان «با تاریخ‌های تخمینی» نمودار تنها آثار تاریخ‌دار را نشان می‌دهد.');
        }

        return [array_merge([
            __('هر اثر در سده‌ای شمرده می‌شود که تألیف شده است، هر جا فهرست تاریخ تألیف را آورده باشد. این نمودار را با نمودار وفات مؤلفان یکی نگیرید: آن یکی اشخاص را می‌شمارد و این یکی آثار را، و پوشش دو نمودار بسیار فرق دارد.'),
            __('فهرست‌نگاران تاریخ تألیف آثار متأخر را بیشتر ثبت کرده‌اند، چون مؤلفان متأخر خود بیشتر در پایان اثر تاریخ گذاشته‌اند. پس بلندی ستون‌های متأخر تا اندازه‌ای از همین است.'),
        ], $reading), $examples];
    }

    private function copyGap(): array
    {
        $g = $this->data['copy_gap'];
        $examples = [];
        $name = fn (array $band) => match (true) {
            $band['above'] === null => __('بیش از :n سال پیش از وفات', ['n' => Num::digits(-$band['upto'])]),
            $band['upto'] === 0 => __('در زمان حیات مؤلف'),
            $band['upto'] === null => __('بیش از :n سال پس از وفات', ['n' => Num::digits($band['above'])]),
            default => __(':from تا :to سال پس از وفات', ['from' => Num::digits($band['above'] + 1), 'to' => Num::digits($band['upto'])]),
        };
        if ($g['placed'] > 0) {
            $peak = self::top($g['bands']);
            $examples[] = __('پرشمارترین ردیف «:name» است: :n نسخه، یعنی :share نسخه‌های این نمودار.', ['name' => $name($peak), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $g['placed'])]);
            $lifetime = collect($g['bands'])->firstWhere('upto', 0);
            $century = array_sum(array_column(array_filter($g['bands'], fn ($b) => $b['above'] !== null && $b['upto'] !== null && $b['upto'] <= 100), 'count'));
            if ($lifetime) {
                $examples[] = __(':n نسخه (:share) در زمان حیات مؤلف کتابت شده‌اند، و روی هم :century نسخه‌ها تا صد سال پس از وفات او.', [
                    'n' => self::n($lifetime['count']), 'share' => self::share($lifetime['count'], $g['placed']), 'century' => self::share($century, $g['placed']),
                ]);
            }
        }
        $examples[] = __('نمونۀ شمارش: نسخه‌ای با تاریخ کتابت ۱۰۸۰ از اثرِ مؤلفی که در ۱۰۳۰ درگذشته است، ۵۰ سال فاصله دارد و در ردیف «۱ تا ۵۰ سال پس از وفات» است.');

        return [[
            __('هر ردیف یک بازۀ زمانی است و نوارش شمار نسخه‌هایی که در آن فاصله از وفات مؤلف کتابت شده‌اند. ردیف «در زمان حیات مؤلف» نسخه‌هایی است که تاریخ کتابتشان پیش از وفات مؤلف یا در همان سال است.'),
            __('هر چه نسخه‌های یک اثر به زمان مؤلف نزدیک‌تر باشند، برای تصحیح متن ارزش بیشتری دارند. ردیف‌های دور نشان می‌دهند که متن تا چند سده پس از مؤلف هنوز خوانده و استنساخ می‌شده است.'),
        ], $examples];
    }

    private function places(): array
    {
        $p = $this->data['places'];
        $cities = $p['cities'];
        $examples = [];
        $first = self::top($cities);
        if ($first) {
            $text = __('بزرگ‌ترین دایره :name است، با :n نسخه، یعنی :share نسخه‌های روی نقشه.', ['name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'share' => self::share($first['count'], $p['mapped'])]);
            if ($first['centuries']) {
                $c = array_search(max($first['centuries']), $first['centuries'], true);
                $text .= ' ' . __('اوج کتابت در این شهر :century است، با :n نسخه.', ['century' => self::century((int) $c), 'n' => self::n($first['centuries'][$c])]);
            }
            $examples[] = $text;
        }
        // The first city of the earliest and of the latest century with enough copies, when they differ
        $leaders = [];
        foreach ($cities as $city) {
            foreach ($city['centuries'] as $c => $n) {
                if (! isset($leaders[$c]) || $n > $leaders[$c][1]) {
                    $leaders[$c] = [$city['name'], $n];
                }
            }
        }
        $leaders = array_filter($leaders, fn ($l) => $l[1] >= (int) config('insights.min_sample'));
        ksort($leaders);
        $early = array_key_first($leaders);
        $late = array_key_last($leaders);
        if (count($leaders) > 1 && $leaders[$early][0] !== $leaders[$late][0]) {
            $examples[] = __('با لغزندۀ سال، جابه‌جایی کانون‌ها دیده می‌شود: در :early بیشترین نسخۀ دارای محل کتابت از :early_city است (:early_n نسخه) و در :late از :late_city (:late_n نسخه).', [
                'early' => self::century((int) $early), 'early_city' => $leaders[$early][0], 'early_n' => self::n($leaders[$early][1]),
                'late' => self::century((int) $late), 'late_city' => $leaders[$late][0], 'late_n' => self::n($leaders[$late][1]),
            ]);
        }
        if (($scribed = self::top($cities, 'scribes')) && $scribed['scribes'] > 1) {
            $examples[] = __('در لایۀ «کاتبان»، نخستین شهر :name است: :n کاتبِ شناخته دست‌کم یک نسخه در آن کتابت کرده‌اند.', ['name' => InsightsShown::name($scribed['name']), 'n' => self::n($scribed['scribes'])]);
        }
        if (($origin = self::top($cities, 'origins')) && $origin['origins'] > 1) {
            $examples[] = __($origin['scribes'] > 0 ? 'در لایۀ «خاستگاه»، نخستین شهر :name است: نام :n مؤلف و کاتب نسبتِ این شهر را دارد، در برابر :scribes کاتبی که نسخه‌ای در خود این شهر نوشته‌اند.'
                : 'در لایۀ «خاستگاه»، نخستین شهر :name است: نام :n مؤلف و کاتب نسبتِ این شهر را دارد.',
                ['name' => InsightsShown::name($origin['name']), 'n' => self::n($origin['origins']), 'scribes' => self::n($origin['scribes'])]);
        }
        $composed = self::top($cities, 'works');
        if ($composed) {
            $examples[] = __('در لایۀ «محل تألیف»، نخستین شهر :name است، با :n اثر. این لایه تنها بر :mapped اثر تکیه دارد.', [
                'name' => InsightsShown::name($composed['name']), 'n' => self::n($composed['works']), 'mapped' => self::n($p['composition']['mapped']),
            ]);
        }

        return [[
            __('هر دایره یک شهر است و مساحتش به شمار نسخه‌هایی بستگی دارد که کاتب در انجامه نوشته آن‌ها را در آن شهر کتابت کرده است. با «لایه» میان نسخه‌ها، آثار، کاتبان و مؤلفان هر شهر، و خاستگاه، زادگاه و محل وفات اشخاص جابه‌جا می‌شوید. با لغزندۀ سال، نقشه را تا یک سال یا در صد سال پیش از آن می‌بینید، و قلمرو حکومت‌های همان دهه زیر شهرها می‌آید. روی هر شهر بزنید تا ارقامش کنار نقشه بیاید؛ فهرست کنار نقشه همان شهرها را به ترتیب شمار می‌آورد.'),
            __('نه همیشه. بیشتر نسخه‌ها محل کتابت ندارند، پس نقشه تصویر همان بخشی است که کاتبش نام شهر را نوشته است. شهری که دایرۀ بزرگ دارد، شاید تا اندازه‌ای از آن رو بزرگ است که کاتبانش بیشتر نام شهر را می‌نوشته‌اند، یا فهرست‌نگاران کتابخانه‌هایش این آگاهی را دقیق‌تر ثبت کرده‌اند.'),
        ], $examples];
    }

    private function movement(): array
    {
        $mv = $this->data['movement'];
        $examples = [];
        if ($origin = $mv['origins'][0] ?? null) {
            $away = self::top(array_filter($origin['items'], fn ($r) => $r['name'] !== $origin['name']));
            $examples[] = __($away ? 'از :total نسخه‌ای که در :name کتابت شده‌اند، :stayed نسخه (:share) هنوز در کتابخانه‌های همان شهرند، و :n نسخه (:away_share) اکنون در :away هستند.'
                : 'از :total نسخه‌ای که در :name کتابت شده‌اند، :stayed نسخه (:share) هنوز در کتابخانه‌های همان شهرند.', [
                    'total' => self::n($origin['total']), 'name' => InsightsShown::name($origin['name']), 'stayed' => self::n($origin['stayed']), 'share' => self::share($origin['stayed'], $origin['total']),
                    'n' => self::n($away['count'] ?? 0), 'away_share' => self::share($away['count'] ?? 0, $origin['total']), 'away' => $away['name'] ?? '',
                ]);
        }
        if ($destination = $mv['destinations'][0] ?? null) {
            $from = self::top(array_filter($destination['items'], fn ($r) => $r['name'] !== $destination['name']));
            if ($from) {
                $examples[] = __('در جهت دیگر: از :total نسخۀ دارای محل کتابت در کتابخانه‌های :name، :n نسخه در :from کتابت شده‌اند و :stayed نسخه در خود :name.', [
                    'total' => self::n($destination['total']), 'name' => InsightsShown::name($destination['name']), 'n' => self::n($from['count']), 'from' => InsightsShown::name($from['name']), 'stayed' => self::n($destination['stayed']),
                ]);
            }
        }
        if ($mv['mapped'] > 0) {
            $examples[] = __('روی هم :pct نسخه‌ها در همان شهری مانده‌اند که کتابت شده‌اند، و بقیه جابه‌جا شده‌اند.', ['pct' => self::pct($mv['stayed_share'])]);
        }

        return [[
            __('این نمودار دو شهر هر نسخه را کنار هم می‌گذارد: شهری که در آن کتابت شده و شهر کتابخانه‌ای که امروز آن را دارد. در حالت «از محل کتابت» یک شهرِ کتابت را برمی‌گزینید و می‌بینید نسخه‌هایش امروز کجایند. در حالت «به شهر امروز» شهر یک کتابخانه را برمی‌گزینید و می‌بینید نسخه‌هایش از کجا آمده‌اند.'),
            __('نمودار از مسیر و زمان جابه‌جایی چیزی نمی‌گوید؛ تنها آغاز و پایان را دارد. نسخه‌ای که در هرات نوشته شده و امروز در مشهد است، شاید چند بار دست‌به‌دست شده باشد. کتابخانه‌های بیرون از ایران هم کمتر در فهارس‌اند، پس نسخه‌هایی که از ایران بیرون رفته‌اند در این آمار کم‌شمارند.'),
        ], $examples];
    }

    /**
     * Two examples of a grid of rows per century: the largest row with its best century, and the row whose share
     * changes most between two centuries with enough copies.
     */
    private function gridExamples(array $grid, string $unit): array // $unit: 'century', 'language' or 'script' (which base the share is of)
    {
        $enough = array_column(array_filter($grid['centuries'], fn ($c) => $c['count'] >= $this->minCopies), 'century');
        if (! $grid['rows'] || count($enough) < 2) {
            return [];
        }
        $examples = [];
        $row = $grid['rows'][0];
        $cells = array_intersect_key($row['cells'], array_flip($enough));
        $best = array_search(max(array_column($cells, 'share')), array_column($cells, 'share', null), true);
        $c = array_keys($cells)[$best];
        $examples[] = __('پرشمارترین ردیف «:name» است، با :total نسخه. بیشترین سهمش در :century است: :n نسخه، یعنی :pct نسخه‌های آن سده.', [
            'name' => InsightsShown::name($row['name']), 'total' => self::n($row['total']), 'century' => self::century($c), 'n' => self::n($cells[$c]['count']), 'pct' => self::pct($cells[$c]['share']),
        ]);

        $swing = null;
        foreach ($grid['rows'] as $row) {
            $cells = array_intersect_key($row['cells'], array_flip($enough));
            $shares = array_map(fn ($cell) => $cell['share'], $cells);
            $gap = max($shares) - min($shares);
            if ($swing === null || $gap > $swing[0]) {
                $swing = [$gap, $row['name'], array_search(min($shares), $shares, true), min($shares), array_search(max($shares), $shares, true), max($shares)];
            }
        }
        if ($swing && $swing[0] >= 1) {
            [, $name, $lowAt, $low, $highAt, $high] = $swing;
            // The earlier century first, as the reader follows the columns
            [$firstAt, $first, $lastAt, $last] = $lowAt < $highAt ? [$lowAt, $low, $highAt, $high] : [$highAt, $high, $lowAt, $low];
            $up = $highAt > $lowAt;
            $args = ['name' => InsightsShown::name($name), 'first_at' => self::century($firstAt), 'first' => self::pct($first), 'last_at' => self::century($lastAt), 'last' => self::pct($last)];
            $examples[] = match ($unit) {
                'century' => __($up ? 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها بالا رفته است.'
                    : 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها پایین آمده است.', $args),
                'language' => __($up ? 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های زبان‌دار همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها بالا رفته است.'
                    : 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های زبان‌دار همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها پایین آمده است.', $args),
                'script' => __($up ? 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های خط‌دار همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها بالا رفته است.'
                    : 'بیشترین دگرگونی در «:name» است: سهمش از نسخه‌های خط‌دار همان سده در :first_at برابر :first است و در :last_at برابر :last؛ یعنی در گذر سده‌ها پایین آمده است.', $args),
            };
        }

        return $examples;
    }

    private function subjects(): array
    {
        return [[
            __('هر ردیف یک موضوع و هر ستون یک سده است. خانۀ برخورد آن دو، نسخه‌های آن موضوع را در آن سده نشان می‌دهد. در حالت «شمار» عدد نسخه‌ها را می‌بینید و در حالت «سهم» درصدشان را از همۀ نسخه‌های همان سده. هر چه خانه پررنگ‌تر باشد، عددش بزرگ‌تر است.'),
            __('برای سنجیدن سده‌ها با هم، حالت «سهم» را بخوانید. شمار نسخه‌ها در سده‌های متأخر در همۀ موضوع‌ها بیشتر است، چون نسخۀ بیشتری مانده است؛ ولی سهم نشان می‌دهد که از نسخه‌های هر سده چه بخشی به یک موضوع رسیده است. موضوع هر نسخه، موضوع اثر آن است.'),
        ], $this->gridExamples($this->data['subjects'], 'century')];
    }

    private function features(): array
    {
        return [[
            __('هر ردیف یک ویژگی نسخه است: مذهّب (آراسته به زر)، تصحیح‌شده، مقابله‌شده با نسخۀ دیگر، دارای حاشیه، و به خط مؤلف. هر خانه نسخه‌هایی را نشان می‌دهد که آن ویژگی را دارند و در آن سده کتابت شده‌اند. یک نسخه می‌تواند چند ویژگی داشته باشد و در چند ردیف شمرده شود.'),
            __('این ارقام بازتاب دقت فهرست‌نگار هم هست. فهرستی که حاشیه‌ها را همیشه یاد می‌کند، سهم «دارای حاشیه» را در نسخه‌های خودش بالا می‌برد. پس اختلاف‌های کوچک میان دو سده را نشانۀ دگرگونی واقعی نگیرید.'),
        ], $this->gridExamples($this->data['features'], 'century')];
    }

    private function scribes(): array
    {
        $sb = $this->data['scribes'];
        $examples = [];
        $years = fn (array $row) => $row['from'] !== null
            ? ($row['from'] === $row['to'] ? __('سال :n', ['n' => Num::digits($row['from'])]) : __('سال‌های :from تا :to', ['from' => Num::digits($row['from']), 'to' => Num::digits($row['to'])]))
            : null;
        if ($first = $sb['items'][0] ?? null) {
            $args = ['name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'years' => $years($first), 'city' => InsightsShown::name($first['city'])];
            $examples[] = match (true) {
                (bool) $years($first) && $first['city'] => __('نخستین ردیف :name است، با :n نسخه. نسخه‌های سال‌دارش از :years است، و بیشترین نسخه‌اش در :city کتابت شده است.', $args),
                (bool) $years($first) => __('نخستین ردیف :name است، با :n نسخه. نسخه‌های سال‌دارش از :years است.', $args),
                (bool) $first['city'] => __('نخستین ردیف :name است، با :n نسخه، و بیشترین نسخه‌اش در :city کتابت شده است.', $args),
                default => __('نخستین ردیف :name است، با :n نسخه.', $args),
            };
            if ($first['from'] !== null && $first['to'] - $first['from'] > 70) {
                $examples[] = __('فاصلۀ :n سالۀ نسخه‌های این ردیف از عمر کاری یک کاتب بیشتر است؛ چنین بازه‌ای نشان می‌دهد که زیر این نام بیش از یک کاتب هم‌نام گرد آمده‌اند، یا تاریخ برخی نسخه‌ها نادرست است.', ['n' => Num::digits($first['to'] - $first['from'])]);
            }
        }
        if ($sb['scribes'] > 0) {
            $examples[] = __('روی هم :n نسخه کاتبِ شناخته دارند، از :scribes کاتب؛ یعنی هر کاتب به‌طور میانگین :mean نسخه. کاتبان این جدول بسیار بالاتر از این میانگین‌اند.', [
                'n' => self::n($sb['with_scribe']), 'scribes' => self::n($sb['scribes']), 'mean' => self::dec(round($sb['with_scribe'] / $sb['scribes'], 1)),
            ]);
        }

        return [[
            __('جدول کاتبانی را می‌آورد که بیشترین نسخه به نامشان ثبت است. ستون «سال‌ها و شهر» بازۀ نسخه‌های سال‌دار هر کاتب و شهری را نشان می‌دهد که بیشتر در آن کتابت کرده است. روی شمار نسخه بزنید تا نسخه‌های همان کاتب را ببینید.'),
            __('نه همیشه. نام‌های پرتکرار مانند «محمد حسین» یا «محمد علی» میان کاتبان بسیار است، و یک ردیف شاید چند کاتب هم‌نام را در خود داشته باشد. بازۀ سال‌ها بهترین نشانه است: بازه‌ای بلندتر از شصت یا هفتاد سال به یک نفر نمی‌خورد.'),
        ], $examples];
    }

    private function topAuthors(): array
    {
        $ta = $this->data['top_authors'];
        $examples = [];
        $works = $ta['by_works'][0] ?? null;
        $copies = $ta['by_copies'][0] ?? null;
        if ($works) {
            $examples[] = __('پراثرترین مؤلف :name است، با :works اثر و :copies نسخه؛ یعنی هر اثرش به‌طور میانگین :mean نسخه دارد.', [
                'name' => InsightsShown::name($works['name']), 'works' => self::n($works['works']), 'copies' => self::n($works['copies']), 'mean' => self::dec(round($works['copies'] / max(1, $works['works']), 1)),
            ]);
        }
        if ($copies && $works && $copies['id'] !== $works['id']) {
            $examples[] = __('پرنسخه‌ترین مؤلف :name است، با :copies نسخه از :works اثر؛ یعنی هر اثرش به‌طور میانگین :mean نسخه دارد.', [
                'name' => InsightsShown::name($copies['name']), 'copies' => self::n($copies['copies']), 'works' => self::n($copies['works']), 'mean' => self::dec(round($copies['copies'] / max(1, $copies['works']), 1)),
            ]);
        }
        $both = count(array_intersect(array_column($ta['by_works'], 'id'), array_column($ta['by_copies'], 'id')));
        if ($works && $copies) {
            $examples[] = __($both > 0 ? 'از :total مؤلف فهرست نخست، :n تن در فهرست دوم هم هستند.' : 'از :total مؤلف فهرست نخست، هیچ‌کدام در فهرست دوم هم هستند.', ['total' => self::n(count($ta['by_works'])), 'n' => self::n($both)]);
        }
        if ($ta['authors'] > 0) {
            $examples[] = __('از :total مؤلف این دامنه، :n تن (:share) تنها یک اثر دارند.', ['total' => self::n($ta['authors']), 'n' => self::n($ta['single']), 'share' => self::share($ta['single'], $ta['authors'])]);
        }

        return [[
            __('دو فهرست کنار هم آمده است: مؤلفانی که بیشترین اثر به نامشان ثبت است، و مؤلفانی که از آثارشان بیشترین نسخه مانده است. در هر ردیف هر دو شمار آمده و شماری که فهرست بر پایۀ آن چیده شده پررنگ است. روی هر شمار بزنید تا آثار یا نسخه‌های همان مؤلف را ببینید.'),
            __('چون شمار اثر از پرکاری مؤلف می‌گوید و شمار نسخه از رواج آثارش. مؤلفی که ده‌ها رسالۀ کوتاه در پاسخ پرسش‌ها نوشته، آثار بسیار دارد و از هر کدام چند نسخه؛ مؤلف یک متن درسی، با چند اثر هزاران نسخه دارد. شمار اثر به شیوۀ فهرست‌نگاری هم بسته است: رساله‌هایی که جدا فهرست شده‌اند هر کدام یک اثر شمرده می‌شوند، و اثری که به نادرست به مؤلفی نسبت داده شده نیز در شمار اوست.'),
        ], $examples];
    }

    private function lifeCities(): array
    {
        $lc = $this->data['life_cities'];
        $kinds = \App\Models\PersonPeriod::KINDS;
        $examples = [];
        if ($first = $lc['cities'][0] ?? null) {
            arsort($first['kinds']);
            $kind = array_key_first($first['kinds']);
            $examples[] = __('پرشمارترین شهر :name است: دورۀ زندگی :people تن در آن ثبت شده، و بیشترینش «:kind» است (:n تن).', [
                'name' => InsightsShown::name($first['name']), 'people' => self::n($first['people']), 'kind' => __($kinds[$kind]), 'n' => self::n($first['kinds'][$kind]),
            ]);
        }
        foreach (['study', 'teaching'] as $kind) {
            $rows = array_filter($lc['cities'], fn ($c) => ($c['kinds'][$kind] ?? 0) > 0);
            usort($rows, fn ($a, $b) => $b['kinds'][$kind] <=> $a['kinds'][$kind]);
            if (count($rows) > 1) {
                $examples[] = __($kind === 'study' ? 'در «تحصیل» نخستین شهر :first است (:n تن) و پس از آن :second (:m تن).'
                    : 'در «تدریس» نخستین شهر :first است (:n تن) و پس از آن :second (:m تن).', [
                        'first' => InsightsShown::name($rows[0]['name']), 'n' => self::n($rows[0]['kinds'][$kind]), 'second' => InsightsShown::name($rows[1]['name']), 'm' => self::n($rows[1]['kinds'][$kind]),
                    ]);
            }
        }
        if ($lc['people'] > 0) {
            $examples[] = __('روی هم :periods دورۀ تأییدشده برای :people تن در :cities شهر ثبت است.', ['periods' => self::n($lc['periods']), 'people' => self::n($lc['people']), 'cities' => self::n($lc['all_cities'])]);
        }

        return [[
            __('هر ردیف یک شهر است و هر ستون یک نوع دوره از زندگی: چند تن در آن شهر زاده شده‌اند، درس خوانده‌اند، درس داده‌اند، ساکن بوده‌اند، منصبی داشته‌اند، به آن سفر کرده‌اند یا در آن درگذشته‌اند. هر کس برای هر شهر و هر نوع یک بار شمرده می‌شود. روی هر شمار بزنید تا همان اشخاص را ببینید.'),
            __('از «دوره‌های زندگی» که از زندگی‌نامه‌های کتاب‌های تراجم خوانده و یکی‌یکی داوری شده است. پس جدول از همۀ اشخاص سایت نمی‌گوید: تنها کسانی در آن هستند که مدخلی در آن کتاب‌ها دارند و آن مدخل به رکوردشان پیوند خورده است، و این کتاب‌ها بیشتر از عالمان شیعه و از سده‌های متأخر می‌گویند. شمار پایین یک شهر یعنی دوره‌ای در آن ثبت نشده، نه این‌که کسی در آن نبوده است. شهرها همان شهرهای نقشۀ کتابت‌اند و جایی که در آن فهرست نیست شمرده نمی‌شود.'),
        ], $examples];
    }

    private function autographs(): array
    {
        $ag = $this->data['autographs'];
        $examples = [];
        if ($ag['copies'] > 0) {
            $examples[] = __(':n نسخه به خط مؤلف خود است، از :works اثر و :authors مؤلف؛ یعنی :share نسخه‌های این دامنه.', [
                'n' => self::n($ag['copies']), 'works' => self::n($ag['works']), 'authors' => self::n($ag['authors']), 'share' => self::share($ag['copies'], $this->data['totals']['manuscripts']),
            ]);
        }
        if ($first = $ag['items'][0] ?? null) {
            $examples[] = __($first['of_works'] > $first['works'] ? 'نخستین ردیف :name است: :n نسخه به خط خودش، از :works اثر، در حالی که :of_works اثر به نامش ثبت است.'
                : 'نخستین ردیف :name است: :n نسخه به خط خودش، از :works اثر.', [
                    'name' => InsightsShown::name($first['name']), 'n' => self::n($first['copies']), 'works' => self::n($first['works']), 'of_works' => self::n($first['of_works']),
                ]);
        }
        if ($other = $ag['others'][0] ?? null) {
            $examples[] = __($other['own'] > 0 ? 'در فهرست دوم، :name :n نسخه از آثار دیگران کتابت کرده است و :own نسخه از آثار خودش.'
                : 'در فهرست دوم، :name :n نسخه از آثار دیگران کتابت کرده است.', [
                    'name' => InsightsShown::name($other['name']), 'n' => self::n($other['others']), 'own' => self::n($other['own']),
                ]);
        }
        if ($ag['author_scribes'] > 0) {
            $examples[] = __('روی هم :n تن هم مؤلف‌اند و هم کاتب؛ :scribes تن از ایشان :copies نسخه از آثار دیگران نوشته‌اند.', [
                'n' => self::n($ag['author_scribes']), 'scribes' => self::n($ag['other_scribes']), 'copies' => self::n($ag['other_copies']),
            ]);
        }

        return [[
            __('فهرست راست مؤلفانی را می‌آورد که بیشترین نسخه به خط خودشان مانده است، با شمار آثاری که نسخۀ خط مؤلف دارند. فهرست چپ کسانی را می‌آورد که خود چند اثر دارند و آثار دیگران را هم کتابت کرده‌اند. نسخه وقتی «به خط مؤلف» شمرده می‌شود که کاتبش یکی از مؤلفان همان اثر باشد، یا فهرست آن را خط مؤلف خوانده و کاتبی جز او ننوشته باشد.'),
            __('نه همیشه. «خط مؤلف» داوری فهرست‌نگار است و گاه با «گویا» و «ظاهراً» آمده است؛ این شمار چنین تردیدی را جدا نمی‌کند. پیش‌نویس، پاک‌نویس و نسخه‌ای که مؤلف تنها بخشی از آن را نوشته نیز یکسان شمرده شده‌اند. در فهرست دوم، هم‌نامی هم هست: کاتبی که با مؤلفی هم‌نام است شاید به رکورد او پیوند خورده باشد. برای کم کردن این خطا، آن فهرست تنها کسانی را می‌آورد که چند اثر از خود دارند؛ کاتب پرکاری که تنها یک رساله نوشته در آن نیست، هرچند در شمار کل هست.'),
        ], $examples];
    }

    private function anonymous(): array
    {
        $an = $this->data['anonymous'];
        $examples = [];
        if ($an['works'] > 0) {
            $examples[] = __($an['unlinked'] > 0 ? 'از :total اثر این دامنه، :n اثر (:share) مؤلفی ندارند؛ :unlinked اثر دیگر نام مؤلف دارند ولی آن نام رکورد شخص ندارد.'
                : 'از :total اثر این دامنه، :n اثر (:share) مؤلفی ندارند.', [
                    'total' => self::n($an['works']), 'n' => self::n($an['nameless']['works']), 'share' => self::share($an['nameless']['works'], $an['works']), 'unlinked' => self::n($an['unlinked']),
                ]);
        }
        $copies = $an['nameless']['copies'] + $an['authored']['copies'];
        if ($an['nameless']['copies'] > 0 && $copies > 0) {
            $examples[] = __('آثار بی مؤلف :n نسخه دارند، یعنی :share نسخه‌هایی که اثرشان معلوم است.', ['n' => self::n($an['nameless']['copies']), 'share' => self::share($an['nameless']['copies'], $copies)]);
        }
        if ($an['nameless']['copied'] > 0 && $an['authored']['copied'] > 0) {
            $examples[] = __(':nameless آثار بی مؤلف تنها یک نسخه دارند، در برابر :authored آثار مؤلف‌دار.', [
                'nameless' => self::share($an['nameless']['single'], $an['nameless']['copied']), 'authored' => self::share($an['authored']['single'], $an['authored']['copied']),
            ]);
        }
        if (count($an['subjects']) > 1) {
            $high = $an['subjects'][0];
            $low = $an['subjects'][count($an['subjects']) - 1];
            $examples[] = __('در میان موضوع‌ها، «:high» بیشترین سهم اثر بی مؤلف را دارد (:share از :works اثر) و «:low» کمترین را (:low_share).', [
                'high' => InsightsShown::name($high['name']), 'share' => self::pct($high['share']), 'works' => self::n($high['works']), 'low' => InsightsShown::name($low['name']), 'low_share' => self::pct($low['share']),
            ]);
        }

        return [[
            __('فهرست راست سهم آثار بی مؤلف را در آثار هر موضوع نشان می‌دهد، از بیشترین. نمودار چپ همین سهم را در آثاری نشان می‌دهد که کهن‌ترین نسخۀ تاریخ‌دارشان از هر سده است. اثر بی مؤلف اثری است که فهرست برایش نام مؤلفی نیاورده است؛ اثری که نام مؤلف دارد ولی آن نام به رکورد شخصی پیوند نخورده، مؤلف‌دار شمرده شده است.'),
            __('نه همیشه. گاه مؤلف به‌راستی ناشناخته است، گاه نسخه آغاز و انجام ندارد و فهرست‌نگار نتوانسته اثر را بشناسد، و گاه نوشته از آغاز مؤلفی به معنای معمول نداشته است، مانند سند، دعا، جُنگ و بیاض. پس سهم بالا در یک موضوع بیشتر از سرشت نوشته‌های آن موضوع می‌گوید تا از کم‌کاری فهرست. سدۀ هر اثر هم سدۀ کهن‌ترین نسخۀ آن است، نه سدۀ تألیف.'),
        ], $examples];
    }

    private function librarySubjects(): array
    {
        $ls = $this->data['library_subjects'];
        $ratio = fn ($v) => self::dec($v);
        $examples = [];
        if (($first = $ls['items'][0] ?? null) && ($subject = $first['subjects'][0] ?? null)) {
            $examples[] = __('در :library، :share نسخه‌ها از «:subject» است (:n نسخه)، در حالی که سهم این موضوع در همۀ کتابخانه‌ها :overall است؛ یعنی :ratio برابر.', [
                'library' => InsightsShown::name($first['name']), 'share' => self::pct($subject['share']), 'subject' => InsightsShown::name($subject['name']), 'n' => self::n($subject['count']),
                'overall' => self::pct($subject['overall']), 'ratio' => $ratio($subject['ratio']),
            ]);
        }
        $rows = array_merge(...array_map(fn ($l) => array_map(fn ($s) => $s + ['library' => InsightsShown::name($l['name'])], $l['subjects']), $ls['items']) ?: [[]]);
        if ($peak = self::top($rows, 'ratio')) {
            $examples[] = __('بزرگ‌ترین نسبت این جدول از :library است: «:subject» با :share نسخه‌هایش، :ratio برابر سهم همین موضوع در کل.', [
                'library' => $peak['library'], 'subject' => InsightsShown::name($peak['name']), 'share' => self::pct($peak['share']), 'ratio' => $ratio($peak['ratio']),
            ]);
        }
        if ($row = $ls['subjects'][0] ?? null) {
            $examples[] = __('در فهرست دوم، «:subject» بیشترین سهم را در :library دارد: :share، در برابر :overall در کل.', [
                'subject' => InsightsShown::name($row['name']), 'library' => InsightsShown::name($row['library']['name']), 'share' => self::pct($row['share']), 'overall' => self::pct($row['overall']),
            ]);
        }

        return [[
            __('جدول نخست برای هر کتابخانه موضوع‌هایی را می‌آورد که سهمشان در نسخه‌های آن کتابخانه بیش از سهمشان در همۀ کتابخانه‌هاست، با همان نسبت. فهرست دوم از سوی دیگر می‌خواند: برای هر موضوع، کتابخانه‌ای که آن موضوع بیشترین سهم را در نسخه‌هایش دارد. روی نام موضوع بزنید تا آمار همان موضوع در همان کتابخانه را ببینید.'),
            __('نه. موضوع پررنگ موضوعی است که کتابخانه بیش از دیگران از آن دارد، نه موضوعی که بیشترین نسخه‌اش را می‌سازد؛ ادبیات و فقه در بیشتر کتابخانه‌ها پرشمارترین‌اند و برای همین کمتر پررنگ می‌شوند. نسبت در کتابخانۀ کوچک با چند نسخه جابه‌جا می‌شود، پس شمار نسخه را هم ببینید. موضوع هر نسخه موضوع اثر آن است، و نسخه‌ای که اثرش موضوع ندارد در این شمارش نیست.'),
        ], $examples];
    }

    private function completeness(): array
    {
        $cp = $this->data['completeness'];
        $by = array_column($cp['fields'], null, 'key');
        $examples = [];
        if ($cp['copies'] > 0) {
            foreach (['date', 'scribe'] as $key) {
                $examples[] = __($key === 'date' ? 'تاریخ کتابت :n نسخه (:share) آمده است؛ فهرست :stated نسخه را «بی‌تا» خوانده و دربارۀ :silent نسخه چیزی نگفته است.'
                    : 'نام کاتب :n نسخه (:share) آمده است؛ فهرست :stated نسخه را «بی‌کا» خوانده و دربارۀ :silent نسخه چیزی نگفته است.', [
                        'n' => self::n($by[$key]['count']), 'share' => self::pct($by[$key]['share']),
                        'stated' => self::n($cp['absent'][$key]['stated']), 'silent' => self::n($cp['absent'][$key]['silent']),
                    ]);
            }
        }
        if (($full = $cp['fullest']) && ($bare = $cp['barest'])) {
            // The comma before a city is part of the place («کتابخانه، شهر»): the two names are joined here, then slotted whole
            $place = fn (array $row) => $row['name'] . ($row['city'] ? __('،') . ' ' . $row['city'] : '');
            $examples[] = __('در میان :libraries کتابخانه‌ای که دست‌کم :min نسخه دارند، میانگین هشت سهم در :full بیشترین است (:full_mean) و در :bare کمترین (:bare_mean).', [
                'libraries' => self::n($cp['library_count']), 'min' => self::n($cp['min_copies']), 'full' => $place($full), 'full_mean' => self::pct($full['mean']),
                'bare' => $place($bare), 'bare_mean' => self::pct($bare['mean']),
            ]);
        }

        return [[
            __('میله‌ها می‌گویند فهرست‌ها برای چه سهمی از نسخه‌ها هر یک از هشت داده را نوشته‌اند. دو جدول همین سهم‌ها را برای بزرگ‌ترین کتابخانه‌ها و پرکارترین فهرست‌نگاران می‌آورند؛ هر خانه درصد نسخه‌هایی است که آن داده را دارند، و خانۀ پررنگ‌تر سهم بیشتر است. ستون «میانگین» میانگین سادۀ هشت سهم است.'),
            __('نه. بسیاری از نسخه‌ها به‌راستی تاریخ یا نام کاتب ندارند، چون کاتب آن را ننوشته یا برگ پایانی افتاده است؛ فهرست این را با «بی‌تا» و «بی‌کا» می‌گوید. جای کتابت را هم کمتر کاتبی نوشته است. ولی شمار برگ، شمار سطر، ابعاد و خط را فهرست‌نگار خود می‌تواند ببیند و بنویسد، پس سهم پایین این چهار داده بیشتر از شیوۀ فهرست می‌گوید: فهرست مختصر، فهرست میکروفیلم و فهرست‌های کهن کمتر به آن‌ها پرداخته‌اند. آمار برگ، سطر، ابعاد و خط این صفحه را با همین سهم‌ها بخوانید.'),
        ], $examples];
    }

    private function derived(): array
    {
        $dv = $this->data['derived'];
        $names = \App\Support\Insights::DERIVED;
        $examples = [];
        if ($first = $dv['items'][0] ?? null) {
            $parts = [];
            foreach ($first['types'] as $type => $n) {
                $parts[] = self::n($n) . ' ' . __($names[$type]);
            }
            $examples[] = __($first['author'] ? 'نخستین ردیف «:title» از :author است: :n اثر بر پایۀ آن نوشته شده است (:parts).'
                : 'نخستین ردیف «:title» است: :n اثر بر پایۀ آن نوشته شده است (:parts).', [
                    'title' => InsightsShown::title($first), 'author' => InsightsShown::name($first['author']), 'n' => self::n($first['count']), 'parts' => implode(__('،') . ' ', $parts),
                ]);
        }
        if ($dv['made'] > 0) {
            $type = $dv['types'][0] ?? null;
            $examples[] = __($type ? 'در این دامنه :made اثر بر پایۀ :texts متن نوشته شده است؛ :n اثر :type است، بر :type_texts متن.'
                : 'در این دامنه :made اثر بر پایۀ :texts متن نوشته شده است.', [
                    'made' => self::n($dv['made']), 'texts' => self::n($dv['texts']), 'n' => self::n($type['made'] ?? 0), 'type' => $type ? __($type['name']) : '', 'type_texts' => self::n($type['texts'] ?? 0),
                ]);
        }
        if ($language = $dv['languages'][0] ?? null) {
            $examples[] = __('از ترجمه‌ها، :n اثر به زبان :language است.', ['n' => self::n($language['count']), 'language' => InsightsShown::name($language['name'])]);
        }
        if ($dv['titled']) {
            $examples[] = __('از :n اثری که عنوانشان با «شرح» آغاز می‌شود، :linked اثر (:share) به متن خود پیوند دارد.', [
                'n' => self::n($dv['titled']['works']), 'linked' => self::n($dv['titled']['linked']), 'share' => self::pct($dv['titled']['share']),
            ]);
        }

        return [[
            __('جدول متن‌هایی را می‌آورد که بیشترین اثر بر پایه‌شان نوشته شده است: شرح، حاشیه، ترجمه، تلخیص، تکمله، نظم و ردیه. سه فهرست زیر آن، پرشرح‌ترین، پرحاشیه‌ترین و پرترجمه‌ترین متن‌ها را جدا می‌آورند. روی عنوان بزنید تا صفحۀ متن و آثار وابسته‌اش را ببینید.'),
            __('این ارقام کف شمارند، نه همۀ آنچه هست. پیوند شرح به متن از مدخل‌های فهرست برآمده است، و شرحی که فهرست آن را زیر متن خود نیاورده یا متنش در این داده رکوردی ندارد شمرده نشده است. شمار، شمار آثار است نه نسخه‌ها: شرحی با صد نسخه و شرحی با یک نسخه هر دو یک اثرند. حاشیه بر شرحِ یک متن هم به نام همان شرح شمرده شده است، نه به نام متن نخست.'),
        ], $examples];
    }

    private function catalogers(): array
    {
        $cg = $this->data['catalogers'];
        $examples = [];
        if ($first = $cg['items'][0] ?? null) {
            $examples[] = __('نخستین ردیف :name است: :n نسخه (:share نسخه‌هایی که فهرست‌نگارشان معلوم است)، در :volumes جلد فهرست از :libraries کتابخانه.', [
                'name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'share' => self::pct($first['share']), 'volumes' => self::n($first['volumes']), 'libraries' => self::n($first['libraries']),
            ]);
        }
        if ($cg['catalogers'] > 5) {
            $examples[] = __('پنج فهرست‌نگار نخست روی هم :share نسخه‌ها را وصف کرده‌اند، از :n فهرست‌نگار این دامنه.', ['share' => self::pct($cg['top_five']), 'n' => self::n($cg['catalogers'])]);
        }
        if ($cg['counted'] > 0) {
            $examples[] = __($cg['unknown'] > 0 ? 'فهرست‌نگار :n نسخه (:share) معلوم است؛ :unknown نسخه فهرست‌نگار ثبت‌شده ندارند.'
                : 'فهرست‌نگار :n نسخه (:share) معلوم است.', ['n' => self::n($cg['counted']), 'share' => self::pct($cg['coverage']), 'unknown' => self::n($cg['unknown'])]);
        }

        return [[
            __('جدول فهرست‌نگارانی را می‌آورد که بیشترین نسخه را وصف کرده‌اند، با شمار کتابخانه‌ها و جلدهای فهرستی که آن نسخه‌ها در آن‌ها آمده‌اند. روی نام بزنید تا صفحۀ فهرست‌نگار را ببینید.'),
            __('چون بیشتر ارقام این صفحه از وصف همین کسان برآمده است. وقتی چند فهرست‌نگار بخش بزرگی از نسخه‌ها را وصف کرده‌اند، شیوۀ هر کدام (این که خط، حاشیه یا ابعاد را همیشه می‌نویسد یا نه) بر آمار ویژگی‌ها و خط‌ها اثر می‌گذارد. هر نسخه به نام یک فهرست‌نگار شمرده شده است: فهرست‌نگار همان بخش از جلد، و در جلدی که چند تن با هم نوشته‌اند، نخستین ایشان.'),
        ], $examples];
    }

    private function formats(): array
    {
        $fm = $this->data['formats'];
        $cm = fn ($v) => self::dec($v);
        $label = fn (array $band) => match (true) {
            $band['upto'] === null => __('بلندتر از :n سانتی‌متر', ['n' => Num::digits($band['above'])]),
            $band['above'] === 0 => __('تا :n سانتی‌متر', ['n' => Num::digits($band['upto'])]),
            default => __('بیش از :from تا :to سانتی‌متر', ['from' => Num::digits($band['above']), 'to' => Num::digits($band['upto'])]),
        };
        $examples = [];
        if ($fm['with_size'] > 0) {
            $peak = self::top($fm['bands']);
            $examples[] = __('پرشمارترین دسته «:band» است: :n نسخه، یعنی :share نسخه‌هایی که ابعاد دارند.', ['band' => $label($peak), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $fm['with_size'])]);
            $examples[] = __('میانۀ بلندی صفحه :n سانتی‌متر است؛ یعنی نیمی از نسخه‌ها به همین بلندی یا کوتاه‌ترند.', ['n' => $cm($fm['median'])]);
        }
        if ($size = $fm['common'][0] ?? null) {
            $examples[] = __('پرشمارترین اندازه :width در :height سانتی‌متر است، با :n نسخه.', ['width' => $cm($size['width']), 'height' => $cm($size['height']), 'n' => self::n($size['count'])]);
        }
        if (count($fm['subjects']) > 1) {
            $high = $fm['subjects'][0];
            $low = $fm['subjects'][count($fm['subjects']) - 1];
            $examples[] = __('در میان موضوع‌ها، نسخه‌های «:high» بلندترین صفحه را دارند (میانگین :high_height سانتی‌متر) و نسخه‌های «:low» کوتاه‌ترین را (میانگین :low_height سانتی‌متر).', [
                'high' => InsightsShown::name($high['name']), 'high_height' => $cm($high['height']), 'low' => InsightsShown::name($low['name']), 'low_height' => $cm($low['height']),
            ]);
        }

        return [[
            __('نمودار راست نسخه‌ها را بر پایۀ بلندی صفحه دسته‌بندی می‌کند و زیر آن اندازه‌هایی را می‌آورد که بیش از همه نوشته شده‌اند. نمودار چپ میانگین بلندی صفحۀ نسخه‌های هر سده را با ستون نشان می‌دهد و عددهای زیر آن میانگین پهناست. فهرست پایین، میانگین بلندی صفحه را در نسخه‌های هر موضوع می‌آورد.'),
            __('نه. فهرست‌ها ابعاد را به سانتی‌متر نوشته‌اند و این آمار همان را دسته‌بندی می‌کند؛ نام‌های قطع (بغلی، رقعی، وزیری، رحلی) در منابع یک اندازۀ یکسان ندارند و اینجا به کار نرفته‌اند. به این نکته‌ها هم توجه کنید: برخی فهرست‌ها اندازۀ جلد را نوشته‌اند و برخی اندازۀ برگ را؛ برگ‌ها در صحافی‌های پیاپی بریده و کوچک‌تر شده‌اند؛ و رساله‌های یک مجموعه همه اندازۀ همان مجلد را دارند و چند بار شمرده می‌شوند.'),
        ], $examples];
    }

    private function libraries(): array
    {
        $lb = $this->data['libraries'];
        $total = $this->data['totals']['manuscripts'];
        $examples = [];
        if ($first = $lb['largest'][0] ?? null) {
            $examples[] = __('بزرگ‌ترین گنجینه :name (:city) است، با :n نسخه، یعنی :share نسخه‌های این آمار.', [
                'name' => InsightsShown::name($first['name']), 'city' => InsightsShown::name($first['city']), 'n' => self::n($first['count']), 'share' => self::share($first['count'], $total),
            ]);
            $sum = array_sum(array_column(array_slice($lb['largest'], 0, 5), 'count'));
            if (count($lb['largest']) >= 5) {
                $examples[] = __('پنج کتابخانۀ نخست روی هم :n نسخه دارند، یعنی :share نسخه‌ها، از میان :libraries کتابخانه.', ['n' => self::n($sum), 'share' => self::share($sum, $total), 'libraries' => self::n($lb['count'])]);
            }
        }
        if ($old = $lb['oldest'][0] ?? null) {
            $examples[] = __('در «کهن‌ترین گنجینه‌ها» نخستین ردیف :name (:city) است: میانگین سال کتابت :n نسخۀ تاریخ‌دارش :mean قمری است.', [
                'name' => InsightsShown::name($old['name']), 'city' => InsightsShown::name($old['city']), 'n' => self::n($old['dated']), 'mean' => Num::digits($old['mean']),
            ]);
        }

        return [[
            __('«بزرگ‌ترین گنجینه‌ها» کتابخانه‌ها را به ترتیب شمار نسخه‌های فهرست‌شده‌شان می‌آورد، نه شمار همۀ نسخه‌هایی که دارند: کتابخانه‌ای که نسخه‌های بیشتری دارد اما شمار کمتری از آن‌ها را فهرست کرده است، پایین‌تر از کتابخانه‌ای کوچک‌تر با فهرست کامل‌تر می‌آید. «کهن‌ترین گنجینه‌ها» آن‌ها را بر پایۀ میانگین سال کتابت نسخه‌های تاریخ‌دارشان می‌چیند: هر چه میانگین کوچک‌تر باشد، نسخه‌های آن کتابخانه روی هم کهن‌ترند. با «آمار» کنار هر نام، همین صفحه را تنها برای نسخه‌های آن کتابخانه می‌بینید.'),
            __('نه لزوماً. میانگین، کهن‌ترین نسخه را نشان نمی‌دهد. کتابخانه‌ای با چند نسخۀ بسیار کهن و هزاران نسخۀ قاجاری، میانگینی متأخر دارد. شمار نسخه هم شمار رکوردهای فهارس است: هر رسالۀ یک مجموعه رکورد جداگانه دارد، پس شمار مجلدهای کتابخانه از این عدد کمتر است.'),
        ], $examples];
    }

    private function dedications(): array
    {
        $dd = $this->data['dedications'];
        $examples = [];
        if ($first = $dd['items'][0] ?? null) {
            $examples[] = __($first['asked'] ? 'نخستین نام :name است: :n اثر به نام او یا به درخواست او نوشته شده است، که :asked اثر از آن‌ها به درخواست او بوده است.'
                : 'نخستین نام :name است: :n اثر به نام او یا به درخواست او نوشته شده است.', [
                    'name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'asked' => self::n($first['asked']),
                ]);
        }
        $cols = array_filter($dd['centuries'], fn ($c) => $c['works'] >= (int) config('insights.min_sample') * 10);
        if ($peak = self::top($cols, 'share')) {
            $examples[] = __('در نمودار سده‌ها، بیشترین سهم از :century است: :n اثر از :works اثرِ تاریخ‌دار آن سده (:share) تقدیم‌نامه یا سفارش‌دهنده دارند.', [
                'century' => self::century($peak['century']), 'n' => self::n($peak['count']), 'works' => self::n($peak['works']), 'share' => self::pct($peak['share']),
            ]);
        }
        if ($court = $dd['courts'][0] ?? null) {
            $examples[] = __('به تفکیک دربار، بیشترین آثار به نام بزرگان :court است: :n اثر، بیش از همه به نام :first.', ['court' => InsightsShown::name($court['name']), 'n' => self::n($court['count']), 'first' => $court['first']]);
        }
        $examples[] = __('روی هم :n اثر (:share) چنین آگاهی‌ای دارند، با :names نام.', ['n' => self::n($dd['works']), 'share' => self::pct($dd['coverage']), 'names' => self::n($dd['names'])]);
        $reading = [];
        if (($dd['estimated_works'] ?? 0) > 0) {
            [$n, $d] = [array_sum(array_column($dd['centuries'], 'works')), array_sum(array_column($dd['centuries'], 'count'))];
            [$en, $ed] = [$dd['estimated_works'], array_sum(array_column($dd['centuries'], 'estimated_count'))];
            $examples[] = __('در نمودار سده‌ها، :share آثار تاریخ‌دار تقدیم‌نامه یا سفارش‌دهنده دارند (:d از :n اثر)؛ با آثارِ دارای تاریخ تخمینی این سهم :all_share می‌شود (:all_d از :all_n اثر).', [
                'share' => self::share($d, $n), 'd' => self::n($d), 'n' => self::n($n),
                'all_share' => self::share($d + $ed, $n + $en), 'all_d' => self::n($d + $ed), 'all_n' => self::n($n + $en),
            ]);
            $reading[] = __('نمودار سده‌ها دو خوانش دارد. بی تاریخ‌های تخمینی، تنها آثاری شمرده می‌شوند که فهرست تاریخ تألیفشان را آورده است؛ این تاریخ بیشتر از دیباچه و پایان اثر می‌آید، همان‌جا که تقدیم‌نامه هم هست، پس سهم تقدیم در میان این آثار از سهم آن در همۀ آثار بیشتر است. با تاریخ‌های تخمینی، آثاری هم می‌آیند که زمانشان از وفات مؤلف، نسخه‌ها یا روزگار مهدی‌الیه برآورد شده و بازۀ آن در یک سده است؛ سهم پایین‌تر می‌آید و به سهم راستین نزدیک‌تر است. ولی این خوانش هم بی‌سوگیری نیست: روزگار مهدی‌الیه خود یکی از نشانه‌های تخمین است، پس اثر تقدیم‌شده آسان‌تر در یک سده جا می‌گیرد.');
        }

        return [array_merge([
            __('فهرست کسانی را می‌آورد که مؤلفان اثرشان را به نام آنان کرده‌اند یا به درخواست آنان نوشته‌اند: پادشاهان، وزیران، حاکمان و عالمان. عدد کنار هر نام شمار آثار است، و «به درخواست» آن بخش را جدا می‌کند که سفارش آن شخص بوده است.'),
            __('تقدیم اثر به یک پادشاه نشان پیوند مؤلف با دربار و پشتیبانی از دانش در آن دوره است. نام‌هایی که به رکورد شخص پیوند نخورده‌اند، با همان صورت نوشتاری‌شان شمرده می‌شوند؛ پس «شاه عباس» و «شاه عباس صفوی» شاید دو ردیف باشند.'),
        ], $reading), $examples];
    }

    private function patrons(): array
    {
        $pt = $this->data['patrons'];
        $examples = [];
        if ($first = $pt['items'][0] ?? null) {
            $examples[] = __('نخستین نام :name است، با :n نسخه که به سفارش او کتابت شده است.', ['name' => InsightsShown::name($first['name']), 'n' => self::n($first['count'])]);
        }
        $cols = array_filter($pt['centuries'], fn ($c) => $c['copies'] >= (int) config('insights.min_sample') * 10);
        if ($peak = self::top($cols, 'share')) {
            $examples[] = __('بیشترین سهم از :century است: :n نسخه از :copies نسخۀ آن سده (:share) سفارش‌دهنده دارند.', [
                'century' => self::century($peak['century']), 'n' => self::n($peak['count']), 'copies' => self::n($peak['copies']), 'share' => self::pct($peak['share']),
            ]);
        }
        $examples[] = __('سفارش‌دهنده تنها برای :n نسخه (:share) ثبت است؛ بیشتر کاتبان برای خود یا بی نام بردن از سفارش‌دهنده نوشته‌اند.', ['n' => self::n($pt['with_patron']), 'share' => self::pct($pt['coverage'])]);

        return [[
            __('سفارش‌دهنده کسی است که کاتب در انجامه نوشته نسخه را برای او یا به دستور او کتابت کرده است. این با تقدیم اثر فرق دارد: آنجا مؤلف اثر را به کسی پیشکش کرده، و اینجا کسی کتابت یک نسخه را خواسته است.'),
            __('نمودار سده‌ها سهم نسخه‌های سفارشی را از نسخه‌های هر سده نشان می‌دهد، نه شمارشان را؛ پس سدۀ کم‌نسخه با سدۀ پرنسخه سنجیدنی است.'),
        ], $examples];
    }

    private function facsimiles(): array
    {
        $fx = $this->data['facsimiles'];
        $examples = [];
        if ($fx['count'] > 0) {
            $examples[] = __(':n نسخۀ این آمار عکسی است، یعنی از هر صد نسخه نزدیک به :per نسخه.', ['n' => self::n($fx['count']), 'per' => Num::digits((int) round($fx['share']))]);
        }
        if ($first = $fx['libraries'][0] ?? null) {
            $examples[] = __('بیشترین نسخۀ عکسی را :name (:city) دارد: :n نسخه، یعنی :share از :holdings نسخۀ این کتابخانه در فهارس.', [
                'name' => InsightsShown::name($first['name']), 'city' => InsightsShown::name($first['city']), 'n' => self::n($first['count']), 'share' => self::pct($first['share']), 'holdings' => self::n($first['holdings']),
            ]);
        }

        return [[
            __('نسخۀ عکسی، عکس یا میکروفیلم نسخه‌ای است که اصلش در جای دیگری است. کتابخانه‌هایی که برای گردآوری عکس نسخه‌ها ساخته شده‌اند، بخش بزرگی از دارایی‌شان عکسی است. درصد کنار هر کتابخانه سهم عکسی‌ها را در نسخه‌های همان کتابخانه نشان می‌دهد.'),
            __('اگر اصل یک نسخۀ عکسی هم در فهارس باشد، همان نسخه در نمودارهای این صفحه دو بار شمرده می‌شود. برای آماری بی این دوباره‌شماری، پیوند «آمار بی نسخه‌های عکسی» را بزنید.'),
        ], $examples];
    }

    private function sizes(): array
    {
        $sz = $this->data['sizes'];
        $examples = [];
        $label = fn (array $band) => $band['upto'] === null
            ? __('بیش از :n برگ', ['n' => Num::digits($band['above'])])
            : __(':from تا :to برگ', ['from' => Num::digits($band['above'] + 1), 'to' => Num::digits($band['upto'])]);
        if ($sz['with_folios'] > 0) {
            $peak = self::top($sz['bands']);
            $examples[] = __('پرشمارترین دسته «:band» است: :n نسخه، یعنی :share نسخه‌هایی که شمار برگ دارند.', ['band' => $label($peak), 'n' => self::n($peak['count']), 'share' => self::share($peak['count'], $sz['with_folios'])]);
            $examples[] = __('میانۀ شمار برگ :n است؛ یعنی نیمی از نسخه‌ها :n برگ یا کمتر دارند و نیمی بیشتر.', ['n' => self::n($sz['median'])]);
        }
        $cols = array_values(array_filter($sz['centuries'], fn ($c) => $c['with_folios'] >= (int) config('insights.min_sample') && $c['folios'] !== null));
        if (count($cols) > 1) {
            $high = self::top($cols, 'folios');
            usort($cols, fn ($a, $b) => $a['folios'] <=> $b['folios']);
            $low = $cols[0];
            if ($high['century'] !== $low['century']) {
                $examples[] = __('در نمودار سده‌ها، نسخه‌های :high_century به‌طور میانگین :high برگ دارند و نسخه‌های :low_century به‌طور میانگین :low برگ.', [
                    'high_century' => self::century($high['century']), 'high' => self::n($high['folios']), 'low_century' => self::century($low['century']), 'low' => self::n($low['folios']),
                ]);
            }
        }

        return [[
            __('نمودار راست نسخه‌ها را بر پایۀ شمار برگ دسته‌بندی می‌کند، از رساله‌های چندبرگی تا کتاب‌های چندصدبرگی. نمودار چپ میانگین شمار برگ نسخه‌های هر سده را با ستون نشان می‌دهد، و عددهای زیر آن میانگین سطرهای هر صفحه است.'),
            __('میانه از میانگین گویاتر است، چون چند نسخۀ بسیار پربرگ میانگین را بالا می‌کشند. در مجموعه‌ها هم فهرست‌ها یکسان نیستند: برخی برگ‌های همان رساله را می‌نویسند و برخی برگ‌های کل مجلد را.'),
        ], $examples];
    }

    private function languageScripts(): array
    {
        $ls = $this->data['language_scripts'];

        return [[
            __('دو جدول در این بخش هست که با دکمۀ بالا جابه‌جا می‌شوند: زبان نسخه‌ها و خط اصلی آن‌ها، هر کدام در گذر سده‌ها. مانند جدول موضوع‌ها، هر خانه شمار یا سهم نسخه‌های یک زبان یا خط را در یک سده نشان می‌دهد.'),
            __('از رکورد اثر و از وصف فهرست‌نگار. زبان هر نسخه، زبان اثر آن است؛ پس نسخه‌ای عربی با ترجمۀ فارسی میان سطرها تنها عربی شمرده می‌شود، مگر اثر دوزبانه ثبت شده باشد. خط هم خط اصلی متن است، نه خط عنوان‌ها یا حاشیه‌ها.'),
        ], array_merge(
            array_map(fn ($e) => __('زبان‌ها: :text', ['text' => $e]), $this->gridExamples($ls['languages'], 'language')),
            array_map(fn ($e) => __('خطوط: :text', ['text' => $e]), $this->gridExamples($ls['scripts'], 'script')),
        )];
    }

    private function topWorks(): array
    {
        $items = $this->data['top_works']['items'];
        $total = $this->data['totals']['manuscripts'];
        $examples = [];
        if ($first = $items[0] ?? null) {
            $examples[] = __($first['author'] ? 'پرنسخه‌ترین اثر «:title» از :author است، با :n نسخه.'
                : 'پرنسخه‌ترین اثر «:title» است، با :n نسخه.', ['title' => InsightsShown::title($first), 'author' => InsightsShown::name($first['author']), 'n' => self::n($first['count'])]);
        }
        if (count($items) > 1) {
            $last = end($items);
            $sum = array_sum(array_column($items, 'count'));
            $examples[] = __('واپسین ردیف جدول «:title» با :n نسخه است. :works اثر این جدول روی هم :copies نسخه دارند، یعنی :share همۀ نسخه‌ها.', [
                'title' => InsightsShown::title($last), 'n' => self::n($last['count']), 'works' => self::n(count($items)), 'copies' => self::n($sum), 'share' => self::share($sum, $total),
            ]);
        }

        return [[
            __('جدول آثاری را می‌آورد که بیشترین نسخه از آن‌ها در فهارس ثبت است. شمار نسخه نشان رواج متن است: متنی که در مدرسه‌ها درس داده می‌شده یا در خانه‌ها خوانده می‌شده، بارها استنساخ شده است.'),
            __('نسخه‌های یک اثر گاه زیر چند عنوان پراکنده‌اند، مثلاً جلدهای یک کتاب بزرگ یا صورت‌های گوناگون نامش؛ پس شمار واقعی برخی آثار از این عدد بیشتر است.'),
        ], $examples];
    }

    private function copiesPerWork(): array
    {
        $pw = $this->data['copies_per_work'];
        $examples = [];
        if ($pw['works'] > 0) {
            $examples[] = __('از :works اثر، :n اثر (:share) تنها یک نسخه دارند؛ این آثار روی هم :copies نسخه‌ها هستند.', [
                'works' => self::n($pw['works']), 'n' => self::n($pw['single']), 'share' => self::share($pw['single'], $pw['works']), 'copies' => self::share($pw['single'], $pw['copies']),
            ]);
            $last = end($pw['bands']);
            if ($last['works'] > 0) {
                $examples[] = __('در سوی دیگر، :n اثر (:share آثار) هر کدام بیش از :above نسخه دارند و روی هم :copies نسخه، یعنی :copies_share همۀ نسخه‌ها.', [
                    'n' => self::n($last['works']), 'share' => self::share($last['works'], $pw['works']), 'above' => Num::digits($last['above']),
                    'copies' => self::n($last['copies']), 'copies_share' => self::share($last['copies'], $pw['copies']),
                ]);
            }
            if ($pw['works'] >= 100) {
                $top = $pw['top'][0];
                $examples[] = __('به بیان دیگر، پرنسخه‌ترین یک درصدِ آثار (:n اثر) :share نسخه‌ها را دارند.', ['n' => self::n($top['works']), 'share' => self::pct($top['share'])]);
            }
        }

        return [[
            __('هر ردیف یک دسته از آثار است، بر پایۀ شمار نسخه‌هایشان. نوار سرخ شمار آثار آن دسته است و نوار طلایی شمار نسخه‌هایی که آن آثار روی هم دارند. دو نوار را با هم بخوانید: دسته‌ای که آثار بسیار دارد، شاید نسخۀ کمی داشته باشد، و برعکس.'),
            __('این نمودار ناهمسانی میراث مکتوب را نشان می‌دهد. اثری که تنها یک نسخه دارد، اگر آن نسخه از میان برود از میان رفته است؛ در برابر، متن‌های درسی و دعایی که بارها استنساخ شده‌اند، با شمار اندکشان بخش بزرگی از نسخه‌ها را پر می‌کنند.'),
        ], $examples];
    }

    private function centuryWorks(): array
    {
        $cols = array_values(array_filter($this->data['century_works']['centuries'], fn ($c) => $c['items']));
        $examples = [];
        if ($cols) {
            $late = self::top($cols);
            $first = $late['items'][0];
            $examples[] = __('در :century، نخستین اثر «:title» است، با :n نسخه از :total نسخۀ آن سده (:share).', [
                'century' => self::century($late['century']), 'title' => InsightsShown::title($first), 'n' => self::n($first['count']), 'total' => self::n($late['count']), 'share' => self::share($first['count'], $late['count']),
            ]);
            // A work listed under the most centuries
            $seen = [];
            foreach ($cols as $col) {
                foreach ($col['items'] as $item) {
                    $seen[$item['title']][] = $col['century'];
                }
            }
            uasort($seen, fn ($a, $b) => count($b) <=> count($a));
            $title = array_key_first($seen);
            if (count($seen[$title]) > 2) {
                $examples[] = __('«:title» در فهرست :n سده آمده است (سده‌های :centuries)؛ یعنی متنی که رواجش چند سده پاییده است.', [
                    'title' => $title, 'n' => self::n(count($seen[$title])), 'centuries' => implode(__('،') . ' ', array_map(fn ($c) => Num::digits($c), $seen[$title])),
                ]);
            }
            $only = array_filter($seen, fn ($c) => count($c) === 1 && $c[0] === $late['century']);
            if ($only && count($cols) > 2) {
                $examples[] = __('در برابر، «:title» تنها در فهرست :century هست و در سده‌های دیگر میان پنج اثر نخست نیست.', ['title' => array_key_first($only), 'century' => self::century($late['century'])]);
            }
        }

        return [[
            __('زیر هر سده، آثاری آمده‌اند که بیشترین نسخه از آن‌ها در همان سده کتابت شده است. عدد کنار هر اثر شمار نسخه‌های آن اثر در همان سده است، نه همۀ نسخه‌هایش. روی عدد بزنید تا همان نسخه‌ها را ببینید.'),
            __('با خواندن ستون‌ها از کهن به نو، دگرگونی متن‌های رایج دیده می‌شود: متنی که در یک سده در صدر است، در سدۀ بعد جایش را به شرح یا متن تازه‌تری می‌دهد. اثری که در سدۀ تألیفش در فهرست نیست و سده‌ای بعد پدیدار می‌شود، دیرتر رواج یافته است. سده‌های کهن نسخۀ کمی دارند، پس فهرستشان بر چند نسخه تکیه دارد.'),
        ], $examples];
    }

    private function unprinted(): array
    {
        $up = $this->data['unprinted'];
        $examples = [];
        if ($first = $up['items'][0] ?? null) {
            $examples[] = __($first['author'] ? 'نخستین ردیف «:title» از :author است: :n نسخه از آن در فهارس هست و در رکوردش نشانی از چاپ نیامده است.'
                : 'نخستین ردیف «:title» است: :n نسخه از آن در فهارس هست و در رکوردش نشانی از چاپ نیامده است.', [
                    'title' => InsightsShown::title($first), 'author' => InsightsShown::name($first['author']), 'n' => self::n($first['count']),
                ]);
        }
        if (count($up['items']) > 1) {
            $last = end($up['items']);
            $examples[] = __('واپسین ردیف جدول، «:title»، هنوز :n نسخه دارد؛ پس همۀ آثار این جدول متن‌هایی‌اند که بارها استنساخ شده‌اند.', ['title' => InsightsShown::title($last), 'n' => self::n($last['count'])]);
        }
        $examples[] = __('فهارس تنها برای :n اثر (:share) آگاهی چاپ دارد؛ نبودِ این آگاهی برای یک اثر، دلیل چاپ‌نشدنش نیست.', ['n' => self::n($up['printed']), 'share' => self::pct($up['coverage'])]);

        return [[
            __('جدول آثاری را می‌آورد که نسخۀ بسیار دارند ولی فهارس چاپی برایشان یاد نکرده است. سه شرط دارند: پدیدآورشان شناخته است، بخش «چاپ» رکوردشان خالی است، و واژۀ «چاپ» در متن رکوردشان نیامده است.'),
            __('نه لزوماً. این جدول راهنمای جست‌وجوست، نه فهرست قطعی آثار چاپ‌نشده. اثری که در آن می‌بینید شاید در سال‌های اخیر چاپ شده باشد، یا چاپش در منبعی آمده باشد که به فهارس نرسیده است. حاشیه‌ها و شرح‌های متن‌های درسی اغلب در این جدول می‌آیند؛ این گونه آثار پرنسخه بوده‌اند و کمتر به چاپ رسیده‌اند.'),
        ], $examples];
    }

    private function collections(): array
    {
        $col = $this->data['collections'];
        $examples = [];
        $label = fn (array $band) => $band['upto'] === null ? __('بیش از :n رساله', ['n' => Num::digits($band['above'])])
            : ($band['upto'] === $band['above'] + 1 ? __(':n رساله', ['n' => Num::digits($band['upto'])]) : __(':from تا :to رساله', ['from' => Num::digits($band['above'] + 1), 'to' => Num::digits($band['upto'])]));
        if ($col['volumes'] > 0) {
            $peak = self::top($col['bands'], 'volumes');
            $examples[] = __('پرشمارترین دسته «:band» است: :n مجموعه، یعنی :share مجموعه‌ها. بزرگ‌ترین مجموعه :largest رساله دارد.', [
                'band' => $label($peak), 'n' => self::n($peak['volumes']), 'share' => self::share($peak['volumes'], $col['volumes']), 'largest' => self::n($col['largest']),
            ]);
            $examples[] = __(':n نسخه (:share نسخه‌ها) رساله‌ای از یک مجموعه‌اند؛ یعنی این رکوردها کتابِ جداگانه نیستند، بخشی از یک مجلدند.', ['n' => self::n($col['copies']), 'share' => self::pct($col['coverage'])]);
        }
        if ($pair = $col['pairs'][0] ?? null) {
            $examples[] = __('«:first» و «:second» در :n مجموعه با هم آمده‌اند؛ بیشترین هم‌نشینی در این آمار.', ['first' => $pair['works'][0]['title'], 'second' => $pair['works'][1]['title'], 'n' => self::n($pair['count'])]);
        }

        return [[
            __('مجموعه مجلدی است که چند رساله را در خود دارد. نمودار راست مجموعه‌ها را بر پایۀ شمار رساله‌هایشان دسته‌بندی می‌کند. فهرست چپ جفت آثاری را می‌آورد که در مجموعه‌های بیشتری کنار هم آمده‌اند، با شمار آن مجموعه‌ها.'),
            __('هم‌نشینی دو اثر اتفاقی نیست: متن و شرحش، دو رسالۀ یک مؤلف، یا متن‌هایی که در یک پایۀ درسی خوانده می‌شده‌اند، با هم صحافی یا با هم کتابت شده‌اند. پس این فهرست برنامۀ درسی و عادت‌های خواندن را نشان می‌دهد.'),
        ], $examples];
    }

    private function scripts(): array
    {
        $s = $this->data['scripts'];
        $examples = [];
        if ($first = $s['items'][0] ?? null) {
            $second = $s['items'][1] ?? null;
            $examples[] = __($second ? 'رایج‌ترین خط :name است، با :n نسخه، یعنی :share نسخه‌های خط‌دار؛ پس از آن :second با :second_n نسخه (:second_share). این دو روی هم :both نسخه‌ها را دارند.'
                : 'رایج‌ترین خط :name است، با :n نسخه، یعنی :share نسخه‌های خط‌دار.', [
                    'name' => InsightsShown::name($first['name']), 'n' => self::n($first['count']), 'share' => self::share($first['count'], $s['counted']),
                    'second' => $second['name'] ?? '', 'second_n' => self::n($second['count'] ?? 0), 'second_share' => self::share($second['count'] ?? 0, $s['counted']),
                    'both' => self::share($first['count'] + ($second['count'] ?? 0), $s['counted']),
                ]);
        }
        if ($s['other'] > 0) {
            $examples[] = __(':kinds گونۀ خط دیگر در ردیف «سایر» گرد آمده‌اند و روی هم تنها :n نسخه دارند.', ['kinds' => self::n($s['other_kinds']), 'n' => self::n($s['other'])]);
        }

        return [[
            __('هر ردیف یک خط است و نوارش سهم آن خط از نسخه‌هایی که خطشان ثبت شده است. خط هر نسخه، خط اصلی متن آن است. روی هر خط بزنید تا نسخه‌هایش را ببینید.'),
            __('نام خط را فهرست‌نگار گذاشته است و مرز خط‌ها همیشه روشن نیست؛ «نسخ» و «نسخ تحریری»، یا «نستعلیق» و «شکسته نستعلیق» را فهرست‌نگاران یکسان به کار نبرده‌اند. دگرگونی سهم خط‌ها در گذر زمان در بخش «زبان‌ها و خطوط در گذر سده‌ها» آمده است.'),
        ], $examples];
    }

    private function languages(): array
    {
        $l = $this->data['languages'];
        $examples = [];
        $works = array_sum(array_column($l['items'], 'works')) + $l['other']['works'];
        $copies = array_sum(array_column($l['items'], 'manuscripts')) + $l['other']['manuscripts'];
        if ($first = $l['items'][0] ?? null) {
            $examples[] = __('زبان نخست :name است: :works اثر (:works_share آثار) و :n نسخه (:share نسخه‌ها).', [
                'name' => InsightsShown::name($first['name']), 'works' => self::n($first['works']), 'works_share' => self::share($first['works'], $works),
                'n' => self::n($first['manuscripts']), 'share' => self::share($first['manuscripts'], $copies),
            ]);
        }
        if ($second = $l['items'][1] ?? null) {
            $perWork = fn ($row) => $row['works'] > 0 ? round($row['manuscripts'] / $row['works'], 1) : 0;
            $examples[] = __(':second :works_share آثار و :share نسخه‌ها را دارد. هر اثر :first به‌طور میانگین :first_mean نسخه دارد و هر اثر :second :second_mean نسخه؛ دکمۀ «نسخه‌ها» همین تفاوت را نشان می‌دهد.', [
                'second' => InsightsShown::name($second['name']), 'works_share' => self::share($second['works'], $works), 'share' => self::share($second['manuscripts'], $copies),
                'first' => InsightsShown::name($first['name']), 'first_mean' => self::dec($perWork($first)), 'second_mean' => self::dec($perWork($second)),
            ]);
        }
        if ($l['multilingual'] > 0) {
            $examples[] = __(':n اثر چندزبانه‌اند، مانند فرهنگ‌های عربی به فارسی، و در هر زبانشان یک بار شمرده شده‌اند.', ['n' => self::n($l['multilingual'])]);
        }

        return [[
            __('هر ردیف یک زبان است. با دکمۀ بالا میان دو شمارش جابه‌جا می‌شوید: «آثار» می‌گوید چند اثر به آن زبان نوشته شده، و «نسخه‌ها» می‌گوید از آثار آن زبان چند نسخه مانده است.'),
            __('دو شمارش یک چیز را نمی‌گویند. زبانی که آثارش بارها استنساخ شده، در «نسخه‌ها» سهم بزرگ‌تری دارد تا در «آثار». زبان را فهرست‌نگار برای اثر ثبت کرده است، نه برای تک‌تک نسخه‌ها.'),
        ], $examples];
    }

    private function sources(): array
    {
        $src = $this->data['sources'];
        $total = $this->data['totals']['manuscripts'];
        $examples = [];
        if ($first = $src['items'][0] ?? null) {
            $examples[] = __($first['volume'] && ! str_contains($first['title'], 'جلد') ? 'بیشترین نسخه از «:title» جلد :volume آمده است: :n نسخه، یعنی :share نسخه‌های این آمار.'
                : 'بیشترین نسخه از «:title» آمده است: :n نسخه، یعنی :share نسخه‌های این آمار.', [
                    'title' => InsightsShown::title($first), 'volume' => Num::digits($first['volume']), 'n' => self::n($first['count']), 'share' => self::share($first['count'], $total),
                ]);
        }
        if ($src['volumes'] > 0) {
            $examples[] = __('نسخه‌های این آمار از :volumes جلد فهرست آمده‌اند؛ یعنی هر جلد به‌طور میانگین :n نسخه داده است.', ['volumes' => self::n($src['volumes']), 'n' => self::n((int) round($src['counted'] / $src['volumes']))]);
        }
        if ($src['unknown'] > 0) {
            $examples[] = __('جلد فهرستِ :n نسخه (:share) هنوز شناخته نیست و در هیچ ردیفی نیامده‌اند.', ['n' => self::n($src['unknown']), 'share' => self::share($src['unknown'], $total)]);
        }

        return [[
            __('هر ردیف یک جلد از فهرست چاپی یک کتابخانه است و نوارش شمار نسخه‌هایی که از آن جلد به فهارس رسیده‌اند. با «آمار» کنار هر ردیف، همین صفحه را تنها برای نسخه‌های آن جلد می‌بینید.'),
            __('همۀ نمودارهای این صفحه بر همین فهرست‌ها بنا شده‌اند. کتابخانه‌ای که فهرستش به فهارس نرسیده، در هیچ نموداری نیست، و دقت هر نمودار به دقت فهرست‌نگاران همین جلدها بسته است. برای داوری دربارۀ هر رقم این صفحه، نخست ببینید نسخه‌هایش از کدام فهرست‌ها آمده‌اند.'),
        ], $examples];
    }

    private function sourceOverlap(): array
    {
        $ov = $this->data['source_overlap'];
        $total = $this->data['totals']['manuscripts'];
        $examples = [];
        if ($ov['described'] > 0) {
            $examples[] = __(':one نسخه (:one_share) تنها در یک فهرست کتابخانه وصف شده‌اند و :several نسخه (:several_share) در دو فهرست یا بیشتر.', [
                'one' => self::n($ov['counts'][1]), 'one_share' => self::share($ov['counts'][1], $total), 'several' => self::n($ov['several']), 'several_share' => self::share($ov['several'], $total),
            ]);
        }
        if ($ov['counts'][0] > 0) {
            $examples[] = __(':n نسخه (:share) هنوز به هیچ فهرست چاپی کتابخانه پیوند ندارند: فهرست کتابخانه‌شان هنوز به فهارس افزوده یا به آن‌ها پیوند نشده است.', ['n' => self::n($ov['counts'][0]), 'share' => self::share($ov['counts'][0], $total)]);
        }
        if ($pair = $ov['pairs'][0] ?? null) {
            $examples[] = __('بیشترین هم‌پوشانی میان «:first» و «:second» است، با :n نسخۀ مشترک.', ['first' => $pair['sources'][0]['title'], 'second' => $pair['sources'][1]['title'], 'n' => self::n($pair['count'])]);
        }

        return [[
            __('نمودار راست می‌گوید هر نسخه در چند فهرست کتابخانه وصف شده است. نسخه‌ای که فهرست کتابخانه‌اش هنوز به فهارس افزوده یا به آن پیوند نشده، در ردیف «هنوز بی فهرست کتابخانه» آمده است. فهرست چپ جفت فهرست‌هایی را می‌آورد که بیشترین نسخۀ مشترک را دارند.'),
            __('نسخه‌ای که دو فهرست وصفش کرده‌اند برای پژوهشگر باارزش‌تر است، چون دو وصف را می‌توان با هم سنجید: فهرست تازه‌تر گاه نام مؤلف یا تاریخ کتابت فهرست کهنه را اصلاح کرده است. هم‌پوشانی بیشتر از سه راه پدید می‌آید: فهرست‌نویسی دوبارۀ یک کتابخانه، فهرست جداگانۀ عکس‌ها و میکروفیلم‌های یک گنجینه، و جابه‌جایی یک مجموعه از کتابخانه‌ای به کتابخانۀ دیگر.'),
        ], $examples];
    }
}
