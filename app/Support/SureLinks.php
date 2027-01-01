<?php

namespace App\Support;

use App\Models\Manuscript;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\Work;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The machine matches awaiting review whose own data confirms them (step 14.841): each rule asks for facts the match
 * was not made on, or for several that agree, and nothing that contradicts it. Hand-read samples of 80 to 95 matches
 * of each queue held no wrong one, so sources:verify-sure-links verifies them in bulk; the rest wait for a reviewer.
 *
 * The second round (step 14.844) adds what the first left out for its form alone: titles spelt otherwise, of one word
 * or cut short (closeTitle), lives whose year of death is a few years off or in words (nearLife, workLife), and copies
 * found by number alone that several facts confirm (confirmedCopy).
 */
class SureLinks
{
    /** queue => what it verifies */
    public const QUEUES = ['copies' => Manuscript::class, 'works' => Work::class, 'lives' => Person::class];

    /** The catalogues whose copy matches were sampled (Sepahsalar and Masjid-e Aʿzam, and those of HEADED_SOURCES). */
    private const COPY_SOURCES = ['sepahsalar-motahhari', 'masjid-azam-ostadi', ...self::HEADED_SOURCES];

    /** Of these, the ones whose matches keep the printed entry with its heading, which must be the copy's work (Turathuna, step 14.961). */
    private const HEADED_SOURCES = ['catalogue-cddd31891851'];

    /** Words that make a book on another book. */
    private const UPON = ['شرح', 'حاشیه', 'حواشی', 'تعلیقه', 'تعلیقات', 'ترجمه', 'مختصر', 'منتخب', 'تلخیص', 'نظم', 'رد', 'تکمله'];

    /** The work methods trusted on the title and the author's name alone, with no year of death in the entry. */
    private const TITLE_METHODS = ['title_author', 'title_author_line', 'cited_number', 'edition_address', 'near_title_author'];

    /** The work methods whose close titles were sampled. */
    private const CLOSE_METHODS = ['title_author', 'title_author_line', 'near_title_author'];

    /** Words that make another book of a title (its commentary, translation, abridgement …) or another version of it. */
    private const DERIVED = ['شرح', 'شرحی', 'حاشیه', 'حواشی', 'ترجمه', 'مختصر', 'منتخب', 'تلخیص', 'خلاصه', 'تتمه', 'ذیل', 'نظم', 'منظومه', 'ارجوزه',
        'تعلیقه', 'تعلیقات', 'تفسیر', 'رد', 'جواب', 'انتخاب', 'گزیده', 'فهرس', 'فهرست', 'تکمله', 'مستدرک', 'اختصار', 'تهذیب', 'تحریر', 'مقدمه', 'خطبه',
        'دیباچه', 'دیوان', 'کلیات', 'تضمین', 'اول', 'دوم', 'سوم', 'ثانی', 'ثالث', 'صغیر', 'کبیر', 'وسیط', 'اوسط', 'صغری', 'کبری', 'اکبر', 'اصغر',
        'صغیره', 'کبیره', 'قدیم', 'جدید', 'قدیمه', 'جدیده'];

    /** Words that make no title of their own. */
    private const PLAIN = ['کتاب', 'رساله', 'دیوان', 'شرح', 'حاشیه', 'تفسیر', 'قران', 'اجازه', 'جنگ', 'مجموعه', 'اشعار', 'فقه', 'اصول', 'منطق'];

    /** Parts of names too common to tell an author by. */
    private const COMMON = ['بن', 'ابن', 'محمد', 'علی', 'حسین', 'حسن', 'احمد', 'ابی', 'ابو', 'عبد', 'الله', 'عبدالله', 'ملا', 'سید',
        'میرزا', 'شیخ', 'محمود', 'ابراهیم', 'الدین', 'دین', 'حسینی', 'قرن', 'ق'];

    /** @return array<int, int> ids of the entries of the queue that are sure */
    public static function ids(string $queue): array
    {
        $ids = [];
        $rows = self::{$queue . 'Query'}()
            ->where('e.origin', SourceEntry::ORIGIN_MATCH)->where('e.status', SourceEntry::STATUS_UNVERIFIED)
            ->where('e.citable_type', self::QUEUES[$queue]);
        $test = 'sure' . ucfirst($queue);
        $rows->chunkById(1000, function ($chunk) use (&$ids, $test, $queue) {
            foreach ($chunk as $row) {
                if (self::$test($row) || ($queue === 'lives' && self::livesByWork($row))) {
                    $ids[] = (int) $row->id;
                }
            }
        }, 'e.id', 'id');

        return $queue === 'copies' ? $ids : self::withoutShared($ids, self::QUEUES[$queue]);
    }

    private static function copiesQuery(): Builder
    {
        return DB::table('source_entries as e')->join('manuscripts as m', 'm.id', '=', 'e.citable_id')
            ->join('sources as s', 's.id', '=', 'e.source_id')->whereIn('s.code', self::COPY_SOURCES)
            ->leftJoin('works as w', 'w.id', '=', 'm.work_id')->leftJoin('people as p', 'p.id', '=', 'w.author_id')
            ->whereIn('e.match_method', ['shelfmark_title', 'shelfmark_single_page', 'shelfmark_only', 'ambiguous'])
            ->select('e.id', 'e.match_method', 'm.shelfmark', 'm.scribe_name', 'm.copy_date_hijri_year as year', 'm.folios')
            ->addSelect('w.primary_title')->selectRaw('COALESCE(p.name, w.author_name) as author')
            ->selectRaw('LEFT(e.copy_text, 900) as copy_text')
            ->selectRaw('IF(s.code IN (' . implode(',', array_fill(0, count(self::HEADED_SOURCES), '?')) . '), LEFT(e.entry_text, 1500), NULL) as heading', self::HEADED_SOURCES)
            ->selectRaw('EXISTS (SELECT 1 FROM source_entries o WHERE o.citable_type = e.citable_type AND o.citable_id = e.citable_id AND o.source_id = e.source_id'
                . ' AND o.id != e.id AND o.origin = e.origin AND o.status != ?) as rival', [SourceEntry::STATUS_REJECTED]);
    }

    private static function worksQuery(): Builder
    {
        return DB::table('source_entries as e')->join('works as w', 'w.id', '=', 'e.citable_id')
            ->leftJoin('people as p', 'p.id', '=', 'w.author_id')->join('source_items as i', 'i.id', '=', 'e.source_item_id')
            ->where('e.role', SourceEntry::ROLE_ENTRY)->where('e.match_method', '!=', 'ambiguous')
            ->select('e.id', 'e.match_method', 'w.primary_title', 'w.author_name', 'p.name as person', 'p.death_year_hijri as death',
                'i.title', 'i.author_text', 'i.author_death_year')
            ->selectRaw('LEFT(i.text, 900) as text');
    }

    private static function livesQuery(): Builder
    {
        return DB::table('source_entries as e')->join('people as p', 'p.id', '=', 'e.citable_id')
            ->join('source_items as i', 'i.id', '=', 'e.source_item_id')
            ->select('e.id', 'e.match_method', 'e.citable_id', 'e.source_item_id', 'p.name', 'p.birth_year_hijri as birth', 'p.death_year_hijri as death', 'i.title', 'i.author_death_year')
            ->selectRaw('LEFT(i.text, 1500) as text');
    }

    /**
     * The copy's line in the catalogue has its number, and no year that contradicts its date. A match by number and
     * title needs no more; one whose title differs needs its year, folios or scribe there too, and only a copy with a
     * number of its own: the line of a collection speaks of all its parts. Two facts are enough for any match, a part of
     * a collection too, and one for such a part found on the only page of its number, if no other line claims the copy.
     * Where the printed heading is kept, it must be the copy's work too (sameWork).
     */
    public static function sureCopies(object $row): bool
    {
        $text = self::normalize($row->copy_text);
        $numbers = self::numbers($text);
        $first = preg_split('/[\/ ]/u', self::normalize($row->shelfmark))[0];
        if ($first === '' || ! in_array($first, $numbers, true)) {
            return false;
        }
        $facts = 0;
        if ($row->year) {
            $years = array_filter($numbers, fn ($n) => preg_match('/^(9|1[0-3])\d\d$/', $n));
            if (in_array((string) $row->year, $numbers, true)) {
                $facts++;
            } elseif ($years && ! array_filter($years, fn ($y) => abs((int) $y - (int) $row->year) <= 1)) {
                return false;
            }
        }
        $facts += (int) ($row->folios > 12 && in_array((string) $row->folios, $numbers, true));
        $scribe = array_filter(self::words($row->scribe_name), fn ($w) => mb_strlen($w) > 3 && ! in_array($w, self::COMMON, true));
        $facts += (int) (bool) array_intersect($scribe, self::words($row->copy_text));
        if (($row->heading ?? null) !== null && ! self::sameWork($row, $facts)) {
            return false;
        }
        if ($row->match_method === 'shelfmark_title') {
            return true;
        }

        $single = $row->match_method === 'shelfmark_single_page';
        if ($single && $facts && ! str_contains((string) $row->shelfmark, '/')) {
            return true;
        }

        return ! ($row->rival ?? false) && $facts >= ($single ? 1 : 2);
    }

    /**
     * The printed entry («(12) title», then its text) is of the copy's work and not of one written on it, which a volume
     * often holds beside it: its title has no more words like «commentary» than the work's. With no fact of the copy
     * itself in the text, the entry must also name the work's author, if he is known (the lines on the copy do not count:
     * they name the authors of what is bound with it).
     */
    private static function sameWork(object $row, int $facts): bool
    {
        $upon = fn (?string $title) => count(array_intersect(self::words($title), self::UPON));
        if ($upon(strtok((string) $row->heading, "\n") ?: '') > $upon($row->primary_title)) {
            return false;
        }
        $name = array_filter(self::words($row->author ?? null), fn ($w) => mb_strlen($w) > 2 && ! in_array($w, self::COMMON, true));

        return $facts || ! $name || array_intersect($name, self::words($row->heading));
    }

    /** The entry's heading is the work's title, of two words or more, and its text names the author, with the year of death or, by a trusted method, two parts of the name. */
    public static function sureWorks(object $row): bool
    {
        $title = self::title($row->primary_title);
        $same = count($title) >= 2 && $title === self::title($row->title);
        if (! $same && ! (in_array($row->match_method, self::CLOSE_METHODS, true) && self::closeTitle((string) $row->primary_title, (string) $row->title))) {
            return false;
        }
        $death = (int) $row->death;
        if ($death && $row->author_death_year && abs($death - (int) $row->author_death_year) > 5) {
            return false;
        }
        $name = array_filter(self::words($row->person ?? $row->author_name), fn ($w) => mb_strlen($w) > 2 && ! in_array($w, self::COMMON, true));
        $words = array_merge(array_slice(self::words($row->text), 0, 70), self::words($row->author_text));
        $hits = count(array_intersect($name, $words));
        if ($hits < 1) {
            return false;
        }
        $years = array_map('intval', self::numbers(mb_substr(self::normalize($row->text), 0, 700)));
        if ($death && (in_array($death, $years, true) || $death === (int) $row->author_death_year)) {
            return true;
        }

        return in_array($row->match_method, self::TITLE_METHODS, true) && $hits >= min(2, count($name));
    }

    /**
     * The two titles are one, spelt otherwise (or spaced otherwise, or of one word), or one is the beginning of the
     * other. A word that makes another book of it (a commentary, a translation) must stand in both or in neither.
     */
    public static function closeTitle(string $a, string $b): bool
    {
        $marks = fn (string $t) => array_values(array_unique(array_intersect(self::DERIVED, self::words($t))));
        if ($marks($a) !== $marks($b)) {
            return false;
        }
        [$a, $b] = array_map(fn ($t) => array_values(array_diff(self::title($t), ['کتاب', 'رساله'])), [$a, $b]);
        if (! $a || ! $b) {
            return false;
        }
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];
        if ($a === $b) {
            return count($a) === 1;
        }
        if (implode('', $a) === implode('', $b)) {
            return true;
        }
        if (count($a) === count($b) && ! array_diff($a, $b) && ! array_diff($b, $a)) {
            return true; // «نهج البلاغة (ترجمه)» and «ترجمۀ نهج البلاغة»
        }
        if (count($short) >= 2 && (! array_diff($short, $long) || ! array_diff($long, $short))) {
            return array_slice($long, 0, count($short)) === $short;
        }

        return self::likeness(implode('', $a), implode('', $b)) >= 0.88;
    }

    /** The share of letters two words have in common, in order (similar_text on letters, not bytes). */
    private static function likeness(string $a, string $b): float
    {
        $codes = [];
        $bytes = function (string $t) use (&$codes) { // one table for both: an arrow function would copy it
            $out = '';
            foreach (mb_str_split($t) as $c) {
                $out .= chr($codes[$c] ??= min(255, count($codes)));
            }

            return $out;
        };
        similar_text($bytes($a), $bytes($b), $percent);

        return $percent / 100;
    }

    /** The life gives the person's year of death, and every part of the name (three or more), or the year of birth and most of the name. */
    public static function sureLives(object $row): bool
    {
        $death = (int) $row->death;
        $years = array_map('intval', self::numbers(self::normalize($row->text)));
        if ($row->author_death_year) {
            if ($death && abs($death - (int) $row->author_death_year) > 5) {
                return false;
            }
            $years[] = (int) $row->author_death_year;
        }
        $name = array_filter(self::words($row->name), fn ($w) => mb_strlen($w) > 2);
        if (! $name || ! $death) {
            return false;
        }
        if (! in_array($death, $years, true)) {
            return self::nearLife($row);
        }
        $share = count(array_intersect($name, self::words($row->title . ' ' . mb_substr((string) $row->text, 0, 500)))) / count($name);

        return ($share > 0.99 && count($name) >= 3) || ($share >= 0.6 && $row->birth && in_array((int) $row->birth, $years, true)) || self::nearLife($row);
    }

    /** The year of death to within three years, as sources differ on it, with the name he is known by and most of the rest. */
    private static function nearLife(object $row): bool
    {
        $years = array_map('intval', self::numbers(self::normalize($row->text)));
        if ($row->author_death_year) {
            $years[] = (int) $row->author_death_year;
        }
        $near = array_filter($years, fn ($y) => $y >= 100 && abs($y - (int) $row->death) <= 3);

        return $near && self::nameShare($row) >= 0.6 && self::hasGivenName($row);
    }

    /**
     * A life with no year to compare: it has the whole name, and names a work the person wrote.
     *
     * @param  iterable<string>  $titles  the titles of the person's works
     */
    public static function workLife(object $row, iterable $titles, string $text): bool
    {
        if ($row->match_method !== 'name_llm' || self::nameShare($row) <= 0.99 || ! self::hasGivenName($row)) {
            return false;
        }
        // a note's number is no year
        if ($row->death && preg_match('/(?<!\d)\d{3,4}(?!\d)/', self::normalize(mb_substr((string) $row->text, 0, 250)))) {
            return false;
        }
        $text = ' ' . implode(' ', self::title($text)) . ' ';
        foreach ($titles as $title) {
            $words = array_slice(array_values(array_diff(self::title($title), ['کتاب', 'رساله'])), 0, 4);
            if (count($words) >= 2 && array_diff($words, self::PLAIN, self::COMMON) && str_contains($text, ' ' . implode(' ', array_slice($words, 0, 3)) . ' ')) {
                return true;
            }
        }

        return false;
    }

    /** The share of the person's name the beginning of the life has; 0 if the name is short or the part he is known by is missing. */
    private static function nameShare(object $row): float
    {
        $long = fn (array $words) => array_filter($words, fn ($w) => mb_strlen($w) > 2);
        $name = $long(self::words($row->name));
        $known = array_diff($long(self::words(explode('،', (string) $row->name)[0])), self::COMMON);
        $begin = implode(' ', self::words($row->title . ' ' . mb_substr((string) $row->text, 0, 1000)));
        if (count($name) < 3 || ! array_filter($known, fn ($w) => str_contains($begin, $w))) {
            return 0;
        }

        return count(array_intersect($name, self::words($row->title . ' ' . mb_substr((string) $row->text, 0, 500)))) / count($name);
    }

    /**
     * Whether the life has the person's own name, the part before the first «بن», however it is spaced: without it the
     * life may be a brother's or a son's («فیومی، احمد بن محمد» and «علي بن محمد الفيومي»).
     */
    private static function hasGivenName(object $row): bool
    {
        $joined = fn (string $s) => str_replace('ال', '', implode('', self::words($s)));
        $rest = explode('،', (string) $row->name, 2)[1] ?? '';
        $given = preg_split('/\s(?:بن|ابن)\s/u', $rest . ' ')[0];
        $text = $joined($row->title . ' ' . mb_substr((string) $row->text, 0, 1000));

        return trim($given) === '' || collect([$given, preg_replace('/^\s*محمد\s+/u', '', $given)])
            ->map($joined)->contains(fn ($g) => $g !== '' && str_contains($text, $g));
    }

    private static function livesByWork(object $row): bool
    {
        if ($row->match_method !== 'name_llm' || self::nameShare($row) <= 0.99 || ! self::hasGivenName($row)) {
            return false;
        }

        return self::workLife($row, DB::table('works')->where('author_id', $row->citable_id)->pluck('primary_title'),
            (string) DB::table('source_items')->where('id', $row->source_item_id)->selectRaw('LEFT(text, 6000) as t')->value('t'));
    }

    /** Leaves out the entries whose printed entry is tied to another record of the same kind too: one of the two may be wrong. */
    private static function withoutShared(array $ids, string $type): array
    {
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $shared = DB::table('source_entries as e')->join('source_entries as o', 'o.source_item_id', '=', 'e.source_item_id')
                ->whereIn('e.id', $chunk)->where('o.citable_type', $type)->whereColumn('o.citable_id', '!=', 'e.citable_id')
                ->where('o.status', '!=', SourceEntry::STATUS_REJECTED)->distinct()->pluck('e.id')->all();
            array_push($out, ...array_values(array_diff($chunk, $shared)));
        }

        return $out;
    }

    private static function normalize(?string $text): string
    {
        $text = strtr((string) $text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ؤ' => 'و', 'ئ' => 'ی', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);

        return trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}_ ]/u', ' ', $text)));
    }

    /** @return array<int, string> the words, without the article «ال» */
    private static function words(?string $text): array
    {
        return array_map(fn ($w) => preg_replace('/^ال/u', '', $w), preg_split('/ /u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** @return array<int, string> a title's words, without the small ones catalogues write differently */
    private static function title(?string $text): array
    {
        return array_values(array_filter(self::words($text), fn ($w) => ! in_array($w, ['', 'فی', 'و', 'در'], true)));
    }

    /** @return array<int, string> */
    private static function numbers(string $normalized): array
    {
        preg_match_all('/(?<!\d)\d+(?!\d)/', $normalized, $m);

        return array_values(array_unique($m[0]));
    }
}
