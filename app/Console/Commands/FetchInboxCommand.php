<?php

namespace App\Console\Commands;

use App\Messaging\Inbox\InboxFiler;
use App\Messaging\Inbox\Mailbox;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Reads the mailbox that holds a copy of every letter to the site's address and files the letters of signed-up users
 * as threads on the admins' message pages (step 14.697; notifications.inbox). Each letter read is removed from that
 * mailbox, filed or not; the address's own mailbox keeps the original. One the database could not take stays for the
 * next run. Scheduled each minute when a host is set.
 */
class FetchInboxCommand extends Command
{
    protected $signature = 'messages:fetch-inbox';

    protected $description = "File the letters of signed-up users to the site's email address as messages to the staff";

    public function handle(Mailbox $mailbox): int
    {
        if (! config('notifications.inbox.host')) {
            $this->info('No inbox is set (INBOX_IMAP_HOST); nothing to read.');

            return self::SUCCESS;
        }

        $counts = [];
        foreach ($mailbox->letters((int) config('notifications.inbox.batch', 50)) as $uid => $raw) {
            try {
                $outcome = InboxFiler::file($raw);
            } catch (QueryException $e) {
                Log::error('Inbox letter left for the next run: ' . $e->getMessage());
                $counts['left'] = ($counts['left'] ?? 0) + 1;

                continue;
            } catch (\Throwable $e) {
                Log::warning('Inbox letter could not be read and was dropped: ' . $e->getMessage());
                $outcome = 'unreadable';
            }
            // without the sender's address: only the staff and the user read the letter
            Log::info('Inbox letter: ' . $outcome);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            $mailbox->remove((string) $uid);
        }

        $this->info($counts ? collect($counts)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', ') : 'No letters.');

        return self::SUCCESS;
    }
}
