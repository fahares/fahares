<?php

namespace App\Http\Controllers;

use App\Auth\HeldCredit;
use App\Models\FieldSuggestion;
use App\Suggestions\NoteTypes;
use App\Suggestions\SuggestionEditor;
use App\Suggestions\SuggestionInput;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A signed-in user's own suggestions: their review status, the standing of their readings,
 * the reviewer's public note, and the name shown beside each approved correction.
 * Only suggestions sent while signed in are listed; guest ones wait for verified emails.
 * Until approval the submitter edits a suggestion, and takes it back while it waits (backlog item 33).
 */
class MySuggestionsController extends Controller
{
    public function index(Request $request)
    {
        $query = FieldSuggestion::where('user_id', $request->user()->id);

        $stats = [
            'total' => (clone $query)->count(),
            'approved' => (clone $query)->where('status', 'approved')->count(),
            'adopted' => (clone $query)->where('status', 'approved')->where('standing', 'adopted')->count(),
            'pending' => (clone $query)->where('status', 'pending')->count(),
        ];

        $suggestions = $query->with(['suggestable', 'supersededBy', 'thread.messages'])->latest('id')->paginate(25);

        return view('my.suggestions', compact('suggestions', 'stats'));
    }

    public function credit(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->user_id === $request->user()->id, 403);
        $validated = $request->validate(['credit_name' => 'nullable|string|max:150']);
        $suggestion->update(HeldCredit::columns($request->user(), $validated['credit_name'] ?? null));

        return back()->with('success', match (true) {
            (bool) $suggestion->credit_name => __('نام «:name» برای این پیشنهاد ثبت شد.', ['name' => $suggestion->credit_name]),
            (bool) $suggestion->held_credit_name => __('نام «:name» ثبت شد و پس از تأیید ایمیل شما منتشر می‌شود.', ['name' => $suggestion->held_credit_name]),
            default => __('نام شما از کنار این پیشنهاد برداشته شد.'),
        });
    }

    /**
     * The edit, from the suggestion form of the record's page (`?edit_suggestion=`), or for site feedback from this
     * page. Its kind, record and field stay; the rest is checked as a new suggestion would be.
     */
    public function update(Request $request, FieldSuggestion $suggestion)
    {
        $user = $request->user();
        abort_unless($suggestion->user_id === $user->id, 403);
        abort_unless($suggestion->editableBy($user), 409, __('این پیشنهاد دیگر ویرایش‌پذیر نیست.'));

        $extra = $request->has('credit_name') ? HeldCredit::columns($user, $request->input('credit_name')) : [];
        if ($suggestion->kind === 'feedback') {
            $validated = $request->validate(['suggested_value' => 'required|string|min:5|max:5000'], ['suggested_value.*' => __('متن گزارش را بنویسید (دست‌کم ۵ نویسه).')]);
            $columns = ['kind' => 'feedback', 'field_name' => $suggestion->field_name, 'suggested_value' => trim($validated['suggested_value'])];
        } else {
            $record = $suggestion->suggestable;
            abort_unless($record, 409, __('رکورد این پیشنهاد دیگر وجود ندارد (شاید ادغام شده است).'));
            // the suggestion's own record, kind and field, whatever the form sends
            $request->merge([
                'type' => SuggestionRegistry::typeKey($record::class),
                'id' => $record->id,
                'kind' => $suggestion->kind,
                'field_name' => $suggestion->field_name,
            ]);
            $validated = $request->validate(SuggestionInput::rules() + ['keep_files' => 'nullable|array', 'keep_files.*' => 'integer'], SuggestionInput::messages());
            $columns = $suggestion->kind === 'note'
                ? $this->noteColumns($request, $suggestion, $record, $validated)
                : SuggestionInput::columns($request, $record, $validated, $suggestion->locale ?? config('locales.default'));
        }

        $before = SuggestionEditor::edit($suggestion, $user, $columns, $extra, $request->ip());

        $message = $before === 'pending'
            ? __('ویرایش شما ذخیره شد؛ داور نسخۀ تازه را می‌بیند.')
            : __('پیشنهاد ویرایش شد و دوباره به صف داوری رفت.');

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'status' => $suggestion->status])
            : redirect()->route('my.suggestions')->with('success', $message);
    }

    public function retract(Request $request, FieldSuggestion $suggestion)
    {
        abort_unless($suggestion->user_id === $request->user()->id, 403);
        SuggestionEditor::retract($suggestion, $request->user(), $request->ip());

        return back()->with('success', __('پیشنهاد #:id پس گرفته شد. اگر بخواهید، با ویرایش آن را دوباره می‌فرستید.', ['id' => $suggestion->id]));
    }

    /** A note's typed fields, and its images: those kept from before and the new ones (stored here). */
    private function noteColumns(Request $request, FieldSuggestion $suggestion, $record, array $validated): array
    {
        $takesFiles = SuggestionInput::noteTakesFiles($suggestion->field_name);
        $existing = $takesFiles ? array_values($suggestion->payload['files'] ?? []) : [];
        $kept = array_values(array_intersect_key($existing, array_flip(array_map('intval', $validated['keep_files'] ?? []))));
        $files = $takesFiles ? $request->file('files', []) : [];
        if (count($kept) + count($files) > NoteTypes::MAX_FILES) {
            throw ValidationException::withMessages(['files' => __('حداکثر :count تصویر می‌توانید داشته باشید.', ['count' => NoteTypes::MAX_FILES])]);
        }
        if ($files && ! $request->boolean('rights_confirmed')) {
            throw ValidationException::withMessages(['rights_confirmed' => __('تأیید کنید که تصویر را خودتان تهیه کرده‌اید یا اجازۀ انتشار آن را دارید.')]);
        }

        $columns = SuggestionInput::noteColumns($record, $validated, (bool) ($kept || $files));
        // images taken out stay on disk with the revision that had them
        $paths = array_merge($kept, $files ? SuggestionController::storeNoteFiles($suggestion, $files) : []);
        if ($paths) {
            $columns['payload'] += ['files' => $paths];
        }

        return $columns;
    }

    /** Public page of the record a suggestion is about, or null once it is gone (e.g. merged away). */
    public static function recordUrl(FieldSuggestion $s): ?string
    {
        if (! $s->suggestable) {
            return null;
        }

        return SuggestionRegistry::describe($s->suggestable)['url'] ?? null;
    }

    /** Where the submitter edits it: the suggestion form on its record's page, opened for this suggestion. */
    public static function editUrl(FieldSuggestion $s): ?string
    {
        $url = $s->kind === 'feedback' ? null : self::recordUrl($s);

        return $url ? $url . (str_contains($url, '?') ? '&' : '?') . 'edit_suggestion=' . $s->id : null;
    }
}
