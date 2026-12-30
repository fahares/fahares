<?php

namespace App\Providers;

use App\Auth\Permissions;
use App\Helpers\SearchHelper;
use App\Suggestions\SuggestionReadings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // route() gives addresses in the language of the page being built (backlog item 138)
        $this->app->extend('url', fn ($url) => \App\Routing\LocalizedUrlGenerator::from($url));
        // The site's mailbox of letters to its address (step 14.697)
        $this->app->bind(\App\Messaging\Inbox\Mailbox::class, fn () => new \App\Messaging\Inbox\ImapMailbox((array) config('notifications.inbox')));
        // The language model mt:translate sends the long texts to (step 14.709); tests bind a fake
        $this->app->bind(\App\Support\MachineTranslation\Translator::class,
            fn () => new \App\Support\MachineTranslation\ClaudeTranslator((string) config('services.anthropic.key')));
        // ...and the one notes:triage asks about readers' notes (step 14.760)
        $this->app->bind(\App\Suggestions\Triage\NoteTriager::class,
            fn () => new \App\Suggestions\Triage\ClaudeNoteTriager((string) config('services.anthropic.key')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The review connector's sign-in (step 14.892): only a reviewer is asked to let an assistant in, a token lasts
        // a working day and is renewed for a month
        \Laravel\Passport\Passport::authorizationView(function (array $parameters) {
            abort_unless((bool) $parameters['user']?->can('suggestions.review'), 403, 'این اتصال فقط برای بازبینان پیشنهادهاست.');

            return view('admin.mcp.authorize', $parameters);
        });
        \Laravel\Passport\Passport::tokensExpireIn(\Carbon\CarbonInterval::hours(12));
        \Laravel\Passport\Passport::refreshTokensExpireIn(\Carbon\CarbonInterval::days(30));

        // a reviewer's decision about a copy's scribe reaches the statement model in the same request (step 14.873)
        \App\Models\AuditLog::created(fn (\App\Models\AuditLog $log) => \App\Statements\Decided::logged($log));
        // and a suggestion about a scribe kept as «قول دیگر», which changes no column (step 14.906)
        \App\Models\FieldSuggestion::saved(fn (\App\Models\FieldSuggestion $suggestion) => \App\Statements\Decided::suggestion($suggestion));

        // the reviewer is told when an author's own copy and the author of its work part ways (step 14.926)
        \App\Models\Work::updated(fn (\App\Models\Work $work) => \App\Statements\AutographWarning::workSaved($work));
        \App\Models\Manuscript::updated(fn (\App\Models\Manuscript $copy) => \App\Statements\AutographWarning::copySaved($copy));

        // an error page of an address no route matched speaks the language of its prefix (step 14.747)
        View::creator(['errors::*', 'errors.*'], fn () => \App\Support\Locales::ofUnmatchedAddress(request()));

        // The columns of one date (App\Support\DateSpan) under a prefix: `$table->dateSpan('stay')` for a new date,
        // `$table->dateSpanKind('copy_date')` for a date that has its outer years, certainty and hedge already
        Blueprint::macro('dateSpanKind', function (string $prefix) {
            /** @var Blueprint $this */
            $this->string("{$prefix}_kind", 8)->nullable()->after("{$prefix}_to");
            $this->unsignedSmallInteger("{$prefix}_start_to")->nullable()->after("{$prefix}_kind");
            $this->unsignedSmallInteger("{$prefix}_end_from")->nullable()->after("{$prefix}_start_to");
        });
        Blueprint::macro('dateSpan', function (string $prefix) {
            /** @var Blueprint $this */
            $this->unsignedSmallInteger("{$prefix}_from")->nullable();
            $this->unsignedSmallInteger("{$prefix}_to")->nullable();
            // not dateSpanKind: «after» has no place in the making of a table (step 14.218)
            $this->string("{$prefix}_kind", 8)->nullable();
            $this->unsignedSmallInteger("{$prefix}_start_to")->nullable();
            $this->unsignedSmallInteger("{$prefix}_end_from")->nullable();
            $this->string("{$prefix}_certainty", 20)->nullable();
            $this->string("{$prefix}_hedge_raw", 60)->nullable();
        });

        // A reviewer's decision on a queue's item goes to the audit log (step 14.611)
        foreach (array_keys(\App\Observers\ReviewDecisions::MODELS) as $class) {
            $class::observe(\App\Observers\ReviewDecisions::class);
        }

        // A source's entry that moves to another record, or whose tie is confirmed or rejected, makes the statements of
        // its records stale (backlog item 206, step 14.799)
        \App\Models\SourceEntry::observe(\App\Statements\EntryObserver::class);

        // The access matrix's permissions answer as Gate abilities; any other ability falls through to its own gate or policy
        Gate::before(fn ($user, string $ability) => Permissions::exists($ability) ? $user->hasPermission($ability) : null);

        Blade::directive('highlight', function ($expression) {
            return "<?php echo \App\Helpers\SearchHelper::highlight({$expression}); ?>";
        });

        // The site's own dates in the calendar and digits of the page's language (App\Support\LocalDate)
        Blade::directive('jdate', fn ($expression) => "<?php echo e(\App\Support\LocalDate::format({$expression})); ?>");
        // The language of a piece of data, as ` lang="fa"`, on a page of another language (App\Support\DataLang)
        Blade::directive('datalang', fn ($expression) => "<?php echo \App\Support\DataLang::attr({$expression}); ?>");
        Blade::directive('jago', fn ($expression) => "<?php echo e(\App\Support\LocalDate::ago({$expression})); ?>");

        // The two emails of signing up and of a lost password, with the texts of the panel (App\Notifications\EmailTexts)
        VerifyEmail::toMailUsing(fn ($notifiable, string $url) => \App\Notifications\EmailTexts::verify($notifiable, $url));
        ResetPassword::toMailUsing(fn ($notifiable, string $token) => \App\Notifications\EmailTexts::reset($notifiable,
            route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()])));

        // Record pages share the readings of their fields so the per-field badges and the readings list can show them
        $records = ['manuscripts.show' => 'manuscript', 'works.show' => 'work', 'people.show' => 'person', 'libraries.show' => 'library', 'sources.show' => 'source',
            'subjects.show' => 'subject', 'catalogers.show' => 'cataloger'];
        View::composer(array_keys($records), function ($view) use ($records) {
            $record = $view->getData()[$records[$view->name()]] ?? null;
            View::share('suggestionReadings', $record ? SuggestionReadings::for($record) : collect());
            // Published research notes, in approval order (see NoteTypes)
            View::share('researchNotes', $record ? \App\Models\FieldSuggestion::where('suggestable_type', $record::class)
                ->where('suggestable_id', $record->getKey())->where('kind', 'note')->where('status', 'approved')
                ->with('user')->orderBy('reviewed_at')->orderBy('id')->get() : collect());
        });
    }
}

if (!function_exists('highlight_search')) {
    function highlight_search(?string $text, ?string $query): string
    {
        return \App\Helpers\SearchHelper::highlight($text, $query);
    }
}

