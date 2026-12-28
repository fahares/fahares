<?php

namespace App\Providers;

use App\Auth\Permissions;
use App\Helpers\SearchHelper;
use App\Suggestions\SuggestionReadings;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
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
        // a reviewer's decision about a copy's scribe reaches the statement model in the same request (step 14.873)
        \App\Models\AuditLog::created(fn (\App\Models\AuditLog $log) => \App\Statements\Decided::logged($log));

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

        // The verification email in Persian, in the site's RTL mail layout
        VerifyEmail::toMailUsing(fn ($notifiable, string $url) => (new MailMessage)
            ->subject(__('تأیید ایمیل') . ' | ' . __('فهارس'))
            ->greeting(__('تأیید نشانی ایمیل'))
            ->line(__(':name گرامی، برای تأیید این نشانی ایمیل در فهارس روی دکمۀ زیر بزنید.', ['name' => \App\Support\AccountName::forMail($notifiable->name)]))
            ->line(__('پس از تأیید، پیشنهادهایی که پیش‌تر بدون ورود و با همین ایمیل فرستاده‌اید به حساب شما وصل می‌شوند.'))
            ->action(__('تأیید ایمیل'), $url)
            ->line(__('این پیوند تا ۶۰ دقیقه معتبر است. اگر در فهارس حساب نساخته‌اید، این ایمیل را نادیده بگیرید.'))
            ->salutation(\App\Models\SiteSetting::text('mail.salutation')));

        ResetPassword::toMailUsing(fn ($notifiable, string $token) => (new MailMessage)
            ->subject(__('بازیابی گذرواژه') . ' | ' . __('فهارس'))
            ->greeting(__('بازیابی گذرواژه'))
            ->line(__(':name گرامی، درخواست بازیابی گذرواژۀ حساب شما در فهارس ثبت شد.', ['name' => \App\Support\AccountName::forMail($notifiable->name)]))
            ->action(__('تعیین گذرواژۀ تازه'), route('password.reset', ['token' => $token, 'email' => $notifiable->getEmailForPasswordReset()]))
            ->line(__('این پیوند تا ۶۰ دقیقه معتبر است. اگر شما این درخواست را نداده‌اید، این ایمیل را نادیده بگیرید؛ گذرواژۀ شما تغییر نمی‌کند.'))
            ->salutation(\App\Models\SiteSetting::text('mail.salutation')));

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

