<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ReindexWorks;
use App\Models\AuditLog;
use App\Models\Library;
use App\Models\SourceEntry;
use App\Models\Subject;
use App\Support\EditMode;
use App\Support\ExternalLinks;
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
        foreach (array_intersect_key($defs, (array) $request->input('values')) as $column => [, $input, $columnRules]) {
            if ($input === 'image') {
                continue; // a file: InlineEditController::logo
            }
            if ($input === 'links') {
                $rules += ExternalLinks::rules($class, "values.{$column}");
                continue;
            }
            $rules["values.{$column}"] = $columnRules;
        }
        abort_if(! $rules, 422, 'ستونی برای ویرایش فرستاده نشد.');
        if (isset($rules['values.name']) && $model instanceof Subject) {
            $rules['values.name'][] = Rule::unique('subjects', 'name')->ignore($model->id);
        }
        // a year may come in Persian or Arabic digits
        $request->merge(['values' => collect((array) $request->input('values'))->map(fn ($v, $c) => ($defs[$c][1] ?? null) === 'year' && is_string($v) ? strtr(trim($v), array_combine([...mb_str_split('۰۱۲۳۴۵۶۷۸۹'), ...mb_str_split('٠١٢٣٤٥٦٧٨٩')], [...range(0, 9), ...range(0, 9)])) : $v)->all()]);
        // a list of links: its rows trimmed, an empty row dropped, before the rules see them
        $request->merge(['values' => collect((array) $request->input('values'))->map(fn ($v, $c) => ($defs[$c][1] ?? null) === 'links' ? ExternalLinks::rows($v) : $v)->all()]);
        $values = array_map(
            fn ($v) => is_array($v) ? $v : (($v = trim(str_replace(["\r\n", "\r"], "\n", (string) $v))) === '' ? null : $v),
            $request->validate($rules, ['values.name.unique' => 'موضوعی با همین نام هست؛ برای یکی کردن، ابزار ادغام موضوع‌ها را به کار ببرید.'] + ExternalLinks::messages('values.links'))['values']
        );
        // a list kept one item per line (a library's other names, as the panel's form keeps them), and a switch
        foreach ($values as $column => $value) {
            $values[$column] = match ($defs[$column][1]) {
                'lines' => array_values(array_unique(array_filter(array_map('trim', preg_split('/\R/u', (string) $value))))) ?: null,
                'checkbox' => (bool) $value,
                'links' => ExternalLinks::normalize($value ?: null),
                default => $value,
            };
        }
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

        // the copies carry the library's name (LibraryController::update)
        if ($log && $model instanceof Library && isset($log->new_values['name'])) {
            $model->syncManuscriptCopies();
        }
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

    /**
     * A library's logo from its page (step 14.476): a new image, its plate, or none. The previous file stays on the
     * disk, so «بازگردانی» and the audit log can put it back; the panel's form (LibraryController::update) drops it.
     */
    public function logo(Request $request)
    {
        abort_unless($request->user()->can(EditMode::TARGETS['library'][1]), 403);
        $validated = $request->validate([
            'id' => 'required|integer',
            // No SVG: it can carry scripts and would be served from our own origin
            'logo' => 'nullable|file|mimes:png,jpg,jpeg,webp,gif|max:2048',
            'logo_on_dark' => 'nullable|boolean',
            'remove_logo' => 'nullable|boolean',
        ], ['logo.mimes' => 'نشان باید PNG، JPG، WebP یا GIF باشد.', 'logo.max' => 'نشان نباید بیش از ۲ مگابایت باشد.']);
        $library = Library::findOrFail($validated['id']);
        $columns = ['logo_path', 'logo_width', 'logo_height', 'logo_on_dark'];
        $old = $library->only($columns);

        $library->logo_on_dark = (bool) ($validated['logo_on_dark'] ?? false);
        if ($request->hasFile('logo')) {
            $file = $request->file('logo');
            [$library->logo_width, $library->logo_height] = @getimagesize($file->getRealPath()) ?: [null, null];
            $library->logo_path = \Illuminate\Support\Facades\Storage::disk('public')->putFileAs(
                'libraries/logos', $file, "library_{$library->id}_" . now()->format('YmdHis') . '_' . Str::random(4) . '.' . strtolower($file->extension() ?: 'png')
            );
        } elseif ($request->boolean('remove_logo')) {
            $library->forceFill(['logo_path' => null, 'logo_width' => null, 'logo_height' => null]);
        }

        $log = null;
        if ($library->isDirty()) {
            $library->save();
            $new = array_intersect_key($library->only($columns), $library->getChanges());
            $log = AuditLog::create([
                'user_id' => $request->user()->id,
                'auditable_type' => Library::class,
                'auditable_id' => $library->id,
                'action' => 'update',
                'old_values' => array_intersect_key($old, $new),
                'new_values' => $new,
                'ip_address' => $request->ip(),
            ]);
        }

        return response()->json(['message' => $log ? 'نشان ذخیره شد.' : 'تغییری نبود.', 'log_id' => $log?->id]);
    }
}
