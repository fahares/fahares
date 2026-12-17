<?php

namespace App\Messaging\Inbox;

/** The mailbox that holds a copy of every letter to the site's address (step 14.697) */
interface Mailbox
{
    /**
     * The letters waiting in it, oldest first, at most $limit
     *
     * @return iterable<string, string> uid => the letter as it came (RFC 5322)
     */
    public function letters(int $limit): iterable;

    /** Takes a letter out of the mailbox once it has been read */
    public function remove(string $uid): void;
}
