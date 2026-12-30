<?php

namespace App\Console\Commands;

use App\Models\Entity;
use App\Models\Judgement;
use App\Models\Property;
use App\Models\Statement;
use App\Models\User;
use App\Statements\Gateway;
use App\Statements\Refresh;
use App\Statements\ReviewList;
use App\Statements\ValueKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Records the judgements of a list the user approved (backlog item 206, step 14.932): for each copy of the file, the
 * statement that names the person is accepted, and in a treatise of a collection, or an author's own copy, «بی‌کا» is kept as «قول دیگر»
 * (the user's decisions of 4 and 9 Dey 1405). The list was read copy by copy and approved by group
 * (docs/plans/statement-model-cutover-judgements.md); the command carries out that decision and judges nothing itself.
 *
 * A copy is left alone, and named, where it is no longer as it was read: a reviewer has decided on it meanwhile, the
 * person is not among its sayings any more, or its «بی‌کا» is gone. Without --apply nothing is written.
 *
 * The file: manuscript_id, group (same_person, role, collection, autograph, single), person_id, tab-separated with a heading line.
 */
class StatementsJudgeListCommand extends Command
{
    protected $signature = 'statements:judge-list {file : A file of database/data/statements}
        {--user= : The reviewer whose decision this is: an id or an email (needed with --apply)}
        {--apply : Record the judgements; without it only what would be done is shown}';

    protected $description = 'Record the judgements of a list of copies the user approved';

    private const REASONS = [
        'same_person' => 'دو منبع یک شخص را با دو عبارت می‌گویند (فهرست داوری‌های پیش از چرخش، دستۀ ۱)',
        'role' => 'فهرست کتابخانه فقط نقش را گفته و فنخا همان را به شخص رسانده است (فهرست داوری‌های پیش از چرخش، دستۀ ۲)',
        'collection' => 'رسالۀ مجموعه: کاتب پذیرفته، «بی‌کا» قول دیگر (تصمیم ۴ دی ۱۴۰۵)',
        'single' => 'فنخا کاتب را نام برده و فهرست کتابخانه «بی‌کا» نوشته: کاتب پذیرفته، «بی‌کا» قول دیگر (تصمیم ۱۰ دی ۱۴۰۵)',
        'autograph' => 'دست‌خط مؤلف: «کاتب = مؤلف»ِ فنخا پذیرفته، «بی‌کا»ی فهرست کتابخانه قول دیگر (تصمیم ۹ دی ۱۴۰۵)',
    ];

    /** the groups where the library's «بی‌کا» stays beside the accepted scribe as another saying */
    private const KEEPS_ABSENT = ['collection', 'autograph', 'single'];

    public function handle(Gateway $gateway, Refresh $refresh, ReviewList $list): int
    {
        $path = base_path('database/data/statements/' . basename((string) $this->argument('file')));
        if (! is_file($path)) {
            $this->error("No file {$path}.");

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $user = $this->option('user') === null ? null
            : User::query()->where(ctype_digit((string) $this->option('user')) ? 'id' : 'email', $this->option('user'))->first();
        if ($apply && ! $user) {
            $this->error('With --apply the reviewer is needed: --user=<id or email>.');

            return self::FAILURE;
        }
        $property = Property::byKey('scribe')->id;
        $tally = ['judged' => 0, 'decided already' => 0, 'person not said' => 0, 'no «بی‌کا»' => 0, 'no such copy' => 0];

        foreach (array_slice(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), 1) as $line) {
            [$copy, $group, $person] = explode("\t", $line);
            if (! isset(self::REASONS[$group])) {
                $this->error("Unknown group «{$group}» for copy {$copy}.");

                return self::FAILURE;
            }
            $entity = Entity::query()->where('type', Entity::MANUSCRIPT)->where('record_id', (int) $copy)->first();
            $named = Entity::query()->where('type', Entity::PERSON)->where('record_id', (int) $person)->value('id');
            if (! $entity || ! $named) {
                $tally['no such copy']++;
                $this->line("{$copy}: no such copy or person");

                continue;
            }
            $statements = Statement::query()->where('subject_entity_id', $entity->id)->where('property_id', $property)->get();
            $standing = fn (Statement $s) => $s->attestations()->standing()->exists();
            $accept = $statements->first(fn (Statement $s) => (int) $s->value_entity_id === (int) $named && $standing($s));
            $absent = $statements->first(fn (Statement $s) => $s->value_key === ValueKey::ABSENT && $standing($s));
            $why = match (true) {
                $statements->contains(fn (Statement $s) => in_array($s->status, [Statement::STATUS_ACCEPTED, Statement::STATUS_ALTERNATIVE, Statement::STATUS_REJECTED], true)) => 'decided already',
                $accept === null => 'person not said',
                in_array($group, self::KEEPS_ABSENT, true) && $absent === null => 'no «بی‌کا»',
                default => null,
            };
            if ($why !== null) {
                $tally[$why]++;
                $this->line("{$copy}: left alone ({$why})");

                continue;
            }
            $tally['judged']++;
            if (! $apply) {
                continue;
            }
            DB::transaction(function () use ($gateway, $refresh, $list, $entity, $accept, $absent, $group, $user) {
                $more = ['reason' => self::REASONS[$group], 'via' => 'panel'];
                $gateway->judge($accept, Judgement::ACCEPT, $user->id, $more);
                if (in_array($group, self::KEEPS_ABSENT, true)) {
                    $gateway->judge($absent, Judgement::ALTERNATIVE, $user->id, $more);
                }
                $refresh->entity($entity->fresh());
                foreach (DB::table(ReviewList::TABLE)->where('entity_id', $entity->id)->whereNull('closed_at')
                    ->whereIn('reason', ['bare_name_beside_person', 'absent_and_named'])->pluck('id') as $item) {
                    $list->close($item, $user->id, 'داوری شد (فهرست تأییدشده)');
                }
            });
        }

        $this->info(($apply ? 'Recorded: ' : 'Nothing written. Would record: ') . collect($tally)->map(fn ($n, $what) => "{$n} {$what}")->implode(', '));

        return self::SUCCESS;
    }
}
