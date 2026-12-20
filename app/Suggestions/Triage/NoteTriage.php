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

    /** The relations it may propose (step 14.764): a copy of another work, or the same copy as another record */
    public const RELATIONS = [
        'manuscript' => ['move_to_work', 'duplicate'],
    ];

    public const CANDIDATES = 12;

    /** A refusal that says the record already holds what the proposal asks */
    public const ALREADY = 'رکورد هم‌اکنون همین را دارد.';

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
        $targets = [];
        if ($answer['verdict'] === 'suggest') {
            $keys = array_column($context['candidates'], 'key');
            foreach (array_values((array) ($answer['proposals'] ?? [])) as $i => $proposal) {
                $found = [];
                try {
                    $made[] = self::suggest($note, $proposal, $keys, $context['note'], $found)->id;
                } catch (ValidationException $e) {
                    $refused[] = ($proposal['record'] ?? '?') . '/' . (($proposal['kind'] ?? 'field') === 'field' ? ($proposal['field'] ?? '?') : $proposal['kind'])
                        . ': ' . collect($e->errors())->flatten()->first();
                }
                // the records a relation's target could be, when it is not one: for the reviewer
                if ($found) {
                    $targets[$i] = $found;
                }
            }
        }
        $already = $refused !== [] && count(array_filter($refused, fn ($r) => str_ends_with($r, self::ALREADY))) === count($refused);
        $outcome = match (true) {
            $made !== [] => 'suggested',
            $answer['verdict'] === 'none' || $already => 'none',
            default => 'unsure',
        };

        return self::record($note, $outcome, [
            'verdict' => $answer['verdict'], 'summary' => (string) ($answer['summary'] ?? ''),
            'proposals' => array_values((array) ($answer['proposals'] ?? [])),
            'suggestions' => $made, 'refused' => $refused, 'targets' => $targets, 'usage' => $reply['usage'], 'model' => ClaudeNoteTriager::MODEL,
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
                // the relations it may propose, with what the record now holds (step 14.764)
                'relations' => self::relations($type, $citable),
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

    /**
     * One proposal as a pending suggestion by the note's writer; throws ValidationException when it does not hold.
     * A relation's target found more than once, or not at all, puts the records it could be in $found.
     */
    private static function suggest(Note $note, array $proposal, array $keys, array $about, array &$found = []): FieldSuggestion
    {
        $key = (string) ($proposal['record'] ?? '');
        $kind = (string) ($proposal['kind'] ?? 'field');
        [$type, $id] = array_pad(explode(':', $key, 2), 2, null);
        $allowed = $kind === 'field' ? in_array($proposal['field'] ?? null, self::FIELDS[$type] ?? [], true) : in_array($kind, self::RELATIONS[$type] ?? [], true);
        if (! in_array($key, $keys, true) || ! $allowed) {
            throw ValidationException::withMessages(['field_name' => 'رکورد، فیلد یا رابطه از میان آنچه به مدل داده شد نیست.']);
        }
        $record = SuggestionRegistry::modelClass($type)::find((int) $id);
        if (! $record) {
            throw ValidationException::withMessages(['id' => 'رکورد پیدا نشد.']);
        }
        $citation = trim(implode(' — ', array_filter([
            trim(($about['source'] ?? '') . ($about['place'] ? '، ' . $about['place'] : ''), '، '),
            $about['quote'] ? '«' . $about['quote'] . '»' : null,
        ])) . "\n\nتعلیق خواننده: " . trim(($note->title ? $note->title . "\n" : '') . $note->body));
        $input = ['type' => $type, 'id' => $record->getKey(), 'rationale_citation' => mb_substr($citation, 0, 5000)];

        if ($kind === 'field') {
            $value = trim((string) ($proposal['value'] ?? ''));
            $field = SuggestionRegistry::fieldOf($record, $proposal['field']);
            if (! $field) {
                throw ValidationException::withMessages(['id' => 'فیلد پیدا نشد.']);
            }
            $current = trim((string) SuggestionRegistry::currentValue($record, $field));
            // an empty value asks for the field to be emptied (step 14.775), where it may be
            $clear = $value === '';
            if ($clear && (! SuggestionRegistry::clearable($field) || $current === '')) {
                throw ValidationException::withMessages(['suggested_value' => $current === '' ? self::ALREADY : 'این فیلد را نمی‌توان خالی کرد.']);
            }
            // the same value whatever its digits, spaces and punctuation (step 14.782): «1393ش» is «۱۳۹۳ ش»
            $folded = TextAnchor::fold($value);
            if (! $clear && $folded === TextAnchor::fold($current)) {
                throw ValidationException::withMessages(['suggested_value' => self::ALREADY]);
            }
            $same = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->getKey())
                ->where('status', 'pending')->where('field_name', $field['name'])->pluck('suggested_value')
                ->contains(fn ($v) => TextAnchor::fold((string) $v) === $folded);
            $input += ['kind' => 'field', 'field_name' => $field['name'], 'suggested_value' => $value] + ($clear ? ['clear' => true] : []);
        } else {
            $candidates = TriageTargets::find($kind, $record, $proposal);
            // the work it is said to be of is the copy's own: the note asks for what is already so (step 14.775)
            if ($kind === 'move_to_work' && count($candidates) === 1 && $candidates[0]->getKey() === (int) $record->work_id) {
                throw ValidationException::withMessages(['target_id' => self::ALREADY]);
            }
            $candidates = array_values(array_filter($candidates, fn ($c) => ! ($kind === 'move_to_work' && $c->getKey() === (int) $record->work_id)));
            if (count($candidates) !== 1) {
                $found = array_map(fn ($r) => ['id' => $r->getKey()] + SuggestionRegistry::describe($r), array_slice($candidates, 0, 5));
                throw ValidationException::withMessages(['target_id' => $candidates ? 'مقصد یکتا پیدا نشد (' . count($candidates) . ' نامزد).' : 'مقصد در فهارس پیدا نشد.']);
            }
            $target = $candidates[0];
            $same = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->getKey())
                ->where('status', 'pending')->where('field_name', $kind)->where('payload->target_id', $target->getKey())->exists();
            $input += ['kind' => 'relation', 'field_name' => $kind, 'target_id' => $target->getKey(), 'suggested_value' => ''];
        }
        if ($same) {
            throw ValidationException::withMessages(['suggested_value' => 'همین پیشنهاد در صف هست.']);
        }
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

    /** @return array<string, array{label: string, current: ?string}> */
    private static function relations(string $type, $record): array
    {
        $out = [];
        foreach (self::RELATIONS[$type] ?? [] as $kind) {
            $out[$kind] = ['label' => SuggestionRegistry::relation($type, $kind)['label'] ?? $kind, 'current' => match ($kind) {
                'move_to_work' => trim(($record->work?->primary_title ?? '') . ($record->work?->author_name ? ' — ' . $record->work->author_name : '')) ?: null,
                'duplicate' => trim(implode('، ', array_filter([$record->library, $record->shelfmark ? 'ش ' . $record->shelfmark : null]))) ?: null,
                default => null,
            }];
        }

        return $out;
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
