<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Work;
use App\Support\DateEstimates\EstimateText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives Fankha's collective entries their entry status (step 14.467, backlog item 130, point 4). Step 14.7 moved a
 * label into works.entry_status only where the description was that label alone («غیر همانند:»); these are left:
 *
 * - LABELS: the label within a sentence of the entry («ناشناخته و ظاهراً غیر همانند:», «نامعلوم و بعضاً همانند:»,
 *   «چندین رساله ناشناس غیر همانند.»), read from the entry's text (its Fankha entry's text), the first rule that matches.
 * - COLLECTIVE: a genre heading of no label that gathers many works («اشعار», «منشآت», «مرقع», «قباله نکاح»…),
 *   the list the user approved, found by id and exact title (the ids are production's, read from its copy).
 *
 * Only a work of no entry status is labelled; each change is logged («update», with corpus_fix) and its rollback
 * puts the status back to none. Then every work of Work::UNDATED_ENTRY_STATUSES loses the estimated date of
 * composition it had (EstimateText::undatedWorks), which fahares:estimate-dates no longer makes, and goes to the search
 * index again. Without --apply nothing is written; a second run finds nothing to do.
 */
class LabelEntryStatusesCommand extends Command
{
    protected $signature = 'works:label-entry-statuses {--apply : Write; without it the command only reports} {--list : List each work labelled}';

    protected $description = 'Give Fankha\'s collective entries their entry status and take away their estimated date of composition (step 14.467)';

    public const STEP = 'label-entry-statuses (step 14.467)';

    /** status => pattern on the entry's text; the first that matches */
    public const LABELS = [
        'probably_heterogeneous' => '/(ظاهرا|ظاهراً|احتمالا|احتمالاً|شاید)\s*(و\s*)?غ[یي]ر\s*همانند/u',
        'heterogeneous' => '/غ[یي]ر\s*همانند/u',
        'partly_similar' => '/(بعضا|بعضاً)\s*همانند/u',
        'similarity_unknown' => '/همانندی\s*نامعلوم/u',
    ];

    /** id => exact title: the genre headings, of no author */
    public const COLLECTIVE = [
        5842 => 'اشعار', 5844 => 'اشعار', 5845 => 'اشعار', 5846 => 'اشعار', 5847 => 'اشعار', 5850 => 'اشعار', 5851 => 'اشعار', 5852 => 'اشعار',
        3853 => 'ادعية', 3854 => 'ادعية',
        66950 => 'نامه ها', 66951 => 'نامه ها', 66952 => 'نامه‌ها',
        65073 => 'منشآت', 65076 => 'منشآت', 65077 => 'منشآت', 65078 => 'منشآت',
        63370 => 'المکاتیب', 63371 => 'مکاتیب', 58766 => 'مراسلات',
        58967 => 'مرقع', 58968 => 'مرقع', 58969 => 'مرقع',
        58725 => 'مراثی', 63828 => 'مناجات', 56845 => 'مجالس',
        5595 => 'اسناد', 48652 => 'فرمان', 50809 => 'قباله نکاح', 50878 => 'قبوض', 51053 => 'قرارداد', 51055 => 'قرارنامه',
        47169 => 'عهدنامه‌ها', 24825 => 'حکم وزارت خارجه', 28201 => 'دفتر شرعیات', 54955 => 'گزارشهای هفتگی',
        52689 => 'کتابچه ثبت فرامین', 52708 => 'کتابچه جمع و خرج', 52729 => 'کتابچه دخل و خرج', 52736 => 'کتابچه دستور العمل', 52820 => 'کتابچه مفاصا حساب',
        71291 => 'یادداشتها', 71300 => 'یادداشت‌های روزانه', 55000 => 'گفتارهای پراکنده',
        48794 => 'فرهنگ عربی به فارسی', 45537 => 'عرفانی (رساله)', 49723 => 'الفوائد', 4205 => 'الاربعون حديثا',
        42875 => 'الصحيفة السجادية (ترجمه)', 50935 => SplitQuranTranslationsCommand::REMAINDER_TITLE,
    ];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $changes = [];
        $missing = [];

        foreach (self::COLLECTIVE as $id => $title) {
            $work = Work::find($id);
            if (! $work || $work->primary_title !== $title || $work->author_id !== null) {
                $missing[] = "#{$id} «{$title}»";
            } elseif ($work->entry_status === null) {
                $changes[$id] = [$work, 'collective'];
            }
        }
        // the entry's text is its Fankha entry's (EntryColumns, step 14.399)
        \App\Support\EntryColumns::query('works', ['id', 'primary_title', 'raw_text', 'entry_status', 'manuscripts_count'])
            ->whereNull('works.entry_status')->whereNotNull('fe.entry_text')
            ->chunkById(5000, function ($works) use (&$changes) {
                foreach ($works as $work) {
                    if (isset($changes[$work->id])) {
                        continue;
                    }
                    foreach (self::LABELS as $status => $pattern) {
                        if (preg_match($pattern, $work->raw_text)) {
                            $changes[$work->id] = [$work, $status];
                            break;
                        }
                    }
                }
            }, 'works.id', 'id');

        $byStatus = collect($changes)->groupBy(fn ($c) => $c[1]);
        foreach ($byStatus as $status => $rows) {
            $this->line(sprintf('%s: %d works, %d copies', $status, $rows->count(), $rows->sum(fn ($c) => $c[0]->manuscripts_count)));
            if ($this->option('list')) {
                foreach ($rows as [$work]) {
                    $this->line("  #{$work->id} «{$work->primary_title}» ({$work->manuscripts_count})");
                }
            }
        }
        foreach ($missing as $line) {
            $this->warn("not found or changed: {$line}");
        }
        $undated = fn () => DB::table('date_estimates')->where('subject_type', 'work')->where('field', 'composition')
            ->whereIn('subject_id', EstimateText::undatedWorks());
        $this->line(sprintf('estimates of composition of works with no date to take away: %d (before labelling)', $undated()->count()));

        if (! $apply) {
            $this->info(sprintf('Dry run: nothing written; %d works to label.', count($changes)));

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as [$work, $status]) {
                Work::whereKey($work->id)->whereNull('entry_status')->update(['entry_status' => $status]);
                AuditLog::create(['user_id' => null, 'auditable_type' => Work::class, 'auditable_id' => $work->id, 'action' => 'update',
                    'old_values' => ['entry_status' => null], 'new_values' => ['entry_status' => $status, 'corpus_fix' => self::STEP]]);
            }
        });
        // derived data, made again each night: not logged
        $ids = $undated()->pluck('subject_id')->all();
        foreach (array_chunk($ids, 1000) as $chunk) {
            DB::table('date_estimates')->where('subject_type', 'work')->where('field', 'composition')->whereIn('subject_id', $chunk)->delete();
        }
        foreach (array_chunk(array_values(array_unique(array_merge($ids, array_keys($changes)))), 500) as $chunk) {
            Work::whereIn('id', $chunk)->get()->searchable();
        }
        $this->info(sprintf('Labelled %d works; took away %d estimates of composition.', count($changes), count($ids)));

        return self::SUCCESS;
    }
}
