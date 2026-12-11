<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Notifications\NotificationPreferences;
use Illuminate\Http\Request;

/** A signed-in user's in-site notifications and their per-type, per-channel settings. */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $notifications = $request->user()->notifications()->latest()->paginate(30);
        // Shown once as new, then marked read
        $unreadIds = $notifications->getCollection()->whereNull('read_at')->pluck('id')->all();
        $request->user()->unreadNotifications()->whereIn('id', $unreadIds)->update(['read_at' => now()]);
        // A site notice read here does not come up again as the site's popup
        $noticeIds = $notifications->getCollection()->whereIn('id', $unreadIds)->pluck('data.announcement_id')->filter()->unique();
        foreach (\App\Models\Announcement::whereIn('id', $noticeIds)->pluck('id') as $noticeId) {
            \Illuminate\Support\Facades\DB::table('announcement_user')->insertOrIgnore(['announcement_id' => $noticeId, 'user_id' => $request->user()->id, 'seen_at' => now()]);
        }

        return view('my.notifications', compact('notifications', 'unreadIds'));
    }

    public function settings(Request $request)
    {
        $user = $request->user();
        $types = NotificationPreferences::typesFor($user);
        // Browser and Telegram columns show only once the server has their keys (backlog item 25)
        $channels = array_filter(NotificationPreferences::channels(), fn ($key) => match ($key) {
            'webpush' => (bool) config('webpush.vapid.public_key'),
            'telegram' => config('notifications.telegram.bot_username') && config('notifications.telegram.webhook_secret'),
            default => true,
        }, ARRAY_FILTER_USE_KEY);
        $enabled = [];
        foreach ($types as $type => $definition) {
            foreach (array_keys($definition['channels']) as $channel) {
                $enabled[$type][$channel] = NotificationPreferences::enabled($user, $type, $channel);
            }
        }

        // The language of what the site sends: offered once more than one language is open to this member
        $languages = collect(\App\Support\Locales::visible($request))->mapWithKeys(fn ($code) => [$code => \App\Support\Locales::get($code)['name'] ?? $code])->all();

        return view('my.notification-settings', compact('types', 'channels', 'enabled', 'languages'));
    }

    public function saveSettings(Request $request)
    {
        $user = $request->user();
        $chosen = (array) $request->input('enabled', []);
        foreach (NotificationPreferences::typesFor($user) as $type => $definition) {
            foreach (array_keys($definition['channels']) as $channel) {
                NotificationPreferences::set($user, $type, $channel, ! empty($chosen[$type][$channel]));
            }
        }

        // The member's language (step 14.648): kept with the account and as the choice of the language switch, so the
        // two never part; the page comes back in it
        $locale = (string) $request->input('locale');
        if (in_array($locale, \App\Support\Locales::visible($request), true) && $locale !== $user->preferredLocale()) {
            \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->update(['locale' => $locale]);
            $cookie = cookie(\App\Support\LocaleGuess::COOKIE, $locale, 60 * 24 * 365, '/', null, null, false, false, 'lax');

            return redirect()->to(\App\Support\Locales::route($locale, 'notifications.settings'))
                ->with('success', \App\Support\Locales::in($locale, fn () => __('تنظیمات اعلان ذخیره شد.')))->withCookie($cookie);
        }

        return back()->with('success', __('تنظیمات اعلان ذخیره شد.'));
    }

    /** One-click unsubscribe from an email footer; the link is signed, so no sign-in is needed. */
    public function unsubscribe(User $user, string $type, string $channel)
    {
        abort_unless(array_key_exists($type, NotificationPreferences::types()) && ! NotificationPreferences::locked($type), 404);
        NotificationPreferences::set($user, $type, $channel, false);

        return view('my.unsubscribed', [
            'label' => NotificationPreferences::types()[$type]['label'],
            'channel' => NotificationPreferences::channels()[$channel] ?? $channel,
        ]);
    }
}
