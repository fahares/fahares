<?php

namespace App\Support;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\ManuscriptPerson;
use App\Models\ManuscriptReview;
use App\Models\Person;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Models\SourcePage;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ProtectedColumns;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The leftovers of the Fankha OCR check (backlog item 124, step 14.487) as the panel's queue settles them, one word,
 * name or shelfmark at a time (FankhaOcrReviewController; filled by reviews:queue-fankha-ocr).
 *
 * A word (fankha_word: an «unsure» word of step 14.449, or a heading word it left) stands on a Fankha page. Its places
 * on the site are found as step 14.451 found them: the page's text, the Fankha entries that span the page (entry and
 * copy text, citation) and the text columns of the works, copies and copy notes made from them, where the word stands
 * whole and the text on one side of it is the one the check read. A field where it stands once is written; one where
 * it stands more than once, a column a reviewed correction protects, an entry written by hand, and an author's or
 * scribe's name (fankha_name's work) are shown and left. Every record written gets an «update» in the audit log, which
 * can be rolled back there.
 *
 * A name (fankha_name, step 14.451's names left untouched) is a misread word in a work's author or a copy's scribe:
 * written in the record's name and its name row, and, when asked, in the linked person's name (the misread name goes to
 * its wrong names). A shelfmark (fankha_shelfmark, step 14.452) is the printed number another copy of the same library
 * holds: written as an approved field suggestion would, only once no other copy holds it.
 */
class FankhaOcrFix
{
    public const WORK_COLUMNS = ['description', 'incipit_text', 'explicit_text', 'print_info', 'dedication', 'composition_place', 'composition_date_raw'];

    public const COPY_COLUMNS = ['incipit_text', 'explicit_text', 'binding', 'paper', 'copy_place', 'copy_date_raw', 'copy_date_note', 'commissioned_by'];

    public const ENTRY_COLUMNS = ['entry_text', 'copy_text', 'citation_text'];

    public const LABELS = [
        'page' => 'متن صفحه', 'entry_text' => 'متن مدخل', 'copy_text' => 'متن نسخه در مدخل', 'citation_text' => 'نشانی مأخذ',
        'description' => 'شرح اثر', 'incipit_text' => 'آغاز', 'explicit_text' => 'انجام', 'print_info' => 'چاپ', 'dedication' => 'اهدا',
        'composition_place' => 'جای تألیف', 'composition_date_raw' => 'تاریخ تألیف', 'binding' => 'جلد', 'paper' => 'کاغذ',
        'copy_place' => 'جای کتابت', 'copy_date_raw' => 'تاریخ کتابت', 'copy_date_note' => 'یادداشت تاریخ', 'commissioned_by' => 'سفارش‌دهنده',
        'note' => 'یادداشت نسخه', 'author_name' => 'نام پدیدآور', 'scribe_name' => 'نام کاتب',
    ];

    private const TABLES = [
        SourcePage::class => 'source_pages', SourceEntry::class => 'source_entries', Work::class => 'works',
        Manuscript::class => 'manuscripts', ManuscriptNote::class => 'manuscript_notes',
    ];

    /** A letter, a vowel sign, the tatweel, the hamza or the ZWNJ: what may not stand beside a whole word. */
    private const LETTER = '\p{L}\p{Mn}\x{0640}\x{0621}\x{200C}';

    public static function wordPattern(string $word): string
    {
        return '/(?<![' . self::LETTER . '])' . preg_quote($word, '/') . '(?![' . self::LETTER . '])/u';
    }

    /** Text without its spaces and ZWNJs, to compare a word's surroundings. */
    public static function bare(string $text): string
    {
        return (string) preg_replace('/[\s\x{200C}]+/u', '', $text);
    }

    /**
     * The byte offsets where the word stands whole in the value with the text the check read on one side of it (the
     * five letters next to it, spaces aside). Without any text on either side, every place counts.
     *
     * @return list<int>
     */
    public static function hits(string $value, string $word, string $left, string $right): array
    {
        if ($word === '' || ! preg_match_all(self::wordPattern($word), $value, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $l = mb_substr(self::bare($left), -5);
        $r = mb_substr(self::bare($right), 0, 5);
        $out = [];
        foreach ($m[0] as [, $at]) {
            $before = mb_substr(self::bare(mb_strcut($value, max(0, $at - 120), min($at, 120))), -5);
            $after = mb_substr(self::bare(mb_strcut($value, $at + strlen($word), 120)), 0, 5);
            if (($l === '' && $r === '') || ($l !== '' && $before === $l) || ($r !== '' && $after === $r)) {
                $out[] = $at;
            }
        }

        return $out;
    }

    /** The Fankha source's id, cached for the request. */
    public static function sourceId(): ?int
    {
        static $id = false;
        if ($id === false || app()->runningUnitTests()) {
            $id = Source::where('code', 'fankha')->value('id');
        }

        return $id;
    }

    /**
     * Where the word of a fankha_word item stands on the site: one row per field that has it, with its offsets.
     *
     * @return list<array{model: string, id: int, column: string, kind: string, label: string, value: string, hits: list<int>, left?: bool, why?: string, url?: ?string, vol: int, page: int}>
     */
    public static function places(ManuscriptReview $review): array
    {
        $s = $review->suggestion;
        $word = (string) ($s['text'] ?? '');
        $out = [];
        $seen = [];
        foreach ((array) ($s['places'] ?? []) as $place) {
            foreach (self::fieldsOf((int) $place['vol'], (int) $place['page']) as $f) {
                $key = $f['model'] . ':' . $f['id'] . ':' . $f['column'];
                if (isset($seen[$key])) {
                    continue;
                }
                $hits = self::hits($f['value'], $word, (string) ($place['left'] ?? ''), (string) ($place['right'] ?? ''));
                if (! $hits) {
                    continue;
                }
                $seen[$key] = true;
                $f['hits'] = $hits;
                $f['vol'] = (int) $place['vol'];
                $f['page'] = (int) $place['page'];
                if (! isset($f['why']) && count($hits) > 1) {
                    $f['why'] = 'چند بار در همین فیلد آمده است';
                }
                $out[] = $f;
            }
        }

        return $out;
    }

    /**
     * Every text field the site made from one Fankha page: the page's text, the entries that span it, and their works,
     * copies and copy notes. A field that may not be written carries «why».
     */
    public static function fieldsOf(int $vol, int $page): array
    {
        $source = self::sourceId();
        if (! $source) {
            return [];
        }
        $out = [];
        $volumeId = DB::table('source_volumes')->where('source_id', $source)->where('volume_number', $vol)->value('id');
        if ($volumeId && ($row = DB::table('source_pages')->where('source_volume_id', $volumeId)->where('page', $page)->first(['id', 'text']))) {
            $out[] = ['model' => SourcePage::class, 'id' => $row->id, 'column' => 'text', 'kind' => 'page', 'label' => self::LABELS['page'],
                'value' => (string) $row->text, 'url' => route('source-pages.show', ['fankha', $vol, $page])];
        }
        $entries = DB::table('source_entries')->where('source_id', $source)->where('volume_number', $vol)
            // the longest Fankha entry runs over 262 pages
            ->whereBetween('page_start', [$page - 300, $page])->where(fn ($q) => $q->where('page_end', '>=', $page)->orWhere(fn ($q) => $q->whereNull('page_end')->where('page_start', $page)))->orderBy('id')
            ->get(['id', 'legacy_type', 'legacy_id', 'citable_type', 'citable_id', 'text_status', ...self::ENTRY_COLUMNS]);
        $works = [];
        $copies = [];
        foreach ($entries as $e) {
            $owner = $e->citable_type === Work::class ? 'work' : ($e->citable_type === Manuscript::class ? 'copy' : null);
            $url = $owner === 'work' ? route('works.permalink', $e->citable_id) : ($owner === 'copy' ? route('manuscripts.permalink', $e->citable_id) : null);
            foreach (self::ENTRY_COLUMNS as $c) {
                if (filled($e->$c)) {
                    $out[] = ['model' => SourceEntry::class, 'id' => $e->id, 'column' => $c, 'kind' => 'entry', 'label' => self::LABELS[$c], 'value' => (string) $e->$c, 'url' => $url]
                        + ($e->text_status === SourceEntry::TEXT_EDITED ? ['why' => 'متن مدخل دستی ویرایش شده است'] : []);
                }
            }
            $owner === 'work' && $works[] = (int) $e->citable_id;
            $owner === 'copy' && $copies[] = (int) $e->citable_id;
        }
        $workGuard = ProtectedColumns::for(Work::class, array_values(array_unique($works)));
        $copyGuard = ProtectedColumns::for(Manuscript::class, array_values(array_unique($copies)));
        foreach (DB::table('works')->whereIn('id', array_unique($works))->get(['id', 'author_name', ...self::existing('works', self::WORK_COLUMNS)]) as $w) {
            foreach ([...self::existing('works', self::WORK_COLUMNS), 'author_name'] as $c) {
                if (filled($w->$c)) {
                    $why = $c === 'author_name' ? 'نام است: از صفحۀ اثر یا شخص اصلاح شود' : ($workGuard->strip($w->id, [$c => true]) === [] ? 'اصلاح بازبینی‌شده دارد' : null);
                    $out[] = ['model' => Work::class, 'id' => $w->id, 'column' => $c, 'kind' => 'work', 'label' => self::LABELS[$c], 'value' => (string) $w->$c,
                        'url' => route('works.permalink', $w->id)] + ($why ? ['why' => $why] : []);
                }
            }
        }
        $copyIds = array_unique($copies);
        foreach (DB::table('manuscripts')->whereIn('id', $copyIds)->get(['id', 'scribe_name', ...self::existing('manuscripts', self::COPY_COLUMNS)]) as $m) {
            foreach ([...self::existing('manuscripts', self::COPY_COLUMNS), 'scribe_name'] as $c) {
                if (filled($m->$c)) {
                    $why = $c === 'scribe_name' ? 'نام است: از صفحۀ نسخه یا شخص اصلاح شود' : ($copyGuard->strip($m->id, [$c => true]) === [] ? 'اصلاح بازبینی‌شده دارد' : null);
                    $out[] = ['model' => Manuscript::class, 'id' => $m->id, 'column' => $c, 'kind' => 'copy', 'label' => self::LABELS[$c], 'value' => (string) $m->$c,
                        'url' => route('manuscripts.permalink', $m->id)] + ($why ? ['why' => $why] : []);
                }
            }
        }
        foreach (DB::table('manuscript_notes')->whereIn('manuscript_id', $copyIds)->get(['id', 'manuscript_id', 'text']) as $n) {
            if (filled($n->text)) {
                $why = $copyGuard->strip($n->manuscript_id, ['notes' => true]) === [] ? 'یادداشت‌های نسخه اصلاح بازبینی‌شده دارد' : null;
                $out[] = ['model' => ManuscriptNote::class, 'id' => $n->id, 'column' => 'text', 'kind' => 'note', 'label' => self::LABELS['note'],
                    'value' => (string) $n->text, 'url' => route('manuscripts.permalink', $n->manuscript_id), 'copy' => $n->manuscript_id] + ($why ? ['why' => $why] : []);
            }
        }

        return $out;
    }

    /** The columns of the list the table still has (works.raw_text and the like have left it). */
    private static function existing(string $table, array $columns): array
    {
        static $have = [];
        $have[$table] ??= \Illuminate\Support\Facades\Schema::getColumnListing($table);

        return array_values(array_intersect($columns, $have[$table]));
    }

    /**
     * Writes the reviewer's reading of a fankha_word item in every field where the word stands once and may be
     * written; returns what was written and what was left. Runs in the caller's transaction.
     *
     * @return array{written: list<array>, left: list<array>, copies: list<int>, works: list<int>}
     */
    public static function writeWord(ManuscriptReview $review, string $reading, ?int $userId, ?string $ip = null): array
    {
        $word = (string) $review->suggestion['text'];
        if ($reading === $word) {
            throw new InvalidArgumentException('این همان واژۀ کنونی است.');
        }
        $byRecord = [];
        $left = [];
        foreach (self::places($review) as $p) {
            if (isset($p['why'])) {
                $left[] = ['model' => class_basename($p['model']), 'id' => $p['id'], 'column' => $p['column'], 'why' => $p['why']];

                continue;
            }
            $at = $p['hits'][0];
            $byRecord[$p['model'] . ':' . $p['id']]['place'] = $p;
            $byRecord[$p['model'] . ':' . $p['id']]['old'][$p['column']] = $p['value'];
            $byRecord[$p['model'] . ':' . $p['id']]['new'][$p['column']] = substr_replace($p['value'], $reading, $at, strlen($word));
        }
        $written = [];
        $works = [];
        $copies = [];
        foreach ($byRecord as $r) {
            $p = $r['place'];
            DB::table(self::TABLES[$p['model']])->where('id', $p['id'])->update($r['new'] + ['updated_at' => now()]);
            AuditLog::create(['user_id' => $userId, 'auditable_type' => $p['model'], 'auditable_id' => $p['id'], 'action' => 'update',
                'old_values' => $r['old'], 'new_values' => $r['new'] + ['review' => 'fankha_word:' . $review->id, 'step' => '14.487'], 'ip_address' => $ip]);
            foreach (array_keys($r['new']) as $c) {
                $written[] = ['model' => class_basename($p['model']), 'id' => $p['id'], 'column' => $c];
            }
            match ($p['kind']) {
                'work' => $works[] = $p['id'],
                'copy' => $copies[] = $p['id'],
                'note' => $copies[] = $p['copy'],
                'entry' => self::entryOwner($p['id'], $works, $copies),
                default => null,
            };
        }

        return ['written' => $written, 'left' => $left, 'works' => array_values(array_unique($works)), 'copies' => array_values(array_unique($copies))];
    }

    private static function entryOwner(int $entryId, array &$works, array &$copies): void
    {
        $e = DB::table('source_entries')->where('id', $entryId)->first(['citable_type', 'citable_id']);
        $e?->citable_type === Work::class && $works[] = (int) $e->citable_id;
        $e?->citable_type === Manuscript::class && $copies[] = (int) $e->citable_id;
    }

    /** The record's name the fankha_name item is about: [table, column, rows table, key, role, model]. */
    private const NAME = [
        'work' => ['works', 'author_name', 'work_people', 'work_id', WorkPerson::AUTHOR, Work::class],
        'copy' => ['manuscripts', 'scribe_name', 'manuscript_people', 'manuscript_id', ManuscriptPerson::SCRIBE, Manuscript::class],
    ];

    /** The record of a fankha_name item and its name now: [model class, id, name] or null when it is gone. */
    public static function nameRecord(ManuscriptReview $review): ?array
    {
        $s = $review->suggestion;
        [$table, $column, , , , $model] = self::NAME[$s['record']] ?? self::NAME['work'];
        $name = DB::table($table)->where('id', $s['site_id'])->value($column);

        return $name === null && ! DB::table($table)->where('id', $s['site_id'])->exists() ? null : [$model, (int) $s['site_id'], (string) $name];
    }

    /**
     * Writes the reviewer's reading of a fankha_name item's misread word in the record's name and its name row, and,
     * with $person, in the linked person's name. Runs in the caller's transaction.
     *
     * @return array{written: list<array>, works: list<int>, copies: list<int>}
     */
    public static function writeName(ManuscriptReview $review, string $reading, bool $person, ?int $userId, ?string $ip = null): array
    {
        $s = $review->suggestion;
        $old = (string) $s['old'];
        if ($reading === $old) {
            throw new InvalidArgumentException('این همان واژۀ کنونی است.');
        }
        [$table, $column, $rows, $key, $role, $model] = self::NAME[$s['record']];
        $tag = ['review' => 'fankha_name:' . $review->id, 'step' => '14.487'];
        $written = [];
        if ($person) {
            $p = Person::find($s['person_id']);
            if (! $p) {
                throw new InvalidArgumentException('شخص پیوندخورده دیگر وجود ندارد.');
            }
            if (ProtectedColumns::for(Person::class, [$p->id])->strip($p->id, ['name' => true]) === []) {
                throw new InvalidArgumentException('نام این شخص اصلاح بازبینی‌شده دارد؛ از صفحۀ شخص اصلاح کنید.');
            }
            [$name, $outcome] = self::patchWord((string) $p->name, $old, $reading);
            if ($outcome !== 'patched') {
                throw new InvalidArgumentException("«{$old}» در نام شخص («{$p->name}») یک بار و کامل نیامده است.");
            }
            $before = ['name' => $p->name, 'wrong_names' => $p->wrong_names];
            $wrong = array_values(array_unique(array_merge((array) ($p->wrong_names ?? []), [$p->name])));
            $p->forceFill(['name' => $name, 'normalized_name' => preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $name), 'wrong_names' => $wrong])->save();
            AuditLog::create(['user_id' => $userId, 'auditable_type' => Person::class, 'auditable_id' => $p->id, 'action' => 'update',
                'old_values' => $before, 'new_values' => ['name' => $name, 'wrong_names' => $wrong] + $tag, 'ip_address' => $ip]);
            $written[] = ['model' => 'Person', 'id' => $p->id, 'column' => 'name'];
        }
        // the record's own name: the person's rename may already have carried it
        $value = (string) DB::table($table)->where('id', $s['site_id'])->value($column);
        [$new, $outcome] = self::patchWord($value, $old, $reading);
        if ($outcome === 'patched') {
            if (ProtectedColumns::for($model, [(int) $s['site_id']])->strip((int) $s['site_id'], [$column => true]) === []) {
                throw new InvalidArgumentException('این نام اصلاح بازبینی‌شده دارد؛ از صفحۀ رکورد اصلاح کنید.');
            }
            DB::table($table)->where('id', $s['site_id'])->update([$column => $new, 'updated_at' => now()]);
            AuditLog::create(['user_id' => $userId, 'auditable_type' => $model, 'auditable_id' => $s['site_id'], 'action' => 'update',
                'old_values' => [$column => $value], 'new_values' => [$column => $new] + $tag, 'ip_address' => $ip]);
            $written[] = ['model' => class_basename($model), 'id' => (int) $s['site_id'], 'column' => $column];
        } elseif ($outcome !== 'already' && ! $person) {
            throw new InvalidArgumentException("«{$old}» در نام رکورد («{$value}») یک بار و کامل نیامده است.");
        }
        foreach (DB::table($rows)->where($key, $s['site_id'])->where('role', $role)->get(['id', 'name']) as $row) {
            [$new, $outcome] = self::patchWord((string) $row->name, $old, $reading);
            if ($outcome === 'patched') {
                DB::table($rows)->where('id', $row->id)->update(['name' => $new, 'updated_at' => now()]);
                AuditLog::create(['user_id' => $userId, 'auditable_type' => $model, 'auditable_id' => $s['site_id'], 'action' => 'update',
                    'old_values' => ['person_name' => $row->name], 'new_values' => ['person_name' => $new] + $tag, 'ip_address' => $ip]);
                $written[] = ['model' => $rows, 'id' => $row->id, 'column' => 'name'];
            }
        }

        // a scribe's corrected wording replaces the old reading in the statement model now (step 14.897)
        if ($s['record'] === 'copy' && $written !== []) {
            \App\Statements\Decided::written([(int) $s['site_id']]);
        }

        return ['written' => $written, 'works' => $s['record'] === 'work' ? [(int) $s['site_id']] : [], 'copies' => $s['record'] === 'copy' ? [(int) $s['site_id']] : []];
    }

    /**
     * The value with the word replaced: «patched» when it stands once as a whole word, «already» when it is gone and
     * the new one is there, «absent» or «conflict» otherwise.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function patchWord(string $value, string $old, string $new): array
    {
        $found = preg_match_all(self::wordPattern($old), $value);
        if ($found === 1) {
            return [preg_replace(self::wordPattern($old), addcslashes($new, '\\$'), $value), 'patched'];
        }
        if ($found === 0 && preg_match(self::wordPattern($new), $value)) {
            return [null, 'already'];
        }

        return [null, $found === 0 ? 'absent' : 'conflict'];
    }

    /**
     * A printed shelfmark as this copy would store it: with the series mark its shelfmark carries, for a copy of the
     * National Library («2897-ف», step 14.720) or a row of the Faculty of Theology («210ج», step 14.754); Fankha prints the
     * number bare.
     */
    public static function storedShelfmark(Manuscript $copy, string $printed): string
    {
        return \App\Support\SeriesMarks::carry(\App\Support\SeriesMarks::kind($copy->library_id), $copy->shelfmark, $printed);
    }

    /** Another copy of the same library that has this shelfmark, or null. */
    public static function shelfmarkHolder(Manuscript $copy, string $shelfmark): ?Manuscript
    {
        $shelfmark = self::storedShelfmark($copy, $shelfmark);

        return Manuscript::where('library_id', $copy->library_id)->where('shelfmark', $shelfmark)->where('id', '!=', $copy->id)->first();
    }
}
