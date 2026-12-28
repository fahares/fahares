<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Str;

/**
 * The name an account is given by whoever makes it (step 14.861). The verification mail greets it by name and goes to an
 * address nobody has confirmed yet, so a web address in the name would be a link of the sender's choice in a mail of
 * the site's: such a name is refused in the forms, and a mail prints the name as plain text whatever it holds.
 */
final class AccountName
{
    /** The longest name a mail prints */
    private const MAIL_LENGTH = 60;

    /** Common endings only: «Dr.Smith» and «Md.Karim» are names */
    private const ADDRESS = '~https?:|://|\bwww\.|\]\s*\(|[\p{L}\p{N}-]\.(?:com|net|org|info|biz|ru|cn|io|me|xyz|top|site|online|shop|store|club|link|click|live|app|dev|ir)(?![\p{L}\p{N}])~iu';

    public static function hasAddress(string $name): bool
    {
        return preg_match(self::ADDRESS, $name) === 1;
    }

    /** The validation rule of a form's name field */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (is_string($value) && self::hasAddress($value)) {
                $fail(__('در نام نمی‌توان نشانی وب نوشت.'));
            }
        };
    }

    /** The name for a mail's text, which is read as Markdown: no markup, and no address (an old or a Google name) */
    public static function forMail(?string $name): string
    {
        $plain = Str::squish(preg_replace('~[\[\]<>*_`\\\\|#]+~u', ' ', (string) $name) ?? '');

        return $plain === '' || self::hasAddress((string) $name) ? __('پژوهشگر') : Str::limit($plain, self::MAIL_LENGTH, '…');
    }
}
