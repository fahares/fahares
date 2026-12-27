<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Visit stats (backlog item 103): the page views noted in the last minutes go into page_views; first, so the
// queue worker below, which may run for 50 seconds, does not hold them back
Schedule::command('fahares:flush-page-views')->everyMinute()->withoutOverlapping(5);
// The 404s and the route timings (step 14.535); once a day the rows past a year are dropped
Schedule::command('fahares:flush-site-metrics')->everyMinute()->withoutOverlapping(5);
Schedule::command('fahares:flush-site-metrics --prune')->dailyAt('05:20')->withoutOverlapping(10);
// The admins are told of a surge of crawlers or of load (step 14.815)
Schedule::call(fn () => \App\Support\SurgeWatch::run())->name('visits:surge-watch')->everyFiveMinutes();
// and each night the past day is folded into daily counts
Schedule::command('fahares:aggregate-page-views')->dailyAt('00:20')->timezone('Asia/Tehran')->withoutOverlapping(30);

// Run every minute by a Coolify scheduled task (`php artisan schedule:run`): the queue holds
// notifications, and this drains it without a long-running worker process
Schedule::command('queue:work --stop-when-empty --tries=3 --max-time=50')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::command('queue:prune-failed --hours=720')->daily();

// Letters of signed-up users to the site's email address, filed as messages to the staff (step 14.697)
Schedule::command('messages:fetch-inbox')->everyMinute()->withoutOverlapping(5)->when(fn () => (bool) config('notifications.inbox.host'));

// How far the copies stand on their libraries' own printed catalogues (item 147, step 14.256): the report the insights
// page and the library pages read from the cache. It reads all copies and their first-hand entries (some 25 s), so
// once a night, after the day's `sources:read-copy-lines` runs and before the insights build
Schedule::command('fahares:firsthand-coverage')->dailyAt('03:10')->withoutOverlapping(30);

// Figures of the insights page (/insights): heavy queries, so built once a night, not per view
Schedule::command('fahares:build-insights')->dailyAt('03:30')->withoutOverlapping(30);

// The admin queues «بازبینی اشخاص» (item 78): new namesake groups and mixed records after the day's
// merges, splits and imports; after the insights build, so the two heavy jobs do not overlap
Schedule::command('fahares:refresh-person-reviews')->dailyAt('04:15')->withoutOverlapping(30);

// The counts and the author and scribe flags of people (step 14.153): the hooks keep them as records are edited;
// this mends what a bulk command changed, before the person reviews above read them
Schedule::command('fahares:sync-person-roles --apply --show=0')->dailyAt('04:00')->withoutOverlapping(30);

// The estimates of undocumented dates and the list of conflicting dates (step 14.166): rebuilt after the night's
// other jobs, from the dates and ties as the day's edits left them. It writes only date_estimates and date_conflicts
Schedule::command('fahares:estimate-dates --apply')->dailyAt('04:40')->withoutOverlapping(30);

// Notifications (backlog item 25): the daily digest in the morning, Tehran time, and the weekly reminder of
// suggestions left unreviewed on Saturday morning
// The desk notes on pieces of source text whose text has changed (step 14.570)
Schedule::command('desk:check-anchors')->dailyAt('05:40')->withoutOverlapping(30);
// The new results of the desks' saved searches and the news of their followed records (step 14.569), before the digest
Schedule::command('desk:check-follows')->dailyAt('06:30')->timezone('Asia/Tehran')->withoutOverlapping(60);
Schedule::command('notifications:digest')->dailyAt('07:30')->timezone('Asia/Tehran')->withoutOverlapping(30);
Schedule::command('notifications:stale-suggestions')->saturdays()->at('08:00')->timezone('Asia/Tehran');
// ...and the machine matches still unreviewed (backlog item 82)
Schedule::command('notifications:unreviewed-data')->saturdays()->at('08:15')->timezone('Asia/Tehran');
// Reviewers' questions on suggestions (backlog item 91): reminders and expired deadlines, before the working day
Schedule::command('notifications:suggestion-questions')->dailyAt('07:00')->timezone('Asia/Tehran');

// After a search index alert, the admins hear once that it answers again
Schedule::call(fn () => \App\Notifications\SystemNotices::checkSearchRecovered())->name('notices:search-recovered')->everyFiveMinutes();

// Search stats (backlog item 83): searches older than a year are dropped
Schedule::command('model:prune', ['--model' => [\App\Models\SearchLog::class]])->dailyAt('05:00');

// Queued search exports (backlog item 83) are kept for a week
Schedule::call(function () {
    $disk = \Illuminate\Support\Facades\Storage::disk('public');
    foreach ($disk->files(\App\Support\SearchExport::DIRECTORY) as $file) {
        if ($disk->lastModified($file) < now()->subDays(\App\Support\SearchExport::KEEP_DAYS)->getTimestamp()) {
            $disk->delete($file);
        }
    }
})->name('search-exports:prune')->dailyAt('05:10');
// ...and the temporary folders of xlsx exports whose process was killed (php-fpm's timeout, the OOM killer) before it
// removed them: a leftover in /tmp blocks the release push (step 14.243)
Schedule::command('fahares:prune-export-temp')->hourly()->withoutOverlapping(10);

// The Arabic translations of long texts (step 14.709, backlog item 138): what the editors changed or added during
// the day goes to the model at night as one Message Batch, a capped number of texts a run; off until the key is set
Schedule::command('mt:translate --write')->dailyAt('02:40')->timezone('Asia/Tehran')->withoutOverlapping(120)
    ->when(fn () => filled(config('services.anthropic.key')) && \App\Support\MachineTranslations::enabled('ar'));
// ...and each hour the answers of a batch that has ended are read, so they land within an hour or two of being ready;
// when no batch is open it costs no request to the API
Schedule::command('mt:translate --write --collect-only')->hourly()->withoutOverlapping(120)
    ->when(fn () => filled(config('services.anthropic.key')) && \App\Models\MachineTranslationBatch::where('status', \App\Models\MachineTranslationBatch::OPEN)->exists());

// Readers' published notes on a source's text are read by a language model each hour, which drafts suggestions from
// those that show a mistake in the data (step 14.760); a note is read once, so most hours cost nothing
Schedule::command('notes:triage --write')->hourly()->withoutOverlapping(60)
    ->when(fn () => filled(config('services.anthropic.key')) && \App\Models\Note::where('triage', 'pending')->exists());

// The statement model's shadow period (backlog item 206, step 14.845): each night the attestations are brought in step
// with what today's code wrote in the records' columns, the statements of what changed are built again, and the
// records that changed are compared with their columns; once a week every copy is compared. Nothing runs before the
// baseline has been taken by hand (`statements:nightly --all --baseline`): the first run is a person's, not the scheduler's.
Schedule::command('statements:nightly')->dailyAt('01:10')->timezone('Asia/Tehran')->withoutOverlapping(120)
    ->when(fn () => \App\Statements\ShadowLog::begun());
Schedule::command('statements:nightly --all --no-fill')->fridays()->at('02:00')->timezone('Asia/Tehran')->withoutOverlapping(180)
    ->when(fn () => \App\Statements\ShadowLog::begun());
