<?php

namespace App\Messaging\Inbox;

/**
 * Whether a letter's From address is really the sender's (step 14.697). The From header can be written by anyone, so
 * the letter is filed under a user only when the mail server's rspamd found it authentic: DMARC passed for the From
 * domain (DMARC_POLICY_ALLOW), or, for a domain that publishes no DMARC policy (DMARC_NA), a valid DKIM signature of
 * that domain (R_DKIM_ALLOW). Every X-Spamd-Result header must say so: a sender can put a forged one in the letter,
 * but not take away the one the mail server adds, which then fails. A letter without any is not trusted.
 */
class SenderCheck
{
    private const FAILURES = ['DMARC_POLICY_REJECT', 'DMARC_POLICY_QUARANTINE', 'DMARC_POLICY_SOFTFAIL', 'DMARC_BAD_POLICY', 'R_DKIM_REJECT'];

    public static function passes(InboxLetter $letter): bool
    {
        $domain = strtolower(substr(strrchr($letter->from, '@') ?: '', 1));
        if ($domain === '' || ! $letter->verdicts) {
            return false;
        }
        foreach ($letter->verdicts as $verdict) {
            if (! self::verdictPasses($verdict, $domain)) {
                return false;
            }
        }

        return true;
    }

    private static function verdictPasses(string $verdict, string $domain): bool
    {
        foreach (self::FAILURES as $symbol) {
            if (preg_match('~\b' . $symbol . '\b~', $verdict)) {
                return false;
            }
        }
        // DMARC_POLICY_ALLOW(-0.50)[gmail.com,none]
        if (preg_match('~\bDMARC_POLICY_ALLOW(?:_WITH_FAILURES)?\([^)]*\)\[([^\],\s]+)~', $verdict, $m)) {
            return self::aligned(strtolower($m[1]), $domain);
        }
        // R_DKIM_ALLOW(-0.20)[example.org:s=mail,other.net:s=k1]
        if (preg_match('~\bDMARC_NA\b~', $verdict) && preg_match('~\bR_DKIM_ALLOW\([^)]*\)\[([^\]]*)\]~', $verdict, $m)) {
            foreach (explode(',', $m[1]) as $signature) {
                if (self::aligned(strtolower(trim(strtok($signature, ':'))), $domain)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Relaxed alignment: the same domain, or one a subdomain of the other */
    private static function aligned(string $checked, string $domain): bool
    {
        return $checked !== '' && ($checked === $domain || str_ends_with($domain, '.' . $checked) || str_ends_with($checked, '.' . $domain));
    }
}
