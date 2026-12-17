<?php

namespace App\Suggestions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Checks a relational suggestion (see SuggestionRegistry::RELATIONS) before it is stored, whether a
 * researcher sends it or a reviewer converts another suggestion into one.
 */
class RelationInput
{
    /**
     * $input: field_name (the relation key), suggested_value, target_id, role, role_name, shelfmark.
     * Returns the relation and its payload; throws ValidationException with the form's field names.
     *
     * @return array{relation: array, payload: array}
     */
    public static function validate(string $type, Model $record, array $input): array
    {
        $relation = SuggestionRegistry::relation($type, $input['field_name'] ?? null);
        if (! $relation || ! empty($relation['queue_only'])) {
            throw ValidationException::withMessages(['field_name' => __('این نوع پیشنهاد برای این رکورد تعریف نشده است.')]);
        }
        $apply = $relation['apply'] ?? null;
        // Another name, a library's new name or what belongs to another record is carried by the submitted text
        if (! empty($relation['needs_text'])) {
            if (trim($input['suggested_value'] ?? '') === '') {
                throw ValidationException::withMessages(['suggested_value' => match ($apply) {
                    'rename_library' => __('نام تازۀ کتابخانه را بنویسید.'),
                    'split' => __('بنویسید کدام بخش‌ها از رکورد دیگری‌اند.'),
                    'person_period' => __('بنویسید کجا، از کی تا کی، و به استناد کدام مأخذ.'),
                    'text_relation' => __('عنوان آن اثر و نام پدیدآورش را بنویسید.'),
                    default => __('نام دیگر را بنویسید.'),
                }]);
            }
            if ($apply === 'rename_library' && trim($input['suggested_value']) === $record->name) {
                throw ValidationException::withMessages(['suggested_value' => __('نام تازه همان نام کنونی کتابخانه است.')]);
            }
        }
        $target = $relation['target'] ? SuggestionRegistry::targetClass($relation['target'])::find($input['target_id'] ?? 0) : null;
        // A cataloger of the source's volumes (step 14.58): a role, a cataloger from the list or only a name, and one volume or all
        if ($apply === 'volume_cataloger') {
            if (! array_key_exists($input['role'] ?? '', VolumeCatalogers::ROLES)) {
                throw ValidationException::withMessages(['role' => __('نقش این شخص را انتخاب کنید.')]);
            }
            if (! $target && trim($input['role_name'] ?? '') === '') {
                throw ValidationException::withMessages(['role_name' => __('فهرست‌نگار را از فهرست انتخاب کنید یا نامش را بنویسید.')]);
            }
            // a part of a volume is written «p{id}» in the list of volumes (step 14.689)
            if (preg_match('/^p(\d+)$/', (string) ($input['volume_id'] ?? ''), $pm)) {
                if (! VolumeCatalogers::hasPart($record, (int) $pm[1])) {
                    throw ValidationException::withMessages(['volume_id' => __('این بخش از همین منبع نیست.')]);
                }
            } elseif (! empty($input['volume_id']) && ! VolumeCatalogers::hasVolume($record, (int) $input['volume_id'])) {
                throw ValidationException::withMessages(['volume_id' => __('این جلد از همین منبع نیست.')]);
            }
        }
        // A person connected with the copy: a role, and a person from the list or only a name
        if (in_array($apply, ['record_relation', 'text_relation'], true) && ! array_key_exists($input['role'] ?? '', RecordRelations::options($type))) {
            throw ValidationException::withMessages(['role' => __('نوع رابطه را انتخاب کنید.')]);
        }
        if ($apply === 'person_period' && ! array_key_exists($input['role'] ?? '', \App\Models\PersonPeriod::KINDS)) {
            throw ValidationException::withMessages(['role' => __('نوع دوره را انتخاب کنید.')]);
        }
        if ($apply === 'person_role') {
            if (! array_key_exists($input['role'] ?? '', SuggestionRegistry::personRoles($type))) {
                throw ValidationException::withMessages(['role' => __('نقش این شخص را انتخاب کنید.')]);
            }
            if (! $target && trim($input['role_name'] ?? '') === '') {
                throw ValidationException::withMessages(['role_name' => __('شخص را از فهرست انتخاب کنید یا نامش را بنویسید.')]);
            }
        }
        // A new library, a new shelfmark, or both
        if ($apply === 'relocate') {
            $shelfmark = trim($input['shelfmark'] ?? '');
            if (! $target && $shelfmark === '') {
                throw ValidationException::withMessages(['shelfmark' => __('کتابخانۀ تازه را انتخاب کنید یا شمارۀ تازۀ نسخه را بنویسید.')]);
            }
            if ((! $target || $target->id === (int) $record->library_id) && ($shelfmark === '' || $shelfmark === $record->shelfmark)) {
                throw ValidationException::withMessages(['shelfmark' => __('کتابخانه و شمارۀ تازه همان نشانی کنونی نسخه است.')]);
            }
        }
        // A wrong period of a person's life is the one whose button sent it (step 14.689)
        if ($apply === 'person_period_fix' && ! ($record instanceof \App\Models\Person && $record->periods()->whereKey((int) ($input['role_row_id'] ?? 0))->exists())) {
            throw ValidationException::withMessages(['role_row_id' => __('دوره را با دکمۀ کنار همان دوره در صفحۀ شخص انتخاب کنید.')]);
        }
        // ...and a wrong relation with a work that has no record is one of the rows added by hand
        if ($apply === 'remove_text_relation' && ! ($record instanceof \App\Models\Work && \Illuminate\Support\Facades\DB::table('work_text_relations')->where('id', (int) ($input['role_row_id'] ?? 0))->where('work_id', $record->id)->where('source', 'suggestion')->exists())) {
            throw ValidationException::withMessages(['role_row_id' => __('رابطه را با دکمۀ کنار همان رابطه در صفحۀ اثر انتخاب کنید.')]);
        }
        // A wrong relation names a record this one is related to (step 14.689)
        if ($apply === 'remove_relation' && $target && RecordRelations::between($record, $target)->isEmpty()) {
            throw ValidationException::withMessages(['target_id' => __('میان این دو رکورد رابطه‌ای ثبت نشده است.')]);
        }
        if ($relation['target'] && ! $target && empty($relation['target_optional'])) {
            throw ValidationException::withMessages(['target_id' => __('رکورد مقصد را انتخاب کنید.')]);
        }
        if ($target?->is($record)) {
            throw ValidationException::withMessages(['target_id' => __('رکورد مقصد نمی‌تواند خود همین رکورد باشد.')]);
        }

        return ['relation' => $relation, 'payload' => array_filter([
            'target_id' => $target?->id,
            'role' => in_array($apply, ['person_role', 'record_relation', 'text_relation', 'volume_cataloger', 'person_period'], true) ? $input['role'] : null,
            'name' => in_array($apply, ['person_role', 'volume_cataloger'], true) ? (trim($input['role_name'] ?? '') ?: null) : null,
            'volume_id' => $apply === 'volume_cataloger' && ! empty($input['volume_id']) && ! str_starts_with((string) $input['volume_id'], 'p') ? (int) $input['volume_id'] : null,
            'part_id' => $apply === 'volume_cataloger' && preg_match('/^p(\d+)$/', (string) ($input['volume_id'] ?? ''), $pm2) ? (int) $pm2[1] : null,
            // The row a removal points at, when it was sent from that row's own button
            'row_id' => in_array($apply, ['person_period_fix', 'remove_text_relation'], true) ? (int) $input['role_row_id'] : (! empty($relation['remove']) && ($record instanceof \App\Models\Work || $record instanceof \App\Models\Manuscript) && ContributorRelations::roleRows($record)->whereKey((int) ($input['role_row_id'] ?? 0))->exists() ? (int) $input['role_row_id'] : null),
            'shelfmark' => $apply === 'relocate' ? (trim($input['shelfmark'] ?? '') ?: null) : null,
        ])];
    }
}
