<?php

namespace App\Suggestions;

use App\Models\FieldSuggestion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The readings of a record's fields built from approved suggestions, as the record page shows them:
 * the main value (an adopted reading, or the catalog's own value), the alternative readings, and a
 * history of superseded readings and credited edits.
 */
class SuggestionReadings
{
    /**
     * @return Collection<string, array{label: string, adopted: ?FieldSuggestion, current: ?string,
     *     alternatives: Collection, baseline: ?string, history: Collection, count: int}>
     */
    public static function for(Model $record): Collection
    {
        $type = SuggestionRegistry::typeKey($record::class);

        $sections = FieldSuggestion::where('suggestable_type', $record::class)
            ->where('suggestable_id', $record->getKey())
            ->where('kind', 'field')
            ->where('status', 'approved')
            ->ofThisLanguage()
            ->whereNotNull('standing')
            ->with('supersededBy')
            ->orderBy('reviewed_at')->orderBy('id')
            ->get()
            // a name corrected in both languages says this page's form (step 14.659)
            ->each(function (FieldSuggestion $s) {
                $s->readInThisLanguage();
                $s->supersededBy?->readInThisLanguage();
            })
            ->groupBy('field_name')
            ->map(function (Collection $items, string $name) use ($record, $type) {
                $field = SuggestionRegistry::field($type, $name);
                // a name may have an adopted reading in each language, and a page lists those that changed its own:
                // the last of them is what the record shows, an earlier one is history
                $adopted = $items->where('standing', 'adopted')->last();
                $alternatives = $items->where('standing', 'alternative')->values();
                $history = $items->filter(fn ($s) => $s->standing === 'superseded' || ($s->standing === 'edit' && $s->credit_name)
                    || ($s->standing === 'adopted' && $s->isNot($adopted)))->values();

                // The value before the first reading was approved, normally the printed catalog's;
                // listed as a reading of its own when it differs from every approved one
                $baseline = $items->where('standing', '!=', 'edit')->first()?->current_value;
                $readings = $items->whereIn('standing', ['adopted', 'alternative'])->map(fn ($s) => self::same($s->display_value));
                if ($baseline !== null && $readings->contains(self::same($baseline))) {
                    $baseline = null;
                }
                // Without an adopted reading the record still shows the catalog's value, which is then the main one
                $current = ! $adopted && $field ? SuggestionRegistry::currentValue($record, ['name' => $name] + $field) : null;
                // The page does not tell «بی‌کاتب» / «بی‌تاریخ» from a value not given (step 14.13)
                if (isset($field['bit_label'])) {
                    [$current, $baseline] = array_map(fn ($v) => $v === $field['bit_label'] ? __('نامشخص') : $v, [$current, $baseline]);
                }
                if ($current !== null && self::same($current) === self::same((string) $baseline)) {
                    $baseline = null;
                }

                // the field's value as the catalogue holds it is Persian («بله»): the page shows it in its language
                $shown = fn (?string $v) => $field ? SuggestionRegistry::displayCurrent(['name' => $name] + $field, $v) : $v;

                return [
                    'label' => $field ? SuggestionRegistry::displayLabel($field) : $name,
                    'adopted' => $adopted,
                    'current' => $shown($current),
                    'alternatives' => $alternatives,
                    'baseline' => $shown($baseline),
                    'history' => $history,
                    'count' => ($adopted || $current !== null ? 1 : 0) + $alternatives->count() + ($baseline !== null ? 1 : 0),
                ];
            })
            ->filter(fn ($r) => $r['adopted'] || $r['alternatives']->isNotEmpty() || $r['history']->isNotEmpty());

        return self::joinConverted($sections);
    }

    /**
     * One suggestion converted into edits of several fields (death year unknown, century 4) reads as a single
     * statement: the fields whose adopted readings come from the same original are shown as one section, under
     * the first field; the other fields keep the section for their badges and are marked merged_into.
     */
    private static function joinConverted(Collection $sections): Collection
    {
        // The original itself may be approved too (the death year cleared), so it groups by its own id
        $groups = $sections->filter(fn ($r) => $r['adopted'] !== null)
            ->groupBy(fn ($r) => $r['adopted']->payload['derived_from'] ?? $r['adopted']->id, preserveKeys: true)
            ->filter(fn ($g) => $g->count() > 1);

        foreach ($groups as $group) {
            $line = fn (array $r, ?string $value) => $r['label'] . ': ' . ($value === null || trim($value) === '' ? __('نامشخص') : $value);
            $baselines = $group->filter(fn ($r) => $r['baseline'] !== null)->map(fn ($r) => $line($r, $r['baseline']));
            $joined = [
                // «A و B و C»: each joint is one key, so that a language with its own way of joining may change it
                'label' => $group->pluck('label')->reduce(fn (?string $joined, string $label) => $joined === null ? $label : __(':first و :second', ['first' => $joined, 'second' => $label])),
                'adopted' => $group->first()['adopted'],
                'value' => $group->map(fn ($r) => $line($r, $r['adopted']->display_value))->implode("\n"),
                'current' => null,
                'alternatives' => $group->pluck('alternatives')->flatten(1)->values(),
                'baseline' => $baselines->isEmpty() ? null : $baselines->implode("\n"),
                'history' => $group->pluck('history')->flatten(1)->values(),
            ];
            $joined['count'] = 1 + $joined['alternatives']->count() + ($joined['baseline'] !== null ? 1 : 0);
            $first = $group->keys()->first();
            foreach ($group->keys() as $key) {
                $sections[$key] = $joined + ($key === $first ? [] : ['merged_into' => $first]);
            }
        }

        return $sections;
    }

    /** Names credited for the main reading of a field, for the badge beside it. */
    public static function badge(Collection $readings, string $field): ?array
    {
        $r = $readings->get($field);
        if (! $r || (! $r['adopted'] && $r['alternatives']->isEmpty())) {
            return null;
        }
        $name = $r['adopted']?->credit_name;

        return [
            'count' => $r['count'],
            'title' => $r['count'] > 1
                ? trans_choice(':count قول دربارۀ این فیلد؛ جزئیات و مستندات در پایین صفحه', $r['count'], ['count' => \App\Support\Num::num($r['count'])])
                : ($name ? __('اصلاح به پیشنهاد :name', ['name' => $name]) : __('اصلاح‌شده بر پایۀ پیشنهاد پژوهشگران؛ مستند در پایین صفحه')),
        ];
    }

    private static function same(string $value): string
    {
        return preg_replace('/\s+/u', ' ', trim($value));
    }
}
