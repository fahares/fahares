<?php

namespace App\Messaging\Inbox;

use Webklex\PHPIMAP\Message;

/**
 * One letter to the site's address (step 14.697), as the filing needs it: the sender's address, the subject, the text
 * and its attachments (decoded by webklex/php-imap), and from the header itself the Message-ID, the letters it
 * answers, rspamd's verdicts (X-Spamd-Result, every one of them) and whether a program sent it.
 */
final class InboxLetter
{
    /**
     * @param  list<string>  $answers  Message-IDs from In-Reply-To and References
     * @param  list<string>  $verdicts  every X-Spamd-Result header, unfolded
     * @param  list<array{filename: string, content_type: string, bytes: string}>  $files
     */
    public function __construct(
        public readonly string $messageId,
        public readonly string $from,
        public readonly string $subject,
        public readonly string $text,
        public readonly string $html,
        public readonly array $files,
        public readonly array $answers,
        public readonly array $verdicts,
        public readonly bool $automatic,
    ) {}

    public static function parse(string $raw): self
    {
        $headers = self::headers($raw);
        $message = Message::fromString($raw);

        $files = [];
        foreach ($message->getAttachments() as $attachment) {
            $files[] = [
                'filename' => (string) ($attachment->getName() ?? ''),
                'content_type' => (string) ($attachment->getMimeType() ?: $attachment->content_type),
                'bytes' => (string) $attachment->getContent(),
            ];
        }
        $from = $message->getFrom()->first();
        $messageId = self::ids($headers['message-id'][0] ?? '')[0] ?? '';

        return new self(
            messageId: $messageId !== '' ? $messageId : 'sha1:' . sha1($raw),
            from: strtolower(trim((string) ($from->mail ?? ''))),
            subject: self::subject($headers['subject'][0] ?? ''),
            text: $message->hasTextBody() ? $message->getTextBody() : '',
            html: $message->hasHTMLBody() ? $message->getHTMLBody() : '',
            files: $files,
            answers: array_values(array_unique(array_merge(self::ids(implode(' ', $headers['in-reply-to'] ?? [])), self::ids(implode(' ', $headers['references'] ?? []))))),
            verdicts: $headers['x-spamd-result'] ?? [],
            automatic: self::automatic($headers),
        );
    }

    /**
     * An auto-reply, a bounce or a list's letter (RFC 3834's Auto-Submitted, Precedence, the empty return path, the
     * mailer daemon): none is a letter of the user's own, and answering it would start a loop
     */
    private static function automatic(array $headers): bool
    {
        $auto = strtolower(trim($headers['auto-submitted'][0] ?? 'no'));
        $precedence = strtolower(trim($headers['precedence'][0] ?? ''));
        $from = strtolower($headers['from'][0] ?? '');

        return $auto !== 'no'
            || in_array($precedence, ['bulk', 'junk', 'list', 'auto_reply'], true)
            || trim($headers['return-path'][0] ?? 'x') === '<>'
            || isset($headers['list-id'])
            || preg_match('~\b(mailer-daemon|postmaster)@~', $from) === 1;
    }

    /** The subject with its encoded words (RFC 2047) decoded, on one line */
    private static function subject(string $value): string
    {
        // the space between two encoded words is not part of the text
        $value = preg_replace('~(=\?[^?\s]+\?[BbQq]\?[^?\s]*\?=)\s+(?==\?)~', '$1', $value);

        return trim(preg_replace('~\s+~u', ' ', mb_decode_mimeheader($value)));
    }

    /** The «<…>» ids of a header */
    private static function ids(string $value): array
    {
        preg_match_all('~<([^<>\s]{3,250})>~', $value, $m);

        return $m[1];
    }

    /** The header fields by lower-case name, each a list of unfolded values in their order */
    private static function headers(string $raw): array
    {
        $head = preg_split("~\r?\n\r?\n~", $raw, 2)[0];
        $head = preg_replace("~\r?\n[ \t]+~", ' ', $head);
        $headers = [];
        foreach (preg_split("~\r?\n~", $head) as $line) {
            if (preg_match('/^([\x21-\x39\x3B-\x7E]+):[ \t]*(.*)$/', $line, $m)) {
                $headers[strtolower($m[1])][] = trim($m[2]);
            }
        }

        return $headers;
    }
}
