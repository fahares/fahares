<?php

namespace App\Support;

/**
 * The figures of each chart of the insights page as plain tables (backlog item 152, step 14.262), shown folded
 * under the chart and downloaded as CSV, so a reader can take the numbers a chart is drawn from. They are read
 * from the data of the page, whole or of a scope, with no query of their own.
 *
 * A table is ['title', 'file', 'columns' => [[label, type]], 'rows' => [[value]]]; a type is `text`, `num` (a
 * count), `year` (no thousands separator), `dec` (one decimal) or `pct`.
 */
class InsightsTables
{
    private array $data;

    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /** @return array<string, array<int, array>> the tables of each chart, by the key of its note (InsightsNotes) */
    public static function for(array $data): array
    {
        $tables = new self($data);
        $all = [];
        foreach (['timeline', 'dynasties', 'authors', 'works', 'copyGap', 'places', 'movement', 'subjects', 'features', 'scribes', 'libraries', 'dedications',
            'patrons', 'facsimiles', 'sizes', 'languageScripts', 'topWorks', 'copiesPerWork', 'centuryWorks', 'unprinted', 'collections',
            'scripts', 'languages', 'sources', 'sourceOverlap', 'topAuthors', 'lifeCities', 'formats', 'autographs', 'anonymous', 'librarySubjects', 'catalogers', 'completeness', 'derived'] as $chart) {
            $all[$chart] = array_values(array_filter($tables->$chart(), fn ($t) => $t['rows']));
        }

        return $all;
    }

    /** The libraries of the first-hand coverage (FirsthandCoverage, step 14.256), which is not part of the cached data */
    public static function firsthand(array $coverage): array
    {
        return array_values(array_filter([self::table(__('سهم نسخه‌های سنجیده با فهرست چاپی در هر کتابخانه'), 'firsthand',
            [[__('کتابخانه'), 'name'], [__('شهر'), 'name'], [__('نسخۀ تأییدشده'), 'num'], [__('نسخۀ سنجیده'), 'num'], [__('همۀ نسخه‌ها'), 'num'], [__('سهم تأییدشده'), 'pct']],
            array_map(fn ($r) => [$r['name'], $r['city'], $r['complete'], $r['read'], $r['copies'], $r['share']], $coverage['libraries']))], fn ($t) => $t['rows']));
    }

    /**
     * The names of these tables as an Arabic page shows them (step 14.734), [Persian name => shown name]: the cells of
     * a 'name' column hold the Persian name the cached figures keep. A word of the vocabulary first (a city, a subject,
     * a library, a dynasty), then a person's or a cataloguer's Arabic name. Empty on a Persian page, with no query.
     *
     * @return array<string, string>
     */
    public static function shownNames(array $tables): array
    {
        if (app()->getLocale() === config('locales.default')) {
            return [];
        }
        $names = [];
        foreach ($tables as $table) {
            $at = array_keys(array_filter($table['columns'], fn ($column) => $column[1] === 'name'));
            foreach ($table['rows'] as $row) {
                foreach ($at as $i) {
                    if (is_string($row[$i] ?? null) && $row[$i] !== '') {
                        $names[$row[$i]] = true;
                    }
                }
            }
        }
        return self::shown(array_keys($names));
    }

    /**
     * These Persian names as a page of another language shows them, [Persian name => shown name]; a name with no
     * other form is left out.
     *
     * @param  array<int, string>  $names
     * @return array<string, string>
     */
    public static function shown(array $names): array
    {
        if (app()->getLocale() === config('locales.default')) {
            return [];
        }
        $shown = $left = [];
        foreach ($names as $name) {
            $term = \App\Support\Vocab::term($name);
            $term !== $name ? $shown[$name] = $term : $left[] = $name;
        }
        if ($left && app()->getLocale() === 'ar') {
            foreach (array_chunk($left, 500) as $chunk) {
                foreach ([\App\Models\Cataloger::class, \App\Models\Person::class] as $model) {
                    $shown += $model::whereIn('name', $chunk)->whereNotNull('name_ar')->where('name_ar', '!=', '')->pluck('name_ar', 'name')->all();
                }
            }
        }

        return $shown;
    }

    private static function table(string $title, string $file, array $columns, array $rows): array
    {
        return ['title' => $title, 'file' => $file, 'columns' => $columns, 'rows' => array_values($rows)];
    }

    /** The name of a band of counts; $unit is `folios`, `copies` or `tracts`: each has its own whole sentences */
    private static function band(array $band, string $unit): string
    {
        $count = $band['upto'] ?? $band['above'];
        $args = ['count' => Num::digits($count), 'from' => Num::digits($band['above'] + 1), 'to' => Num::digits($band['upto'])];

        return match (true) {
            $band['upto'] === null => match ($unit) {
                'folios' => trans_choice('بیش از :count برگ', $count, $args),
                'copies' => trans_choice('بیش از :count نسخه', $count, $args),
                'tracts' => trans_choice('بیش از :count رساله', $count, $args),
            },
            $band['upto'] === $band['above'] + 1 => match ($unit) {
                'folios' => trans_choice(':count برگ', $count, $args),
                'copies' => trans_choice(':count نسخه', $count, $args),
                'tracts' => trans_choice(':count رساله', $count, $args),
            },
            default => match ($unit) {
                'folios' => trans_choice(':from تا :to برگ', $count, $args),
                'copies' => trans_choice(':from تا :to نسخه', $count, $args),
                'tracts' => trans_choice(':from تا :to رساله', $count, $args),
            },
        };
    }

    /** The four layers of a chart of centuries (Insights::centuryLayers), and its decades where it has them */
    private function layers(array $layers, array $titles, string $file, bool $decades = false): array
    {
        // the works' chart has a layer of estimated dates too (step 14.468)
        $estimated = ($layers['estimated_shown'] ?? 0) > 0;
        $rows = array_filter($layers['centuries'], fn ($c) => $c['count'] + ($estimated ? $c['estimated'] : 0) > 0);
        $tables = [self::table($titles['centuries'], $file,
            array_merge([[__('سدۀ هجری'), 'year'], [__('سال معین'), 'num'], [__('سال معین، مردد'), 'num'], [__('تنها سده یا بخشی از آن'), 'num'], [__('تنها سده، مردد'), 'num'], [__('جمع'), 'num']],
                $estimated ? [[__('تخمینی'), 'num'], [__('جمع با تخمینی'), 'num']] : []),
            array_map(fn ($c) => array_merge([$c['century'], $c['exact'], $c['exact_doubtful'], $c['range'], $c['range_doubtful'], $c['count']],
                $estimated ? [$c['estimated'], $c['count'] + $c['estimated']] : []), $rows))];
        if ($decades) {
            $list = [];
            foreach ($rows as $c) {
                foreach ($c['decades'] as $i => $n) {
                    if ($n + $c['decades_doubtful'][$i] > 0) {
                        $from = ($c['century'] - 1) * 100 + $i * 10 + 1;
                        $list[] = [$c['century'], $from, $from + 9, $n, $c['decades_doubtful'][$i], $n + $c['decades_doubtful'][$i]];
                    }
                }
            }
            $tables[] = self::table($titles['decades'], $file . '-decades',
                [[__('سدۀ هجری'), 'year'], [__('از سال'), 'year'], [__('تا سال'), 'year'], [__('قطعی'), 'num'], [__('مردد'), 'num'], [__('جمع'), 'num']], $list);
        }

        return $tables;
    }

    /** A grid of rows per century (Insights::centuryGrid): the counts, with the copies of each century in the last row */
    private function grid(array $grid, string $what, string $title, string $file): array
    {
        $columns = [[$what, 'name'], [__('جمع'), 'num']];
        foreach ($grid['centuries'] as $c) {
            $columns[] = [__('سدۀ :n', ['n' => Num::digits($c['century'])]), 'num'];
        }
        $rows = array_map(fn ($row) => [$row['name'], $row['total'], ...array_map(fn ($cell) => $cell['count'], array_values($row['cells']))], $grid['rows']);
        if ($rows) {
            $rows[] = [__('همۀ نسخه‌های سده'), $grid['counted'], ...array_column($grid['centuries'], 'count')];
        }

        return self::table($title, $file, $columns, $rows);
    }

    private function timeline(): array
    {
        return $this->layers($this->data['timeline'], ['centuries' => __('شمار نسخه‌ها در هر سده'), 'decades' => __('شمار نسخه‌ها سال‌دار در هر دهه')], 'copies-by-century', decades: true);
    }

    private function dynasties(): array
    {
        $dy = $this->data['dynasties'];
        $table = fn (string $title, string $file, bool $works, array $items) => self::table($title, $file,
            [[__('سلسله'), 'name'], [__($works ? 'اثر' : 'نسخه'), 'num'], [__('سال‌های حکومت'), 'num'], [__($works ? 'اثر در هر ده سال' : 'نسخه در هر ده سال'), 'dec'], [__('سهم از همان سال‌ها'), 'pct'],
                [__('آغاز حکومت'), 'year'], [__('پایان حکومت'), 'year'], [__($works ? 'سال نخستین اثر' : 'سال نخستین نسخه'), 'year'], [__($works ? 'سال واپسین اثر' : 'سال واپسین نسخه'), 'year'], [__('شمار شهرها'), 'num'], [__($works ? 'شهرهای پراثر' : 'شهرهای پرنسخه'), 'text']],
            array_map(fn ($r) => [$r['name'], $r['count'], $r['years'], $r['density'], $r['share'], $r['rule_from'], $r['rule_to'], $r['from'], $r['to'], $r['city_kinds'],
                implode('، ', array_map(fn ($c) => $c['name'] . ' ' . $c['count'], $r['cities']))], $items));

        return [
            $table(__('نسخه‌ها در روزگار هر سلسله'), 'copies-by-dynasty', false, $dy['items']),
            // The works composed under each dynasty (step 14.288)
            $table(__('آثار تألیف‌شده در روزگار هر سلسله'), 'works-by-dynasty', true, $dy['works']['items']),
        ];
    }

    private static function courtTable(array $courts, string $title, string $file, string $unit): array
    {
        return self::table($title, $file, [[__('دربار'), 'name'], [$unit, 'num'], [__('شمار نام‌ها'), 'num'], [__('پرشمارترین نام'), 'name']],
            array_map(fn ($r) => [$r['name'], $r['count'], $r['people'], $r['first']], $courts));
    }

    private function authors(): array
    {
        return $this->layers($this->data['authors'], ['centuries' => __('شمار مؤلفان (بر پایۀ وفات) در هر سده')], 'authors-by-century');
    }

    private function works(): array
    {
        return $this->layers($this->data['compositions'], ['centuries' => __('شمار آثار (بر پایۀ تألیف) در هر سده')], 'works-by-century');
    }

    private function copyGap(): array
    {
        $name = fn (array $band) => match (true) {
            $band['above'] === null => trans_choice('بیش از :count سال پیش از وفات', -$band['upto'], ['count' => Num::digits(-$band['upto'])]),
            $band['upto'] === 0 => __('در زمان حیات مؤلف'),
            $band['upto'] === null => trans_choice('بیش از :count سال پس از وفات', $band['above'], ['count' => Num::digits($band['above'])]),
            default => trans_choice(':from تا :count سال پس از وفات', $band['upto'], ['from' => Num::digits($band['above'] + 1), 'count' => Num::digits($band['upto'])]),
        };

        return [self::table(__('فاصلۀ کتابت تا وفات مؤلف'), 'copy-gap', [[__('فاصله'), 'text'], [__('قطعی'), 'num'], [__('مردد'), 'num'], [__('جمع'), 'num']],
            array_map(fn ($b) => [$name($b), $b['certain'], $b['doubtful'], $b['count']], $this->data['copy_gap']['bands']))];
    }

    private function places(): array
    {
        [$first, $last] = config('insights.centuries');
        $centuries = range($first, $last);
        $columns = fn (string $all) => [[__('شهر'), 'name'], [$all, 'num'], ...array_map(fn ($c) => [__('سدۀ :n', ['n' => Num::digits($c)]), 'num'], $centuries)];
        $rows = fn (string $count, string $per) => array_map(
            fn ($city) => [$city['name'], $city[$count], ...array_map(fn ($c) => $city[$per][$c] ?? 0, $centuries)],
            array_filter($this->data['places']['cities'], fn ($city) => $city[$count] > 0));
        $works = $rows('works', 'work_centuries');
        usort($works, fn ($a, $b) => $b[1] <=> $a[1]);

        // The people of the map (backlog item 137): the scribes and the authors of each city, each once per city
        $people = array_map(fn ($city) => [$city['name'], $city['scribes'], $city['authors'], $city['origins'], $city['births'], $city['deaths'], $city['residences'], $city['count'], $city['works']],
            array_filter($this->data['places']['cities'], fn ($city) => $city['scribes'] + $city['authors'] + $city['origins'] + $city['births'] + $city['deaths'] + $city['residences'] > 0));
        usort($people, fn ($a, $b) => [$b[1], $b[2]] <=> [$a[1], $a[2]]);

        return [
            self::table(__('نسخه‌ها بر پایۀ محل کتابت'), 'copy-places', $columns(__('همۀ نسخه‌ها')), $rows('count', 'centuries')),
            self::table(__('آثار بر پایۀ محل تألیف'), 'composition-places', $columns(__('همۀ آثار')), $works),
            self::table(__('اشخاص هر شهر'), 'people-places', [[__('شهر'), 'name'], [__('کاتب'), 'num'], [__('مؤلف'), 'num'], [__('با نسبت این شهر'), 'num'], [__('زادۀ این شهر'), 'num'],
                [__('درگذشته در این شهر'), 'num'], [__('ساکن این شهر'), 'num'], [__('نسخه'), 'num'], [__('اثر'), 'num']], $people),
        ];
    }

    private function movement(): array
    {
        $rows = [];
        foreach ($this->data['movement']['origins'] as $origin) {
            foreach ($origin['items'] as $to) {
                $rows[] = [$origin['name'], $to['name'], $to['count']];
            }
            if ($origin['other'] > 0) {
                $rows[] = [$origin['name'], trans_choice('سایر (:count شهر)', $origin['other_kinds'], ['count' => Num::num($origin['other_kinds'])]), $origin['other']];
            }
        }

        return [self::table(__('از محل کتابت تا شهر کتابخانۀ امروز'), 'movement', [[__('محل کتابت'), 'name'], [__('شهر امروز'), 'name'], [__('نسخه'), 'num']], $rows)];
    }

    private function subjects(): array
    {
        return [$this->grid($this->data['subjects'], __('موضوع'), __('نسخه‌های هر موضوع در هر سده'), 'subjects-by-century')];
    }

    private function features(): array
    {
        // a feature's name is a label of the interface (SearchFilters::FLAGS), not a name of the vocabulary
        $features = $this->data['features'];
        $features['rows'] = array_map(fn ($row) => array_merge($row, ['name' => __($row['name'])]), $features['rows'] ?? []);

        return [$this->grid($features, __('ویژگی'), __('نسخه‌های هر ویژگی در هر سده'), 'features-by-century')];
    }

    private function scribes(): array
    {
        return [self::table(__('کاتبان پرکار'), 'scribes', [[__('کاتب'), 'name'], [__('نسخه'), 'num'], [__('نخستین سال'), 'year'], [__('واپسین سال'), 'year'], [__('شهر'), 'name']],
            array_map(fn ($r) => [$r['name'], $r['count'], $r['from'], $r['to'], $r['city']], $this->data['scribes']['items']))];
    }

    private function topAuthors(): array
    {
        $ta = $this->data['top_authors'];
        $columns = [[__('مؤلف'), 'name'], [__('سال درگذشت'), 'year'], [__('اثر'), 'num'], [__('نسخه'), 'num']];
        $rows = fn (array $items) => array_map(fn ($r) => [$r['name'], $r['death'], $r['works'], $r['copies']], $items);

        return [
            self::table(__('مؤلفان با بیشترین اثر'), 'authors-by-works', $columns, $rows($ta['by_works'])),
            self::table(__('مؤلفان با بیشترین نسخه'), 'authors-by-copies', $columns, $rows($ta['by_copies'])),
        ];
    }

    private function lifeCities(): array
    {
        $kinds = \App\Models\PersonPeriod::KINDS;

        return [self::table(__('شمار اشخاص در هر شهر به تفکیک نوع دورۀ زندگی'), 'life-cities',
            [[__('شهر'), 'name'], [__('اشخاص'), 'num'], ...array_map(fn ($label) => [__($label), 'num'], array_values($kinds))],
            array_map(fn ($c) => [$c['name'], $c['people'], ...array_map(fn ($kind) => $c['kinds'][$kind] ?? 0, array_keys($kinds))], $this->data['life_cities']['cities']))];
    }

    private function autographs(): array
    {
        $ag = $this->data['autographs'];

        return [
            self::table(__('مؤلفان با بیشترین نسخۀ خط خود'), 'autographs', [[__('مؤلف'), 'name'], [__('سال درگذشت'), 'year'], [__('نسخۀ خط مؤلف'), 'num'], [__('اثر با نسخۀ خط مؤلف'), 'num'], [__('همۀ آثار'), 'num']],
                array_map(fn ($r) => [$r['name'], $r['death'], $r['copies'], $r['works'], $r['of_works']], $ag['items'])),
            self::table(__('مؤلفانی که آثار دیگران را کتابت کرده‌اند'), 'author-scribes', [[__('شخص'), 'name'], [__('سال درگذشت'), 'year'], [__('نسخه از آثار دیگران'), 'num'], [__('نسخه از آثار خود'), 'num']],
                array_map(fn ($r) => [$r['name'], $r['death'], $r['others'], $r['own']], $ag['others'])),
        ];
    }

    private function anonymous(): array
    {
        $an = $this->data['anonymous'];

        return [
            self::table(__('آثار بی مؤلف در هر موضوع'), 'anonymous-by-subject', [[__('موضوع'), 'name'], [__('اثر'), 'num'], [__('اثر بی مؤلف'), 'num'], [__('سهم'), 'pct']],
                array_map(fn ($s) => [$s['name'], $s['works'], $s['anonymous'], $s['share']], $an['subjects'])),
            self::table(__('آثار بی مؤلف بر پایۀ سدۀ کهن‌ترین نسخه'), 'anonymous-by-century', [[__('سدۀ هجری'), 'year'], [__('اثر'), 'num'], [__('اثر بی مؤلف'), 'num'], [__('سهم'), 'pct']],
                array_map(fn ($c) => [$c['century'], $c['works'], $c['anonymous'], $c['share']], array_filter($an['centuries'], fn ($c) => $c['works'] > 0))),
        ];
    }

    private function librarySubjects(): array
    {
        $ls = $this->data['library_subjects'];
        $columns = [[__('کتابخانه'), 'name'], [__('شهر'), 'name'], [__('موضوع'), 'name'], [__('نسخه'), 'num'], [__('سهم در کتابخانه'), 'pct'], [__('سهم در کل'), 'pct'], [__('نسبت'), 'dec']];
        $strong = [];
        foreach ($ls['items'] as $library) {
            foreach ($library['subjects'] as $s) {
                $strong[] = [$library['name'], $library['city'], $s['name'], $s['count'], $s['share'], $s['overall'], $s['ratio']];
            }
        }

        return [
            self::table(__('موضوع‌های پررنگ هر کتابخانه'), 'library-subjects', $columns, $strong),
            self::table(__('کتابخانه‌ای که هر موضوع در آن بیشترین سهم را دارد'), 'subject-libraries', $columns,
                array_map(fn ($s) => [$s['library']['name'], $s['library']['city'], $s['name'], $s['count'], $s['share'], $s['overall'], $s['ratio']], $ls['subjects'])),
        ];
    }

    private function completeness(): array
    {
        $cp = $this->data['completeness'];
        $names = array_map(fn ($f) => [__($f['name']), 'pct'], $cp['fields']);
        $cells = fn (array $r) => [...array_values($r['shares']), $r['mean']];
        $grid = fn (string $title, string $file, array $lead, array $rows) => self::table($title, $file, [...$lead, [__('نسخه'), 'num'], ...$names, [__('میانگین'), 'pct']], $rows);

        return [
            self::table(__('داده‌ای که فهرست‌ها از هر نسخه نوشته‌اند'), 'completeness', [[__('داده'), 'text'], [__('نسخه'), 'num'], [__('سهم'), 'pct']],
                array_map(fn ($f) => [__($f['name']), $f['count'], $f['share']], $cp['fields'])),
            $grid(__('سهم هر داده در بزرگ‌ترین کتابخانه‌ها'), 'completeness-libraries', [[__('کتابخانه'), 'name'], [__('شهر'), 'name']],
                array_map(fn ($r) => [$r['name'], $r['city'], $r['count'], ...$cells($r)], $cp['libraries'])),
            $grid(__('سهم هر داده در کار فهرست‌نگاران پرکار'), 'completeness-catalogers', [[__('فهرست‌نگار'), 'name']],
                array_map(fn ($r) => [$r['name'], $r['count'], ...$cells($r)], $cp['catalogers'])),
            $grid(__('سهم هر داده در هر جلد فهرست'), 'completeness-volumes', [[__('جلد فهرست'), 'text']],
                array_map(fn ($r) => [$r['title'], $r['count'], ...$cells($r)], $cp['volumes'])),
        ];
    }

    private function derived(): array
    {
        $dv = $this->data['derived'];
        $names = \App\Support\Insights::DERIVED;
        $tables = [
            self::table(__('آثاری که بر پایۀ متنی دیگر نوشته شده‌اند'), 'derived-types', [[__('گونه'), 'text'], [__('اثر'), 'num'], [__('متن پایه'), 'num']],
                array_map(fn ($t) => [__($t['name']), $t['made'], $t['texts']], $dv['types'])),
            self::table(__('متن‌هایی که بیشترین اثر بر پایه‌شان نوشته شده'), 'derived-texts', [[__('متن'), 'text'], [__('مؤلف'), 'name'], [__('اثر'), 'num'], ...array_map(fn ($n) => [__($n), 'num'], array_values($names))],
                array_map(fn ($r) => [$r['title'], $r['author'], $r['count'], ...array_map(fn ($type) => $r['types'][$type] ?? 0, array_keys($names))], $dv['items'])),
        ];
        foreach ($dv['lists'] as $type => $rows) {
            $tables[] = self::table(match ($type) {
                'commentary' => __('متن‌هایی با بیشترین شرح'),
                'gloss' => __('متن‌هایی با بیشترین حاشیه'),
                'translation' => __('متن‌هایی با بیشترین ترجمه'),
                'abridgment' => __('متن‌هایی با بیشترین تلخیص'),
                'supplement' => __('متن‌هایی با بیشترین تکمله'),
                'versification' => __('متن‌هایی با بیشترین نظم'),
                'refutation' => __('متن‌هایی با بیشترین ردیه'),
            }, 'derived-' . $type, [[__('متن'), 'text'], [__('مؤلف'), 'name'], [__($names[$type]), 'num']],
                array_map(fn ($r) => [$r['title'], $r['author'], $r['count']], $rows));
        }
        $tables[] = self::table(__('زبان ترجمه‌ها'), 'translation-languages', [[__('زبان'), 'name'], [__('اثر'), 'num']], array_map(fn ($l) => [$l['name'], $l['count']], $dv['languages']));

        return $tables;
    }

    private function catalogers(): array
    {
        return [self::table(__('فهرست‌نگاران پرکار'), 'catalogers', [[__('فهرست‌نگار'), 'name'], [__('نسخه'), 'num'], [__('سهم'), 'pct'], [__('کتابخانه'), 'num'], [__('جلد فهرست'), 'num']],
            array_map(fn ($r) => [$r['name'], $r['count'], $r['share'], $r['libraries'], $r['volumes']], $this->data['catalogers']['items']))];
    }

    private function formats(): array
    {
        $fm = $this->data['formats'];
        $band = fn (array $b) => match (true) {
            $b['upto'] === null => __('بلندتر از :n', ['n' => Num::digits($b['above'])]),
            $b['above'] === 0 => __('تا :n', ['n' => Num::digits($b['upto'])]),
            default => __('بیش از :from تا :to', ['from' => Num::digits($b['above']), 'to' => Num::digits($b['upto'])]),
        };

        return [
            self::table(__('نسخه‌ها بر پایۀ بلندی صفحه'), 'page-heights', [[__('بلندی (سانتی‌متر)'), 'text'], [__('نسخه'), 'num']],
                array_map(fn ($b) => [$band($b), $b['count']], $fm['bands'])),
            self::table(__('پرشمارترین اندازه‌های صفحه'), 'page-sizes', [[__('پهنا (سانتی‌متر)'), 'dec'], [__('بلندی (سانتی‌متر)'), 'dec'], [__('نسخه'), 'num']],
                array_map(fn ($s) => [$s['width'], $s['height'], $s['count']], $fm['common'])),
            self::table(__('میانگین اندازۀ صفحه در نسخه‌های هر سده'), 'page-by-century',
                [[__('سدۀ هجری'), 'year'], [__('میانگین بلندی'), 'dec'], [__('میانگین پهنا'), 'dec'], [__('نسخه'), 'num']],
                array_map(fn ($c) => [$c['century'], $c['height'], $c['width'], $c['count']], array_filter($fm['centuries'], fn ($c) => $c['count'] > 0))),
            self::table(__('میانگین اندازۀ صفحه در نسخه‌های هر موضوع'), 'page-by-subject',
                [[__('موضوع'), 'name'], [__('میانگین بلندی'), 'dec'], [__('میانگین پهنا'), 'dec'], [__('نسخه'), 'num']],
                array_map(fn ($s) => [$s['name'], $s['height'], $s['width'], $s['count']], $fm['subjects'])),
        ];
    }

    private function libraries(): array
    {
        $lb = $this->data['libraries'];
        $columns = [[__('کتابخانه'), 'name'], [__('شهر'), 'name'], [__('نسخه'), 'num'], [__('نسخۀ تاریخ‌دار'), 'num'], [__('میانگین سال کتابت'), 'year']];
        $rows = fn (array $list) => array_map(fn ($r) => [$r['name'], $r['city'], $r['count'], $r['dated'], $r['mean']], $list);

        return [
            self::table(__('بزرگ‌ترین گنجینه‌ها'), 'libraries-largest', $columns, $rows($lb['largest'])),
            self::table(__('کهن‌ترین گنجینه‌ها'), 'libraries-oldest', $columns, $rows($lb['oldest'])),
        ];
    }

    private function dedications(): array
    {
        $dd = $this->data['dedications'];

        return [
            self::table(__('کسانی که اثری به نام یا به درخواستشان نوشته شده'), 'dedicatees', [[__('نام'), 'name'], [__('اثر'), 'num'], [__('به درخواست'), 'num']],
                array_map(fn ($r) => [$r['name'], $r['count'], $r['asked']], $dd['items'])),
            // with the works of an estimated date beside the dated ones (step 14.480)
            self::table(__('آثار تقدیم‌شده یا سفارشی در هر سدۀ تألیف'), 'dedications-by-century',
                [[__('سدۀ هجری'), 'year'], [__('اثرِ تاریخ‌دار'), 'num'], [__('تقدیم‌شده یا سفارشی'), 'num'], [__('سهم'), 'pct'], [__('اثر با تاریخ تخمینی'), 'num'], [__('تقدیم‌شده یا سفارشی از آن‌ها'), 'num'], [__('سهم با تخمینی‌ها'), 'pct']],
                array_map(fn ($c) => [$c['century'], $c['works'], $c['count'], $c['share'], $c['estimated_works'] ?? 0, $c['estimated_count'] ?? 0, $c['with_estimates_share'] ?? $c['share']],
                    array_filter($dd['centuries'], fn ($c) => $c['works'] + ($c['estimated_works'] ?? 0) > 0))),
            self::courtTable($dd['courts'], __('آثار تقدیم‌شده یا سفارشی به تفکیک دربار'), 'dedications-by-court', __('اثر')),
        ];
    }

    private function patrons(): array
    {
        $pt = $this->data['patrons'];

        return [
            self::table(__('سفارش‌دهندگان کتابت'), 'patrons', [[__('نام'), 'name'], [__('نسخه'), 'num']], array_map(fn ($r) => [$r['name'], $r['count']], $pt['items'])),
            self::table(__('نسخه‌های دارای سفارش‌دهنده در هر سده'), 'patrons-by-century', [[__('سدۀ هجری'), 'year'], [__('نسخه'), 'num'], [__('دارای سفارش‌دهنده'), 'num'], [__('سهم'), 'pct']],
                array_map(fn ($c) => [$c['century'], $c['copies'], $c['count'], $c['share']], array_filter($pt['centuries'], fn ($c) => $c['copies'] > 0))),
            self::courtTable($pt['courts'], __('نسخه‌های سفارشی به تفکیک دربار'), 'patrons-by-court', __('نسخه')),
        ];
    }

    private function facsimiles(): array
    {
        return [self::table(__('نسخه‌های عکسی هر کتابخانه'), 'facsimiles', [[__('کتابخانه'), 'name'], [__('شهر'), 'name'], [__('نسخۀ عکسی'), 'num'], [__('همۀ نسخه‌ها'), 'num'], [__('سهم'), 'pct']],
            array_map(fn ($r) => [$r['name'], $r['city'], $r['count'], $r['holdings'], $r['share']], $this->data['facsimiles']['libraries']))];
    }

    private function sizes(): array
    {
        $sz = $this->data['sizes'];

        return [
            self::table(__('نسخه‌ها بر پایۀ شمار برگ'), 'folios', [[__('شمار برگ'), 'text'], [__('نسخه'), 'num']],
                array_map(fn ($b) => [self::band($b, 'folios'), $b['count']], $sz['bands'])),
            self::table(__('میانگین برگ و سطر نسخه‌های هر سده'), 'folios-by-century',
                [[__('سدۀ هجری'), 'year'], [__('میانگین برگ'), 'num'], [__('نسخه با شمار برگ'), 'num'], [__('میانگین سطر'), 'dec'], [__('نسخه با شمار سطر'), 'num']],
                array_map(fn ($c) => [$c['century'], $c['folios'], $c['with_folios'], $c['lines'], $c['with_lines']],
                    array_filter($sz['centuries'], fn ($c) => $c['with_folios'] + $c['with_lines'] > 0))),
        ];
    }

    private function languageScripts(): array
    {
        $ls = $this->data['language_scripts'];

        return [
            $this->grid($ls['languages'], __('زبان'), __('نسخه‌های هر زبان در هر سده'), 'languages-by-century'),
            $this->grid($ls['scripts'], __('خط'), __('نسخه‌های هر خط در هر سده'), 'scripts-by-century'),
        ];
    }

    private static function workRows(array $items): array
    {
        return array_map(fn ($w, $i) => [$i + 1, $w['title'], $w['author'], $w['count']], $items, array_keys($items));
    }

    private static function workColumns(): array
    {
        return [[__('ردیف'), 'year'], [__('اثر'), 'text'], [__('پدیدآور'), 'name'], [__('نسخه'), 'num']];
    }

    private function topWorks(): array
    {
        return [self::table(__('آثار پرنسخه'), 'top-works', self::workColumns(), self::workRows($this->data['top_works']['items']))];
    }

    private function copiesPerWork(): array
    {
        return [self::table(__('آثار بر پایۀ شمار نسخه'), 'copies-per-work', [[__('شمار نسخۀ هر اثر'), 'text'], [__('اثر'), 'num'], [__('نسخه'), 'num']],
            array_map(fn ($b) => [$b['upto'] === 1 ? __('تک‌نسخه') : self::band($b, 'copies'), $b['works'], $b['copies']],
                array_filter($this->data['copies_per_work']['bands'], fn ($b) => $b['works'] > 0)))];
    }

    private function centuryWorks(): array
    {
        $rows = [];
        foreach ($this->data['century_works']['centuries'] as $col) {
            foreach ($col['items'] as $i => $w) {
                $rows[] = [$col['century'], $i + 1, $w['title'], $w['author'], $w['count'], $col['count']];
            }
        }

        return [self::table(__('پرنسخه‌ترین آثار هر سده'), 'works-of-each-century',
            [[__('سدۀ هجری'), 'year'], [__('ردیف'), 'year'], [__('اثر'), 'text'], [__('پدیدآور'), 'name'], [__('نسخه در آن سده'), 'num'], [__('همۀ نسخه‌های سده'), 'num']], $rows)];
    }

    private function unprinted(): array
    {
        return [self::table(__('آثار پرنسخۀ بی نشانی چاپ'), 'no-note-of-printing', self::workColumns(), self::workRows($this->data['unprinted']['items']))];
    }

    private function collections(): array
    {
        $col = $this->data['collections'];

        return [
            self::table(__('مجموعه‌ها بر پایۀ شمار رساله'), 'bound-volumes', [[__('شمار رساله'), 'text'], [__('مجموعه'), 'num'], [__('رساله'), 'num']],
                array_map(fn ($b) => [self::band($b, 'tracts'), $b['volumes'], $b['copies']], array_filter($col['bands'], fn ($b) => $b['volumes'] > 0))),
            self::table(__('آثاری که با هم در یک مجلد آمده‌اند'), 'bound-together', [[__('اثر یکم'), 'text'], [__('پدیدآور'), 'name'], [__('اثر دوم'), 'text'], [__('پدیدآور'), 'name'], [__('مجموعه'), 'num']],
                array_map(fn ($p) => [$p['works'][0]['title'], $p['works'][0]['author'], $p['works'][1]['title'], $p['works'][1]['author'], $p['count']], $col['pairs'])),
        ];
    }

    private function scripts(): array
    {
        $s = $this->data['scripts'];
        $rows = array_map(fn ($r) => [$r['name'], $r['count']], $s['items']);
        if ($s['other'] > 0) {
            $rows[] = [trans_choice('سایر (:count گونه)', $s['other_kinds'], ['count' => Num::num($s['other_kinds'])]), $s['other']];
        }

        return [self::table(__('نسخه‌ها بر پایۀ خط اصلی'), 'scripts', [[__('خط'), 'name'], [__('نسخه'), 'num']], $rows)];
    }

    private function languages(): array
    {
        $l = $this->data['languages'];
        $rows = array_map(fn ($r) => [$r['name'], $r['works'], $r['manuscripts']], $l['items']);
        if ($l['other']['works'] > 0) {
            $rows[] = [trans_choice('سایر (:count زبان)', $l['other']['kinds'], ['count' => Num::num($l['other']['kinds'])]), $l['other']['works'], $l['other']['manuscripts']];
        }

        return [self::table(__('آثار و نسخه‌های هر زبان'), 'languages', [[__('زبان'), 'name'], [__('اثر'), 'num'], [__('نسخه'), 'num']], $rows)];
    }

    private function sources(): array
    {
        $src = $this->data['sources'];
        $rows = array_map(fn ($r) => [$r['title'], $r['volume'], $r['library'], $r['count']], $src['items']);
        if ($src['other'] > 0) {
            $rows[] = [trans_choice('سایر (:count جلد فهرست)', $src['other_kinds'], ['count' => Num::num($src['other_kinds'])]), null, null, $src['other']];
        }

        return [self::table(__('نسخه‌های هر جلد فهرست'), 'catalogue-volumes', [[__('فهرست'), 'text'], [__('جلد'), 'text'], [__('کتابخانه'), 'name'], [__('نسخه'), 'num']], $rows)];
    }

    private function sourceOverlap(): array
    {
        $ov = $this->data['source_overlap'];
        $names = [__('هنوز بی فهرست کتابخانه'), __('یک فهرست'), __('دو فهرست'), __('سه فهرست و بیشتر')];

        return [
            self::table(__('نسخه‌ها بر پایۀ شمار فهرست‌های کتابخانه'), 'catalogues-per-copy', [[__('شمار فهرست'), 'text'], [__('نسخه'), 'num']],
                array_map(fn ($k) => [$names[$k], $ov['counts'][$k]], array_keys($names))),
            self::table(__('فهرست‌هایی که نسخۀ مشترک دارند'), 'catalogue-pairs', [[__('فهرست یکم'), 'text'], [__('فهرست دوم'), 'text'], [__('نسخۀ مشترک'), 'num']],
                array_map(fn ($p) => [$p['sources'][0]['title'], $p['sources'][1]['title'], $p['count']], $ov['pairs'])),
        ];
    }
}
