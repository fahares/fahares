<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Keeps simple bots out of a form open to guests: a honeypot field people do not see, and a sealed time the page was
 * made, so a form sent within MIN_SECONDS is refused. The fields are printed by <x-form-guard />. First written for the
 * contact form (step 14.431); the sign-up forms have it since step 14.858.
 */
final class FormGuard
{
    /** A form sent sooner than this after the page was rendered is taken for a bot */
    public const MIN_SECONDS = 3;

    /** The sealed time for the form; a form shown again after an error keeps its first one, so a quick correction passes */
    public static function stamp(): string
    {
        $old = old('started');

        return is_string($old) && self::openedAt($old) ? $old : encrypt(now()->timestamp);
    }

    /** Whether the form was open long enough; false for a missing or forged time */
    public static function waited(mixed $stamp): bool
    {
        $opened = self::openedAt($stamp);

        return $opened > 0 && now()->timestamp - $opened >= self::MIN_SECONDS;
    }

    /** Refuses the request with an error on «form» when it looks like a bot's */
    public static function check(Request $request): void
    {
        $message = match (true) {
            $request->filled('website') => __('ارسال پذیرفته نشد.'),
            ! self::openedAt($request->input('started')) => __('ارسال پذیرفته نشد. صفحه را دوباره باز کنید.'),
            ! self::waited($request->input('started')) => __('ارسال پذیرفته نشد. چند لحظه بعد دوباره بفرستید.'),
            default => null,
        };
        if ($message) {
            throw ValidationException::withMessages(['form' => $message]);
        }
    }

    private static function openedAt(mixed $stamp): int
    {
        try {
            return is_string($stamp) ? (int) decrypt($stamp) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }
}
