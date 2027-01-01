<?php

namespace App\Suggestions;

use App\Models\Library;
use App\Models\Manuscript;
use App\Models\ManuscriptNote;
use App\Models\ManuscriptReview;
use App\Models\Source;
use App\Models\SourceEntry;
use App\Support\Fa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A reviewer's decision on a question of the queue «نسخه‌های ترکیه» (step 14.973, backlog item 167): records of
 * «حافظۀ ملی» the import left out, because the reading could not say which work they are of (kind work), which library
 * of Konya has them (library) or whether their shelfmark is right (shelfmark). The copies the reviewer ticks are made
 * here as catalogs:import-copies and catalogs:enrich-copies make theirs (their record in metadata.nlai, their entry in
 * the source, the catalogue's notes), or are left out; the others stay in the question.
 *
 * Each copy has its «create» entry in the audit log, and is taken back there; reopen() then brings it back here.
 */
class NlaiCopyDecision
{
    public const TYPE = 'nlai_copy';

    public const SOURCE = 'nlai-hafeze';

    public const KINDS = ['work' => 'کدام اثر؟', 'library' => 'کدام کتابخانه؟', 'shelfmark' => 'کدام شماره؟'];

    /** The copies of the question no one has decided on, by record. */
    public static function pending(ManuscriptReview $review): array
    {
        return array_diff_key(array_column($review->suggestion['copies'] ?? [], null, 'record'), $review->decision['copies'] ?? []);
    }

    /**
     * Makes the ticked copies.
     *
     * @param  list<string>  $records
     * @param  array  $choice  work («new», «other» or the id of a candidate), work_id (of «other»), work_title, author_id,
     *                         author_name, author_new, confirm_people; library_id; shelfmark; confirm_duplicate
     * @return list<int> the copies made
     */
    public function make(ManuscriptReview $review, array $records, array $choice, ?int $userId, ?string $ip = null): array
    {
        // a copy is indexed about four times while it is made, and its work with all its copies: once is enough
        return HeldIndexEngine::during(fn () => DB::transaction(function () use ($review, $records, $choice, $userId, $ip) {
            [$review, $copies] = $this->take($review, $records);
            $source = Source::where('code', self::SOURCE)->first() ?? throw new InvalidArgumentException('منبع «حافظۀ ملی» در سایت نیست.');
            $kind = $review->suggestion['kind'];
            $work = $kind === 'work' ? $this->work($review, $choice) : null;
            $libraries = $done = $made = [];
            foreach ($copies as $record => $copy) {
                $library = $libraries[$copy['library']] ??= $this->library($review, $copy, $choice);
                $form = $this->form($copy, $library, $kind === 'shelfmark' ? trim((string) ($choice['shelfmark'] ?? '')) : $copy['shelfmark'])
                    + ($work ?? ['work_mode' => 'existing', 'work_id' => $copy['work_id'] ?? null]);
                $this->refuseTwin($form, $copy, $source, ! empty($choice['confirm_duplicate']));
                $manuscript = app(ManuscriptCreator::class)->create($form, $userId, $ip);
                $this->complete($manuscript, $copy, $source);
                if (($form['work_mode'] ?? null) === 'new') {
                    $this->describeWork($manuscript, $review->suggestion['new'] ?? []);
                    // the other copies go under the work the first one made
                    $work = ['work_mode' => 'existing', 'work_id' => $manuscript->work_id];
                }
                $made[] = $manuscript->id;
                $done[$record] = ['manuscript_id' => $manuscript->id, 'work_id' => $manuscript->work_id];
            }
            $this->close($review, $done, $userId);
            Cache::forget('sources:shelf');
            \App\Http\Controllers\SourceController::forgetLinked((int) $source->id);

            return $made;
        }));
    }

    /** «وارد نشود»: the ticked copies stay off the site. */
    public function leaveOut(ManuscriptReview $review, array $records, ?int $userId): void
    {
        DB::transaction(function () use ($review, $records, $userId) {
            [$review, $copies] = $this->take($review, $records);
            $this->close($review, array_map(fn () => ['left_out' => true], $copies), $userId);
        });
    }

    /** Back in the queue: the copies left out, and those since taken back in the audit log. */
    public function reopen(ManuscriptReview $review): int
    {
        return DB::transaction(function () use ($review) {
            $review = ManuscriptReview::lockForUpdate()->findOrFail($review->id);
            $done = $review->decision['copies'] ?? [];
            $alive = Manuscript::whereIn('id', array_filter(array_column($done, 'manuscript_id')))->pluck('id')->flip();
            $kept = array_filter($done, fn ($d) => isset($d['manuscript_id'], $alive[$d['manuscript_id']]));
            if (count($kept) < count($done)) {
                $review->update(['status' => 'open', 'decision' => $kept ? ['copies' => $kept] : null]);
            }

            return count($done) - count($kept);
        });
    }

    /** @return array{0: ManuscriptReview, 1: array<string, array>} the question, locked against a second click, and its ticked copies */
    private function take(ManuscriptReview $review, array $records): array
    {
        $review = ManuscriptReview::lockForUpdate()->findOrFail($review->id);
        $copies = array_intersect_key(self::pending($review), array_flip($records));
        if (! $copies) {
            throw new InvalidArgumentException('نسخه‌ای انتخاب نشده است، یا دربارۀ آن پیش‌تر تصمیم گرفته شده.');
        }

        return [$review, $copies];
    }

    private function close(ManuscriptReview $review, array $done, ?int $userId): void
    {
        $done += $review->decision['copies'] ?? [];
        $left = count($review->suggestion['copies']) - count($done);
        $review->update(['decision' => ['copies' => $done], 'decided_by' => $userId, 'decided_at' => now(),
            'status' => $left ? 'open' : (array_filter(array_column($done, 'manuscript_id')) ? 'fixed' : 'kept')]);
    }

    /** The fields of ManuscriptCreator's form that say the work. */
    private function work(ManuscriptReview $review, array $choice): array
    {
        $picked = (string) ($choice['work'] ?? '');
        if ($picked !== 'new') {
            $id = (int) ($picked === 'other' ? ($choice['work_id'] ?? 0) : $picked);

            return ['work_mode' => 'existing', 'work_id' => $id ?: throw new InvalidArgumentException('اثر را انتخاب کنید.')];
        }
        $name = trim((string) ($choice['author_name'] ?? ''));
        if (empty($choice['author_id']) && ! empty($choice['author_new']) && empty($choice['confirm_people'])
            && ($same = app(RecordCreator::class)->personDuplicates($name))->isNotEmpty()) {
            throw new InvalidArgumentException('شخصی با این نام در سایت هست: ' . $same->take(5)->map(fn ($p) => "{$p->name} (#" . Fa::digits((string) $p->id) . ')')->implode('، ')
                . '. اگر همان است، او را انتخاب کنید؛ وگرنه «شخص دیگری است» را تیک بزنید.');
        }

        return ['work_mode' => 'new', 'work_title' => $choice['work_title'] ?? null, 'author_id' => $choice['author_id'] ?? null,
            'author_name' => $name ?: null, 'author_new' => ! empty($choice['author_new'])];
    }

    private function library(ManuscriptReview $review, array $copy, array $choice): Library
    {
        if ($review->suggestion['kind'] === 'library') {
            return Library::find($choice['library_id'] ?? 0) ?? throw new InvalidArgumentException('کتابخانه را انتخاب کنید.');
        }
        $row = $review->suggestion['libraries'][$copy['library']];

        return Library::firstOrCreate(['slug' => $row['slug']], $row + ['manuscripts_count' => 0]);
    }

    private function form(array $copy, Library $library, string $shelfmark): array
    {
        return ['library_id' => $library->id, 'shelfmark' => $shelfmark, 'source_kind' => $copy['source_kind'], 'source_url' => $copy['source_url'],
            'source_text' => $copy['source_text']] + $copy['fields'];
    }

    /** The record may be on the site by now, or another record of the same copy. */
    private function refuseTwin(array $form, array $copy, Source $source, bool $confirmed): void
    {
        if (SourceEntry::where('source_id', $source->id)->where('citable_type', Manuscript::class)->where('url', $copy['source_url'])->exists()) {
            throw new InvalidArgumentException("رکورد {$copy['record']} پیش‌تر وارد سایت شده است.");
        }
        $twin = $confirmed || $form['work_mode'] !== 'existing' ? null
            : app(ManuscriptCreator::class)->duplicates($form['library_id'], $form['shelfmark'])->firstWhere('work_id', $form['work_id']);
        if ($twin) {
            throw new InvalidArgumentException("نسخه‌ای از همین اثر با شمارۀ {$form['shelfmark']} در سایت هست (#" . Fa::digits((string) $twin->id)
                . '). اگر نسخۀ دیگری است، «با همان شماره ساخته شود» را تیک بزنید.');
        }
    }

    /** What the import gives a copy beside the form's fields: its record, its entry in the source and the catalogue's notes. */
    private function complete(Manuscript $manuscript, array $copy, Source $source): void
    {
        $manuscript->update(['metadata' => ['nlai' => $copy['nlai']] + ($manuscript->metadata ?? [])]);
        foreach ($copy['notes'] ?? [] as $i => $note) {
            ManuscriptNote::create($note + ['manuscript_id' => $manuscript->id, 'position' => $i + 1, 'typed_by' => 'catalogue', 'lang' => 'fa']);
        }
        SourceEntry::create(['citable_type' => Manuscript::class, 'citable_id' => $manuscript->id, 'source_id' => $source->id, 'url' => $copy['source_url'],
            'text_status' => SourceEntry::TEXT_NONE, 'role' => SourceEntry::ROLE_ENTRY, 'origin' => SourceEntry::ORIGIN_CATALOGUE,
            'status' => SourceEntry::STATUS_VERIFIED, 'reviewed_at' => now()]);
    }

    /** A new work takes the subject and language its records give. */
    private function describeWork(Manuscript $manuscript, array $new): void
    {
        $manuscript->work->update(array_filter(['subject_summary' => $new['subject'] ?? null, 'language_summary' => $new['language'] ?? null]));
        app(RecordCreator::class)->linkTerms($manuscript->work);
    }
}
