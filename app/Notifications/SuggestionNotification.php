<?php

namespace App\Notifications;

use App\Models\FieldSuggestion;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Shared shape of the suggestion notifications: one title, a few lines and a link, rendered
 * for mail, the in-site list and Telegram. Users get the channels they chose for the type;
 * a route-only notifiable (a guest's email, the reviewers' group) gets the channel it routes.
 */
abstract class SuggestionNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const TYPE = '';

    /** No language is fixed here: each member gets the notice in their own (User::preferredLocale, step 14.646). */
    public function __construct(public FieldSuggestion $suggestion) {}

    abstract protected function title(): string;

    /** @return string[] */
    abstract protected function lines(object $notifiable): array;

    abstract protected function url(object $notifiable): string;

    protected function actionLabel(): string
    {
        return __('مشاهده');
    }

    public function via(object $notifiable): array
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return array_map(fn ($c) => $c === 'telegram' ? TelegramChannel::class : $c, array_keys($notifiable->routes));
        }

        return $notifiable instanceof User ? NotificationPreferences::channelsFor($notifiable, static::TYPE) : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->title() . ' | ' . __('فهارس'))->greeting($this->title());
        foreach ($this->lines($notifiable) as $line) {
            $mail->line($line);
        }
        $mail->action($this->actionLabel(), $this->url($notifiable))->salutation(\App\Models\SiteSetting::text('mail.salutation'));

        if ($notifiable instanceof User) {
            $unsubscribe = URL::signedRoute('notifications.unsubscribe', ['user' => $notifiable->id, 'type' => static::TYPE, 'channel' => 'mail']);
            $mail->line(__('برای قطع این نوع ایمیل: [لغو اشتراک](:unsubscribe) — همۀ تنظیمات اعلان: :settings', ['unsubscribe' => $unsubscribe, 'settings' => route('notifications.settings')]));
        }

        return $mail;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => static::TYPE,
            'title' => $this->title(),
            'body' => implode("\n", $this->lines($notifiable)),
            'url' => $this->url($notifiable),
        ];
    }

    public function toTelegram(object $notifiable): string
    {
        $lines = array_map(fn ($l) => e($l), $this->lines($notifiable));

        return '<b>' . e($this->title()) . "</b>\n\n" . implode("\n", $lines) . "\n\n" . '<a href="' . e($this->url($notifiable)) . '">' . e($this->actionLabel()) . '</a>';
    }

    /** Browser push passes through the browser vendor's service, so it carries the title, the record and the link only. */
    public function toWebPush(object $notifiable, $notification = null): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->title())
            ->body(self::short($this->placeLine(), 120))
            ->icon(asset('images/brand/shamseh-192.png'))
            ->tag(static::TYPE . '-' . $this->suggestion->id)
            ->data(['url' => $this->url($notifiable)])
            ->options(['TTL' => 86400, 'urgency' => 'normal']);
    }

    /** The "where" line: the record, or for site feedback the page it was sent from. */
    protected function placeLine(): string
    {
        if ($this->suggestion->kind === 'feedback') {
            $payload = $this->suggestion->payload ?? [];

            return __('صفحه: :title', ['title' => $payload['title'] ?? $payload['url'] ?? __('نامشخص')]);
        }

        return __('رکورد: :record', ['record' => $this->recordLabel()]);
    }

    protected function recordLabel(): string
    {
        $record = $this->suggestion->suggestable;

        if (! $record) {
            return __('رکورد حذف‌شده');
        }

        // A person or a library is named in the reader's language, as on its page (steps 14.632, 14.642)
        return $record instanceof \App\Models\Person || $record instanceof \App\Models\Library
            ? (string) $record->tr('name')
            : SuggestionRegistry::describe($record)['label'];
    }

    protected function recordUrl(): string
    {
        if ($this->suggestion->kind === 'feedback') {
            return $this->suggestion->place_url ?? route('home');
        }
        $record = $this->suggestion->suggestable;
        if (! $record) {
            return route('home');
        }
        // a correction of a name's form in one language shows on that language's pages (step 14.659)
        $locale = $this->suggestion->locale;

        return $this->suggestion->changedItsLanguageAlone() && \App\Support\Locales::isPublic($locale)
            ? \App\Support\Locales::in($locale, fn () => SuggestionRegistry::describe($record)['url'])
            : SuggestionRegistry::describe($record)['url'];
    }

    /** The name of the field, in the reader's language (the labels are keys, as on «پیشنهادهای من») */
    protected function fieldLabel(): string
    {
        return __($this->suggestion->field_label);
    }

    protected static function short(?string $text, int $limit = 300): string
    {
        return Str::limit(trim((string) $text), $limit) ?: '—';
    }
}
