<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ReindexWorks;
use App\Models\AuditLog;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Support\EditMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The edit mode's columns outside the suggestion registry (backlog item 67, phase 3, step 14.459): a cataloger's name
 * and biography, a subject's name, and the text of a source entry. Each needs the permission of its own panel section
 * (EditMode::TARGETS), writes an «update» entry of the audit log as that section does, and can be taken back for a
 * while from the page (SuggestionController::undoDirectEdit).
 */
class InlineEditController extends Controller
{
    public function update(Request $request)
    {
        $request->validate([
            'target' => ['required', Rule::in(array_keys(EditMode::TARGETS))],
            'id' => 'required|integer',
            'values' => 'required|array',
        ]);
        [$class, $permission, $defs] = EditMode::TARGETS[$request->input('target')];
        abort_unless($request->user()->can($permission), 403);
        $model = $class::findOrFail($request->integer('id'));

        $rules = [];
        foreach (array_intersect_key($defs, (array) $request->input('values')) as $column => [, , $columnRules]) {
            $rules["values.{$column}"] = $columnRules;
        }
        abort_if(! $rules, 422, 'ستونی برای ویرایش فرستاده نشد.');
        if (isset($rules['values.name']) && $model instanceof Subject) {
            $rules['values.name'][] = Rule::unique('subjects', 'name')->ignore($model->id);
        }
        // a year may come in Persian or Arabic digits
        $request->merge(['values' => collect((array) $request->input('values'))->map(fn ($v, $c) => ($defs[$c][1] ?? null) === 'year' && is_string($v) ? strtr(trim($v), array_combine([...mb_str_split('۰۱۲۳۴۵۶۷۸۹'), ...mb_str_split('٠١٢٣٤٥٦٧٨٩')], [...range(0, 9), ...range(0, 9)])) : $v)->all()]);
        $values = array_map(
            fn ($v) => ($v = trim(str_replace(["\r\n", "\r"], "\n", (string) $v))) === '' ? null : $v,
            $request->validate($rules, ['values.name.unique' => 'موضوعی با همین نام هست؛ برای یکی کردن، ابزار ادغام موضوع‌ها را به کار ببرید.'])['values']
        );
        // the keys of the metadata go into its column, an emptied one dropped as the panel's form does
        $meta = array_filter($values, fn ($c) => str_starts_with($c, EditMode::META_PREFIX), ARRAY_FILTER_USE_KEY);
        $values = array_diff_key($values, $meta);
        if ($meta) {
            $metadata = $model->metadata ?? [];
            foreach ($meta as $column => $value) {
                $metadata[substr($column, strlen(EditMode::META_PREFIX))] = $value;
            }
            $values['metadata'] = array_filter($metadata, fn ($v) => $v !== null) ?: null;
        }

        $log = DB::transaction(function () use ($model, $values, $request) {
            $model->forceFill($values);
            if ($model instanceof Subject && $model->isDirty('name')) {
                // as the panel's subject form does
                $model->slug = Str::slug((string) $model->name, '-', null) ?: $model->slug;
            }
            if ($model instanceof SourceEntry && $model->isDirty(['entry_text', 'copy_text'])) {
                // a text written by hand: no automatic reading writes over it (SourceEntryController::update)
                $model->forceFill(['text_volume_number' => $model->volumeNumber(), 'text_page' => $model->page_start, 'text_status' => SourceEntry::TEXT_EDITED]);
            }
            if (! $model->isDirty()) {
                return null;
            }
            $at = fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d H:i:s') : $v;
            $old = array_map($at, array_intersect_key($model->getOriginal(), $model->getDirty()));
            $model->save();
            $new = array_map($at, array_diff_key($model->getChanges(), ['updated_at' => 1]));

            return AuditLog::create([
                'user_id' => $request->user()->id,
                'auditable_type' => $model::class,
                'auditable_id' => $model->getKey(),
                'action' => 'update',
                'old_values' => array_intersect_key($old, $new),
                'new_values' => $new,
                'ip_address' => $request->ip(),
            ]);
        });

        // a subject's name is in the search documents of its works and of their copies
        if ($log && $model instanceof Subject && isset($log->new_values['name'])) {
            ReindexWorks::dispatch($model->works()->pluck('works.id')->all());
        }

        return response()->json([
            'message' => $log ? 'ویرایش اعمال شد.' : 'تغییری نبود.',
            'log_id' => $log?->id,
            'values' => collect($defs)->keys()->mapWithKeys(fn ($c) => [$c => EditMode::value($model->fresh(), $c)])->all(),
        ]);
    }
}
