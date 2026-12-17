<?php

namespace App\Suggestions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The suggestion form's input, checked and turned into a suggestion's columns: shared by a new suggestion
 * (SuggestionController::store) and by its submitter's edit (MySuggestionsController::update, backlog item 33).
 */
final class SuggestionInput
{
    public static function rules(): array
    {
        return [
            'type' => ['required', Rule::in(array_keys(SuggestionRegistry::TYPES))],
            'id' => 'required|integer',
            'kind' => ['required', Rule::in(SuggestionRegistry::KINDS)],
            'field_name' => 'nullable|string|max:100',
            // a field's value is checked in columns(): it may be left out when the field is to be emptied
            'suggested_value' => 'required_if:kind,general|nullable|string|max:20000',
            'clear' => 'nullable|boolean',
            'rationale_citation' => 'nullable|string|max:5000',
            'person_id' => 'nullable|integer|exists:people,id',
            'pair_value' => 'nullable|string|max:600',
            'target_id' => 'nullable|integer',
            'credit_name' => 'nullable|string|max:150',
            'role' => 'nullable|string|max:30',
            'role_name' => 'nullable|string|max:600',
            'role_row_id' => 'nullable|integer',
            'shelfmark' => 'nullable|string|max:255',
            // a volume's id, or «p{id}» for a part of one (step 14.689)
            'volume_id' => ['nullable', 'regex:/^p?\d+$/'],
            'note' => 'nullable|array',
            'files' => 'nullable|array|max:' . NoteTypes::MAX_FILES,
            'files.*' => 'image|mimes:jpg,jpeg,png,webp|max:2048',
            'rights_confirmed' => 'nullable|boolean',
            'date_conflict_id' => 'nullable|integer',
        ];
    }

    public static function messages(): array
    {
        return [
            'suggested_value.required' => __('متن پیشنهاد را وارد کنید.'),
            'suggested_value.required_if' => __('متن پیشنهاد را وارد کنید.'),
            'files.max' => __('حداکثر :count تصویر می‌توانید بارگذاری کنید.', ['count' => \App\Support\Num::num(NoteTypes::MAX_FILES)]),
            'files.*.image' => __('فقط تصویر (JPG، PNG یا WebP) پذیرفته می‌شود.'),
            'files.*.mimes' => __('فقط تصویر (JPG، PNG یا WebP) پذیرفته می‌شود.'),
            'files.*.max' => __('حجم هر تصویر حداکثر ۲ مگابایت است.'),
        ];
    }

    /**
     * The columns of a field correction, a relation or a general suggestion about $record: kind, field_name,
     * locale, current_value, suggested_value, rationale_citation and payload.
     */
    public static function columns(Request $request, Model $record, array $validated, ?string $locale = null): array
    {
        // the language of the page the suggestion is written on; its submitter's later edit keeps it
        $locale ??= app()->getLocale();
        $locale = $locale === config('locales.default') ? null : $locale;
        $field = null;
        if ($validated['kind'] === 'field') {
            // an address field must be one of this record's own: its reference, or a page its bibliography cites
            $field = SuggestionRegistry::fieldOf($record, $validated['field_name'] ?? null);
            if (! $field) {
                throw ValidationException::withMessages(['field_name' => __('این فیلد برای پیشنهاد اصلاح تعریف نشده است.')]);
            }
            // «نامعلوم است؛ این فیلد خالی شود» (step 14.690): e.g. the copy's scribe is not the one recorded and is not known
            $clear = (bool) ($validated['clear'] ?? false);
            if ($clear && ! SuggestionRegistry::clearable($field)) {
                throw ValidationException::withMessages(['suggested_value' => __('این فیلد را نمی‌توان خالی کرد.')]);
            }
            if ($clear && SuggestionRegistry::currentValue($record, $field) === null) {
                throw ValidationException::withMessages(['suggested_value' => __('این فیلد هم‌اکنون خالی است.')]);
            }
            if (! $clear && trim((string) ($validated['suggested_value'] ?? '')) === '') {
                throw ValidationException::withMessages(['suggested_value' => __('متن پیشنهاد را وارد کنید.')]);
            }
            $fieldValue = $clear ? '' : SuggestionRegistry::submittedValue($field, $validated['suggested_value'] ?? '');
            // a city or a country written as a page of another language shows it is stored as its Persian word (step 14.689)
            if ($locale && ! empty($field['vocab_term']) && $fieldValue !== '') {
                $fieldValue = \App\Support\Vocab::word($fieldValue, $locale) ?? $fieldValue;
            }
            self::requireCitation($validated);
        }

        $relation = null;
        $relationPayload = [];
        if ($validated['kind'] === 'relation') {
            ['relation' => $relation, 'payload' => $relationPayload] = RelationInput::validate($validated['type'], $record, $validated);
            self::requireCitation($validated);
        }

        $payload = array_filter([
            'person_id' => $field && $field['input'] === 'person' && empty($clear) ? ($validated['person_id'] ?? null) : null,
            'clear' => ! empty($clear),
        ]) + $relationPayload;
        // the transliteration sent with a title, and the one the record had then (step 14.286)
        if ($field && isset($field['pair']) && $request->has('pair_value') && empty($clear)) {
            $payload += ['pair' => trim((string) ($validated['pair_value'] ?? '')), 'pair_current' => (string) SuggestionRegistry::pairCurrent($record, $field)];
        }

        // a name with a form of its own in each language (LocalForms): the suggestion is about the form its page shows,
        // and the other language's form then is kept for the reviewer
        $current = $field ? SuggestionRegistry::currentValue($record, $field) : null;
        if ($field && LocalForms::applies($record, $field, $locale)) {
            $payload['other_current'] = (string) $current;
            $current = LocalForms::current($record, $field, $locale);
        }

        return [
            'kind' => $validated['kind'],
            'locale' => $locale,
            'field_name' => $field['name'] ?? $relation['key'] ?? null,
            'current_value' => $current,
            // A relation needs no extra text; its label stands in when the submitter adds none
            'suggested_value' => $field ? $fieldValue : (trim($validated['suggested_value'] ?? '') ?: $relation['label']),
            'rationale_citation' => $validated['rationale_citation'] ?? null,
            'payload' => $payload ?: null,
        ];
    }

    /**
     * A research note's columns: its typed fields in payload. $hasFiles: whether images go with it, new or kept;
     * the caller stores the files and adds their paths.
     */
    public static function noteColumns(Model $record, array $validated, bool $hasFiles): array
    {
        $type = SuggestionRegistry::typeKey($record::class);
        $noteType = $validated['field_name'] ?? null;
        if (! NoteTypes::allowed($type, $noteType)) {
            throw ValidationException::withMessages(['field_name' => __('این نوع یادداشت برای این رکورد تعریف نشده است.')]);
        }
        $values = NoteTypes::clean($noteType, (array) ($validated['note'] ?? []), $hasFiles);

        return [
            'kind' => 'note',
            'field_name' => $noteType,
            'current_value' => null,
            'suggested_value' => NoteTypes::summary($noteType, $values),
            'rationale_citation' => trim($validated['rationale_citation'] ?? '') ?: null,
            'payload' => $values,
        ];
    }

    /** Whether the note type takes images. */
    public static function noteTakesFiles(?string $noteType): bool
    {
        return ! empty(NoteTypes::TYPES[$noteType]['files']);
    }

    private static function requireCitation(array $validated): void
    {
        if (mb_strlen(trim($validated['rationale_citation'] ?? '')) < 5) {
            throw ValidationException::withMessages(['rationale_citation' => __('مستند یا منبع پیشنهاد را بنویسید (دست‌کم ۵ نویسه).')]);
        }
    }
}
