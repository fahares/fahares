<?php

namespace App\Messaging\Inbox;

use App\Messaging\Conversations;
use App\Messaging\EmailAttachments;
use App\Messaging\ReplyText;
use App\Models\Message;
use App\Models\MessageThread;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Files one letter to the site's address as a message to the staff (step 14.697). Only a signed-up user's letter is
 * filed: its From address is the user's verified email, and the mail server found that address authentic
 * (SenderCheck). A letter that answers one of the user's own still-open email threads (In-Reply-To or References name
 * a letter of it) goes on in that thread; any other opens a new one. The rest — a guest's letter, an unverified
 * address, a forged sender, an auto-reply — stays only in the address's own mailbox.
 */
class InboxFiler
{
    public const FILED = 'filed';

    public const CONTINUED = 'continued';

    public const DUPLICATE = 'duplicate';

    public const AUTOMATIC = 'automatic';

    public const NOT_USER = 'not_user';

    public const UNVERIFIED = 'unverified';

    public const UNAUTHENTICATED = 'unauthenticated';

    public const EMPTY = 'empty';

    public static function file(string $raw): string
    {
        $letter = InboxLetter::parse($raw);
        if ($letter->automatic) {
            return self::AUTOMATIC;
        }
        $user = $letter->from !== '' ? User::where('email', $letter->from)->first() : null;
        if (! $user) {
            return self::NOT_USER;
        }
        if (! $user->email_verified_at) {
            return self::UNVERIFIED;
        }
        if (! SenderCheck::passes($letter)) {
            return self::UNAUTHENTICATED;
        }

        // The quoted history is cut, as in a reply; a letter that is nothing but a forwarded one keeps its whole text
        $text = ReplyText::extract($letter->text, $letter->html);
        if ($text === '') {
            $text = trim(self::plain($letter));
        }
        $skipped = [];
        $pictures = EmailAttachments::fromFiles($letter->files, $skipped);
        if ($pictures) {
            $text = EmailAttachments::withoutMarkers($text);
        }
        if ($text === '' && ! $pictures && ! $skipped) {
            return self::EMPTY;
        }
        $notice = EmailAttachments::notice($skipped);
        $text = trim(Str::limit($text, Message::MAX_LENGTH - mb_strlen($notice) - 2, '') . ($notice !== '' ? "\n\n" . $notice : ''));

        $thread = self::answered($letter, $user);
        $subject = Str::limit($letter->subject !== '' ? $letter->subject : 'بی‌موضوع', 200, '');
        $message = Conversations::fromEmail($user, $subject, $text, self::token($letter->messageId), $thread);
        if (! $message->wasRecentlyCreated) {
            return self::DUPLICATE;
        }
        EmailAttachments::keep($message, $pictures);

        return $thread ? self::CONTINUED : self::FILED;
    }

    /** The token of a letter: its Message-ID, hashed to fit the column */
    public static function token(string $messageId): string
    {
        return 'mail:' . sha1($messageId);
    }

    /** The user's own open email thread that holds a letter this one answers */
    private static function answered(InboxLetter $letter, User $user): ?MessageThread
    {
        if (! $letter->answers) {
            return null;
        }

        return Message::with('thread')->whereIn('client_token', array_map(self::token(...), $letter->answers))->latest('id')->get()
            ->pluck('thread')
            ->first(fn (?MessageThread $t) => $t && $t->kind === MessageThread::KIND_EMAIL && $t->user_id === $user->id && $t->acceptsReplies());
    }

    /** The whole text of the letter, the HTML made plain when there is no plain text */
    private static function plain(InboxLetter $letter): string
    {
        if (trim($letter->text) !== '') {
            return $letter->text;
        }

        return html_entity_decode(strip_tags(preg_replace(['~<br\s*/?>~i', '~</(p|div|li|tr|h\d)>~i'], "\n", $letter->html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
