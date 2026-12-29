<?php

namespace App\Console\Commands;

use App\Models\FieldSuggestion;
use App\Models\User;
use App\Suggestions\ReviewDesk;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * The review of suggestions from the command line (step 14.887), for a session that works on the server without the
 * panel. It writes nothing itself: each action is the panel's own, called through ReviewDesk as a signed-in reviewer,
 * so the records it changes are guarded as in the panel (ReviewedLock) and its changes are in the audit log.
 */
class ReviewSuggestionsCommand extends Command
{
    protected $signature = 'suggestions:review
        {action : list, show, or one of the panel\'s actions (see --help)}
        {id? : the suggestion, for an action about one}
        {--as= : the reviewer\'s user id (default: REVIEW_DESK_USER)}
        {--input= : the form\'s fields as JSON; «-» reads them from standard input}
        {--commit : write the change; without it the action is rehearsed and rolled back}';

    protected $description = 'List, read and decide suggestions as the panel does; a rehearsal unless --commit';

    public function handle(ReviewDesk $desk): int
    {
        $action = (string) $this->argument('action');
        $id = $this->argument('id') !== null ? (int) $this->argument('id') : null;

        try {
            if ($action === 'list') {
                return $this->show($desk->open());
            }
            if ($action === 'show') {
                $suggestion = FieldSuggestion::find((int) $id) ?? throw new InvalidArgumentException("Suggestion #{$id} was not found.");

                return $this->show($desk->show($suggestion));
            }

            $reviewer = User::find((int) ($this->option('as') ?: config('services.review_desk.user')))
                ?? throw new InvalidArgumentException('No reviewer: pass --as=<user id> or set REVIEW_DESK_USER.');
            $result = $desk->run($reviewer, $action, $id, $this->fields(), (bool) $this->option('commit'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $this->show($result);

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, mixed> */
    private function fields(): array
    {
        $json = (string) $this->option('input');
        if ($json === '-') {
            $json = (string) stream_get_contents(STDIN);
        }
        if (trim($json) === '') {
            return [];
        }
        $input = json_decode($json, true);
        if (! is_array($input)) {
            throw new InvalidArgumentException('--input is not a JSON object: ' . json_last_error_msg());
        }

        return $input;
    }

    private function show(array $data): int
    {
        $this->line(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
