<?php

namespace App\Suggestions;

use App\Models\FieldSuggestion;
use Illuminate\Database\Eloquent\Model;

/**
 * The suggestion form of a record's page, opened to edit one of the user's own suggestions (backlog item 33):
 * which form to open (the `detail` of the form's start), and what to fill it with.
 */
final class SuggestionEditForm
{
    /**
     * @param  mixed  $id  the page's `edit_suggestion`
     * @param  array  $config  the form's config: its fields, relations, note types and grounds
     * @return array|null null when there is nothing this user may edit here
     */
    public static function state(mixed $id, Model $record, array $config): ?array
    {
        if (! is_numeric($id) || ! ($user = auth()->user())) {
            return null;
        }
        $s = FieldSuggestion::find((int) $id);
        if (! $s || ! $s->editableBy($user) || $s->suggestable_type !== $record::class || (int) $s->suggestable_id !== (int) $record->id) {
            return null;
        }

        $payload = (array) ($s->payload ?? []);
        $state = [
            'value' => '',
            'rationale' => '',
            'basisKey' => '',
            'creditOn' => (bool) ($s->credit_name ?? $s->held_credit_name),
            'creditName' => (string) ($s->credit_name ?? $s->held_credit_name ?? ''),
        ];

        switch ($s->kind) {
            case 'field':
                if (! isset($config['fields'][$s->field_name])) {
                    return null;
                }
                $detail = ['field' => $s->field_name];
                $state['value'] = (string) $s->suggested_value;
                if (array_key_exists('pair', $payload)) {
                    $state['pairValue'] = (string) $payload['pair'];
                }
                $state['personId'] = $payload['person_id'] ?? null;
                // a request to empty the field (step 14.690)
                $state['clear'] = ! empty($payload['clear']);
                break;
            case 'relation':
                $relation = SuggestionRegistry::relation($record::class, $s->field_name);
                if (! $relation || ! collect($config['relations'])->contains('key', $s->field_name)) {
                    return null;
                }
                $detail = ['general' => true, 'relation' => $s->field_name];
                // the relation's own label stood in for an empty text
                $state['value'] = $s->suggested_value === $relation['label'] ? '' : (string) $s->suggested_value;
                $target = $s->relationTarget();
                $state += [
                    'target' => $target ? ['id' => $target->id] + SuggestionRegistry::describe($target) : null,
                    'roleKey' => (string) ($payload['role'] ?? ''),
                    'roleName' => (string) ($payload['name'] ?? ''),
                    'roleRowId' => $payload['row_id'] ?? null,
                    'volumeId' => isset($payload['part_id']) ? 'p' . $payload['part_id'] : (isset($payload['volume_id']) ? (string) $payload['volume_id'] : ''),
                    'newShelfmark' => (string) ($payload['shelfmark'] ?? ''),
                ];
                break;
            case 'note':
                if (! isset($config['noteTypes'][$s->field_name])) {
                    return null;
                }
                $detail = ['note' => true];
                $state['noteType'] = $s->field_name;
                $state['note'] = (object) array_diff_key($payload, ['files' => 1]);
                $state['rationale'] = (string) $s->rationale_citation;
                $state['keptFiles'] = collect($payload['files'] ?? [])->keys()
                    ->map(fn ($i) => ['index' => $i, 'url' => route('notes.file', [$s, $i]), 'keep' => true])->values()->all();
                break;
            case 'general':
                $detail = ['general' => true];
                $state['value'] = (string) $s->suggested_value;
                $state['rationale'] = (string) $s->rationale_citation;
                break;
            default:
                return null;
        }

        // the ground was stored as «label: detail» (SuggestionDesk.fullRationale)
        if (in_array($s->kind, ['field', 'relation'], true)) {
            [$state['basisKey'], $state['rationale']] = self::basis((string) $s->rationale_citation, $config['basis'], $s->kind === 'field');
        }

        return [
            'id' => $s->id,
            'status' => $s->status,
            'url' => route('my.suggestions.update', $s),
            'backUrl' => route('my.suggestions'),
            // why it was rejected, shown above the form it is edited in
            'publicNote' => $s->status === 'rejected' ? $s->public_note : null,
            'awaiting' => (bool) $s->awaiting_reply_since,
            'conflict' => $s->date_conflict_id,
            'detail' => $detail,
            'state' => $state,
        ];
    }

    /** @return array{0: string, 1: string} the ground's key and the submitter's own words after it */
    private static function basis(string $citation, array $options, bool $field): array
    {
        foreach ($options as $option) {
            if (! $field && ! empty($option['fieldOnly'])) {
                continue;
            }
            if ($citation === $option['label']) {
                return [$option['key'], ''];
            }
            if (str_starts_with($citation, $option['label'] . ': ')) {
                return [$option['key'], mb_substr($citation, mb_strlen($option['label']) + 2)];
            }
        }

        // written before the grounds existed: the whole text as «another reason»
        return ['other', $citation];
    }
}
