<?php

namespace App\Observers;

use App\Auth\Permissions;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Notice;
use App\Notifications\NotificationPreferences;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Account changes that are told whatever path made them (backlog item 25): a role or verified-scholar change to
 * the user and, for a role, to the admins; an email or password change to the user, the old email included.
 */
class UserNotices
{
    public function updated(User $user): void
    {
        try {
            if ($user->wasChanged('role')) {
                $this->roleChanged($user, (string) $user->getOriginal('role'));
            } elseif ($user->wasChanged('is_verified_scholar') && $user->is_verified_scholar) {
                $this->notifyUser($user, 'account.role', fn () => [__('حساب شما تأیید شد'), [__('حساب شما در فهارس به‌عنوان «پژوهشگر تأییدشده» تأیید شد.')], route('my.suggestions')]);
            }
            if ($user->wasChanged('email') || $user->wasChanged('password')) {
                $this->securityChanged($user);
            }
        } catch (\Throwable $e) {
            Log::warning('Account notice failed: ' . $e->getMessage());
        }
    }

    private function roleChanged(User $user, string $old): void
    {
        $labels = Role::options();
        $from = $labels[$old] ?? $old;
        $to = $labels[$user->role] ?? $user->role;
        $by = auth()->user();
        $lines = ["نقش {$user->name} ({$user->email}) از «{$from}» به «{$to}» تغییر کرد.", 'به دست: ' . ($by ? $by->name : 'خط فرمان سرور')];
        if (in_array($user->role, [Permissions::SUPER_ROLE, 'editor'], true)) {
            $lines[] = 'این نقش به پنل مدیریت دسترسی دارد.';
        }
        NotificationPreferences::broadcast('user.role_changed', new Notice('user.role_changed', 'تغییر نقش کاربر', $lines, route('admin.users.edit', $user), 'صفحۀ کاربر در پنل'));

        $this->notifyUser($user, 'account.role', fn () => [__('نقش حساب شما تغییر کرد'), [__('نقش حساب شما در فهارس از «:from» به «:to» تغییر کرد.', ['from' => __($from), 'to' => __($to)])], route('notifications.settings')]);
    }

    /**
     * A user's own exceptions to their role changed (backlog item 84): told like a role change.
     *
     * @param  array{granted: list<string>, denied: list<string>, cleared: list<string>}  $changes
     */
    public static function permissionsChanged(User $user, array $changes): void
    {
        try {
            $names = fn (array $keys) => implode(__('، '), array_map(fn ($key) => '«' . Permissions::label($key) . '»', $keys));
            $mine = fn () => array_values(array_filter([
                $changes['granted'] ? __('داده شد: :names', ['names' => $names($changes['granted'])]) : null,
                $changes['denied'] ? __('گرفته شد: :names', ['names' => $names($changes['denied'])]) : null,
                $changes['cleared'] ? __('به پیروی از نقش برگشت: :names', ['names' => $names($changes['cleared'])]) : null,
            ]));
            $by = auth()->user();
            $lines = ["دسترسی ویژۀ {$user->name} ({$user->email}) تغییر کرد.", ...\App\Support\Locales::in('fa', $mine), 'به دست: ' . ($by ? $by->name : 'خط فرمان سرور')];
            if (in_array('panel.access', $changes['granted'], true)) {
                $lines[] = 'این کاربر اکنون به پنل مدیریت دسترسی دارد.';
            }
            NotificationPreferences::broadcast('user.role_changed', new Notice('user.role_changed', 'تغییر دسترسی ویژۀ کاربر', $lines, route('admin.users.edit', $user), 'صفحۀ کاربر در پنل'));
            (new self)->notifyUser($user, 'account.role', fn () => [__('دسترسی حساب شما تغییر کرد'), [__('دسترسی حساب شما در فهارس، جدا از نقش آن، تغییر کرد.'), ...$mine()], route('notifications.settings')]);
        } catch (\Throwable $e) {
            Log::warning('Account notice failed: ' . $e->getMessage());
        }
    }

    private function securityChanged(User $user): void
    {
        $email = $user->wasChanged('email');
        $notice = $user->inLanguage(fn () => new Notice('account.security', __($email ? 'تغییر ایمیل حساب' : 'تغییر گذرواژۀ حساب'), [
            __($email ? 'ایمیل حساب شما در فهارس در :date تغییر کرد.' : 'گذرواژۀ حساب شما در فهارس در :date تغییر کرد.', ['date' => \App\Support\LocalDate::format(now())]),
            __('اگر این کار را شما نکرده‌اید، بی‌درنگ گذرواژه را بازیابی کنید و به ما خبر دهید.'),
        ], route('password.request'), __('بازیابی گذرواژه')));
        $user->notify($notice);
        // The old address hears of an email change too: it is the one an intruder would have replaced
        $old = $user->getOriginal('email');
        if ($user->wasChanged('email') && $old) {
            Notification::route('mail', $old)->notify($notice);
        }
    }

    /** @param  callable(): array{0: string, 1: array, 2: string}  $build  [title, lines, url], built in the user's language */
    private function notifyUser(User $user, string $type, callable $build): void
    {
        if ($user->id !== auth()->id()) {
            $user->notify($user->inLanguage(function () use ($type, $build) {
                [$title, $lines, $url] = $build();

                return new Notice($type, $title, $lines, $url);
            }));
        }
    }
}
