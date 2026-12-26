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
 */
class SureLinks
{
    /** queue => what it verifies */
    public const QUEUES = ['copies' => Manuscript::class, 'works' => Work::class, 'lives' => Person::class];

    /** The catalogues whose copy matches were sampled (Sepahsalar and Masjid-e Aʿzam). */
    private const COPY_SOURCES = ['sepahsalar-motahhari', 'masjid-azam-ostadi'];

    /** The work methods trusted on the title and the author's name alone, with no year of death in the entry. */
    private const TITLE_METHODS = ['title_author', 'title_author_line', 'cited_number', 'edition_address', 'near_title_author'];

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
        $rows->chunkById(1000, function ($chunk) use (&$ids, $test) {
            foreach ($chunk as $row) {
                if (self::$test($row)) {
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
            ->whereIn('e.match_method', ['shelfmark_title', 'shelfmark_single_page'])
            ->select('e.id', 'e.match_method', 'm.shelfmark', 'm.scribe_name', 'm.copy_date_hijri_year as year', 'm.folios')
            ->selectRaw('LEFT(e.copy_text, 900) as copy_text');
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
            ->join('source_items as i', 'i.id', '=', 'e.source_item_id')->whereNotNull('p.death_year_hijri')
            ->select('e.id', 'p.name', 'p.birth_year_hijri as birth', 'p.death_year_hijri as death', 'i.title', 'i.author_death_year')
            ->selectRaw('LEFT(i.text, 1500) as text');
    }

    /**
     * The copy's line in the catalogue has its number, and no year that contradicts its date. A match by number and
     * title needs no more; one whose title differs needs its year, folios or scribe there too, and only a copy with a
     * number of its own: the line of a collection speaks of all its parts.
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
        if ($row->match_method === 'shelfmark_title') {
            return true;
        }
        if (str_contains((string) $row->shelfmark, '/')) {
            return false;
        }
        $facts += (int) ($row->folios > 12 && in_array((string) $row->folios, $numbers, true));
        $scribe = array_filter(self::words($row->scribe_name), fn ($w) => mb_strlen($w) > 3 && ! in_array($w, self::COMMON, true));
        $facts += (int) (bool) array_intersect($scribe, self::words($row->copy_text));

        return $facts > 0;
    }

    /** The entry's heading is the work's title, of two words or more, and its text names the author, with the year of death or, by a trusted method, two parts of the name. */
    public static function sureWorks(object $row): bool
    {
        $title = self::title($row->primary_title);
        if (count($title) < 2 || $title !== self::title($row->title)) {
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

    /** The life gives the person's year of death, and every part of the name (three or more), or the year of birth and most of the name. */
    public static function sureLives(object $row): bool
    {
        $death = (int) $row->death;
        $years = array_map('intval', self::numbers(self::normalize($row->text)));
        if ($row->author_death_year) {
            if (abs($death - (int) $row->author_death_year) > 5) {
                return false;
            }
            $years[] = (int) $row->author_death_year;
        }
        $name = array_filter(self::words($row->name), fn ($w) => mb_strlen($w) > 2);
        if (! $name || ! in_array($death, $years, true)) {
            return false;
        }
        $share = count(array_intersect($name, self::words($row->title . ' ' . mb_substr((string) $row->text, 0, 500)))) / count($name);

        return ($share > 0.99 && count($name) >= 3) || ($share >= 0.6 && $row->birth && in_array((int) $row->birth, $years, true));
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
