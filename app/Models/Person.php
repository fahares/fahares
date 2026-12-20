<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Person extends Model
{
    use Searchable;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // Derived columns follow their source unless the caller set them too
        static::saving(function (Person $person) {
            $person->followArabicName();
            // The transliterations of the other names go with the names: one of a name that is gone is dropped (step 14.299)
            if ($person->isDirty('aliases') || $person->isDirty('alias_transliterations')) {
                $kept = array_intersect_key(array_filter((array) ($person->alias_transliterations ?? []), fn ($t) => is_string($t) && trim($t) !== ''), array_flip((array) ($person->aliases ?? [])));
                $person->alias_transliterations = $kept ?: null;
            }
            if ($person->isDirty('name') && ! $person->isDirty('normalized_name') && $person->exists) {
                $person->normalized_name = mb_substr(\App\Helpers\TextNormalizer::normalize($person->name), 0, 600);
            }
            // The middle of a century that an import sets as the death year of «ق 13» is no year (step 14.213), nor is
            // a lone year or the year before an open dash («1360 قمری», «1357 - قمری»; step 14.225)
            if (($person->isDirty('life_dates_raw') || $person->isDirty('death_year_hijri')) && $person->death_year_hijri
                && self::isNoDeathYear($person->life_dates_raw, (int) $person->death_year_hijri)) {
                $life = self::lifeYear($person->life_dates_raw);
                if ($life && $life['birth']) {
                    $person->birth_year_hijri ??= $life['year'];
                }
                $person->century_hijri ??= self::lifeCentury($person->life_dates_raw) ?? (int) ceil($person->death_year_hijri / 100);
                $person->death_year_hijri = null;
            }
            if ($person->isDirty('death_year_hijri') && ! $person->isDirty('century_hijri') && $person->death_year_hijri) {
                $person->century_hijri = (int) ceil($person->death_year_hijri / 100);
            }
            // ...and the death range, certainty and hedge word, as for a copy's date (backlog item 96)
            if ($person->isDirty('life_dates_raw') || $person->isDirty('death_year_hijri')) {
                $person->forceFill(self::deathColumns($person->life_dates_raw, $person->death_year_hijri));
                $person->forceFill(self::deathKind($person->only(['death_from', 'death_to'])));
                // ...and life dates that give the year of death fill an empty death year (step 14.179)
                if (! $person->death_year_hijri && $person->death_from !== null && $person->death_from === $person->death_to) {
                    $person->death_year_hijri = $person->death_from;
                    $person->century_hijri = (int) ceil($person->death_from / 100);
                }
                // ...and life dates that only name the century the person lived in give that century
                if (! $person->death_year_hijri && $person->death_from === null && ! $person->isDirty('century_hijri')
                    && ($century = self::lifeCentury($person->life_dates_raw)) !== null) {
                    $person->century_hijri = $century;
                }
            }
            // ...and the first century of the life (step 14.247): the birth's when there is a birth year, else what
            // a reviewer set, which stands while it is before the person's century
            if ($person->isDirty(['birth_year_hijri', 'death_year_hijri', 'century_hijri', 'century_from'])) {
                $person->century_from = self::centuryFrom($person->birth_year_hijri, $person->century_hijri, $person->century_from,
                    $person->isDirty('century_from'));
            }
        });
        // The works and copies that carried the person's old name take the new one, and the works' search documents
        // are made again when a name they hold changes (step 14.295)
        static::updated(function (Person $person) {
            if ($person->wasChanged('name')) {
                \App\Support\PersonNames::follow($person, (string) $person->getOriginal('name'));
            }
            if ($person->wasChanged(['name', 'aliases', 'wrong_names'])) {
                Work::where('author_id', $person->id)->with('author')->chunkById(500, fn ($works) => $works->each->searchable());
                // ...and those of the parts that read the author from these works (step 14.308)
                Work::where('author_id', $person->id)->pluck('id')->each(fn ($id) => \App\Support\WorkParts::reindexBelow($id));
            }
        });
        // The author and scribe rows go with the person, as their old tables' cascade did; the other roles keep the name
        static::deleting(function (Person $person) {
            WorkPerson::where('person_id', $person->id)->where('role', WorkPerson::AUTHOR)->delete();
            ManuscriptPerson::where('person_id', $person->id)->where('role', ManuscriptPerson::SCRIBE)->delete();
        });
    }

    /**
     * The three or four digit year written before the dash of the life dates, a birth year («1040 - 1124 قمری») or a
     * year the person was alive in («1107ق- 12 قمری»); null when there is no dash or no such year.
     */
    public static function yearBeforeDash(?string $lifeDates): ?int
    {
        $text = strtr((string) $lifeDates, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        $parts = preg_split('/\s*[-–]\s*/u', $text);

        return count($parts) > 1 && preg_match('/(?<!\d)(\d{3,4})(?!\d)/u', $parts[0], $m) ? (int) $m[1] : null;
    }

    /**
     * The authority files a person may have an id in (authority_ids, step 14.522): the label shown and the address of
     * the record, %s standing for the id. VIAF ids come from the Fihrist copies (fahares:link-viaf); the others follow.
     */
    public const AUTHORITIES = [
        'viaf' => ['label' => 'VIAF', 'url' => 'https://viaf.org/viaf/%s/'],
        'wikidata' => ['label' => 'Wikidata', 'url' => 'https://www.wikidata.org/wiki/%s'],
        'lc' => ['label' => 'LC', 'url' => 'https://id.loc.gov/authorities/names/%s.html'],
    ];

    /**
     * The person's records in the authority files, in the order of AUTHORITIES.
     *
     * @return array<int, array{key: string, label: string, id: string, url: string, title: string}>
     */
    public function authorityLinks(): array
    {
        $ids = (array) ($this->authority_ids ?? []);
        $links = [];
        foreach (self::AUTHORITIES as $key => $file) {
            $id = trim((string) ($ids[$key] ?? ''));
            if ($id !== '') {
                // the LC heading (lc_label, for the English site) is the link's title
                $links[] = ['key' => $key, 'label' => $file['label'], 'id' => $id, 'url' => sprintf($file['url'], rawurlencode($id)),
                    'title' => $key === 'lc' ? trim((string) ($ids['lc_label'] ?? '')) : ''];
            }
        }

        return $links;
    }

    /** The highest number that a lone number in the life dates may be as a century («- 13» is «قرن 13»). */
    public const LAST_CENTURY = 15;

    private const DIGITS = ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    public const SOLAR = 'solar';

    public const GREGORIAN = 'gregorian';

    public const BEFORE = 'before';

    /**
     * The calendar life dates are written in when it is not the Hijri one: SOLAR («1250 - 1312 شمسی», «-1313ش»),
     * GREGORIAN («1884 - 1967 میلادی», «46؟ - 120 ؟ م») or BEFORE, a time before Christ or before the Hijra, which has
     * no Hijri year («384 - 322؟ق.م», «ق 6 قبل میلاد»). Null for Hijri dates and for no dates.
     */
    public static function lifeCalendar(?string $lifeDates): ?string
    {
        $text = (string) $lifeDates;

        return match (true) {
            preg_match('/(?:قبل|پیش)\s*(?:از\s*)?میلاد|ق\.\s*م(?!\p{L})|هجرت/u', $text) === 1 => self::BEFORE,
            preg_match('/شمسی|خورشیدی|(?<![\p{L}])ش(?!\p{L})/u', $text) === 1 => self::SOLAR,
            preg_match('/میلاد|(?<![\p{L}])م(?!\p{L})/u', $text) === 1 => self::GREGORIAN,
            default => null,
        };
    }

    /**
     * What life dates of another calendar say, in Hijri years (step 14.214; HijriYear::otherCalendar, as a copy's date):
     *   - death: the Hijri years the year after the dash spans («1250 - 1312 شمسی» is 1351-1352), or the century
     *     after it («1284-ق14 شمسی», the solar years 1301 to 1400, is 1340-1443);
     *   - birth: the same for the year before the dash; a year with «ق» is Hijri as it stands («1270ق-14 شمسی»);
     *   - life: with no dash, the century the person lived in («ق 14 شمسی»), or the years one year spans («1272 شمسی»,
     *     which the catalogue writes for the living and the dead alike, so it is neither a birth nor a death);
     *   - gregorian: the death as a Gregorian year («1312 شمسی» is 1933).
     * A year with no Hijri year (before Christ, before the Hijra, a solar year outside 1200-1500) gives null; so
     * does every part of a BEFORE text. Null when the dates are Hijri.
     *
     * «numbers» are the text's own: the birth and death years, the lone «year», the century and a year marked
     * Hijri («hijri»); «dash» says whether the text has one.
     *
     * @return array{calendar: string, birth: ?array{0: int, 1: int}, death: ?array{0: int, 1: int}, life: ?array{0: int, 1: int}, gregorian: ?int, hedge: ?string, numbers: array<string, ?int>, dash: bool}|null
     */
    public static function otherCalendarLife(?string $lifeDates): ?array
    {
        $calendar = self::lifeCalendar($lifeDates);
        if ($calendar === null) {
            return null;
        }
        $found = ['calendar' => $calendar, 'birth' => null, 'death' => null, 'life' => null, 'gregorian' => null, 'hedge' => null,
            'numbers' => ['birth' => null, 'death' => null, 'year' => null, 'century' => null, 'hijri' => null], 'dash' => false];
        $before = $calendar === self::BEFORE;
        $mark = $calendar === self::SOLAR ? 'ش' : 'م';
        $span = fn (int $year) => $before ? null : \App\Support\HijriYear::otherCalendar("{$year}{$mark}");
        $parts = preg_split('/\s*[-–]\s*/u', strtr((string) $lifeDates, self::DIGITS));
        $dash = $found['dash'] = count($parts) > 1;
        // «ق.م» is the calendar's mark, not a century's «ق»
        $last = preg_replace('/ق\.\s*م(?!\p{L})/u', ' ', end($parts));
        $range = null;
        if (preg_match('/' . self::CENTURY . '\s*(\d{1,2})(?!\d)/u', $last, $m) || ($dash && ! $before && preg_match('/^\s*(\d{1,2})(?!\d)/u', $last, $m))) {
            $found['numbers']['century'] = (int) $m[1];
            [$first, $end] = [$span(((int) $m[1] - 1) * 100 + 1), $span((int) $m[1] * 100)];
            $range = $first && $end ? [$first[0], $end[1]] : null;
        } elseif (preg_match('/(?<!\d)(\d{' . ($before ? '2' : '3') . ',4})(?!\d)(?!\s*ق(?![\p{L}.]))/u', $last, $m)) {
            $found['numbers'][$dash ? 'death' : 'year'] = (int) $m[1];
            $range = $span((int) $m[1]);
            // a Gregorian death year stands as it is, a solar one only where the calendar holds it
            $found['gregorian'] = match (true) {
                ! $dash, $before => null,
                $calendar === self::GREGORIAN => (int) $m[1],
                default => $range ? (int) $m[1] + 621 : null,
            };
        }
        $found[$dash ? 'death' : 'life'] = $range;
        $found['hedge'] = $dash && $range && str_contains($last, '؟') ? '؟' : null;
        if ($dash && preg_match('/(?<!\d)(\d{' . ($before ? '2' : '3') . ',4})(?!\d)(\s*ق(?![\p{L}.]))?/u', $parts[0], $m)) {
            $found['numbers']['birth'] = isset($m[2]) ? null : (int) $m[1];
            $found['birth'] = isset($m[2]) ? [(int) $m[1], (int) $m[1]] : $span((int) $m[1]);
        }
        // a Hijri year before the rest: «1297ق 14 شمسی», «1270ق-14 شمسی»
        if (preg_match('/(?<!\d)(\d{3,4})\s*ق(?![\p{L}.])/u', $parts[0], $m)) {
            $found['numbers']['hijri'] = (int) $m[1];
        }

        return $found;
    }

    /**
     * The Hijri century the person lived in, when the life dates say no more of the death (step 14.213): a century
     * with no dash before it («ق 13 قمری», «قرن 9», «1307 ق 14 قمری») is the century of the life, not of the death, as
     * is the century of a lone year («1360 قمری», lifeYear, step 14.225), and
     * so is a century or a lone year of another calendar («ق 14 شمسی», «1272 شمسی»), by the middle of the Hijri years
     * it spans. After a dash the century is the death's («- قرن 13 قمری») and this is null.
     */
    public static function lifeCentury(?string $lifeDates): ?int
    {
        $other = self::otherCalendarLife($lifeDates);
        if ($other !== null) {
            return $other['life'] ? (int) ceil(intdiv($other['life'][0] + $other['life'][1], 2) / 100) : null;
        }
        $life = self::lifeYear($lifeDates);
        if ($life !== null) {
            return $life['birth'] ? null : (int) ceil($life['year'] / 100);
        }
        $text = strtr((string) $lifeDates, self::DIGITS);
        if (trim($text) === '' || preg_match('/[-–]/u', $text)) {
            return null;
        }
        $range = \App\Support\CopyDateRange::parse(preg_replace('/(?<![\p{L}\d])ق\s*(\d{1,2})(?!\d)/u', 'قرن $1', $text));

        return $range['to'] !== null && $range['to'] % 100 === 0 && $range['from'] === $range['to'] - 99 ? intdiv($range['to'], 100) : null;
    }

    /**
     * A Hijri year in the life dates that is no year of death (step 14.225): a lone year with no dash («1360 قمری»,
     * «1150؟ قمری», «1295»), which the catalogue writes for a year the person was alive in, most often the birth year
     * of someone living; and the year before a dash that nothing follows («1357 - قمری», «1254 ق-»), a birth year.
     * Null for any other text, and for dates of another calendar (otherCalendarLife).
     *
     * @return array{year: int, birth: bool}|null
     */
    public static function lifeYear(?string $lifeDates): ?array
    {
        if (self::lifeCalendar($lifeDates) !== null) {
            return null;
        }
        $text = strtr((string) $lifeDates, self::DIGITS);
        if (! preg_match('/^\s*(\d{3,4})\s*؟?\s*(?:ق|قمری)?\s*؟?\s*(?:([-–])\s*(?:ق|قمری)?\s*)?$/u', $text, $m)) {
            return null;
        }

        return ['year' => (int) $m[1], 'birth' => isset($m[2])];
    }

    /** Whether the death year is a number the life dates give for something else: isCenturyMiddle, or lifeYear's year. */
    public static function isNoDeathYear(?string $lifeDates, int $deathYear): bool
    {
        return self::isCenturyMiddle($lifeDates, $deathYear) || (self::lifeYear($lifeDates)['year'] ?? null) === $deathYear;
    }

    /**
     * Whether a death year is only the middle of the century the life dates name («ق 13 قمری» with 1250, «ق 14 شمسی»
     * with 1350): the number an import makes to sort by, which is no year of death.
     */
    public static function isCenturyMiddle(?string $lifeDates, int $deathYear): bool
    {
        if ($deathYear % 100 !== 50) {
            return false;
        }
        // the century of the life, or after a dash that of the death («-قرن 11ق» with 1050)
        $parts = preg_split('/\s*[-–]\s*/u', strtr((string) $lifeDates, self::DIGITS));

        return preg_match('/' . self::CENTURY . '\s*(\d{1,2})(?!\d)/u', end($parts), $m) === 1 && (int) $m[1] * 100 - 50 === $deathYear;
    }

    /** «قرن 13», «ق 13», and the «14» of «1297ق 14 شمسی». */
    private const CENTURY = '(?:قرن|سده|(?<![\p{L}\d])ق|(?<=\dق)\s)';

    /**
     * The first century of a life that lies in more than one (step 14.247), beside century_hijri, its last: the
     * century of the birth year (970 with century 11 gives 10), else the one a reviewer set ($current) for a person
     * of no birth year. Null when the life lies in one century or the century is not known, and for a birth year
     * after the person's century or more than two centuries before it, which is an error in one of the two.
     * $set: the caller wrote $current itself, so it stands against the birth year.
     */
    public static function centuryFrom(?int $birthYear, ?int $century, ?int $current, bool $set = false): ?int
    {
        if (! $century) {
            return null;
        }
        if ($birthYear && ! $set) {
            $current = (int) ceil($birthYear / 100);
            $current = $century - $current <= 2 ? $current : null;
        }

        return $current && $current >= 1 && $current < $century ? $current : null;
    }

    /** The people who lived in a century, by any century of the life: the century filter of the people lists. */
    public static function whereInCentury($query, int $century)
    {
        return $query->where(fn ($q) => $q->where('people.century_hijri', $century)
            ->orWhere(fn ($q) => $q->where('people.century_from', '<=', $century)->where('people.century_hijri', '>', $century)));
    }

    /**
     * The Hijri centuries of the life, in order: from century_from to century_hijri, or the one century. Empty when
     * no century is known.
     *
     * @return array<int, int>
     */
    public function lifeCenturies(): array
    {
        if (! $this->century_hijri) {
            return [];
        }
        $from = self::centuryFrom(null, (int) $this->century_hijri, $this->century_from) ?? (int) $this->century_hijri;

        return range($from, (int) $this->century_hijri);
    }

    /** «سدۀ ۱۰ ق», «سده‌های ۹ و ۱۰ ق», «سده‌های ۹ تا ۱۱ ق»; null when no century is known. */
    public function getCenturiesTextAttribute(): ?string
    {
        return $this->centuriesText();
    }

    /**
     * The same with the list's own word for one century («قرن», null for «سدۀ») and ending (null for « ق», «» for none).
     * A word the caller gives is the caller's to translate.
     */
    public function centuriesText(?string $one = null, ?string $suffix = null): ?string
    {
        $c = array_map(fn ($n) => \App\Support\Num::digits($n), $this->lifeCenturies());
        $hijri = $suffix === null;
        $text = match (count($c)) {
            0 => null,
            1 => $one === null
                ? __($hijri ? 'سدۀ :n ق' : 'سدۀ :n', ['n' => $c[0]])
                : "{$one} {$c[0]}" . ($suffix ?? ' ق'),
            2 => __($hijri ? 'سده‌های :a و :b ق' : 'سده‌های :a و :b', ['a' => $c[0], 'b' => $c[1]]),
            default => __($hijri ? 'سده‌های :a تا :b ق' : 'سده‌های :a تا :b', ['a' => $c[0], 'b' => end($c)]),
        };

        // a suffix other than none or the default is the caller's own and goes after the plain sentence
        return $text !== null && ! $hijri && $suffix !== '' && ($one === null || count($c) > 1) ? $text . $suffix : $text;
    }

    /** The year the lists order and filter a person by: the death year, else the middle of the person's century. */
    public const ERA_YEAR_SQL = 'COALESCE(people.death_year_hijri, people.century_hijri * 100 - 50)';

    public function eraYear(): ?int
    {
        return match (true) {
            (bool) $this->death_year_hijri => (int) $this->death_year_hijri,
            (bool) $this->century_hijri => (int) $this->century_hijri * 100 - 50,
            default => null,
        };
    }

    /**
     * The death range columns (CopyDateRange) of the catalogue's life dates: the death is what follows the dash
     * («1040 - 1124 ؟ قمری» is 1124 with «؟», «730؟ - 834» a certain 834) and «ق13» is «قرن 13». With no dash a century
     * is the one the person lived in and gives no range (lifeCentury, step 14.213), nor does the middle of that
     * century as a death year. Solar and Gregorian dates give the Hijri years they span (otherCalendarLife, step
     * 14.214); dates before Christ give none. After a dash, one or two digits are a year of the first century («- 40 قمری»), or the
     * century when they are less than the birth year («1297-14 ق»). A number of 15 or less is the century as well
     * («- 13 ؟ قمری», «13ق - 13 قمری» are 1201-1300; step 14.173): the catalogue writes both the same way, and nearly
     * all of its people lived after year 15. It is the year only when the person's death year says so («- 11 قمری» of
     * a person whose death_year_hijri is 11). A death given as a span starts no earlier than the year before the dash
     * when that year lies in it: «1107ق- 12 قمری», alive in 1107 and dead in the 12th century, is 1107-1200 (step
     * 14.179). Without a range from the text, a death year is a range of its own.
     */
    public static function deathColumns(?string $lifeDates, ?int $deathYear): array
    {
        // death_kind is not among them: deathKind() gives it, so that the commands that compare these four stay as they are
        $range = ['from' => null, 'to' => null, 'certainty' => null, 'hedge' => null];
        $text = strtr((string) $lifeDates, self::DIGITS);
        $other = self::otherCalendarLife($lifeDates);
        if ($deathYear && self::isNoDeathYear($lifeDates, $deathYear)) {
            $deathYear = null;
        }
        if ($other !== null) {
            if ($other['death']) {
                $range = ['from' => $other['death'][0], 'to' => $other['death'][1], 'certainty' => \App\Support\PersonNameMatcher::certainty($other['hedge']), 'hedge' => $other['hedge']];
            }
        } elseif (self::lifeCentury($lifeDates) !== null || self::lifeYear($lifeDates) !== null) {
            // the century of the life, a year of it or the birth year: nothing is said of the death
        } elseif (trim($text) !== '') {
            $parts = preg_split('/\s*[-–]\s*/u', $text);
            $death = preg_replace('/(?<![\p{L}\d])ق\s*(\d{1,2})(?!\d)/u', 'قرن $1', end($parts));
            if (count($parts) > 1 && preg_match('/^\s*(\d{1,2})\s*(؟)?\s*(?:ق|قمری)?\s*(؟)?\s*$/u', $death, $m) && (int) $m[1] > 0) {
                $hedge = ($m[2] ?? '') . ($m[3] ?? '') !== '' ? '؟' : null;
                $birth = preg_match('/(?<!\d)(\d{1,4})(?!\d)/u', $parts[0], $b) ? (int) $b[1] : null;
                $century = ($birth !== null && (int) $m[1] < $birth) || ((int) $m[1] <= self::LAST_CENTURY && (int) $m[1] !== $deathYear);
                $range = $century
                    ? \App\Support\CopyDateRange::parse("قرن {$m[1]}" . ($hedge ? ' ؟' : ''))
                    : ['from' => (int) $m[1], 'to' => (int) $m[1], 'certainty' => \App\Support\PersonNameMatcher::certainty($hedge), 'hedge' => $hedge];
            } else {
                $range = \App\Support\CopyDateRange::parse($death);
            }
            $first = self::yearBeforeDash($lifeDates);
            if ($first !== null && $range['from'] !== null && $range['to'] !== null && $range['from'] < $first && $first <= $range['to']) {
                $range['from'] = $first;
            }
        }
        if ($range['from'] === null && $range['to'] === null && $deathYear) {
            $range = ['from' => $deathYear, 'to' => $deathYear, 'certainty' => null, 'hedge' => null];
        }

        return ['death_from' => $range['from'], 'death_to' => $range['to'], 'death_certainty' => $range['certainty'],
            'death_hedge_raw' => $range['hedge'] ? mb_substr($range['hedge'], 0, 60) : null];
    }

    /**
     * The kind column that goes with death columns (DateSpan, step 14.188): a death is one event, so a range of it is
     * always the years it may lie in.
     *
     * @return array{death_kind: ?string}
     */
    public static function deathKind(array $columns): array
    {
        return ['death_kind' => ($columns['death_from'] ?? null) !== ($columns['death_to'] ?? null) ? \App\Support\DateSpan::BETWEEN : null];
    }

    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            // The Arabic of the other names, Persian name => Arabic name (step 14.642)
            'aliases_ar' => 'array',
            // ...and those of them whose Arabic a person wrote or approved: no draft replaces it (step 14.658)
            'aliases_ar_manual' => 'array',
            // name => transliteration, for the other names that have one (step 14.299)
            'alias_transliterations' => 'array',
            // Misspelt forms (backlog item 90): searchable, not listed among the other names
            'wrong_names' => 'array',
            // The ids in the world's authority files, {"viaf": "57523601"} (step 14.522, backlog item 184)
            'authority_ids' => 'array',
            'birth_year_hijri' => 'integer',
            'death_year_hijri' => 'integer',
            'century_hijri' => 'integer',
            'century_from' => 'integer',
            'death_year_gregorian' => 'integer',
            'death_from' => 'integer',
            'death_to' => 'integer',
            'is_author' => 'boolean',
            'is_scribe' => 'boolean',
            'is_translator' => 'boolean',
            'is_donor' => 'boolean',
            'works_count' => 'integer',
            'manuscripts_count' => 'integer',
            'scribed_from' => 'integer',
            'scribed_to' => 'integer',
            'scribed_gap' => 'integer',
        ];
    }

    /**
     * Life dates for display next to the name, in Persian digits: «۸۱۷–۸۹۸ ق», «د. ۸۹۸ ق»
     * or «سدۀ ۱۰ ق», «سده‌های ۹ و ۱۰ ق» for a life in two centuries (step 14.247). Null when nothing is known.
     */
    public function getLifeSpanAttribute(): ?string
    {
        $birth = $this->birth_year_hijri;
        // a death the catalogue gave with doubt («- 1050؟») keeps its «؟» (backlog item 18, step 14.766)
        $death = $this->death_year_hijri ? $this->death_year_hijri . ($this->death_certainty === \App\Support\Certainty::DOUBTFUL && (int) $this->death_from === (int) $this->death_year_hijri ? '؟' : '') : null;

        $text = match (true) {
            $birth && $death => __(':birth–:death ق', ['birth' => \App\Support\Num::digits($birth), 'death' => \App\Support\Num::digits($death)]),
            (bool) $death => __('د. :death ق', ['death' => \App\Support\Num::digits($death)]),
            (bool) $birth => __('ز. :birth ق', ['birth' => \App\Support\Num::digits($birth)]),
            default => $this->centuriesText(),
        };

        return $text ?: null;
    }

    public function getPersianSlugAttribute(): string
    {
        $slug = \Illuminate\Support\Str::slug($this->name, '-', null);
        if (mb_strlen($slug) > 75) {
            $slug = mb_substr($slug, 0, 75);
            $lastHyphen = mb_strrpos($slug, '-');
            if ($lastHyphen > 30) {
                $slug = mb_substr($slug, 0, $lastHyphen);
            }
        }
        return $slug ?: 'person';
    }

    public function getRouteKey(): string
    {
        $slug = $this->persian_slug;
        return $slug ? "{$this->id}-{$slug}" : (string) $this->id;
    }

    public const NAME_RULE = 'rule';
    public const NAME_MODEL = 'model';
    public const NAME_MANUAL = 'manual';

    /**
     * The name in the page's language (step 14.642, backlog item 138): on an Arabic page the Arabic name, where the
     * person has one. Only for what is shown: addresses, comparisons, index fields and stored text keep `name`.
     */
    public function tr(string $field, ?string $locale = null): ?string
    {
        $locale ??= app()->getLocale();

        return $field === 'name' && $locale === 'ar' && filled($this->name_ar) ? $this->name_ar : $this->getAttribute($field);
    }

    /** The language of what tr() gives, for `lang` on a page of another language (App\Support\DataLang). */
    public function trLanguage(string $field, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        return $field === 'name' && $locale === 'ar' && filled($this->name_ar) ? 'ar' : config('locales.default');
    }

    /** One of the other names in the page's language. */
    public function trAlias(string $alias, ?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'ar' ? (string) (((array) $this->aliases_ar)[$alias] ?? $alias) : $alias;
    }

    /**
     * The Arabic draft follows the Persian name: a renamed person gets the rules' draft of the new name, unless a
     * person wrote the Arabic one, and the Arabic of a name that is no longer among the other names goes.
     */
    /** Set by a reviewer who chose to change the Persian name alone (LocalForms, step 14.658): the Arabic one stays. */
    public bool $keepsArabicName = false;

    public function followArabicName(): void
    {
        if ($this->isDirty('name') && ! $this->keepsArabicName && ! $this->isDirty('name_ar') && $this->name_ar_source !== self::NAME_MANUAL) {
            $draft = \App\Support\ArabicNames\Rules::draft((string) $this->name);
            $this->name_ar = $draft['name'] ?? null;
            $this->name_ar_source = $draft ? self::NAME_RULE : null;
        }
        if ($this->aliases_ar && $this->isDirty('aliases')) {
            $this->aliases_ar = array_intersect_key((array) $this->aliases_ar, array_flip((array) ($this->aliases ?? []))) ?: null;
        }
        if ($this->aliases_ar_manual && ($this->isDirty('aliases') || $this->isDirty('aliases_ar'))) {
            $this->aliases_ar_manual = array_values(array_intersect((array) $this->aliases_ar_manual, array_keys((array) ($this->aliases_ar ?? [])))) ?: null;
        }
    }

    public function searchableAs(): string
    {
        return 'people_index';
    }

    /**
     * The other names with their transliterations (step 14.299).
     *
     * @return list<array{name: string, transliteration: ?string}>
     */
    public function aliasItems(): array
    {
        $map = (array) ($this->alias_transliterations ?? []);

        return array_map(fn ($name) => ['name' => (string) $name, 'transliteration' => $map[$name] ?? null], array_values((array) ($this->aliases ?? [])));
    }

    /** Other names and misspelt forms: a search by either finds the person (backlog item 90). */
    public function searchAliases(): array
    {
        return array_values(array_merge((array) ($this->aliases ?? []), (array) ($this->wrong_names ?? [])));
    }

    /** What scribeFacts gives for this person, set for a whole batch by makeSearchableUsing */
    public ?array $scribeFacts = null;

    /** One query for the copies of all the scribes of a batch being indexed, not one for each */
    public function makeSearchableUsing(\Illuminate\Support\Collection $models): \Illuminate\Support\Collection
    {
        $facts = self::scribeFacts($models->where('is_scribe', true)->map->getKey()->all());
        $lives = self::lifePlaces($models->map->getKey()->all());
        foreach ($models as $person) {
            $person->scribeFacts = $facts[$person->id] ?? self::NO_COPIES;
            $person->lifePlaces = $lives[$person->id] ?? self::NO_LIFE_PLACES;
        }

        return $models;
    }

    private const NO_COPIES = ['from' => null, 'to' => null, 'gap' => null, 'centuries' => [], 'cities' => []];

    /** What lifePlaces gives for this person, set for a whole batch by makeSearchableUsing */
    public ?array $lifePlaces = null;

    private const NO_LIFE_PLACES = ['cities' => [], 'kinds' => [], 'places' => []];

    /**
     * Where each of the people lived, by person id (backlog item 139, step 14.369): the cities of the approved periods
     * of the life, their kinds, and each kind with its city («study:نجف»), which the people's filters «شهر زندگی» and
     * «نوع دوره» match. A person without an approved period is not in the result.
     *
     * @return array<int, array{cities: string[], kinds: string[], places: string[]}>
     */
    public static function lifePlaces(array $ids): array
    {
        $found = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach (\Illuminate\Support\Facades\DB::table('person_periods')->whereIn('person_id', $chunk)->where('status', PersonPeriod::APPROVED)
                ->select('person_id', 'kind', 'city')->distinct()->get() as $row) {
                $found[$row->person_id] ??= self::NO_LIFE_PLACES;
                $found[$row->person_id]['kinds'][$row->kind] = $row->kind;
                if ($row->city !== null) {
                    $found[$row->person_id]['cities'][$row->city] = $row->city;
                    $found[$row->person_id]['places'][] = "{$row->kind}:{$row->city}";
                }
            }
        }

        return array_map(fn ($f) => ['cities' => array_values($f['cities']), 'kinds' => array_values($f['kinds']), 'places' => $f['places']], $found);
    }

    /**
     * When and where each of the people copied (step 14.155), by person id: the first and last year of their dated
     * copies, the centuries a copy of theirs lies wholly in (Manuscript::copyBounds, as the copies' own century
     * filter), and the cities of their copies' places (CopyPlaces). A person without copies is not in the result.
     * «gap» is the years the copies surely lie apart (step 14.430): the latest start less the earliest end among the
     * copies with both bounds, 0 when they may all be of one time.
     *
     * @return array<int, array{from: ?int, to: ?int, gap: ?int, centuries: array<int, int>, cities: array<int, string>}>
     */
    public static function scribeFacts(array $ids): array
    {
        $facts = [];
        $rows = $ids ? \Illuminate\Support\Facades\DB::table('manuscript_people')->join('manuscripts', 'manuscripts.id', '=', 'manuscript_people.manuscript_id')
            ->where('manuscript_people.role', ManuscriptPerson::SCRIBE)->whereIn('manuscript_people.person_id', $ids)
            ->get(['manuscript_people.person_id', 'manuscripts.copy_date_from', 'manuscripts.copy_date_to', 'manuscripts.copy_place']) : [];
        foreach ($rows as $row) {
            $f = $facts[$row->person_id] ?? self::NO_COPIES;
            $from = $row->copy_date_from !== null && $row->copy_date_from >= 1 && $row->copy_date_from <= 1500 ? (int) $row->copy_date_from : null;
            $to = $row->copy_date_to !== null && $row->copy_date_to >= 1 && $row->copy_date_to <= 1500 ? (int) $row->copy_date_to : null;
            if ($from !== null) {
                $f['from'] = min($f['from'] ?? $from, $from);
            }
            if ($to !== null) {
                $f['to'] = max($f['to'] ?? $to, $to);
            }
            if ($from !== null && $to !== null && intdiv($from - 1, 100) === intdiv($to - 1, 100)) {
                $f['centuries'][intdiv($from - 1, 100) + 1] = true;
            }
            if ($from !== null && $to !== null) {
                $f['latest_start'] = max($f['latest_start'] ?? $from, $from);
                $f['earliest_end'] = min($f['earliest_end'] ?? $to, $to);
            }
            if ($city = \App\Support\CopyPlaces::cityOf($row->copy_place)) {
                $f['cities'][$city] = true;
            }
            $facts[$row->person_id] = $f;
        }

        return array_map(function ($f) {
            ksort($f['centuries']);
            $gap = isset($f['latest_start']) ? max(0, $f['latest_start'] - $f['earliest_end']) : null;
            unset($f['latest_start'], $f['earliest_end']);

            return ['centuries' => array_keys($f['centuries']), 'cities' => array_keys($f['cities']), 'gap' => $gap] + $f;
        }, $facts);
    }

    /**
     * Whether the record likely holds several namesake scribes (backlog item 125): its copies surely lie more than
     * PersonReviewQueue::MIXED_SPAN years apart. The scribes' tab then shows no period, and no place or year of the
     * copies is said of the person.
     */
    public function isMixedScribe(): bool
    {
        return $this->scribed_gap !== null && $this->scribed_gap > \App\Services\PersonReviewQueue::MIXED_SPAN;
    }

    /**
     * When the person copied, beside the name in the scribes' tab: «کتابت ۱۰۸۵ ق» for one year, else the centuries
     * («کتابت سدۀ ۱۱ ق», «کتابت سده‌های ۱۱ تا ۱۲ ق»), since a copy dated by its century alone gives no year.
     */
    public function getScribedSpanAttribute(): ?string
    {
        $from = $this->scribed_from ?? $this->scribed_to;
        $to = $this->scribed_to ?? $this->scribed_from;
        if (! $from) {
            return null;
        }
        [$first, $last] = [intdiv($from - 1, 100) + 1, intdiv($to - 1, 100) + 1];
        $text = match (true) {
            $from === $to => __('کتابت :year ق', ['year' => \App\Support\Num::digits($from)]),
            $first === $last => __('کتابت سدۀ :n ق', ['n' => \App\Support\Num::digits($first)]),
            default => __('کتابت سده‌های :a تا :b ق', ['a' => \App\Support\Num::digits($first), 'b' => \App\Support\Num::digits($last)]),
        };

        return $text;
    }

    /**
     * The year the person was last seen alive (EstimateText::aliveYear), null with a death year. An import reads it
     * with the people (makeAllSearchableUsing), a single person by a query of its own.
     */
    public function aliveYear(): ?int
    {
        if ($this->death_year_hijri) {
            return null;
        }
        if (! array_key_exists('alive_year', $this->attributes)) {
            $this->attributes['alive_year'] = \App\Support\DateEstimates\EstimateText::aliveYear((int) $this->id);
            // not a column of the table: kept out of what a save would write
            $this->syncOriginalAttributes(['alive_year']);
        }

        return $this->attributes['alive_year'] === null ? null : (int) $this->attributes['alive_year'];
    }

    public function makeAllSearchableUsing($query)
    {
        return $query->select('people.*')->selectRaw(\App\Support\DateEstimates\EstimateText::ALIVE_YEAR_SQL . ' AS alive_year');
    }

    public function toSearchableArray(): array
    {
        $aliases = $this->searchAliases();
        $copies = $this->scribeFacts ?? ($this->is_scribe ? self::scribeFacts([$this->id])[$this->id] ?? self::NO_COPIES : self::NO_COPIES);
        $lives = $this->lifePlaces ?? self::lifePlaces([$this->id])[$this->id] ?? self::NO_LIFE_PLACES;
        $normalizedWithAliases = trim($this->normalized_name . ' ' . implode(' ', $aliases));

        return [
            'id' => (int) $this->id,
            'name' => \App\Helpers\TextNormalizer::expandVariants($this->name),
            'normalized_name' => \App\Helpers\TextNormalizer::expandVariants($normalizedWithAliases),
            'aliases' => array_map(fn($a) => \App\Helpers\TextNormalizer::expandVariants($a), $aliases),
            // The Arabic name and the Arabic of the other names, so a search in Arabic spelling finds the person:
            // «العلامة المجلسي» (step 14.642). The Persian fields above stay as they are.
            'name_ar' => array_values(array_filter(array_map(fn ($a) => \App\Helpers\TextNormalizer::expandVariants($a), [(string) $this->name_ar, ...array_values((array) ($this->aliases_ar ?? []))]))) ?: null,
            'slug' => $this->slug,
            // with the transliterations of the other names, so a search in Latin letters finds the person by them too (step 14.299)
            'transliteration' => trim($this->transliteration . ' ' . implode(' ', (array) ($this->alias_transliterations ?? []))) ?: null,
            'death_year_hijri' => $this->death_year_hijri ? (int) $this->death_year_hijri : null,
            'century_hijri' => $this->century_hijri ? (int) $this->century_hijri : null,
            // Every century of the life, which the century filter matches (step 14.247); century_hijri stays for the order
            'life_centuries' => $this->lifeCenturies(),
            // The century a person of no known century was last seen alive in, for readers who ask for estimates
            // too, and the year the order by death falls back on (step 14.198)
            'alive_century' => ! $this->century_hijri && ($alive = $this->aliveYear()) ? intdiv($alive - 1, 100) + 1 : null,
            'death_sort_year' => $this->death_year_hijri ? (int) $this->death_year_hijri : ($this->aliveYear() ?? $this->eraYear()),
            // The year the plain order by death uses: the death year, else the middle of the person's century (step 14.213)
            'era_year' => $this->eraYear(),
            'death_year_gregorian' => $this->death_year_gregorian ? (int) $this->death_year_gregorian : null,
            'is_author' => (bool) $this->is_author,
            'is_scribe' => (bool) $this->is_scribe,
            'is_translator' => (bool) $this->is_translator,
            'is_donor' => (bool) $this->is_donor,
            'works_count' => (int) $this->works_count,
            'manuscripts_count' => (int) $this->manuscripts_count,
            // The scribes' tab (step 14.155): when and where the person copied
            'scribed_from' => $copies['from'],
            'scribed_to' => $copies['to'],
            'copy_centuries' => $copies['centuries'],
            'copy_cities' => $copies['cities'],
            // The approved periods of the life (step 14.369): where, of what kind, and the two together
            'life_cities' => $lives['cities'],
            'life_kinds' => $lives['kinds'],
            'life_places' => $lives['places'],
        ];
    }

    /**
     * Works this person authored, alone or with others.
     */
    public function authoredWorks(): BelongsToMany
    {
        return $this->belongsToMany(Work::class, 'work_people')->withPivotValue('role', WorkPerson::AUTHOR)->withPivot(['position', 'note', 'certainty', 'hedge_raw']);
    }

    public function works(): BelongsToMany
    {
        return $this->authoredWorks();
    }

    /** The periods of the person's life a reviewer entered, in the order of their years (item 139, step 14.218). */
    public function periods(): HasMany
    {
        return $this->hasMany(PersonPeriod::class)->where('status', PersonPeriod::APPROVED)->orderByRaw('COALESCE(period_from, period_to)')->orderBy('id');
    }

    /** The periods read from the biographies in the sources that wait for a reviewer (step 14.220). */
    public function proposedPeriods(): HasMany
    {
        return $this->hasMany(PersonPeriod::class)->where('status', PersonPeriod::PROPOSED)->orderBy('id');
    }

    /**
     * Manuscripts this person copied, alone or with others.
     */
    public function scribedManuscripts(): BelongsToMany
    {
        return $this->belongsToMany(Manuscript::class, 'manuscript_people')->withPivotValue('role', ManuscriptPerson::SCRIBE)->withPivot(['position', 'note', 'certainty', 'hedge_raw']);
    }

    /**
     * Works where this person is the primary author (works.author_id).
     */
    public function primaryWorks(): HasMany
    {
        return $this->hasMany(Work::class, 'author_id');
    }

    /** Manuscripts this person is connected with in another role (owner, endower…). */
    public function manuscriptRoles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ManuscriptPerson::class)->where('role', '!=', ManuscriptPerson::SCRIBE);
    }

    /** Works this person is connected with in a role other than author (translator, dedicatee…). */
    public function workRoles(): HasMany
    {
        return $this->hasMany(WorkPerson::class)->where('role', '!=', WorkPerson::AUTHOR);
    }

    /**
     * Recompute works_count, manuscripts_count and the author and scribe flags from the person's rows of work_people
     * and manuscript_people. The flags are exactly «has a work» and «has a copy» (step 14.153): the search tabs of
     * authors and of scribes are divided by them, so a person whose last work is taken away stops being an author.
     * The rows' own hooks (RecountsPerson, SyncsPrimaryContributor) call this; what a bulk query changes is mended
     * each night by fahares:sync-person-roles.
     */
    public function recountContributions(): void
    {
        $works = $this->authoredWorks()->count();
        $manuscripts = $this->scribedManuscripts()->count();
        $copies = $manuscripts ? self::scribeFacts([$this->id])[$this->id] ?? self::NO_COPIES : self::NO_COPIES;
        $this->scribeFacts = $copies;

        $this->update([
            'works_count' => $works,
            'manuscripts_count' => $manuscripts,
            'is_author' => $works > 0,
            'is_scribe' => $manuscripts > 0,
            'scribed_from' => $copies['from'],
            'scribed_to' => $copies['to'],
            'scribed_gap' => $copies['gap'],
        ]);
    }

    /**
     * After the date or the place of copies changed: their scribes' years, and their index documents, which hold
     * the centuries and cities too (a change of the place alone changes no column of the person).
     */
    public static function refreshScribesOf(array $manuscriptIds): void
    {
        $ids = $manuscriptIds ? \Illuminate\Support\Facades\DB::table('manuscript_people')->where('role', ManuscriptPerson::SCRIBE)
            ->whereIn('manuscript_id', $manuscriptIds)->whereNotNull('person_id')->distinct()->pluck('person_id')->all() : [];
        if ($ids) {
            static::withoutSyncingToSearch(fn () => static::recountMany($ids));
            static::whereIn('id', $ids)->get()->searchable();
        }
    }

    /** The people whose stored counts, flags or years of copying are not what their rows give (fahares:sync-person-roles) */
    public static function roleDrift(): \Illuminate\Support\Collection
    {
        $bound = fn (string $fn, string $column) => "{$fn}(CASE WHEN manuscripts.{$column} BETWEEN 1 AND 1500 THEN manuscripts.{$column} END)";
        // the bound of a copy whose start and end are both kept, as scribeFacts' gap
        $both = fn (string $fn, string $column) => "{$fn}(CASE WHEN manuscripts.copy_date_from BETWEEN 1 AND 1500 AND manuscripts.copy_date_to BETWEEN 1 AND 1500 THEN manuscripts.{$column} END)";
        $years = \Illuminate\Support\Facades\DB::table('manuscript_people')->join('manuscripts', 'manuscripts.id', '=', 'manuscript_people.manuscript_id')
            ->where('manuscript_people.role', ManuscriptPerson::SCRIBE)->whereNotNull('manuscript_people.person_id')->groupBy('manuscript_people.person_id')
            ->selectRaw("manuscript_people.person_id, {$bound('MIN', 'copy_date_from')} AS f, {$bound('MAX', 'copy_date_to')} AS t,
                GREATEST({$both('MAX', 'copy_date_from')} - {$both('MIN', 'copy_date_to')}, 0) AS g");
        $count = fn (string $table, string $role) => \Illuminate\Support\Facades\DB::table($table)->where('role', $role)->whereNotNull('person_id')
            ->groupBy('person_id')->selectRaw('person_id, COUNT(*) AS n');

        return \Illuminate\Support\Facades\DB::table('people')
            ->leftJoinSub($count('work_people', WorkPerson::AUTHOR), 'w', 'w.person_id', '=', 'people.id')
            ->leftJoinSub($count('manuscript_people', ManuscriptPerson::SCRIBE), 'm', 'm.person_id', '=', 'people.id')
            ->leftJoinSub($years, 'y', 'y.person_id', '=', 'people.id')
            ->whereRaw('(people.works_count <> COALESCE(w.n, 0) OR people.manuscripts_count <> COALESCE(m.n, 0)
                OR people.is_author <> (COALESCE(w.n, 0) > 0) OR people.is_scribe <> (COALESCE(m.n, 0) > 0)
                OR NOT (people.scribed_from <=> y.f) OR NOT (people.scribed_to <=> y.t) OR NOT (people.scribed_gap <=> y.g))')
            ->orderBy('people.id')
            ->selectRaw('people.id, people.name, people.works_count, people.manuscripts_count, people.is_author, people.is_scribe,
                COALESCE(w.n, 0) AS works, COALESCE(m.n, 0) AS manuscripts,
                (NOT (people.scribed_from <=> y.f) OR NOT (people.scribed_to <=> y.t) OR NOT (people.scribed_gap <=> y.g)) AS years_differ')
            ->get();
    }

    /** recountContributions for each of the people that exist; nulls and repeats are skipped */
    public static function recountMany(iterable $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', [...$ids]))));
        foreach ($ids ? static::whereIn('id', $ids)->get() : [] as $person) {
            $person->recountContributions();
        }
    }
}
