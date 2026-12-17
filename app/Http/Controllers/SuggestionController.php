<?php

namespace App\Http\Controllers;

use App\Auth\HeldCredit;
use App\Models\DateConflict;
use App\Models\FieldSuggestion;
use App\Models\Person;
use App\Support\TextSearch;
use App\Notifications\SuggestionNotifier;
use App\Suggestions\SuggestionInput;
use App\Suggestions\SuggestionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Suggestions, relations and research notes come only from signed-in users (backlog item 76; the route has
 * `auth`). Earlier guest suggestions keep their guest_name and guest_email.
 */
class SuggestionController extends Controller
{
    public function store(Request $request)
    {
        // Pages cached before the per-field form still post the class name and the old "other" field
        if (! $request->filled('type') && $request->filled('suggestable_type')) {
            $request->merge([
                'type' => SuggestionRegistry::typeKey((string) $request->input('suggestable_type')),
                'id' => $request->input('suggestable_id'),
                'kind' => $request->input('field_name') === 'other' ? 'general' : 'field',
            ]);
        }

        $validated = $request->validate(SuggestionInput::rules(), SuggestionInput::messages());

        $record = SuggestionRegistry::modelClass($validated['type'])::find($validated['id']);
        if (! $record) {
            throw ValidationException::withMessages(['id' => __('رکورد مورد نظر پیدا نشد.')]);
        }

        if ($validated['kind'] === 'note') {
            return $this->storeNote($request, $record, $validated);
        }

        $columns = SuggestionInput::columns($request, $record, $validated);
        $user = $request->user();

        $suggestion = FieldSuggestion::create([
            'suggestable_type' => $record::class,
            'suggestable_id' => $record->id,
            'user_id' => $user->id,
            'guest_name' => $user->name,
            'guest_email' => $user->email,
            'status' => 'pending',
            'date_conflict_id' => DateConflict::idNaming($validated['date_conflict_id'] ?? null, $validated['type'], (int) $record->id),
            // credit_name is sent only when the submitter ticked the consent box; held until the email is verified
        ] + $columns + HeldCredit::columns($user, $validated['credit_name'] ?? null));

        SuggestionNotifier::submitted($suggestion);

        $message = __('پیشنهاد شما ثبت شد و پس از بررسی هیئت علمی اعمال خواهد شد. سپاس از همراهی‌تان.');

        return $request->expectsJson()
            ? response()->json(['message' => $message])
            : back()->with('success', $message);
    }

    /**
     * A research note: its typed fields in payload and, for images, uploaded files. Files come with the
     * submitter's confirmation that they may publish them; they stay unlisted until approval.
     */
    private function storeNote(Request $request, $record, array $validated)
    {
        $user = $request->user();
        $files = SuggestionInput::noteTakesFiles($validated['field_name'] ?? null) ? $request->file('files', []) : [];
        if ($files && ! $request->boolean('rights_confirmed')) {
            throw ValidationException::withMessages(['rights_confirmed' => __('تأیید کنید که تصویر را خودتان تهیه کرده‌اید یا اجازۀ انتشار آن را دارید.')]);
        }
        $columns = SuggestionInput::noteColumns($record, $validated, (bool) $files);

        $suggestion = FieldSuggestion::create([
            'suggestable_type' => $record::class,
            'suggestable_id' => $record->id,
            'user_id' => $user->id,
            'guest_name' => $user->name,
            'guest_email' => $user->email,
            'status' => 'pending',
        ] + $columns + HeldCredit::columns($user, $validated['credit_name'] ?? null));

        if ($files) {
            $suggestion->update(['payload' => $columns['payload'] + ['files' => self::storeNoteFiles($suggestion, $files)]]);
        }

        SuggestionNotifier::submitted($suggestion);

        $message = __('یادداشت شما ثبت شد و پس از بررسی هیئت علمی در صفحه منتشر می‌شود. سپاس از همراهی‌تان.');

        return $request->expectsJson() ? response()->json(['message' => $message]) : back()->with('success', $message);
    }

    /** Unguessable names on the persistent public volume; served through NoteFileController. */
    public static function storeNoteFiles(FieldSuggestion $suggestion, array $files): array
    {
        return array_map(fn ($file) => $file->storeAs("notes/{$suggestion->id}", Str::random(40) . '.' . $file->extension(), 'public'), $files);
    }

    /**
     * Target picker for relational suggestions: a pasted fahares link or id, or a title/name search.
     */
    /**
     * One of the site's lists for the picker of a subject, a language or a script (step 14.682), in the language of
     * the page that asks: loaded when the picker opens, so the record pages do not carry the lists.
     */
    public function vocab(Request $request, string $list)
    {
        $locale = (string) $request->query('locale', config('locales.default'));
        $locale = array_key_exists($locale, \App\Support\Locales::active()) ? $locale : config('locales.default');

        return response()->json(\App\Support\Locales::in($locale, fn () => \App\Suggestions\Vocabularies::options($list)));
    }

    public function lookup(Request $request)
    {
        // The catalogers of a source's volumes (step 14.58): by a pasted /catalogers/ link, an id or a name
        if ($request->query('type') === 'cataloger') {
            $q = trim((string) $request->query('q', ''));
            $id = \App\Http\Controllers\Admin\SuggestionController::recordId('cataloger', $q);
            $records = $id ? \App\Models\Cataloger::whereKey($id)->get() : (mb_strlen($q) < 2 ? collect()
                : TextSearch::where(\App\Models\Cataloger::query(), 'name', $q)
                    ->orderByDesc('volumes_count')->limit(10)->get());

            return response()->json($records->map(fn ($r) => SuggestionRegistry::describe($r))->values());
        }
        $type = SuggestionRegistry::typeKey((string) $request->query('type', ''));
        $class = $type ? SuggestionRegistry::modelClass($type) : null;
        $q = trim((string) $request->query('q', ''));
        if (! $class || mb_strlen($q) < 1) {
            return response()->json([]);
        }

        if ($type === 'source') {
            // Sources are addressed by code; a few thousand rows, matched by title, short name or code
            $id = \App\Http\Controllers\Admin\SuggestionController::recordId('source', $q);
            $records = $id ? $class::whereKey($id)->get() : (mb_strlen($q) < 2 ? collect() : $class::where(fn ($w) => TextSearch::where($w, ['title', 'short_name'], $q)->orWhere('code', $q))->orderBy('rank')->limit(10)->get());

            return response()->json($records->map(fn ($r) => SuggestionRegistry::describe($r))->values());
        }
        // a subject (step 14.689): a few hundred rows, by a pasted link, an id or the name
        if ($type === 'subject') {
            $id = \App\Http\Controllers\Admin\SuggestionController::recordId('subject', $q);
            $records = $id ? $class::whereKey($id)->get() : (mb_strlen($q) < 2 ? collect() : TextSearch::where($class::query(), 'name', $q)->orderByDesc('works_count')->limit(10)->get());

            return response()->json($records->map(fn ($r) => SuggestionRegistry::describe($r))->values());
        }
        $prefix = ['manuscript' => 'm|manuscripts', 'work' => 'w|works', 'person' => 'p|people', 'library' => 'libraries'][$type];
        if (preg_match('~/(?:' . $prefix . ')/(\d+)~u', $q, $m) || preg_match('/^\s*#?(\d+)\s*$/u', strtr($q, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']), $m)) {
            $records = $class::whereKey((int) $m[1])->get();
        } elseif ($type === 'manuscript' || mb_strlen($q) < 2) {
            // Manuscripts have no useful text search here; they are picked by link or id
            $records = collect();
        } elseif ($type === 'library') {
            // Libraries are not in the search index; a few hundred rows, matched by name or city
            // ...or by its name in another language, written in the panel (step 14.657)
            $named = TextSearch::where(\App\Models\Translation::where('translatable_type', $class), 'value', $q)->pluck('translatable_id');
            $records = $class::where(fn ($w) => TextSearch::where($w, ['name', 'full_name', 'aliases', 'city'], $q)->orWhereIn('id', $named))
                ->orderByDesc('manuscripts_count')->limit(10)->get();
        } else {
            try {
                $records = $class::search(\App\Helpers\TextNormalizer::normalize($q))->take(10)->get();
            } catch (\Throwable) {
                $column = $type === 'work' ? 'primary_title' : 'name';
                $records = TextSearch::where($class::query(), $column, $q)->limit(10)->get();
            }
        }

        return response()->json($records->map(fn ($r) => SuggestionRegistry::describe($r))->values());
    }

    /** Name lookup for the scribe/author picker in the suggestion form. */
    public function people(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        try {
            $people = Person::search(\App\Helpers\TextNormalizer::normalize($q))->take(10)->get();
        } catch (\Throwable) {
            $people = TextSearch::where(Person::query(), 'name', $q)->orderByDesc('manuscripts_count')->limit(10)->get();
        }

        return response()->json($people->map(fn (Person $p) => [
            'id' => $p->id,
            // in the page's language, as the person's own page writes it
            'name' => $p->tr('name'),
            'years' => self::lifeYears($p),
            'manuscripts_count' => (int) $p->manuscripts_count,
            'works_count' => (int) $p->works_count,
            'url' => route('people.show', $p),
        ])->values());
    }

    public static function lifeYears(Person $p): ?string
    {
        return $p->life_span;
    }
}
