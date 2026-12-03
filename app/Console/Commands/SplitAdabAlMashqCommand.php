<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Manuscript;
use App\Models\Person;
use App\Models\Work;
use App\Models\WorkPerson;
use App\Suggestions\ContributorRelations;
use App\Suggestions\RecordMerger;
use App\Suggestions\RecordRelations;
use App\Suggestions\SuggestionApplier;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Parts the two recensions of «آداب المشق» again (step 14.506), as Maryam Namdar explained in her email of 10 Azar
 * 1405 with notes on Fankha vol. 1, pp. 167–170. Her suggestion 668 had moved Fankha's entry «میرعماد» to باباشاه
 * اصفهانی; but that entry is a forged recension, not باباشاه's own text, which is Fankha's entry above it:
 *
 * - ORIGINAL, باباشاه's recension («ذکر و سپاس خداوندی را که مفردات و مرکبات عالم آفرید…»), keeps its author and
 *   gets the incipit and explicit she gave and the edition of 1391 (Peykareh) from the Punjab University autograph.
 * - FORGED, «صبا به عطرآمیزی رقم مشکین بسم الله…», whose preface a forger rewrote to put «عماد الحسنی» in it: its
 *   author is unknown (the author field cleared); میرعماد becomes a person it is falsely attributed to
 *   (WorkPerson::FALSELY_ATTRIBUTED), and the work a recension of the original (RecordRelations «recension»).
 * - Majlis 14684/1, whose incipit is the original's, moves from the forged work to the original.
 * - Fankha's «آداب مشق» of Razavi 29379 (شریف استرآبادی) is the forged recension too, by its incipit; its one copy is
 *   already among the forged work's (a second record of it): merged into the forged work, the copies folded. Its
 *   author's name stays on the work as a person of another role, with the Razavi catalogue named as his source.
 *
 * Works are found by title and copies, people by exact name, never by id: local ids are not production's. Without
 * --apply nothing is written. Each change is logged as the site's own edits are, so the audit log can roll it back,
 * and a change already made says «already»: a second run writes nothing.
 */
class SplitAdabAlMashqCommand extends Command
{
    protected $signature = 'works:split-adab-al-mashq {--apply : Write; without it the command only reports}';

    protected $description = 'Part the original «آداب المشق» of باباشاه from its forged recension attributed to میرعماد (step 14.506)';

    public const STEP = 'split-adab-al-mashq (step 14.506)';

    public const TITLE = 'آداب المشق';

    public const BABA_SHAH = 'اصفهانی، بابا شاه';

    public const MIR_EMAD = 'میرعماد';

    public const SHARIF = 'شریف استرآبادی، علی بن علی';

    /** A copy each work's Fankha entry lists, to tell the two works of one title apart */
    public const ORIGINAL_COPY = ['مفتاح', '914'];

    public const FORGED_COPY = ['سلطنتی', '2221'];

    /** Fankha's entry «آداب مشق» of شریف استرآبادی and its one copy */
    public const SHARIF_TITLE = 'آداب مشق';

    public const SHARIF_COPY = ['رضوی', '29379'];

    /** The copy of the original recension under the forged work */
    public const MOVE_COPY = ['مجلس', '14684/1'];

    public const ORIGINAL_INCIPIT = 'ذکر و سپاس خداوندی را که مفردات و مرکبات عالم آفرید و آدم را به شرافت قابلیت معرفت از جمله موجودات برگزید ... اما بعد، بر رأی مدققان جهان صنایع و موی‌شکافان عالم بدایع پوشیده نماند که روزی این فقیر حقیر فانی باباشاه اصفهانی بحسب اتفاق به مطالعۀ خط نسخ تعلیق مشغول بود';

    public const ORIGINAL_EXPLICIT = 'خوبی مهره آن است که چنان روشن شود که عکس روی در وی نماید والله اعلم بالصواب';

    public const ORIGINAL_EDITION = 'پژوهش حمیدرضا قلیچ‌خانی، با همکاری معین نظامی، تهران: پیکره، 1391 (بر پایۀ نسخۀ دانشگاه پنجاب لاهور، شمارۀ 63962، که به خط مؤلف معرفی شده است)';

    public const FALSE_NOTE = 'تحریر مجعول: دیباچۀ آداب المشق باباشاه اصفهانی دستکاری و نام «عماد الحسنی» در آن نهاده شده است';

    public const RECENSION_NOTE = 'تحریر مجعول: دیباچه بازنویسی شده، نام «عماد الحسنی» در آن آمده و نام باباشاه از آن افتاده است';

    public const SHARIF_NOTE = 'فهرست رضوی (نسخۀ ۲۹۳۷۹) این تحریر را به او نسبت داده است';

    private array $counts = [];

    public function handle(SuggestionApplier $applier, ContributorRelations $contributors, RecordRelations $relations, RecordMerger $merger): int
    {
        $apply = (bool) $this->option('apply');
        $this->counts = [];

        $original = $this->workWith(self::TITLE, self::ORIGINAL_COPY);
        $forged = $this->workWith(self::TITLE, self::FORGED_COPY);
        $people = [];
        foreach ([self::BABA_SHAH, self::MIR_EMAD, self::SHARIF] as $name) {
            $found = Person::where('name', $name)->get();
            $people[$name] = $found->count() === 1 ? $found->first() : null;
        }
        $missing = array_keys(array_filter($people, fn ($p) => $p === null));
        if (! $original || ! $forged || $original->is($forged) || $missing) {
            $this->error('not found, or more than one: ' . implode('، ', array_filter([! $original ? 'the original work' : null, ! $forged ? 'the forged work' : null, ...$missing])));

            return self::FAILURE;
        }
        if ($original->author_id !== $people[self::BABA_SHAH]->id) {
            $this->error("the original work #{$original->id} is not باباشاه's any more; nothing done");

            return self::FAILURE;
        }
        $this->line("original #{$original->id}, forged #{$forged->id}");

        $run = function () use ($apply, $applier, $contributors, $relations, $merger, $original, $forged, $people) {
            // first: the merge gives the forged work, then of no author, the merged one's (MergeComparison)
            $this->mergeSharif($forged, $people[self::SHARIF], $contributors, $merger, $apply);
            $this->clearAuthor($forged, $applier, $apply);
            $this->addRole($forged, WorkPerson::FALSELY_ATTRIBUTED, $people[self::MIR_EMAD], self::FALSE_NOTE, $contributors, $apply);
            $this->relate($forged, $original, $relations, $apply);
            $this->edit($original, 'incipit_text', self::ORIGINAL_INCIPIT, $applier, $apply, fn ($old) => $old === null);
            $this->edit($original, 'explicit_text', self::ORIGINAL_EXPLICIT, $applier, $apply, fn ($old) => $old === null);
            $this->edit($original, 'print_info', self::ORIGINAL_EDITION, $applier, $apply,
                fn ($old) => ! str_contains((string) $old, 'قلیچ‌خانی'), fn ($old) => $old ? "{$old}؛ " . self::ORIGINAL_EDITION : self::ORIGINAL_EDITION);
            $this->move($forged, $original, self::MOVE_COPY, $merger, $apply);
        };
        $apply ? DB::transaction($run) : $run();

        $this->line(collect($this->counts)->map(fn ($n, $k) => "{$k} {$n}")->implode(', ') ?: 'nothing');
        $this->info($apply ? 'Done.' : 'Dry run: nothing written.');

        return self::SUCCESS;
    }

    /** The one work of this title that has this copy */
    private function workWith(string $title, array $copy): ?Work
    {
        $found = Work::where('primary_title', $title)
            ->whereIn('id', Manuscript::where('library', $copy[0])->where('shelfmark', $copy[1])->select('work_id'))->get();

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

    /** A field changed as a direct edit of the site's is, logged as one («verify» with direct_edit) */
    private function log(Model $record, array $result): void
    {
        AuditLog::create(['user_id' => null, 'auditable_type' => $record::class, 'auditable_id' => $record->id, 'action' => 'verify',
            'old_values' => $result['old'] ?: null, 'new_values' => ($result['new'] ?: []) + ['direct_edit' => true, 'corpus_fix' => self::STEP]]);
    }

    private function clearAuthor(Work $work, SuggestionApplier $applier, bool $apply): void
    {
        if (! $work->author_id && blank($work->author_name)) {
            $this->count('already', "#{$work->id} has no author");

            return;
        }
        $this->count('author', "#{$work->id} «{$work->author_name}» (#{$work->author_id}) → unknown");
        if ($apply) {
            $this->log($work, $applier->apply($work, SuggestionRegistry::field(Work::class, 'author_name'), ['applied_value' => null, 'person_action' => 'clear']));
        }
    }

    private function addRole(Work $work, string $role, Person $person, string $note, ContributorRelations $contributors, bool $apply): void
    {
        if ($work->workPeople()->where('role', $role)->where('person_id', $person->id)->exists()) {
            $this->count('already', "#{$work->id} {$role} {$person->name}");

            return;
        }
        $this->count('role', "#{$work->id} {$role} {$person->name} #{$person->id}");
        if ($apply) {
            $this->log($work, $contributors->addRole($work, $role, $person, null, $note, null));
        }
    }

    private function relate(Work $forged, Work $original, RecordRelations $relations, bool $apply): void
    {
        if (DB::table('work_relations')->where(['work_id' => $forged->id, 'related_work_id' => $original->id, 'type' => 'recension'])->exists()) {
            $this->count('already', "#{$forged->id} recension of #{$original->id}");

            return;
        }
        // The «وابسته است به» a reviewer gave the pair (suggestion 669) is this relation of a kind not told: it gives way,
        // and a rollback of this log puts it back
        $pair = fn ($q) => $q->where(['work_id' => $forged->id, 'related_work_id' => $original->id])
            ->orWhere(fn ($q) => $q->where(['work_id' => $original->id, 'related_work_id' => $forged->id]));
        $vague = DB::table('work_relations')->where('type', 'related')->where($pair)->get()->map(fn ($r) => (array) $r)->all();
        $this->count('relation', "#{$forged->id} recension of #{$original->id}" . ($vague ? ', in place of «related» #' . implode(', #', array_column($vague, 'id')) : ''));
        if ($apply) {
            DB::table('work_relations')->whereIn('id', array_column($vague, 'id'))->delete();
            $result = $relations->add($forged, $original, 'recension', self::RECENSION_NOTE, null);
            if ($vague) {
                $result['old']['removed_record_relations'] = ['table' => 'work_relations', 'rows' => $vague];
            }
            $this->log($forged, $result);
        }
    }

    /** @param  callable  $due  whether the field, with this old value, is still to be written */
    private function edit(Work $work, string $name, string $value, SuggestionApplier $applier, bool $apply, callable $due, ?callable $compose = null): void
    {
        $old = $work->{$name};
        if (! $due($old)) {
            $this->count('already', "#{$work->id} {$name}");

            return;
        }
        $new = $compose ? $compose($old) : $value;
        $this->count('field', "#{$work->id} {$name}: " . mb_substr($new, 0, 70) . '…');
        if ($apply) {
            $this->log($work, $applier->apply($work, SuggestionRegistry::field(Work::class, $name), ['applied_value' => $new]));
        }
    }

    private function move(Work $from, Work $to, array $copy, RecordMerger $merger, bool $apply): void
    {
        $m = $this->copy($from->id, $copy);
        if (! $m) {
            $this->count($this->copy($to->id, $copy) ? 'already' : 'missing', "{$copy[0]} {$copy[1]} → #{$to->id}");

            return;
        }
        $this->count('move', "{$copy[0]} {$copy[1]} #{$m->id} → #{$to->id}");
        if (! $apply) {
            return;
        }
        $result = $merger->moveManuscript($m, $to);
        $m->searchable();
        Work::whereKey([$from->id, $to->id])->searchable();
        AuditLog::create(['user_id' => null, 'auditable_type' => Manuscript::class, 'auditable_id' => $m->id, 'action' => 'verify',
            'old_values' => $result['old'], 'new_values' => $result['new'] + ['corpus_fix' => self::STEP]]);
    }

    /** شریف استرآبادی's «آداب مشق» folds into the forged work; he stays on it as a person of another role */
    private function mergeSharif(Work $forged, Person $sharif, ContributorRelations $contributors, RecordMerger $merger, bool $apply): void
    {
        $found = Work::where('primary_title', self::SHARIF_TITLE)->where('author_id', $sharif->id)->get()
            ->filter(fn (Work $w) => $this->copy($w->id, self::SHARIF_COPY) && Manuscript::where('work_id', $w->id)->count() === 1);
        if ($found->count() !== 1) {
            $this->count($found->isEmpty() && $this->copy($forged->id, self::SHARIF_COPY) ? 'already' : 'missing', '«' . self::SHARIF_TITLE . "» → #{$forged->id}");
        } else {
            $source = $found->first();
            $this->count('merge', "#{$source->id} «" . self::SHARIF_TITLE . "» → #{$forged->id}");
            if ($apply) {
                $result = $merger->mergeWork($source, $forged);
                AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $forged->id, 'action' => 'merge',
                    'old_values' => ['source_id' => $source->id] + $result, 'new_values' => ['target_id' => $forged->id, 'corpus_fix' => self::STEP]]);
            }
        }
        $this->addRole($forged, 'other', $sharif, self::SHARIF_NOTE, $contributors, $apply);
    }
}
