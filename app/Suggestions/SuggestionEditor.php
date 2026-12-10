<?php

namespace App\Suggestions;

use App\Models\AuditLog;
use App\Models\FieldSuggestion;
use App\Models\FieldSuggestionRevision;
use App\Models\User;
use App\Notifications\Notice;
use App\Notifications\NotificationPreferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The submitter edits their suggestion until it is approved, or takes it back while it waits (backlog item 33,
 * step 14.481). An edit of a rejected or retracted suggestion sends it to the queue again; an edit while the
 * reviewers wait for the submitter's answer counts as the answer. Each change keeps the earlier text in
 * field_suggestion_revisions and raises `revision`, so a decision taken on the older text is refused.
 */
final class SuggestionEditor
{
    /** The submitter's own text, kept before each change */
    private const TEXT = ['suggested_value', 'rationale_citation', 'payload', 'current_value'];

    /** ...and the decision an edit reopens */
    private const DECISION = ['reviewed_by', 'reviewed_at', 'public_note', 'standing', 'admin_notes'];

    /**
     * @param  array  $columns  the form's columns (SuggestionInput): kind and field_name must stay, the rest replace
     * @param  array  $extra  other columns to save without counting as a change, e.g. the credit
     * @return string the status it had before
     */
    public static function edit(FieldSuggestion $suggestion, User $user, array $columns, array $extra = [], ?string $ip = null): string
    {
        [$before, $reopened, $previousReviewer] = DB::transaction(function () use ($suggestion, $user, $columns, $extra, $ip) {
            $s = self::locked($suggestion, $user);
            if (($columns['kind'] ?? $s->kind) !== $s->kind || ($columns['field_name'] ?? null) !== $s->field_name) {
                throw ValidationException::withMessages(['field_name' => __('نوع پیشنهاد و فیلد آن را نمی‌توان عوض کرد؛ برای آن پیشنهاد تازه‌ای بفرستید.')]);
            }
            $text = array_intersect_key($columns, array_flip(['suggested_value', 'rationale_citation', 'payload', 'current_value']));
            // a retracted suggestion may go back as it was; a rejected one needs a change to be reviewed again
            if (! self::changes($s, $text) && $s->status !== FieldSuggestion::RETRACTED) {
                throw ValidationException::withMessages(['form' => __('تغییری در پیشنهاد نداده‌اید.')]);
            }

            $before = $s->status;
            $old = $s->only(array_keys($text));
            $previousReviewer = $s->reviewed_by;
            self::keep($s, $user, 'edit');
            $reopen = $before !== 'pending' ? [
                'status' => 'pending',
                'reviewed_by' => null,
                'reviewed_at' => null,
                'public_note' => null,
                'standing' => null,
            ] : [];
            // the reviewers' question is answered by the new text (Conversations::userReply does the same for a letter)
            $answered = $s->awaiting_reply_since ? ['awaiting_reply_since' => null, 'reply_state' => 'answered'] : [];
            $s->update($text + $extra + $reopen + $answered + ['revision' => $s->revision + 1, 'edited_at' => now()]);

            AuditLog::create([
                'user_id' => $user->id,
                'auditable_type' => FieldSuggestion::class,
                'auditable_id' => $s->id,
                'action' => 'suggestion_edit',
                'old_values' => ['status' => $before] + $old,
                'new_values' => ['status' => $s->status, 'revision' => $s->revision],
                'ip_address' => $ip,
            ]);
            $suggestion->setRawAttributes($s->getAttributes(), true);

            return [$before, (bool) $reopen, $previousReviewer];
        });

        self::notify($suggestion, $before, $reopened, $previousReviewer);

        return $before;
    }

    /** The submitter takes back a suggestion that waits for a decision. */
    public static function retract(FieldSuggestion $suggestion, User $user, ?string $ip = null): void
    {
        DB::transaction(function () use ($suggestion, $user, $ip) {
            $s = self::locked($suggestion, $user);
            if ($s->status !== 'pending') {
                throw new HttpException(409, 'فقط پیشنهاد در انتظار داوری را می‌توان پس گرفت.');
            }
            self::keep($s, $user, 'retract');
            $s->update(['status' => FieldSuggestion::RETRACTED, 'revision' => $s->revision + 1, 'edited_at' => now()]);
            AuditLog::create([
                'user_id' => $user->id,
                'auditable_type' => FieldSuggestion::class,
                'auditable_id' => $s->id,
                'action' => 'suggestion_retract',
                'old_values' => ['status' => 'pending'],
                'new_values' => ['status' => FieldSuggestion::RETRACTED],
                'ip_address' => $ip,
            ]);
            $suggestion->setRawAttributes($s->getAttributes(), true);
        });
    }

    /** Whether the new text differs from the suggestion's own: the value, the citation or the structured extras. */
    public static function changes(FieldSuggestion $s, array $text): bool
    {
        foreach (['suggested_value', 'rationale_citation'] as $key) {
            if (array_key_exists($key, $text) && trim((string) $text[$key]) !== trim((string) $s->{$key})) {
                return true;
            }
        }

        return array_key_exists('payload', $text) && self::normal($text['payload']) !== self::normal($s->payload);
    }

    private static function normal(mixed $payload): array
    {
        $payload = (array) ($payload ?? []);
        // what the form adds by itself, the record's transliteration then, is no change of the submitter's
        unset($payload['pair_current']);
        $payload = array_filter($payload, fn ($v) => $v !== null && $v !== '' && $v !== []);
        ksort($payload);

        return array_map(fn ($v) => is_array($v) ? $v : (string) $v, $payload);
    }

    private static function locked(FieldSuggestion $suggestion, User $user): FieldSuggestion
    {
        $s = FieldSuggestion::whereKey($suggestion->id)->lockForUpdate()->firstOrFail();
        if (! $s->editableBy($user)) {
            throw new HttpException(409, $s->status === 'approved' || $s->status === 'converted'
                ? 'این پیشنهاد در این میان داوری شده است و دیگر ویرایش نمی‌شود.'
                : 'این پیشنهاد ویرایش‌پذیر نیست.');
        }

        return $s;
    }

    private static function keep(FieldSuggestion $s, User $user, string $action): void
    {
        FieldSuggestionRevision::create([
            'field_suggestion_id' => $s->id,
            'user_id' => $user->id,
            'action' => $action,
            'status_before' => $s->status,
            'before' => $s->only(self::TEXT) + array_filter(
                ['reviewed_at' => $s->reviewed_at?->toDateTimeString()] + $s->only(array_diff(self::DECISION, ['reviewed_at'])),
                fn ($v) => $v !== null,
            ),
        ]);
    }

    private static function notify(FieldSuggestion $s, string $before, bool $reopened, ?int $previousReviewer): void
    {
        $heading = ($reopened ? 'پیشنهاد ' . ($before === 'rejected' ? 'ردشده' : 'پس‌گرفته') . ' ویرایش شد و به صف برگشت: ' : 'پیشنهاد در انتظار داوری ویرایش شد: ') . $s->field_label;
        $notice = new Notice('suggestion.edited', $heading, array_values(array_filter([
            'پیشنهاد #' . $s->id . ($s->suggestable ? ' — ' . $s->record_title : ''),
            'متن تازه: ' . Str::limit((string) $s->suggested_value, 600),
            $s->rationale_citation ? 'مستند: ' . Str::limit($s->rationale_citation, 300) : null,
            'پیشنهاددهنده: ' . ($s->guest_name ?: 'کاربر'),
        ])), route('admin.suggestions.show', $s), 'دیدن نسخۀ تازه');
        NotificationPreferences::broadcast('suggestion.edited', $notice, $s->user_id);

        // the reviewer who rejected it hears of it even without the reviewers' notice turned on
        $reviewer = $previousReviewer && $before === 'rejected' ? User::find($previousReviewer) : null;
        if ($reviewer && $reviewer->id !== $s->user_id && ! NotificationPreferences::recipients('suggestion.edited')->contains('id', $reviewer->id)) {
            rescue(fn () => $reviewer->notify($notice), report: false);
        }
    }
}
