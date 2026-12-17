<?php

namespace App\Messaging\Inbox;

use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Message;

/**
 * The site's mailbox read over IMAP (step 14.697), with the settings of notifications.inbox. A letter is read without
 * marking it seen, and removed (deleted and expunged) one at a time once filed.
 */
class ImapMailbox implements Mailbox
{
    private ?Client $client = null;

    /** @var array<string, Message> */
    private array $messages = [];

    public function __construct(private array $config) {}

    public function letters(int $limit): iterable
    {
        $this->client = (new ClientManager(['options' => [
            // by UID: a sequence number shifts after each expunge, and the next deletion would hit another letter
            'sequence' => IMAP::ST_UID,
            'fetch_order' => 'asc',
            'soft_fail' => false,
            'debug' => false,
        ]]))->make([
            'host' => $this->config['host'],
            'port' => (int) $this->config['port'],
            'encryption' => $this->config['encryption'] ?: false,
            'validate_cert' => true,
            'username' => $this->config['username'],
            'password' => $this->config['password'],
            'protocol' => 'imap',
        ]);
        $this->client->connect();
        $folder = $this->client->getFolderByPath((string) $this->config['folder']);
        if (! $folder) {
            throw new \RuntimeException('The inbox folder ' . $this->config['folder'] . ' does not exist.');
        }

        foreach ($folder->messages()->all()->leaveUnread()->setFetchOrder('asc')->limit($limit)->get() as $message) {
            $uid = (string) $message->getUid();
            $this->messages[$uid] = $message;

            yield $uid => rtrim($message->getHeader()->raw) . "\r\n\r\n" . $message->getRawBody();
        }
    }

    public function remove(string $uid): void
    {
        if (isset($this->messages[$uid])) {
            $this->messages[$uid]->delete(true);
            unset($this->messages[$uid]);
        }
    }

    public function __destruct()
    {
        try {
            $this->client?->disconnect();
        } catch (\Throwable) {
            // the connection is gone already
        }
    }
}
