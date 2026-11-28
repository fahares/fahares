<?php

namespace App\Console\Commands;

use App\Helpers\TextNormalizer;
use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Suggestions\RecordMerger;
use App\Suggestions\RecordRelations;
use App\Suggestions\RecordSplitter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Splits Fankha's collective entry «قرآن کریم (مترجم)» (vol. 25, p. 15) into the translations its copies name (step
 * 14.461, backlog item 130). The entry held every Qur'an with a translation, 428 copies from the 4th century to the
 * 15th; the plan below is what the user approved on 7 Azar 1405 after the copies' texts were read:
 *
 * - SPLITS: a copy whose catalogue names its translator gets a work of its own (RecordSplitter::splitWork, audit
 *   action «split»), the translator its author as in #50934; a translator not on the site is made a person. The Urdu
 *   translations, of no named translator, go to one work «قرآن کریم (مترجم به اردو)».
 * - MOVES: a copy of a work the site has goes to it (RecordMerger::moveManuscript, audit action «verify», as a «move
 *   to another work» suggestion): Shah Wali Allah's «فتح الرحمان», «القرآن الکریم» for the two copies with no
 *   translation, and Tajalli's «تفسیر سلیمانی» for the two translated in 1084 for Shah Sulayman.
 * - MERGES: «قرآن کریم (ترجمه و تفسیر)» of the Mahdavi copy 602 is that same «تفسیر سلیمانی» (begun Shawwal 1082 for
 *   Shah Sulayman, by Mirza Ali Reza Tajalli): folded into it behind a redirect (RecordMerger::mergeWork).
 * - RELATIONS: Tabasi 44, whose catalogue doubts its translation is Mulla Hadi Mazandarani's, stays and points at his
 *   (RecordRelations::CROSS_TYPES «possibly_of»).
 * - What stays is retitled «قرآن کریم (ترجمه‌های ناشناخته)», the old title kept among its other titles; that title
 *   gets no estimated date of composition (EstimateText::UNDATED_TITLES).
 *
 * Works are found by title, author and place, copies by library and shelfmark under their work, never by id: local
 * ids are not production's. Without --apply nothing is written. Safe to run again: a copy that has left the entry is
 * passed over, a split's work is found again by its audit log (new_values.split_group), and a done move, merge,
 * relation or title says «already».
 */
class SplitQuranTranslationsCommand extends Command
{
    protected $signature = 'works:split-quran-translations {--apply : Write; without it the command only reports}';

    protected $description = 'Split the collective work «قرآن کریم (مترجم)» into the translations its copies name (step 14.461)';

    public const STEP = 'split-quran-translations (step 14.461)';

    public const SOURCE_TITLE = 'قرآن کریم (مترجم)';

    public const REMAINDER_TITLE = 'قرآن کریم (ترجمه‌های ناشناخته)';

    /** key => title, author (an existing person's exact name, a new person's name, or none), languages, copies [library, shelfmark] */
    public const SPLITS = [
        'mazandarani' => ['title' => 'قرآن کریم (مترجم)', 'person' => 'مازندرانی، محمد هادی بن محمد صالح',
            'copies' => [['وزیری', '2769']]],
        'kalarestani' => ['title' => 'قرآن کریم (مترجم)', 'new_person' => 'کلارستانی ولیانی، شاهمراد بن محمد صالح',
            'copies' => [['مرکز مطالعات', '128']]],
        // not «همدانی، علی اصغر بن محمد ربیع», a 14th-century author: the Majlis copy is dated 1034
        'hamadani' => ['title' => 'قرآن کریم (مترجم)', 'new_person' => 'همدانی، علی اصغر',
            'copies' => [['مجلس', '12174']]],
        'hadi-amin' => ['title' => 'قرآن کریم (مترجم)', 'new_person' => 'محمد هادی بن محمد امین',
            'copies' => [['موزه ملی', '4294']]],
        'urdu' => ['title' => 'قرآن کریم (مترجم به اردو)', 'languages' => ['عربی', 'اردو'],
            'copies' => [['رضوی', '2611'], ['رضوی', '3278'], ['رضوی', '3279'], ['ارگانی بهبهانی', '35']]],
    ];

    /** Copies that go to a work the site has: [library, shelfmark] => [title, author name or null] */
    public const MOVES = [
        [['رضوی', '3378'], ['فتح الرحمان بترجمة القرآن', 'شاه ولی الله، احمد بن عبدالرحیم']],
        [['دانشگاه', '10950'], ['القرآن الکریم', null]],
        [['حافظیان، ابوالفضل', '12'], ['القرآن الکریم', null]],
        [['ملی', '6026'], ['تفسیر سلیمانی', 'تجلی شیرازی، علیرضا بن حسین']],
        [['ملی', '5570'], ['تفسیر سلیمانی', 'تجلی شیرازی، علیرضا بن حسین']],
    ];

    /** The work of this one copy, by title and copy => the work it is the same as */
    public const MERGES = [
        [['قرآن کریم (ترجمه و تفسیر)', ['مهدوی', '602']], ['تفسیر سلیمانی', 'تجلی شیرازی، علیرضا بن حسین']],
    ];

    /** A copy that stays => the split whose work it may be of, and the catalogue's doubt */
    public const RELATIONS = [
        [['طبسی', '44'], 'mazandarani', 'possibly_of', 'به گفتۀ فهرست: «دانسته نیست آیا ترجمه حاضر از ملاهادی است یا غیر او»؛ حواشی به امضای «هادی»، به گواهی صاحب الذریعة، از اوست'],
    ];

    private array $counts = [];

    public function handle(RecordSplitter $splitter, RecordMerger $merger): int
    {
        $apply = (bool) $this->option('apply');
        $this->counts = [];
        $source = $this->source();
        if (! $source) {
            $this->error('the work «' . self::SOURCE_TITLE . '» (Fankha vol. 25, p. 15, no author) was not found, or more than one');

            return self::FAILURE;
        }
        $this->line(sprintf('source #%d «%s»: %d copies', $source->id, $source->primary_title, Manuscript::where('work_id', $source->id)->count()));

        $run = function () use ($source, $splitter, $merger, $apply) {
            $made = [];
            foreach (self::SPLITS as $key => $plan) {
                $made[$key] = $this->split($source, $key, $plan, $splitter, $merger, $apply);
            }
            foreach (self::MERGES as [[$title, $copy], $to]) {
                $this->merge($title, $copy, $to, $merger, $apply);
            }
            foreach (self::MOVES as [$copy, $to]) {
                $target = $this->work(...$to);
                $this->move($source, $copy, $target, "«{$to[0]}»", $merger, $apply);
            }
            foreach (self::RELATIONS as [$copy, $key, $type, $note]) {
                $this->relate($source, $copy, $made[$key] ?? null, $type, $note, $apply);
            }
            $this->retitle($source, $apply);
        };
        $apply ? DB::transaction($run) : $run();

        $this->line(collect($this->counts)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') ?: 'nothing');
        $this->info(sprintf('%s; %d copies left on #%d.', $apply ? 'Done' : 'Dry run: nothing written',
            Manuscript::where('work_id', $source->id)->count(), $source->id));

        return self::SUCCESS;
    }

    /** The entry, by either of its titles (a run renames it), at its Fankha place, with no author */
    private function source(): ?Work
    {
        $found = Work::whereIn('primary_title', [self::SOURCE_TITLE, self::REMAINDER_TITLE])->whereNull('author_id')->get()
            ->filter(fn (Work $w) => array_intersect_key(\App\Sources\RecordEntries::fankhaOf($w), ['volume_number' => 0, 'page_start' => 0]) == ['volume_number' => 25, 'page_start' => 15]);

        return $found->count() === 1 ? $found->first() : null;
    }

    /** A work by exact title and its author's exact name (null: no author); null unless exactly one */
    private function work(string $title, ?string $author): ?Work
    {
        $query = Work::where('primary_title', $title);
        $author === null ? $query->whereNull('author_id') : $query->whereIn('author_id', Person::where('name', $author)->select('id'));
        $found = $query->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    private function copy(int $workId, array $copy): ?Manuscript
    {
        $found = Manuscript::where('work_id', $workId)->where('library', $copy[0])->where('shelfmark', $copy[1])->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    private function count(string $what, string $line): void
    {
        $this->counts[$what] = ($this->counts[$what] ?? 0) + 1;
        $this->line("  {$what}: {$line}");
    }

    /** The split's work: made by an earlier run (its audit log), else now; null on a dry run that would make it */
    private function split(Work $source, string $key, array $plan, RecordSplitter $splitter, RecordMerger $merger, bool $apply): ?Work
    {
        $made = AuditLog::where('auditable_type', Work::class)->where('auditable_id', $source->id)->where('action', 'split')->orderBy('id')->get()
            ->first(fn (AuditLog $log) => ($log->new_values['split_group'] ?? null) === $key);
        $work = $made ? Work::find($made->new_values['created_id'] ?? 0) : null;

        $copies = [];
        foreach ($plan['copies'] as $copy) {
            $m = $this->copy($source->id, $copy);
            if ($m) {
                $copies[] = $m;
            } elseif ($work && $this->copy($work->id, $copy)) {
                $this->count('already', "{$copy[0]} {$copy[1]} on #{$work->id} ({$key})");
            } else {
                $this->count('missing', "{$copy[0]} {$copy[1]} ({$key})");
            }
        }
        if (! $copies) {
            return $work;
        }
        $label = implode('، ', array_map(fn (Manuscript $m) => "{$m->library} {$m->shelfmark}", $copies));

        if ($work) {
            foreach ($copies as $m) {
                $this->move($source, [$m->library, $m->shelfmark], $work, "#{$work->id} ({$key})", $merger, $apply);
            }

            return $work;
        }

        $person = null;
        if (isset($plan['person'])) {
            $people = Person::where('name', $plan['person'])->get();
            if ($people->count() !== 1) {
                $this->count('missing', "person «{$plan['person']}» ({$key})");

                return null;
            }
            $person = $people->first();
        } elseif (isset($plan['new_person'])) {
            $person = Person::where('name', $plan['new_person'])->first();
        }
        $who = $person ? "{$person->name} #{$person->id}" : ($plan['new_person'] ?? null ? "new person «{$plan['new_person']}»" : 'no author');
        $this->count('split', "«{$plan['title']}», {$who} ← {$label} ({$key})");
        if (! $apply) {
            return null;
        }

        if (! $person && isset($plan['new_person'])) {
            $person = Person::create(['name' => $plan['new_person'], 'normalized_name' => mb_substr(TextNormalizer::normalize($plan['new_person']), 0, 600),
                'slug' => 'person-' . Str::random(12)]);
            $person->update(['slug' => (Str::slug($plan['new_person'], '-', null) ?: 'person') . '-' . $person->id]);
            AuditLog::create(['user_id' => null, 'auditable_type' => Person::class, 'auditable_id' => $person->id, 'action' => 'create',
                'old_values' => null, 'new_values' => ['name' => $person->name, 'corpus_fix' => self::STEP, 'split_group' => $key]]);
        }
        $result = $splitter->splitWork($source, ['title' => $plan['title'], 'author' => $person ? 'person' : 'none',
            'author_id' => $person?->id, 'copy_subjects' => true], array_map(fn (Manuscript $m) => $m->id, $copies));
        $work = Work::findOrFail($result['created_id']);
        if (isset($plan['languages'])) {
            $work->languages()->sync(DB::table('languages')->whereIn('name', $plan['languages'])->pluck('id')->all());
            foreach (DB::table('languages')->whereIn('name', array_merge($plan['languages'], ['فارسی']))->pluck('id') as $id) {
                DB::table('languages')->where('id', $id)->update(['works_count' => DB::table('language_work')->where('language_id', $id)->count()]);
            }
            $work->searchable();
        }
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $source->id, 'action' => 'split',
            'old_values' => $result, 'new_values' => ['created_id' => $work->id, 'corpus_fix' => self::STEP, 'split_group' => $key]]);

        return $work;
    }

    private function move(Work $source, array $copy, ?Work $target, string $name, RecordMerger $merger, bool $apply): void
    {
        if (! $target) {
            $this->count('missing', "target {$name} of {$copy[0]} {$copy[1]}");

            return;
        }
        $m = $this->copy($source->id, $copy);
        if (! $m) {
            $this->count($this->copy($target->id, $copy) ? 'already' : 'missing', "{$copy[0]} {$copy[1]} → #{$target->id} {$name}");

            return;
        }
        $this->count('move', "{$copy[0]} {$copy[1]} #{$m->id} → #{$target->id} {$name}");
        if (! $apply) {
            return;
        }
        $result = $merger->moveManuscript($m, $target);
        $m->searchable();
        Work::whereKey([$source->id, $target->id])->searchable();
        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'verify',
            'old_values' => $result['old'], 'new_values' => $result['new'] + ['corpus_fix' => self::STEP]]);
    }

    private function merge(string $title, array $copy, array $to, RecordMerger $merger, bool $apply): void
    {
        $target = $this->work(...$to);
        $from = Work::where('primary_title', $title)->whereNull('author_id')->get()
            ->filter(fn (Work $w) => $this->copy($w->id, $copy) && Manuscript::where('work_id', $w->id)->count() === 1);
        if (! $target) {
            $this->count('missing', "«{$to[0]}» to merge «{$title}» into");

            return;
        }
        if ($from->count() !== 1) {
            $this->count($from->isEmpty() && $this->copy($target->id, $copy) ? 'already' : 'missing', "«{$title}» of {$copy[0]} {$copy[1]} → #{$target->id} «{$to[0]}»");

            return;
        }
        $source = $from->first();
        $this->count('merge', "#{$source->id} «{$title}» ({$copy[0]} {$copy[1]}) → #{$target->id} «{$to[0]}»");
        if (! $apply) {
            return;
        }
        $result = $merger->mergeWork($source, $target);
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $target->id, 'action' => 'merge',
            'old_values' => ['source_id' => $source->id] + $result, 'new_values' => ['target_id' => $target->id, 'corpus_fix' => self::STEP]]);
    }

    private function relate(Work $source, array $copy, ?Work $work, string $type, string $note, bool $apply): void
    {
        $m = $this->copy($source->id, $copy);
        if (! $m) {
            $this->count('missing', "{$copy[0]} {$copy[1]} for «{$type}»");

            return;
        }
        if (! $work) {
            // on a dry run the split's work is still to be made
            $this->count($apply ? 'missing' : 'relation', "{$copy[0]} {$copy[1]} {$type} the work to be made");

            return;
        }
        if (DB::table('manuscript_work_relations')->where(['manuscript_id' => $m->id, 'work_id' => $work->id, 'type' => $type])->exists()) {
            $this->count('already', "{$copy[0]} {$copy[1]} {$type} #{$work->id}");

            return;
        }
        $this->count('relation', "{$copy[0]} {$copy[1]} #{$m->id} {$type} #{$work->id}");
        if (! $apply) {
            return;
        }
        $id = RecordRelations::addCross($m, $work, $type, $note);
        // as a relation suggestion logs it: «verify», whose rollback deletes the added row
        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'verify',
            'old_values' => ['relations' => DB::table('manuscript_work_relations')->where('manuscript_id', $m->id)->count() - 1],
            'new_values' => ['added_record_relation' => ['table' => 'manuscript_work_relations', 'id' => $id], 'corpus_fix' => self::STEP]]);
    }

    private function retitle(Work $source, bool $apply): void
    {
        if ($source->primary_title === self::REMAINDER_TITLE) {
            $this->count('already', "#{$source->id} «" . self::REMAINDER_TITLE . '»');

            return;
        }
        $this->count('retitle', "#{$source->id} «{$source->primary_title}» → «" . self::REMAINDER_TITLE . '»');
        if (! $apply) {
            return;
        }
        $old = $source->only(['primary_title', 'clean_title', 'alternative_titles']);
        $titles = (array) ($source->alternative_titles ?? []);
        $known = array_map(fn ($t) => is_array($t) ? ($t['title'] ?? '') : (string) $t, $titles);
        if (! in_array($source->primary_title, $known, true)) {
            $titles[] = ['title' => $source->primary_title];
        }
        $source->forceFill(['primary_title' => self::REMAINDER_TITLE, 'clean_title' => self::REMAINDER_TITLE, 'alternative_titles' => $titles])->save();
        $source->searchable();
        AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $source->id, 'action' => 'update',
            'old_values' => $old, 'new_values' => $source->only(['primary_title', 'clean_title', 'alternative_titles']) + ['corpus_fix' => self::STEP]]);
    }
}
