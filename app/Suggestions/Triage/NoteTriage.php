<?php

namespace App\Suggestions\Triage;

use App\Models\FieldSuggestion;
use App\Models\Manuscript;
use App\Models\Note;
use App\Models\NoteLink;
use App\Models\Person;
use App\Models\SourceEntry;
use App\Models\SourceItem;
use App\Models\SourceVolume;
use App\Models\Work;
use App\Suggestions\SuggestionInput;
use App\Suggestions\SuggestionRegistry;
use App\Suggestions\TextContributions;
use App\Support\TextAnchor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A published note on a source's text, read by a language model (step 14.760, backlog item 205 part C): the records
 * whose entries stand on that text are its candidates, and the fields below are what it may propose to change. A
 * proposal it is sure of becomes a pending suggestion by the note's writer, built and checked as the public form's
 * (SuggestionInput), with the note as its evidence; nothing is applied without a reviewer. `notes.triage`:
 * pending → none | suggested | unsure | failed; a reviewer may set dismissed.
 */
final class NoteTriage
{
    /** The fields a model may propose a change to: those a reader's note on a source's text can show */
    public const FIELDS = [
        'manuscript' => ['scribe_name', 'copy_date_raw', 'copy_place', 'shelfmark', 'folios', 'lines', 'dimensions', 'script_names',
            'incipit_text', 'explicit_text', 'ownership_and_seals'],
        'work' => ['primary_title', 'author_name', 'composition_date_raw', 'composition_place', 'subject_summary', 'language_summary',
            'dedication', 'print_info'],
        'person' => ['name', 'aliases', 'birth_year_hijri', 'death_year_hijri', 'life_dates_raw'],
    ];

    public const CANDIDATES = 12;

    private const ENTRY_TEXT = 3000;

    public function __construct(private readonly NoteTriager $triager) {}

    /**
     * Reads one note and records the outcome on it. Returns the outcome (none, suggested, unsure or failed).
     */
    public function run(Note $note): string
    {
        $context = self::context($note);
        if (! $context['candidates']) {
            return self::record($note, 'none', ['summary' => 'رکوردی از سایت بر این متن نیست.', 'proposals' => []]);
        }
        try {
            $reply = $this->triager->ask($context);
        } catch (Throwable $e) {
            return self::record($note, 'failed', ['error' => class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 200)]);
        }
        $answer = $reply['answer'];
        if (! $answer || ! in_array($answer['verdict'] ?? null, ['none', 'suggest', 'unsure'], true)) {
            return self::record($note, 'failed', ['error' => 'stop: ' . $reply['stop'], 'usage' => $reply['usage']]);
        }
        $made = [];
        $refused = [];
        if ($answer['verdict'] === 'suggest') {
            $keys = array_column($context['candidates'], 'key');
            foreach ((array) ($answer['proposals'] ?? []) as $proposal) {
                try {
                    $made[] = self::suggest($note, $proposal, $keys, $context['note'])->id;
                } catch (ValidationException $e) {
                    $refused[] = ($proposal['record'] ?? '?') . '/' . ($proposal['field'] ?? '?') . ': ' . collect($e->errors())->flatten()->first();
                }
            }
        }
        $outcome = match (true) {
            $made !== [] => 'suggested',
            $answer['verdict'] === 'none' => 'none',
            default => 'unsure',
        };

        return self::record($note, $outcome, [
            'verdict' => $answer['verdict'], 'summary' => (string) ($answer['summary'] ?? ''),
            'proposals' => array_values((array) ($answer['proposals'] ?? [])),
            'suggestions' => $made, 'refused' => $refused, 'usage' => $reply['usage'], 'model' => ClaudeNoteTriager::MODEL,
        ]);
    }

    /**
     * What the model is given: the note, the piece of text and its place, and the candidate records with their
     * entry's text and the fields it may change.
     */
    public static function context(Note $note): array
    {
        $link = $note->links()->whereNotNull('quote')->where('lost', false)->first();
        $record = $link?->linkable;
        $place = $record ? TextContributions::place($record, (int) $link->page) : null;
        $quote = TextAnchor::fold($link?->quote);
        $candidates = [];
        foreach ($record ? self::entries($record, (int) $link->page) : [] as $entry) {
            $citable = $entry->citable;
            $type = $citable ? SuggestionRegistry::typeKey($citable::class) : null;
            if (! isset(self::FIELDS[$type])) {
                continue;
            }
            $key = $type . ':' . $citable->getKey();
            if (isset($candidates[$key])) {
                continue;
            }
            // a copy's lines in a work's entry are its own text (copy_text); the entry's text is the work's
            $text = (string) ($entry->copy_text ?: $entry->entry_text ?: '');
            $fields = [];
            foreach (self::FIELDS[$type] as $name) {
                if ($field = SuggestionRegistry::fieldOf($citable, $name)) {
                    $fields[$name] = ['label' => $field['label'], 'current' => SuggestionRegistry::currentValue($citable, $field)];
                }
            }
            $candidates[$key] = [
                'key' => $key,
                'label' => SuggestionRegistry::describe($citable)['label'] ?? $key,
                'entry_text' => mb_substr($text, 0, self::ENTRY_TEXT),
                'quote_in_entry' => $quote !== '' && mb_strpos(TextAnchor::fold($text), $quote) !== false,
                'fields' => $fields,
            ];
        }
        // the entry the piece is in comes first, and only a few are sent
        $candidates = collect($candidates)->sortByDesc('quote_in_entry')->take(self::CANDIDATES)->values()->all();

        return [
            'note' => [
                'title' => $note->title, 'body' => $note->body, 'quote' => $link?->quote,
                'source' => $record instanceof SourceItem || $record instanceof SourceVolume ? $record->source?->title : null,
                'place' => $place['label'] ?? null,
            ],
            'candidates' => $candidates,
        ];
    }

    /**
     * @return iterable<SourceEntry> the entries printed on this text: an entry's own, or those on the page. One query
     * a kind of target: an OR of both lets the database scan the whole table.
     */
    private static function entries(Model $record, int $page): iterable
    {
        $items = [];
        $pages = [];
        foreach (NoteLink::textTargets($record, $page) as [$type, $id, $p]) {
            if ($type === SourceItem::class) {
                $items[] = $id;
            } elseif ($type === SourceVolume::class && $p) {
                $pages[$id][] = $p;
            }
        }
        $base = fn () => SourceEntry::query()->with('citable')->whereIn('citable_type', [Manuscript::class, Work::class, Person::class])->limit(100);
        $entries = $items ? $base()->whereIn('source_item_id', $items)->get() : collect();
        foreach ($pages as $volume => $list) {
            // an entry starts at most a few pages before the page it runs over
            $entries = $entries->merge($base()->where('source_volume_id', $volume)
                ->whereBetween('page_start', [max(1, min($list) - 30), max($list)])
                ->whereRaw('COALESCE(page_end, page_start) >= ?', [min($list)])->get());
        }

        return $entries->unique('id')->sortBy('id')->values();
    }

    /** One proposal as a pending suggestion by the note's writer; throws ValidationException when it does not hold. */
    private static function suggest(Note $note, array $proposal, array $keys, array $about): FieldSuggestion
    {
        $key = (string) ($proposal['record'] ?? '');
        [$type, $id] = array_pad(explode(':', $key, 2), 2, null);
        if (! in_array($key, $keys, true) || ! in_array($proposal['field'] ?? null, self::FIELDS[$type] ?? [], true)) {
            throw ValidationException::withMessages(['field_name' => 'رکورد یا فیلد از میان آنچه به مدل داده شد نیست.']);
        }
        $record = SuggestionRegistry::modelClass($type)::find((int) $id);
        $value = trim((string) ($proposal['value'] ?? ''));
        $field = $record ? SuggestionRegistry::fieldOf($record, $proposal['field']) : null;
        if (! $field) {
            throw ValidationException::withMessages(['id' => 'رکورد پیدا نشد.']);
        }
        if ($value === trim((string) SuggestionRegistry::currentValue($record, $field))) {
            throw ValidationException::withMessages(['suggested_value' => 'مقدار پیشنهادی همان مقدار کنونی است.']);
        }
        $duplicate = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->getKey())
            ->where('status', 'pending')->where('field_name', $field['name'])->where('suggested_value', $value)->exists();
        if ($duplicate) {
            throw ValidationException::withMessages(['suggested_value' => 'همین پیشنهاد در صف هست.']);
        }
        $citation = trim(implode(' — ', array_filter([
            trim(($about['source'] ?? '') . ($about['place'] ? '، ' . $about['place'] : ''), '، '),
            $about['quote'] ? '«' . $about['quote'] . '»' : null,
        ])) . "\n\nتعلیق خواننده: " . trim(($note->title ? $note->title . "\n" : '') . $note->body));
        $input = ['type' => $type, 'id' => $record->getKey(), 'kind' => 'field', 'field_name' => $field['name'],
            'suggested_value' => $value, 'rationale_citation' => mb_substr($citation, 0, 5000)];
        $validated = Validator::make($input, SuggestionInput::rules())->validate();
        // the note is written in Persian on a Persian page: the suggestion is too
        $columns = SuggestionInput::columns(Request::create('/', 'POST', $input), $record, $validated, config('locales.default'));

        return FieldSuggestion::create([
            'suggestable_type' => $record::class, 'suggestable_id' => $record->getKey(),
            'user_id' => $note->user_id, 'guest_name' => $note->user?->name, 'guest_email' => $note->user?->email, 'status' => 'pending',
            'credit_name' => $note->credit_name, 'held_credit_name' => $note->held_credit_name,
        ] + array_replace($columns, ['payload' => ($columns['payload'] ?? []) + [
            'from_note' => $note->id, 'triage' => ['model' => ClaudeNoteTriager::MODEL, 'reason' => (string) ($proposal['reason'] ?? '')],
        ]]));
    }

    private static function record(Note $note, string $outcome, array $result): string
    {
        // quietly, and without touching updated_at: the note's own saving hook must not put it back in the queue,
        // and the contributions page dates a note by it
        $note->timestamps = false;
        $note->forceFill(['triage' => $outcome, 'triaged_at' => now(), 'triage_result' => $result])->saveQuietly();
        $note->timestamps = true;

        return $outcome;
    }
}
