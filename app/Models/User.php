<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Database\Factories\UserFactory;
use App\Observers\UserNotices;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;

#[ObservedBy(UserNotices::class)]
#[Fillable(['name', 'email', 'google_id', 'password', 'role', 'affiliation', 'phone', 'is_verified_scholar', 'locale'])]
// The phone is never shown publicly; the panel shows it only with the users.contact permission (backlog item 74)
#[Hidden(['password', 'remember_token', 'google_id', 'phone', 'telegram_chat_id'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    // HasApiTokens: a reviewer's assistant signs in to the review connector with the site's own account (step 14.892)
    use HasApiTokens, HasFactory, HasPushSubscriptions, Notifiable;

    /** Searches are kept with the account until the user turns it off (backlog item 83) */
    protected $attributes = ['search_history' => true];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_verified_scholar' => 'boolean',
            'name_kept_at' => 'datetime',
            'search_history' => 'boolean',
            'last_active_at' => 'datetime',
        ];
    }

    /** A Latin-only name the user has not chosen to keep: a bar asks them to write it in Persian (backlog item 75). */
    public function shouldWriteNameInPersian(): bool
    {
        return ! $this->name_kept_at && \App\Support\PersonName::isLatinOnly($this->name);
    }

    /**
     * The language of what the site sends this member (step 14.646): the one kept in `locale` while it is open to
     * them (a public language, or a beta one for staff), else the default one. So nothing changes while a language
     * is off.
     */
    public function preferredLocale(): string
    {
        $open = $this->canAccessAdmin() ? array_keys(\App\Support\Locales::active()) : \App\Support\Locales::publicCodes();

        return is_string($this->locale) && in_array($this->locale, $open, true) ? $this->locale : config('locales.default');
    }

    /** Runs $build in this member's language: for a notice whose text is put together before it is sent. */
    public function inLanguage(callable $build): mixed
    {
        return \App\Support\Locales::in($this->preferredLocale(), $build);
    }

    /** In the member's language (preferredLocale), like the other notifications. */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new \Illuminate\Auth\Notifications\VerifyEmail);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new \Illuminate\Auth\Notifications\ResetPassword($token));
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isEditor(): bool
    {
        return in_array($this->role, ['admin', 'editor']);
    }

    /** Whether the user may enter the admin panel; each section has its own permission (App\Auth\Permissions) */
    public function canAccessAdmin(): bool
    {
        return $this->hasPermission('panel.access');
    }

    /**
     * A permission of the access matrix; also available as a Gate ability, e.g. `can:people.edit`. The user's own
     * exception (backlog item 84) comes before the role's grant; the admin role always holds every permission.
     */
    public function hasPermission(string $key): bool
    {
        if ($this->role !== \App\Auth\Permissions::SUPER_ROLE && \App\Auth\Permissions::exists($key)
            && array_key_exists($key, $own = $this->permissionExceptions())) {
            return $own[$key];
        }

        return \App\Auth\Permissions::allows($this->role, $key);
    }

    /** @var array<string, bool>|null the user's exceptions, read once per instance */
    private ?array $permissionExceptionsCache = null;

    /** @return array<string, bool> permission => given (true) or taken (false), beside the role */
    public function permissionExceptions(): array
    {
        if ($this->permissionExceptionsCache === null) {
            $this->permissionExceptionsCache = $this->exists
                ? \Illuminate\Support\Facades\DB::table('user_permissions')->where('user_id', $this->id)->pluck('granted', 'permission')
                    ->map(fn ($granted) => (bool) $granted)->all()
                : [];
        }

        return $this->permissionExceptionsCache;
    }

    public function forgetPermissionExceptions(): void
    {
        $this->permissionExceptionsCache = null;
    }

    /** The user's picture, uploaded or copied from Google (backlog item 66); null means the plain bust (x-ui.no-picture). */
    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar_path ? asset('storage/' . $this->avatar_path) : null;
    }

    /** The records and source pages kept on the user's «میز کار» (step 14.551) */
    public function bookmarks(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Bookmark::class);
    }

    /** The notes of the user's «میز کار» (step 14.561). */
    public function notes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Note::class);
    }

    public function suggestions()
    {
        return $this->hasMany(FieldSuggestion::class);
    }

    public function annotations()
    {
        return $this->hasMany(ScholarlyAnnotation::class);
    }

    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class);
    }

    /** The user's own Telegram chat, linked from the notification settings (backlog item 25). */
    public function routeNotificationForTelegram(): ?string
    {
        return $this->telegram_chat_id;
    }
}
