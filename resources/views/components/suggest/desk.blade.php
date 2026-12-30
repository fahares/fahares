@props(['type', 'record'])
@php
    use App\Models\FieldSuggestion;
    use App\Suggestions\SuggestionRegistry;

    $pending = FieldSuggestion::where('suggestable_type', $record::class)
        ->where('suggestable_id', $record->id)
        ->where('status', 'pending')
        ->where('kind', 'field')
        ->selectRaw('field_name, count(*) as n')
        ->groupBy('field_name')
        ->pluck('n', 'field_name');

    // The fields with an adopted reading: a documented edit in place asks what becomes of it (backlog item 67)
    $adopted = FieldSuggestion::where('suggestable_type', $record::class)->where('suggestable_id', $record->id)
        ->where('kind', 'field')->where('standing', 'adopted')->pluck('field_name')->flip();

    $fields = [];
    // With one address field per catalogue reference of the copy (backlog item 51)
    // ...but for the places in a source the reader does not see on the page, Fankha's (backlog item 147)
    $unseen = array_flip(SuggestionRegistry::unseenSourceFields($record));
    $defs = array_diff_key(SuggestionRegistry::recordFields($record), $unseen);
    $childRows = SuggestionRegistry::childRows($defs);
    foreach ($defs as $name => $def) {
        $field = ['name' => $name] + $def;
        $current = SuggestionRegistry::currentValue($record, $field, $childRows);
        // a name with a form of its own in each language: the form shows and edits the one of this page (step 14.657)
        if (\App\Suggestions\LocalForms::applies($record, $field, app()->getLocale())) {
            $current = \App\Suggestions\LocalForms::current($record, $field, app()->getLocale());
            if (isset($field['label_args']['name'])) {
                $field['label_args']['name'] = $record->trAlias($field['label_args']['name']);
            }
        }
        $fields[$name] = [
            // the labels are Persian in the registry (stored and compared); the form shows them in the page's language
            'label' => SuggestionRegistry::displayLabel($field),
            'input' => $def['input'],
            'current' => SuggestionRegistry::displayCurrent($field, $current),
            // Start the edit from the stored text, never from display stand-ins like «بی‌تاریخ»
            'prefill' => match (true) {
                $def['input'] === 'boolean' || (! empty($def['bit_column']) && $record->{$name} === null) => '',
                // a list's names as the site has them, which the picker shows as chosen (step 14.682)
                isset($def['vocab']) => \App\Suggestions\Vocabularies::prefill($record, $field, $current),
                // a city or a country as this page shows it; the suggestion takes it back to the Persian word (step 14.689)
                // (one chosen from the list is its stored word, which the picker shows by the page's name for it: step 14.710)
                isset($def['pick']) => $current ?? '',
                ! empty($def['vocab_term']) => \App\Support\Vocab::term($current) ?? '',
                default => $current ?? '',
            },
            // the site's list to choose from, for a subject, a language or a script (step 14.682)
            // (the list itself is fetched when the picker opens, from url)
            'vocab' => isset($def['vocab']) ? ['url' => route('suggestions.vocab', ['list' => $def['vocab'], 'locale' => app()->getLocale()]),
                'separator' => \App\Suggestions\Vocabularies::separator($def['vocab'])]
                // ...or one word of the libraries' cities or countries (step 14.710)
                : (isset($def['pick']) ? ['url' => route('suggestions.vocab', ['list' => $def['pick'], 'locale' => app()->getLocale()]), 'separator' => '، ', 'single' => true] : null),
            'pending' => (int) ($pending[$name] ?? 0),
            'adopted' => isset($adopted[$name]),
            'withRow' => ! empty($def['with_row']),
            'canBeAbsent' => ! empty($def['can_be_absent']),
            'unit' => $def['unit'] ?? 'ص',
            // a title's transliteration, corrected with it (step 14.286)
            'pair' => isset($def['pair']) ? ['label' => __($def['pair']['label']), 'current' => SuggestionRegistry::pairCurrent($record, $field)] : null,
            // the field that adds another title has no value now
            // ...nor has the one that adds another name (step 14.299); the value's label, or false
            'adds' => match (true) {
                ($def['alt_title'] ?? null) === 'new' => __('عنوان دیگر:'),
                ($def['alias'] ?? null) === 'new' => __('نام دیگر:'),
                // ...nor has a note to add to a copy (step 14.318)
                isset($def['new_note_type']) => __('متن یادداشت:'),
                // ...nor one more incipit or explicit of a copy (step 14.419)
                ($def['quote_item'] ?? null) === 'new' => __('متن:'),
                default => false,
            },
            // the values a choice submits stay Persian; optionLabels is what each is called on the page
            'options' => $def['options'] ?? [],
            'optionLabels' => SuggestionRegistry::displayOptions($def),
            'required' => ! empty($def['required']),
            'newNote' => isset($def['new_note_type']),
            // a record's external links, one to a line (step 14.689)
            'links' => ! empty($def['links']),
            // a value that is wrong and whose right one is not known may be asked to be emptied (step 14.690)
            'clearable' => SuggestionRegistry::clearable($def) && $current !== null && $current !== '',
        ];
    }

    $config = [
        'type' => $type,
        'typeLabel' => __(SuggestionRegistry::typeLabel($type)),
        'id' => $record->id,
        'fields' => $fields,
        'storeUrl' => route('suggestions.store'),
        // the panel's addresses have no language: a direct edit says which page it is made on
        'locale' => app()->getLocale(),
        'peopleUrl' => route('suggestions.people'),
        'lookupUrl' => route('suggestions.lookup'),
        // Relations with options carry them: roles of people in the copy, or the kinds of relation between records
        // (the options' keys are what is submitted; their labels are in the page's language)
        'relations' => SuggestionRegistry::relationChoices($type, true),
        // ...gathered in the window's cards, which «مشارکت در این صفحه» offers first (step 14.603)
        'cards' => $cards = \App\Suggestions\ContributeChoices::cards($type),
        // this record's name, for a relation's wording once the other record is chosen (step 14.290)
        'recordLabel' => in_array(SuggestionRegistry::typeKey($type), ['work', 'manuscript'], true) ? \App\Support\Bidi::isolateCodes(SuggestionRegistry::describe($record)['label']) : null,
        'csrf' => csrf_token(),
        'userName' => auth()->user()?->name,
        'creditName' => auth()->user() ? \App\Models\FieldSuggestion::creditNameFor(auth()->user()) : null,
        // Guests get a sign-in dialog instead of the form (backlog item 76); the name is published once the email is verified
        'signedIn' => auth()->check(),
        'verified' => (bool) auth()->user()?->hasVerifiedEmail(),
        'registerUrl' => route('register.post'),
        'myUrl' => route('my.suggestions'),
        'loginUrl' => route('login'),
        'googleUrl' => route('auth.google'),
        // Reviewers may fix a typo at once, without a suggestion or a reading
        'directUrl' => auth()->user()?->can('suggestions.direct_edit') ? route('admin.suggestions.direct-edit') : null,
        // ...and take it back for a while from the edit mode (backlog item 67)
        // ...or file it as an adopted reading with its source, for whoever may also adopt readings
        'readingUrl' => auth()->user()?->can('suggestions.direct_edit') && auth()->user()->can('suggestions.review') ? route('admin.suggestions.direct-reading') : null,
        'undoUrl' => auth()->user()?->can('suggestions.direct_edit') ? route('admin.suggestions.direct-edit.undo', ['log' => '__LOG__']) : null,
        // ...and run a structural tool at once, after its preview in the panel (backlog item 45)
        'structureUrl' => auth()->user()?->can('structure.direct') && in_array($type, SuggestionRegistry::STRUCTURE_TYPES, true) ? route('admin.structure.show', [$type, $record->id]) : null,
        // Research notes (see NoteTypes)
        'noteTypes' => \App\Suggestions\NoteTypes::forRecord($type, true),
        'noteFields' => array_map(fn ($label) => __($label), \App\Suggestions\NoteTypes::FIELDS),
        'maxFiles' => \App\Suggestions\NoteTypes::MAX_FILES,
        // The current number, shown beside the «moved or renumbered» suggestion
        'shelfmark' => $type === 'manuscript' ? \App\Support\ShownShelfmark::text($record->shelfmark, $record->library, $record->city) : null,
        // A source's volumes with their catalogers, for «the cataloger is someone else» (step 14.58)
        // ...and their parts, «p{id}» (step 14.689)
        'volumes' => $type === 'source' ? array_merge(\App\Suggestions\VolumeCatalogers::volumes($record, true), \App\Suggestions\VolumeCatalogers::parts($record, true)) : [],
    ];
    // The types of note a copy can take, by section of its page: «افزودن یادداشت» asks which (step 14.318)
    $newNotes = [];
    foreach ($type === 'manuscript' ? \App\Models\ManuscriptNote::GROUPS : [] as $group) {
        $types = array_filter($group['types'], fn ($noteType) => isset($fields[SuggestionRegistry::NEW_NOTE_PREFIX . $noteType]));
        if ($types) {
            $newNotes[$group['title']] = array_combine(array_map(fn ($noteType) => SuggestionRegistry::NEW_NOTE_PREFIX . $noteType, $types),
                array_map(fn ($noteType) => \App\Models\ManuscriptNote::TYPES[$noteType], $types));
        }
    }
    $config['newNotes'] = (bool) $newNotes;
    // The grounds a suggestion may stand on, instead of a required free text (step 14.156); `detail`: the note under it
    $typeKey = SuggestionRegistry::typeKey($type) ?? $type;
    // The ground's label is Persian: it is stored in front of the submitter's words («label: detail», SuggestionEditForm::basis
    // reads it back); what the form shows is its title, in the page's language
    // @i18n
    $seen = ['manuscript' => 'نسخه را خودم دیده‌ام', 'work' => 'نسخه یا چاپ اثر را خودم دیده‌ام', 'library' => 'از خود کتابخانه می‌دانم'][$typeKey] ?? null;
    // @i18n label
    $config['basis'] = array_values(array_filter([
        ['key' => 'typo', 'label' => 'غلط تایپی یا املایی است', 'fieldOnly' => true, 'detail' => 'optional', 'placeholder' => __('اگر توضیحی لازم است')],
        $seen ? ['key' => 'seen', 'label' => $seen, 'detail' => 'optional', 'placeholder' => __('مثلاً: ترقیمۀ برگ آخر، یا مهر برگ نخست')] : null,
        ['key' => 'catalog', 'label' => 'در فهرست یا منبع چاپی چنین آمده', 'detail' => 'optional', 'placeholder' => __('نام منبع، جلد و صفحه (اگر در دست دارید)')],
        ['key' => 'other', 'label' => 'دلیل یا منبع دیگر', 'detail' => 'required', 'placeholder' => __('در یک جمله بنویسید')],
    ]));
    $config['basis'] = array_map(fn ($ground) => $ground + ['title' => __($ground['label'])], $config['basis']);
    // Opened from «پیشنهادهای من» to edit one of the user's own suggestions about this record (backlog item 33)
    $config['editing'] = \App\Suggestions\SuggestionEditForm::state(request()->query('edit_suggestion'), $record, $config);
    $inputClass = 'w-full px-3 py-2.5 rounded-sm border border-line-strong bg-paper text-ink text-[15px] leading-relaxed focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 outline-none transition';
    $labelClass = 'block text-[13px] font-bold text-ink';
@endphp

<div x-data="suggestDesk(@js($config))" @suggest-field.window="start($event.detail)" @keydown.escape.window="close()">

    <!-- Edit-mode banner (backlog item 67) -->
    <div x-show="$store.edit.on" x-cloak x-transition data-edit-banner
        class="fixed bottom-4 inset-x-4 sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2 z-40 max-w-xl mx-auto p-3 sm:px-4 rounded-sm bg-[#10241C] text-[#E3F2EA] border border-emerald-500/60 shadow-2xl flex items-center gap-3 text-[13px]">
        <div class="flex-1 leading-relaxed">
            <strong class="text-emerald-300">{{ __('حالت ویرایش.') }}</strong>
            {!! __('روی :pencil کنار هر فیلد بزنید؛ ویرایش بی‌درنگ اعمال و در لاگ ممیزی ثبت می‌شود.', ['pencil' => '<span class="inline-flex w-5 h-5 items-center justify-center rounded-md bg-emerald-600 text-white align-middle">✎</span>']) !!}
        </div>
        <button type="button" @click="$store.edit.toggle()" class="shrink-0 px-4 py-2 rounded-sm border border-emerald-100/40 hover:bg-white/10 font-bold cursor-pointer">{{ __('پایان') }}</button>
    </div>

    <!-- The edit mode's editor in place: under the ✎ of its field -->
    <template x-teleport="body">
        <div x-show="inline" x-cloak x-transition.opacity data-inline-editor role="dialog" :aria-label="'{{ __('ویرایش') }} ' + field.label"
            @click.outside="if (!submitting && !$event.target.closest('[data-suggest-field]')) inline = false"
            @keydown.ctrl.enter.prevent="submitDirect()" @keydown.meta.enter.prevent="submitDirect()"
            @scroll.window.passive="inline && placeInline()" @resize.window="inline && placeInline()"
            :style="{ position: 'fixed', top: inlinePos.top + 'px', left: inlinePos.left + 'px', width: inlinePos.width + 'px' }"
            class="z-50 max-h-[80vh] overflow-y-auto p-3 rounded-sm bg-surface border-2 border-emerald-600 shadow-2xl text-start text-sm space-y-2">
            <div class="flex items-baseline justify-between gap-2">
                <span class="font-bold text-ink" x-text="field.label"></span>
                <span class="text-[11px] text-muted">{!! __('ذخیره: :save · انصراف: :cancel', ['save' => '<kbd dir="ltr">Ctrl+Enter</kbd>', 'cancel' => '<kbd dir="ltr">Esc</kbd>']) !!}</span>
            </div>
            <div x-ref="inlineInput" class="space-y-2">
                <template x-if="['textarea', 'quote', 'list'].includes(field.input)">
                    <textarea x-model="value" rows="5" class="{{ $inputClass }}" :placeholder="field.input === 'list' ? '{{ __('هر مورد در یک سطر') }}' : (field.links ? '{{ __('هر پیوند در یک سطر: برچسب، دونقطه و نشانی؛ مثلاً «وبگاه کتابخانه: https://…»') }}' : '')"></textarea>
                </template>
                <template x-if="['text', 'hijri_date'].includes(field.input) && !field.vocab">
                    <input type="text" x-model="value" @keydown.enter.prevent="submitDirect()" class="{{ $inputClass }}">
                </template>
                <template x-if="field.vocab">
                    <x-suggest.vocab-picker :input-class="$inputClass" tone="emerald" />
                </template>
                <template x-if="field.input === 'integer'">
                    <input type="text" inputmode="numeric" x-model="value" @keydown.enter.prevent="submitDirect()" class="{{ $inputClass }} font-mono w-40">
                </template>
                <template x-if="field.input === 'choice'">
                    <select x-model="value" class="{{ $inputClass }} w-56">
                        <option value="" disabled :selected="value === ''">{{ __('— برگزینید —') }}</option>
                        <template x-for="option in field.options" :key="option">
                            <option :value="option" x-text="field.optionLabels?.[option] || option || '—'" :selected="option === value"></option>
                        </template>
                    </select>
                </template>
                <!-- several of a few values: the forms of a work (step 14.707) -->
                <template x-if="field.input === 'choices'">
                    <div class="flex flex-wrap gap-x-4 gap-y-1 pt-1">
                        <template x-for="option in field.options" :key="option">
                            <label class="inline-flex items-center gap-1.5"><input type="checkbox" :checked="(value || '').split('، ').includes(option)" @change="value = field.options.filter((o) => o === option ? $event.target.checked : (value || '').split('، ').includes(o)).join('، ')" class="text-emerald"> <span x-text="field.optionLabels?.[option] || option"></span></label>
                        </template>
                    </div>
                </template>
                <template x-if="field.input === 'boolean'">
                    <div class="flex gap-5 pt-1">
                        <label class="inline-flex items-center gap-1.5 font-bold"><input type="radio" value="بله" x-model="value" class="text-emerald-600"> {{ __('بله') }}</label>
                        <label class="inline-flex items-center gap-1.5 font-bold"><input type="radio" value="خیر" x-model="value" class="text-emerald-600"> {{ __('خیر') }}</label>
                    </div>
                </template>
                <template x-if="field.input === 'person'">
                    <div class="relative">
                        <input type="text" x-model="value" @input="searchPeople()" autocomplete="off" class="{{ $inputClass }}" placeholder="{{ __('نام را بنویسید و از فهرست اشخاص انتخاب کنید') }}">
                        <ul x-show="personResults.length" class="absolute z-10 inset-x-0 mt-1 max-h-56 overflow-y-auto rounded-sm border border-line-strong bg-white dark:bg-paper shadow-xl">
                            <template x-for="p in personResults" :key="p.id">
                                <li><button type="button" @click="pickPerson(p)" class="w-full text-start px-3 py-2 hover:bg-emerald-50 dark:hover:bg-emerald-950/40 flex justify-between gap-2">
                                    <span class="font-bold text-ink" x-text="p.name"></span>
                                    <span class="text-muted shrink-0" x-text="[p.years, p.manuscripts_count + ' {{ __('نسخه') }}'].filter(Boolean).join(' · ')"></span>
                                </button></li>
                            </template>
                        </ul>
                        <p class="mt-1 text-xs" :class="personId ? 'text-emerald-700 dark:text-emerald-400' : 'text-muted'" x-text="personId ? '✓ {{ __('به شخص ثبت‌شده پیوند می‌خورد.') }}' : '{{ __('بی انتخاب از فهرست، فقط متن نام عوض می‌شود و پیوند می‌ماند.') }}'"></p>
                    </div>
                </template>
                <template x-if="field.pair">
                    <label class="grid gap-1"><span class="text-xs text-muted" x-text="field.pair.label"></span>
                        <input type="text" x-model="pairValue" dir="ltr" data-pair-value class="{{ $inputClass }} text-start"></label>
                </template>
            </div>
            <!-- A correction of substance is filed as an adopted reading with its source (backlog item 67, phase 2) -->
            <template x-if="config.readingUrl">
                <div class="space-y-2 pt-1 border-t border-line">
                    <label class="flex items-center gap-2 pt-2 text-[13px] cursor-pointer">
                        <input type="checkbox" x-model="documented" data-inline-documented class="rounded text-emerald-600">
                        <span><strong>{{ __('این اصلاح محتوایی است:') }}</strong> {{ __('با مأخذش قرائت منتخب شود و در اصلاحات عمومی صفحه بیاید.') }}</span>
                    </label>
                    <div x-show="documented" class="space-y-2">
                        <label class="grid gap-1"><span class="text-xs font-bold text-ink">{{ __('مأخذ:') }}</span>
                            <input type="text" x-model="rationale" data-inline-citation class="{{ $inputClass }}" placeholder="{{ __('مثلاً: ترقیمۀ نسخه، برگ ۲۱۰ب؛ یا الذریعه، ج ۴، ص ۱۲') }}"></label>
                        <p x-show="errors.rationale_citation" x-text="errors.rationale_citation" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                        <template x-if="field.adopted">
                            <div class="space-y-2 p-2 rounded-sm bg-paper">
                                <p class="text-xs text-muted">{{ __('این فیلد قرائت منتخب پیشینی دارد. آن قرائت:') }}</p>
                                <div class="flex gap-4 text-xs">
                                    <label class="inline-flex items-center gap-1.5"><input type="radio" value="superseded" x-model="previousStanding" class="text-emerald-600"> {{ __('منسوخ شود') }}</label>
                                    <label class="inline-flex items-center gap-1.5"><input type="radio" value="alternative" x-model="previousStanding" class="text-emerald-600"> {{ __('«قول دیگر» بماند') }}</label>
                                </div>
                                <label class="grid gap-1"><span class="text-xs font-bold text-ink">{{ __('یادداشت عمومی: چرا این قول ترجیح دارد؟') }}</span>
                                    <textarea x-model="publicNote" rows="2" data-inline-public-note class="{{ $inputClass }}"></textarea></label>
                                <p x-show="errors.public_note || errors.previous_standing" x-text="errors.public_note || errors.previous_standing" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
            <p x-show="errors.suggested_value || errors.form || errors.field_name" x-text="errors.suggested_value || errors.form || errors.field_name" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
            <div class="flex items-center gap-2">
                <button type="button" @click="submitDirect()" :disabled="submitting" data-inline-save
                    class="px-4 py-1.5 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold cursor-pointer disabled:opacity-50"
                    x-text="submitting ? '{{ __('در حال ذخیره…') }}' : '{{ __('ذخیره') }}'"></button>
                <button type="button" @click="inline = false" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold cursor-pointer">{{ __('انصراف') }}</button>
                <button type="button" @click="inlineToForm()" class="ms-auto text-xs text-cinnabar hover:underline cursor-pointer" title="{{ __('همین فیلد در فرم پیشنهاد، برای پیشنهاد مستند یا قرائت') }}">{{ __('فرم کامل') }}</button>
            </div>
        </div>
    </template>

    <!-- After an edit in place: what was saved, and «بازگردانی» for a while -->
    <div x-show="undo" x-cloak x-transition.opacity data-edit-undo role="status"
        class="fixed bottom-24 inset-x-4 sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2 z-40 max-w-md mx-auto px-4 py-2.5 rounded-sm bg-surface border border-emerald-600 shadow-xl flex items-center gap-3 text-[13px]">
        <span class="flex-1 text-ink" x-text="undo ? (undo.error || (undo.undone ? '{{ __('«:label» بازگردانده شد.') }}'.replace(':label', undo.label) : (undo.id ? '{{ __('«:label» ذخیره شد.') }}'.replace(':label', undo.label) : '{{ __('تغییری در «:label» نبود.') }}'.replace(':label', undo.label)))) : ''"></span>
        <button type="button" x-show="undo && undo.id && !undo.error" @click="takeBack()" :disabled="undoBusy" data-edit-undo-button
            class="shrink-0 px-3 py-1 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar cursor-pointer disabled:opacity-50">{{ __('بازگردانی') }}</button>
    </div>

    <!-- Suggestion-mode banner -->
    <div x-show="$store.suggest.on && !$store.edit.on" x-cloak x-transition
        class="fixed bottom-4 inset-x-4 sm:inset-x-auto sm:left-1/2 sm:-translate-x-1/2 z-40 max-w-xl mx-auto p-3 sm:px-4 rounded-sm bg-[#221C17] text-[#F3EAD6] border border-gold/50 shadow-2xl flex items-center gap-3 text-[13px]">
        <div class="flex-1 leading-relaxed">
            <strong class="text-amber-200">{{ __('اصلاح فیلدها.') }}</strong>
            {!! __('روی :pencil کنار هر فیلد بزنید. فیلدهای خالی این صفحه هم اکنون دیده می‌شوند.', ['pencil' => '<span class="inline-flex w-5 h-5 items-center justify-center rounded-md bg-amber-50 text-cinnabar align-middle">✎</span>']) !!}
        </div>
        <div class="flex gap-2 shrink-0">
            <button type="button" @click="$store.suggest.toggle()" class="px-4 py-2 rounded-sm border border-amber-100/40 hover:bg-white/10 font-bold cursor-pointer">{{ __('پایان') }}</button>
        </div>
    </div>

    <!-- Modal -->
    <div x-show="open" x-cloak x-transition.opacity
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm">
        <div @click.outside="close()" role="dialog" aria-modal="true" aria-labelledby="suggest-desk-title"
            class="bg-surface w-full max-w-xl rounded-sm border border-gold shadow-2xl text-start max-h-[92vh] overflow-y-auto text-sm text-ink">

            <div class="sticky top-0 z-10 flex items-start justify-between gap-3 px-5 sm:px-7 pt-5 pb-3 bg-surface border-b border-line">
                <p id="suggest-desk-title" class="font-naskh text-xl font-bold text-ink leading-relaxed" x-text="open ? (editing || editedId ? '{{ __('ویرایش پیشنهاد') }} #' + (editing ? editing.id : editedId) : (mode === 'choose' ? '{{ __('چه می‌خواهید بگویید؟') }}' : (mode === 'general' ? '{{ __('پیشنهاد دربارۀ این صفحه') }}' : (mode === 'note' ? '{{ __('افزودن یادداشت یا منبع') }}' : title)))) : ''"></p>
                <button type="button" @click="close()" class="w-8 h-8 shrink-0 inline-flex items-center justify-center rounded-sm text-muted hover:text-ink hover:bg-paper text-lg cursor-pointer" aria-label="{{ __('بستن') }}">✕</button>
            </div>
            <div class="px-5 sm:px-7 py-5">

            <!-- Thank-you state -->
            <template x-if="done">
                <div class="space-y-4">
                    <div class="p-4 rounded-sm bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-300 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 font-bold leading-relaxed" x-text="done"></div>
                    <p class="text-[13px] text-muted leading-relaxed" x-show="editedId">
                        <a :href="config.myUrl" class="font-bold text-cinnabar hover:underline" data-edit-back>{{ __('بازگشت به «پیشنهادهای من»') }}</a>
                    </p>
                    <p class="text-[13px] text-muted leading-relaxed" x-show="!editedId">
                        {!! __('نتیجۀ بررسی به شما خبر داده می‌شود. وضعیت همۀ پیشنهادهایتان در :link هست.', ['link' => '<a href="' . e(route('my.suggestions')) . '" class="font-bold text-cinnabar hover:underline">' . e(__('«پیشنهادهای من»')) . '</a>']) !!}
                    </p>
                    @auth<x-web-push context="suggest" />@endauth
                    <div class="flex justify-end">
                        <button type="button" @click="close()" class="px-5 py-2.5 bg-cinnabar hover:opacity-90 text-on-cinnabar rounded-sm font-bold cursor-pointer">{{ __('بستن') }}</button>
                    </div>
                </div>
            </template>

            <!-- «چه می‌خواهید بگویید؟»: the window's first step (step 14.603) -->
            <template x-if="!done && mode === 'choose'">
                <div class="space-y-5" data-contribute-choices>
                    <div class="grid gap-2">
                        <x-suggest.choice key="field" icon="field" :main="true" :title="__('یک مقدار غلط است یا جا افتاده')"
                            :example="__('تاریخ، نام، شماره…؛ ✎ کنار همان را می‌زنید')" />
                        @if($config['noteTypes'])
                            <x-suggest.choice key="note" icon="note" :main="true" :title="__('چیزی می‌دانم که در صفحه نیست')"
                                :example="\App\Suggestions\ContributeChoices::noteExample($type)" />
                        @endif
                    </div>
                    @if($cards)
                        <div class="space-y-2">
                            <p class="text-xs font-bold text-muted">{{ \App\Suggestions\ContributeChoices::heading($type) }}</p>
                            <div class="grid sm:grid-cols-2 gap-2">
                                @foreach($cards as $card)
                                    <x-suggest.choice :key="$card['key']" :icon="$card['icon']" :title="$card['title']" :example="$card['example']" />
                                @endforeach
                            </div>
                        </div>
                    @endif
                    <x-suggest.choice key="free" icon="more" :other="true" :title="__('چیز دیگری')" :example="__('هر نکته‌ای که در گزینه‌های بالا نمی‌گنجد')" />
                    {{-- the illustrated guide to all of this (step 14.620) --}}
                    <p class="m-0 text-xs text-muted text-center"><a href="{{ route('guide.contribute') }}" target="_blank" class="text-cinnabar hover:underline" data-contribute-guide-link>{{ __('راهنمای مشارکت، با تصویر') }}</a></p>
                </div>
            </template>

            <template x-if="!done && mode !== 'choose'">
                <form @submit.prevent="submit()" @input="saveDraft()" @change="saveDraft()" class="space-y-5">

                    <!-- Editing one of the user's own suggestions (backlog item 33) -->
                    <template x-if="editing">
                        <div class="p-3 rounded-sm bg-sky-50 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-900 text-[13px] text-sky-900 dark:text-sky-200 leading-relaxed space-y-1.5" data-editing-banner>
                            <p x-show="editing.status === 'pending' && !editing.awaiting">{{ __('این پیشنهاد هنوز در انتظار داوری است؛ داور نسخۀ ویرایش‌شده را می‌بیند.') }}</p>
                            <p x-show="editing.status === 'pending' && editing.awaiting">{{ __('داور پرسشی دربارۀ این پیشنهاد کرده است؛ ویرایش آن پاسخ شما به‌شمار می‌آید و پیشنهاد به صف داوری برمی‌گردد.') }}</p>
                            <p x-show="editing.status === 'rejected'">{{ __('این پیشنهاد رد شده بود. با ذخیرۀ تغییرات، دوباره به صف داوری می‌رود.') }}</p>
                            <p x-show="editing.status === 'retracted'">{{ __('این پیشنهاد را پس گرفته بودید. با ذخیره، دوباره به صف داوری می‌رود.') }}</p>
                            <p x-show="editing.publicNote" class="whitespace-pre-line"><span class="font-bold">{{ __('یادداشت داور:') }}</span> <span x-text="editing.publicNote"></span></p>
                        </div>
                    </template>

                    <!-- The choice this form answers (step 14.603); a card with more than one relation asks which -->
                    <template x-if="mode === 'general' || mode === 'note'">
                        <div class="space-y-3" data-chosen-card>
                            <button type="button" x-show="!editing" @click="backToChoices()" class="text-[13px] font-bold text-cinnabar hover:underline cursor-pointer" data-back-to-choices>→ {{ __('گزینۀ دیگری') }}</button>
                            @php
                                $chosen = [['key' => 'note', 'icon' => 'note', 'title' => __('چیزی می‌دانم که در صفحه نیست')], ['key' => 'free', 'icon' => 'more', 'title' => __('چیز دیگری')], ...$cards];
                            @endphp
                            @foreach($chosen as $card)
                                <template x-if="cardKey === @js($card['key'])">
                                    <div class="flex items-center gap-3 px-3 py-2.5 rounded-sm bg-amber-50/70 dark:bg-amber-950/30">
                                        <span class="shrink-0 w-8 h-8 rounded-sm bg-white dark:bg-paper text-cinnabar inline-flex items-center justify-center"><x-suggest.icon :name="$card['icon']" /></span>
                                        <span class="font-bold text-ink leading-relaxed">{{ $card['title'] }}</span>
                                    </div>
                                </template>
                            @endforeach
                            <template x-if="card && card.relations.length > 1">
                                <fieldset class="space-y-1.5">
                                    <legend class="{{ $labelClass }} mb-1.5">{{ __('کدام درست است؟') }}</legend>
                                    <div class="grid sm:grid-cols-2 gap-2">
                                        <template x-for="r in card.relations" :key="r.key">
                                            <label class="flex items-start gap-2 px-3 py-2 rounded-sm border cursor-pointer transition leading-relaxed"
                                                :class="relationKey === r.key ? 'border-cinnabar bg-cinnabar/5 text-ink font-bold' : 'border-line-strong hover:border-gold'">
                                                <input type="radio" name="relation" :value="r.key" x-model="relationKey" @change="chooseRelation()" :disabled="Boolean(editing)" class="mt-1 text-cinnabar focus:ring-cinnabar">
                                                <span x-text="r.label"></span>
                                            </label>
                                        </template>
                                    </div>
                                </fieldset>
                            </template>
                        </div>
                    </template>

                    <template x-if="mode === 'general'">
                        <div class="space-y-3">
                            <p x-show="!relationKey" class="text-xs text-muted leading-relaxed">
                                {{ __('هر نکته‌ای که در گزینه‌های دیگر نمی‌گنجد اینجا بنویسید.') }}
                            </p>

                            <!-- A person connected with the copy: role, then a person from the list or a name -->
                            <template x-if="relation && relation.options">
                                <div class="space-y-1">
                                    <label class="block text-[13px] font-bold text-ink" x-text="['person_role', 'volume_cataloger'].includes(relation.apply) ? '{{ __('نقش:') }}' : (relation.apply === 'person_period' ? '{{ __('نوع دوره:') }}' : '{{ __('نوع رابطه:') }}')"></label>
                                    <select x-model="roleKey" class="{{ $inputClass }}">
                                        <option value="">{{ __('انتخاب کنید…') }}</option>
                                        <template x-for="(label, key) in relation.options" :key="key"><option :value="key" x-text="relationLabel(label)"></option></template>
                                    </select>
                                    <p x-show="errors.role" x-text="errors.role" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                </div>
                            </template>

                            <!-- Target picker for relational suggestions (another name of a person has none) -->
                            <template x-if="relation && relation.target">
                                <div class="space-y-1 relative">
                                    <label class="block text-[13px] font-bold text-ink"
                                        x-text="relation.apply === 'source_link' ? (relation.target === 'library' ? '{{ __('کتابخانۀ درست (اگر این منبع به کتابخانه‌ای وابسته نیست، خالی بگذارید):') }}' : '{{ __('منبعی که این منبع یکی از چاپ‌های آن است (اگر از چاپ‌های منبع ثبت‌شده نیست، خالی بگذارید):') }}') : relation.target === 'cataloger' ? '{{ __('فهرست‌نگار (اگر در فهارس ثبت شده است):') }}' : relation.apply === 'relocate' ? '{{ __('کتابخانۀ تازه (اگر کتابخانه عوض شده است):') }}' : relation.target === 'library' ? '{{ __('آن کتابخانۀ دیگر:') }}' : (relation.target_optional ? '{{ __('شخص (اگر در فهارس ثبت شده است):') }}' : (relation.target === 'work' ? '{{ __('آن اثر دیگر:') }}' : (relation.target === 'person' ? '{{ __('آن شخص در فهارس:') }}' : '{{ __('آن نسخۀ دیگر:') }}')))"></label>
                                    <input type="text" x-model="targetQuery" @input="searchTargets()" autocomplete="off" class="{{ $inputClass }}"
                                        :placeholder="relation.target === 'source' ? '{{ __('عنوان منبع را بنویسید یا پیوند صفحه‌اش را بچسبانید') }}' : relation.target === 'cataloger' ? '{{ __('نام فهرست‌نگار را بنویسید یا پیوند صفحه‌اش در فهارس را بچسبانید') }}' : relation.target === 'manuscript' ? '{{ __('پیوند یا شناسۀ نسخه در فهارس، مثلاً fahares.net/m/1234') }}' : (relation.target === 'library' ? '{{ __('نام کتابخانه یا شهر را بنویسید') }}' : '{{ __('عنوان یا نام را بنویسید، یا پیوند فهارس را بچسبانید') }}')">
                                    <ul x-show="targetResults.length" class="absolute z-10 inset-x-0 mt-1 max-h-56 overflow-y-auto rounded-sm border border-line-strong bg-white dark:bg-paper shadow-xl">
                                        <template x-for="r in targetResults" :key="r.id">
                                            <li>
                                                <button type="button" @click="pickTarget(r)" class="w-full text-start px-3 py-2 hover:bg-amber-50 dark:hover:bg-amber-950/40">
                                                    <span class="block font-bold text-ink" x-text="r.label"></span>
                                                    <span class="block text-muted" x-text="'#' + r.id + (r.sub ? ' · ' + r.sub : '')"></span>
                                                </button>
                                            </li>
                                        </template>
                                    </ul>
                                    <template x-if="target">
                                        <div class="p-2.5 rounded-sm bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-300 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200">
                                            ✓ <a :href="target.url" target="_blank" class="font-bold hover:underline" x-text="target.label"></a>
                                            <span class="text-emerald-700/70 dark:text-emerald-300/70" x-text="'#' + target.id"></span>
                                        </div>
                                    </template>
                                    <p x-show="errors.target_id" x-text="errors.target_id" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                    <template x-if="['person_role', 'volume_cataloger'].includes(relation.apply) && !target">
                                        <div class="space-y-1 pt-1">
                                            <label class="block text-[13px] font-bold text-ink" x-text="relation.apply === 'volume_cataloger' ? '{{ __('یا نام او، همان‌گونه که در صفحۀ عنوان یا دیباچۀ فهرست آمده:') }}' : config.type === 'work' ? '{{ __('یا نام او، همان‌گونه که در فهرست یا دیباچه آمده:') }}' : '{{ __('یا نام او، همان‌گونه که در نسخه آمده:') }}'"></label>
                                            <input type="text" x-model="roleName" class="{{ $inputClass }}" placeholder="{{ __('مثلاً محمدحسین بن علی تبریزی') }}">
                                            <p x-show="errors.role_name" x-text="errors.role_name" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                        </div>
                                    </template>
                                </div>
                            </template>

                            <!-- A cataloger of the source: one volume or all, with the people each has now (step 14.58) -->
                            <template x-if="relation && relation.apply === 'volume_cataloger'">
                                <div class="space-y-1">
                                    <label class="block text-[13px] font-bold text-ink">{{ __('کدام جلد:') }}</label>
                                    <select x-model="volumeId" class="{{ $inputClass }}">
                                        <option value="">{{ __('همۀ جلدها') }}</option>
                                        <template x-for="v in config.volumes" :key="v.id">
                                            <option :value="String(v.id)" x-text="v.label + (v.people ? ' — {{ __('اکنون:') }} ' + v.people : ' — {{ __('فهرست‌نگار ثبت نشده') }}')"></option>
                                        </template>
                                    </select>
                                    <p class="text-xs text-muted leading-relaxed" x-text="relation.replace ? '{{ __('شخص انتخاب‌شده جای فهرست‌نگار کنونیِ همان نقش را در جلد می‌گیرد.') }}' : '{{ __('شخص انتخاب‌شده کنار فهرست‌نگاران کنونی جلد می‌آید.') }}'"></p>
                                    <p x-show="errors.volume_id" x-text="errors.volume_id" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                </div>
                            </template>

                            <!-- The copy moved or was renumbered: the new shelfmark (the library is picked above) -->
                            <template x-if="relation && relation.apply === 'relocate'">
                                <div class="space-y-1">
                                    <label class="block text-[13px] font-bold text-ink">{{ __('شمارۀ تازۀ نسخه (اگر شماره عوض شده است):') }}</label>
                                    <input type="text" x-model="newShelfmark" class="{{ $inputClass }}" :placeholder="'{{ __('شمارۀ کنونی:') }} ' + (config.shelfmark ?? '{{ __('بی‌شماره') }}')">
                                    <p class="text-xs text-muted leading-relaxed">{{ __('اگر کتابخانۀ تازه در فهرست نیست، نام و شهرش را در توضیح بنویسید. نشانی پیشین نسخه در شناسنامه‌اش می‌ماند.') }}</p>
                                    <p x-show="errors.shelfmark" x-text="errors.shelfmark" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                </div>
                            </template>
                        </div>
                    </template>

                    <template x-if="mode === 'field'">
                        <div class="space-y-3">
                            {{-- a note to add to the copy: its type first, which is the field (step 14.318) --}}
                            <template x-if="picking">
                                <div class="space-y-1">
                                    <label for="suggest-new-note-type" class="{{ $labelClass }}">{{ __('نوع یادداشت:') }}</label>
                                    <select id="suggest-new-note-type" x-model="newNoteName" @change="chooseNewNote()" required data-new-note-type class="{{ $inputClass }} sm:w-72">
                                        <option value="">{{ __('انتخاب کنید…') }}</option>
                                        @foreach($newNotes as $groupTitle => $groupTypes)
                                            <optgroup label="{{ __($groupTitle) }}">
                                                @foreach($groupTypes as $fieldName => $typeLabel)
                                                    <option value="{{ $fieldName }}">{{ __($typeLabel) }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                    <p x-show="errors.note_type" x-text="errors.note_type" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                </div>
                            </template>
                            <div class="space-y-1" x-show="!field.adds && !picking">
                                <span class="block text-xs font-bold text-muted">{{ __('اکنون در فهارس:') }}</span>
                                <div class="px-3 py-2 border-s-2 border-line-strong text-ink/80 whitespace-pre-line max-h-32 overflow-y-auto leading-relaxed">
                                    <span x-text="field.current ?? '{{ __('ثبت نشده') }}'"></span>
                                    <template x-if="field.pair && field.pair.current"><span class="block text-xs text-muted" dir="ltr" x-text="field.pair.current"></span></template>
                                </div>
                            </div>
                            <template x-if="field.pending > 0">
                                <p class="p-2.5 rounded-sm bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-900 text-[13px] text-amber-800 dark:text-amber-300 leading-relaxed">
                                    {!! __('برای این فیلد :n پیشنهاد دیگر در انتظار بررسی است.', ['n' => '<strong x-text="field.pending"></strong>']) !!}
                                </p>
                            </template>
                        </div>
                    </template>

                    <!-- Research note: typed fields, and images for the image type -->
                    <template x-if="mode === 'note'">
                        <div class="space-y-3">
                            <div class="space-y-1.5">
                                <span class="block text-[13px] font-bold text-ink">{{ __('چه چیزی؟') }}</span>
                                <div class="flex flex-wrap gap-1.5" data-note-types>
                                    <template x-for="t in Object.values(config.noteTypes)" :key="t.key">
                                        <label class="px-3 py-1 rounded-full border text-[13px] leading-relaxed transition"
                                            :class="[noteType === t.key ? 'border-cinnabar bg-cinnabar/5 text-cinnabar font-bold' : 'border-line-strong hover:border-gold', editing ? 'cursor-default' : 'cursor-pointer']">
                                            <input type="radio" name="note_type" :value="t.key" x-model="noteType" :disabled="Boolean(editing)" class="sr-only"> <span x-text="t.label"></span>
                                        </label>
                                    </template>
                                </div>
                                <p class="text-xs text-muted leading-relaxed" x-text="noteDef.hint"></p>
                            </div>
                            <template x-for="f in noteDef.fields" :key="noteType + f">
                                <div class="space-y-1">
                                    <label class="block text-[13px] font-bold text-ink">
                                        <span x-text="config.noteFields[f]"></span><span x-show="noteDef.required.includes(f)" class="text-red-600"> *</span>
                                    </label>
                                    <template x-if="f === 'text'">
                                        <textarea x-model="note[f]" rows="4" class="{{ $inputClass }}"></textarea>
                                    </template>
                                    <template x-if="f !== 'text'">
                                        <input type="text" x-model="note[f]" :dir="f === 'url' ? 'ltr' : null" :placeholder="f === 'url' ? 'https://' : ''" class="{{ $inputClass }}">
                                    </template>
                                    <p x-show="errors['note.' + f]" x-text="errors['note.' + f]" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                </div>
                            </template>
                            <template x-if="noteDef.files">
                                <div class="space-y-1.5 p-3 rounded-sm bg-paper border border-line">
                                    <span class="block text-[13px] font-bold text-ink">{!! __('بارگذاری تصویر (اختیاری؛ حداکثر :n تصویر):', ['n' => '<span x-text="config.maxFiles"></span>']) !!}</span>
                                        <template x-if="keptFiles.length">
                                            <div class="flex flex-wrap gap-3" data-kept-files>
                                                <template x-for="f in keptFiles" :key="f.index">
                                                    <label class="flex flex-col items-center gap-1 text-xs cursor-pointer">
                                                        <img :src="f.url" alt="" class="w-20 h-20 object-cover rounded-sm border border-line" :class="f.keep ? '' : 'opacity-30'">
                                                        <span class="flex items-center gap-1"><input type="checkbox" x-model="f.keep" class="rounded text-cinnabar"> {{ __('بماند') }}</span>
                                                    </label>
                                                </template>
                                            </div>
                                        </template>
                                        <div class="space-y-1.5">
                                            <input type="file" accept="image/jpeg,image/png,image/webp" multiple @change="pickFiles($event)" class="block w-full text-ink/80">
                                            <p class="text-xs text-muted">{{ __('تصویرهای بزرگ پیش از ارسال کوچک می‌شوند.') }}</p>
                                            <template x-if="noteFiles.length">
                                                <p class="text-emerald-700 dark:text-emerald-400" x-text="noteFiles.length + ' {{ __('تصویر آمادۀ ارسال') }}'"></p>
                                            </template>
                                            <label x-show="noteFiles.length" class="flex items-start gap-2 cursor-pointer">
                                                <input type="checkbox" x-model="rightsOk" class="mt-0.5 rounded border-stone-300 text-cinnabar">
                                                <span>{{ __('این تصویر را خودم تهیه کرده‌ام یا اجازۀ انتشار آن را دارم.') }}</span>
                                            </label>
                                            <p x-show="errors.files || errors.rights_confirmed" x-text="errors.files || errors.rights_confirmed" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                                        </div>
                                </div>
                            </template>
                        </div>
                    </template>

                    <template x-if="mode !== 'note'">
                        <div class="space-y-4">
                    <!-- Suggested value, by input type -->
                    <div class="space-y-1" x-show="!picking || field.name">
                        {{-- a relation sent from one row has no card to name it (step 14.689) --}}
                        <p class="text-[13px] text-muted" x-show="mode === 'general' && relation?.from_row" x-text="relation?.label"></p>
                        <label class="block text-[13px] font-bold text-ink" x-show="!clearing"
                            x-text="mode === 'general' ? (relation && relation.needs_text ? (relation.apply === 'rename_library' ? '{{ __('نام تازۀ کتابخانه:') }}' : (relation.apply === 'split' ? '{{ __('کدام نسخه‌ها یا آثار از رکورد دیگری‌اند، و آن رکورد چیست؟') }}' : (relation.apply === 'person_period' ? '{{ __('کجا، از کی تا کی، و به استناد کدام مأخذ؟') }}' : (relation.apply === 'person_period_fix' ? '{{ __('چه چیزی در این دوره نادرست است و درستش چیست؟') }}' : (relation.apply === 'text_relation' ? '{{ __('عنوان و پدیدآور آن اثر (مثلاً «شرح الکافیة؛ قمولی، احمد بن محمد»):') }}' : '{{ __('نام دیگر:') }}'))))) : (relation && relation.apply === 'person_role' ? '{{ __('توضیح (اختیاری؛ مثلاً «مهر بیضی به تاریخ ۱۲۴۰ق در برگ نخست»):') }}' : (relationKey ? '{{ __('توضیح (اختیاری):') }}' : '{{ __('چه چیزی را باید بدانیم؟') }}'))) : (field.adds ? field.adds : '{{ __('مقدار درست:') }}')"></label>

                        <!-- The right value is not known: the field is asked to be emptied (step 14.690) -->
                        <template x-if="mode === 'field' && field.clearable">
                            <label class="flex items-start gap-2 cursor-pointer text-ink" data-suggest-clear>
                                <input type="checkbox" x-model="clear" class="mt-0.5 rounded border-stone-300 dark:border-stone-600 text-cinnabar focus:ring-cinnabar">
                                <span>{{ __('نامعلوم است؛ مقدار کنونی نادرست است و مقدار درستی جای آن نمی‌نشیند، پس این فیلد خالی شود.') }}</span>
                            </label>
                        </template>

                        <template x-if="!clearing">
                        <div class="space-y-1">

                        <template x-if="mode === 'general' || ['textarea', 'quote', 'list'].includes(field.input)">
                            <textarea x-model="value" :rows="relationKey ? 2 : 5" :required="!relationKey || Boolean(relation && relation.needs_text)" class="{{ $inputClass }}"
                                :placeholder="mode === 'field' && field.input === 'list' ? '{{ __('هر مورد در یک سطر') }}' : (mode === 'field' && field.links ? '{{ __('هر پیوند در یک سطر: برچسب، دونقطه و نشانی؛ مثلاً «وبگاه کتابخانه: https://…»') }}' : '')"></textarea>
                        </template>

                        <template x-if="mode === 'field' && ['text', 'hijri_date'].includes(field.input) && !field.vocab">
                            <input type="text" x-model="value" required class="{{ $inputClass }}">
                        </template>

                        <!-- Names from the site's list: chosen, or proposed as new (step 14.682) -->
                        <template x-if="mode === 'field' && field.vocab">
                            <x-suggest.vocab-picker :input-class="$inputClass" tone="amber" />
                        </template>

                        <!-- The transliteration that goes with a title (step 14.286) -->
                        <template x-if="mode === 'field' && field.pair">
                            <div class="space-y-1 pt-2">
                                <label class="block text-[13px] font-bold text-ink" x-text="field.pair.label + ' {{ __('(اختیاری):') }}'"></label>
                                <input type="text" x-model="pairValue" dir="ltr" data-pair-value class="{{ $inputClass }} text-start">
                                <p class="text-xs text-muted" x-show="!field.adds">{{ __('اگر این را عوض می‌کنید، آوانگاری‌اش را هم درست کنید.') }}</p>
                            </div>
                        </template>

                        <template x-if="mode === 'field' && field.input === 'integer'">
                            <input type="text" inputmode="numeric" x-model="value" required class="{{ $inputClass }} font-mono w-40">
                        </template>

                        <!-- An address in a source: volume, page (and row in Fankha), composed into «ج ۲، ص ۷» -->
                        <template x-if="mode === 'field' && field.input === 'catalog_page'">
                            <div x-data="{
                                    vol: '', pg: '', row: '', absent: false,
                                    read(text, key) { const m = (text || '').replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d)).match(new RegExp(key + '\\s*(\\d+)')); return m ? m[1] : ''; },
                                    compose() { value = this.absent ? 'نیست' : (this.vol && this.pg ? 'ج ' + this.vol + '، ' + (field.unit || 'ص') + ' ' + this.pg + (this.row ? '، ردیف ' + this.row : '') : ''); },
                                }"
                                x-init="vol = read(value, 'ج'); pg = read(value, '(?:ص|ستون)'); row = read(value, 'ردیف'); absent = value === 'نیست'; compose()"
                                class="space-y-2">
                                <div class="flex flex-wrap items-end gap-3" :class="absent && 'opacity-40'">
                                    <label class="grid gap-1"><span class="text-muted">{{ __('جلد') }}</span>
                                        <input type="text" inputmode="numeric" x-model="vol" @input="compose()" :disabled="absent" :required="!absent" class="{{ $inputClass }} font-mono w-24"></label>
                                    <label class="grid gap-1"><span class="text-muted" x-text="field.unit === 'ستون' ? '{{ __('ستون') }}' : '{{ __('صفحه') }}'"></span>
                                        <input type="text" inputmode="numeric" x-model="pg" @input="compose()" :disabled="absent" :required="!absent" class="{{ $inputClass }} font-mono w-24"></label>
                                    <template x-if="field.withRow">
                                        <label class="grid gap-1"><span class="text-muted">{{ __('ردیف') }}</span>
                                            <input type="text" inputmode="numeric" x-model="row" @input="compose()" :disabled="absent" class="{{ $inputClass }} font-mono w-24"></label>
                                    </template>
                                </div>
                                <template x-if="field.canBeAbsent">
                                    <label class="inline-flex items-center gap-1.5"><input type="checkbox" x-model="absent" @change="compose()" class="text-cinnabar"> {{ match ($type) { 'work' => __('این اثر در این منبع نیامده است'), 'library' => __('این کتابخانه در این منبع نیامده است'), default => __('این نسخه در این فهرست نیامده است') } }}</label>
                                </template>
                                <p class="text-xs text-muted">{{ __('صفحه‌ای را بنویسید که مدخل از آن آغاز می‌شود.') }}</p>
                            </div>
                        </template>

                        <!-- One of a few values, by its label: the type of a copy's note (step 14.269) -->
                        <template x-if="mode === 'field' && field.input === 'choice'">
                            <select x-model="value" :required="field.required" class="{{ $inputClass }} w-56">
                                <option value="" disabled :selected="value === ''">{{ __('— برگزینید —') }}</option>
                                <template x-for="option in field.options" :key="option">
                                    <option :value="option" x-text="field.optionLabels?.[option] || option || '—'" :selected="option === value"></option>
                                </template>
                            </select>
                        </template>

                        <!-- Several of a few values, by their labels: the forms of a work (step 14.707) -->
                        <template x-if="mode === 'field' && field.input === 'choices'">
                            <div class="flex flex-wrap gap-x-4 gap-y-1 pt-1">
                                <template x-for="option in field.options" :key="option">
                                    <label class="inline-flex items-center gap-1.5"><input type="checkbox" :checked="(value || '').split('، ').includes(option)" @change="value = field.options.filter((o) => o === option ? $event.target.checked : (value || '').split('، ').includes(o)).join('، ')" class="text-cinnabar"> <span x-text="field.optionLabels?.[option] || option"></span></label>
                                </template>
                            </div>
                        </template>
                        <template x-if="mode === 'field' && field.input === 'boolean'">
                            <div class="flex gap-5 pt-1">
                                <label class="inline-flex items-center gap-1.5 font-bold"><input type="radio" value="بله" x-model="value" class="text-cinnabar"> {{ __('بله') }}</label>
                                <label class="inline-flex items-center gap-1.5 font-bold"><input type="radio" value="خیر" x-model="value" class="text-cinnabar"> {{ __('خیر') }}</label>
                            </div>
                        </template>

                        <template x-if="mode === 'field' && field.input === 'person'">
                            <div class="relative">
                                <input type="text" x-model="value" @input="searchPeople()" required autocomplete="off" class="{{ $inputClass }}"
                                    placeholder="{{ __('نام را بنویسید و اگر در فهرست اشخاص هست، انتخاب کنید') }}">
                                <ul x-show="personResults.length" class="absolute z-10 inset-x-0 mt-1 max-h-56 overflow-y-auto rounded-sm border border-line-strong bg-white dark:bg-paper shadow-xl">
                                    <template x-for="p in personResults" :key="p.id">
                                        <li>
                                            <button type="button" @click="pickPerson(p)" class="w-full text-start px-3 py-2 hover:bg-amber-50 dark:hover:bg-amber-950/40 flex justify-between gap-2">
                                                <span class="font-bold text-ink" x-text="p.name"></span>
                                                <span class="text-muted shrink-0" x-text="[p.years, p.manuscripts_count + ' {{ __('نسخه') }}'].filter(Boolean).join(' · ')"></span>
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                                <p class="mt-1 text-xs text-emerald-700 dark:text-emerald-400" x-show="personId">{{ __('✓ به شخص ثبت‌شده در فهارس پیوند می‌خورد.') }}</p>
                                <p class="mt-1 text-xs text-muted" x-show="!personId">{{ __('اگر شخص در فهرست نیامد، نام کامل را همان‌گونه که در نسخه آمده بنویسید.') }}</p>
                            </div>
                        </template>

                        <template x-if="mode === 'field' && field.input === 'hijri_date'">
                            <p class="text-xs text-muted">{{ __('تاریخ را همان‌گونه که در ترقیمه آمده بنویسید، مثلاً «یک‌شنبه ۲۳ ربیع‌الاول ۱۲۳۶ق». برای تاریخ شمسی یا میلادی، «ش» یا «م» را بیاورید.') }}</p>
                        </template>
                        </div>
                        </template>

                        <p x-show="errors.suggested_value" x-text="errors.suggested_value" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                    </div>

                    <template x-if="basisOptions.length">
                        <fieldset class="space-y-2">
                            <legend class="{{ $labelClass }} mb-1.5">{{ __('این را از کجا می‌دانید؟') }}</legend>
                            <div class="grid sm:grid-cols-2 gap-2">
                                <template x-for="b in basisOptions" :key="b.key">
                                    <label class="flex items-center gap-2 px-3 py-2 rounded-sm border cursor-pointer transition"
                                        :class="basisKey === b.key ? 'border-cinnabar bg-cinnabar/5 text-ink font-bold' : 'border-line-strong hover:border-gold'">
                                        <input type="radio" name="basis" :value="b.key" x-model="basisKey" class="text-cinnabar focus:ring-cinnabar">
                                        <span x-text="b.title"></span>
                                    </label>
                                </template>
                            </div>
                            <div x-show="basis" x-cloak class="space-y-1 pt-1">
                                <label class="{{ $labelClass }}" x-text="basis && basis.detail === 'required' ? '{{ __('دلیل یا منبع:') }}' : '{{ __('توضیح یا نشانی منبع (اختیاری):') }}'"></label>
                                <textarea x-model="rationale" rows="2" class="{{ $inputClass }}" :placeholder="basis ? basis.placeholder : ''"></textarea>
                            </div>
                            <p x-show="errors.rationale_citation" x-text="errors.rationale_citation" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                        </fieldset>
                    </template>
                    <template x-if="!basisOptions.length">
                        <div class="space-y-1">
                            <label class="{{ $labelClass }}">{{ __('مستند یا منبع (اختیاری):') }}</label>
                            <textarea x-model="rationale" rows="2" class="{{ $inputClass }}"
                                placeholder="{{ __('مثال: ترقیمۀ برگ آخر نسخه، یا فهرست کتابخانۀ ملی، ج ۴، ص ۱۲') }}"></textarea>
                            <p x-show="errors.rationale_citation" x-text="errors.rationale_citation" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                        </div>
                    </template>

                        </div>
                    </template>

                    <div class="space-y-2 pt-4 border-t border-line">
                        <label class="flex items-start gap-2 cursor-pointer text-ink">
                            <input type="checkbox" x-model="creditOn" @change="toggleCredit()" class="mt-0.5 rounded border-stone-300 dark:border-stone-600 text-cinnabar focus:ring-cinnabar">
                            <span x-text="mode === 'note' ? '{{ __('مایلم در صورت تأیید، نامم در کنار این یادداشت در سایت درج شود.') }}' : '{{ __('مایلم در صورت تأیید، نامم در کنار این اصلاح در سایت درج شود.') }}'"></span>
                        </label>
                        <div x-show="creditOn" x-cloak class="space-y-1">
                            <label class="block text-[13px] font-bold text-ink">{{ __('نام به این صورت درج شود:') }}</label>
                            <input type="text" x-model="creditName" maxlength="150" :required="creditOn" class="{{ $inputClass }}" placeholder="{{ __('مثلاً: دکتر … ، پژوهشگر نسخ خطی') }}">
                            <p x-show="errors.credit_name" x-text="errors.credit_name" class="text-xs text-red-600 dark:text-red-400 font-bold"></p>
                            <p x-show="config.signedIn && !config.verified" class="text-xs text-muted leading-relaxed">{!! __('نام شما پس از :link منتشر می‌شود؛ پیشنهاد همین حالا ثبت می‌شود.', ['link' => '<a href="' . e(route('verification.notice')) . '" target="_blank" class="text-cinnabar hover:underline font-bold">' . e(__('تأیید ایمیل')) . '</a>']) !!}</p>
                        </div>
                    </div>

                    <p x-show="errors.form || errors.field_name || errors.id"
                        x-text="errors.form || errors.field_name || errors.id"
                        class="p-2.5 rounded-sm bg-red-50 dark:bg-red-950/30 text-red-700 dark:text-red-300 font-bold"></p>

                    <p x-show="!config.signedIn" class="text-xs text-muted leading-relaxed">{{ __('در گام بعد، برای ثبت پیشنهاد یک ایمیل و گذرواژه (یا حساب گوگل) می‌خواهیم؛ آنچه نوشته‌اید نگه داشته می‌شود.') }}</p>

                    <div class="pt-4 flex flex-wrap items-center justify-end gap-3 border-t border-line">
                        <button type="button" @click="cancel()" class="px-4 py-2.5 rounded-sm text-muted hover:bg-paper font-semibold cursor-pointer">{{ __('انصراف') }}</button>
                        <template x-if="!editing && config.structureUrl && mode === 'general' && relationKey">
                            <button type="button" @click="openStructure()"
                                title="{{ __('بی‌آنکه پیشنهادی ثبت شود: در پنل، اثر تغییر را می‌بینید و پس از تأیید اجرا می‌شود') }}"
                                class="px-4 py-2.5 rounded-sm border border-gold text-cinnabar hover:bg-amber-50 dark:hover:bg-amber-950/30 font-bold transition">
                                {{ __('اعمال مستقیم (با پیش‌نمایش)') }}
                            </button>
                        </template>
                        <template x-if="!editing && config.directUrl && mode === 'field'">
                            {{-- adding a title is no typo fix: the same action under its own name (step 14.286) --}}
                            <button type="button" @click="submitDirect()" :disabled="submitting" data-direct-edit
                                :title="field.adds || picking ? '{{ __('بی‌درنگ افزوده می‌شود، مستند نمی‌خواهد و پیشنهاد یا قول به‌شمار نمی‌آید') }}' : '{{ __('فقط برای غلط تایپی و خطای آشکار: بی‌درنگ اعمال می‌شود، مستند نمی‌خواهد و قول به‌شمار نمی‌آید') }}'"
                                class="px-4 py-2.5 rounded-sm border border-gold text-cinnabar hover:bg-amber-50 dark:hover:bg-amber-950/30 disabled:opacity-60 font-bold transition"
                                x-text="field.adds || picking ? '{{ __('افزودن مستقیم') }}' : '{{ __('ویرایش مستقیم (غلط تایپی)') }}'">
                                {{ __('ویرایش مستقیم (غلط تایپی)') }}
                            </button>
                        </template>
                        <button type="submit" :disabled="submitting" class="px-6 py-2.5 bg-cinnabar hover:opacity-90 disabled:opacity-60 text-on-cinnabar rounded-sm font-bold transition cursor-pointer">
                            <span x-text="submitting ? '{{ __('در حال ارسال…') }}' : (editing ? (editing.status === 'pending' ? '{{ __('ذخیرۀ ویرایش') }}' : '{{ __('ذخیره و ارسال دوباره') }}') : (config.signedIn ? '{{ __('ارسال پیشنهاد') }}' : '{{ __('ادامه') }}'))"></span>
                        </button>
                    </div>
                </form>
            </template>
            </div>
        </div>
    </div>
    <!-- Sign-in dialog for guests (backlog item 76), the last step of their suggestion (step 14.156) -->
    <div x-show="gate" x-cloak x-transition.opacity
        class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm">
        <div @click.outside="close()" role="dialog" aria-modal="true" aria-labelledby="suggest-gate-title"
            class="bg-surface w-full max-w-md rounded-sm p-6 sm:p-8 border border-gold shadow-2xl space-y-5 text-start max-h-[90vh] overflow-y-auto">
            <div class="flex items-start justify-between gap-3">
                <p id="suggest-gate-title" class="font-naskh text-xl font-bold text-ink leading-relaxed" x-text="pendingSend ? '{{ __('یک گام تا ارسال') }}' : '{{ __('ورود به فهارس') }}'">{{ __('ورود به فهارس') }}</p>
                <button type="button" @click="close()" class="text-muted hover:text-ink text-lg cursor-pointer" aria-label="{{ __('بازگشت به فرم') }}">✕</button>
            </div>
            <p class="text-sm text-ink leading-7">{{ __('پیشنهاد شما آماده است. برای ثبت آن یک ایمیل و گذرواژه بگذارید، یا با حساب گوگل وارد شوید. با همین حساب نتیجۀ بررسی را هم می‌بینید.') }}</p>

            @include('auth.partials.google-button', ['label' => __('ورود با حساب گوگل'), 'hrefExpr' => 'authUrl(config.googleUrl)'])

            @guest
                @php $gateField = 'w-full px-3 py-2.5 rounded-sm border border-line-strong bg-paper text-ink text-sm focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 transition outline-none'; @endphp
                <form @submit.prevent="register($el)" class="space-y-3">
                    <x-form-guard />
                    <div class="space-y-1">
                        <label for="gate-email" class="block text-xs font-bold text-ink">{{ __('ایمیل:') }}</label>
                        <input type="email" id="gate-email" name="email" required dir="ltr" autocomplete="email" maxlength="255" class="{{ $gateField }} text-start">
                        <p x-show="gateErrors.email" x-text="gateErrors.email" class="text-[11px] text-red-500 font-medium"></p>
                    </div>
                    <div class="space-y-1">
                        <label for="gate-password" class="block text-xs font-bold text-ink">{{ __('گذرواژه (دست‌کم ۸ نویسه):') }}</label>
                        <div class="relative" x-data="{ show: false }">
                            <input type="password" :type="show ? 'text' : 'password'" id="gate-password" name="password" required minlength="8" dir="ltr" autocomplete="new-password" class="{{ $gateField }} text-start pl-11">
                            <x-password-toggle />
                        </div>
                        <p x-show="gateErrors.password" x-text="gateErrors.password" class="text-[11px] text-red-500 font-medium"></p>
                    </div>
                    <p x-show="gateErrors.form || gateErrors.name" x-text="gateErrors.form || gateErrors.name" class="p-2.5 rounded-sm bg-red-50 dark:bg-red-950/30 text-xs text-red-700 dark:text-red-300 font-bold"></p>
                    <button type="submit" :disabled="gateBusy" class="w-full py-2.5 px-4 rounded-sm bg-cinnabar text-on-cinnabar font-bold text-sm hover:opacity-90 disabled:opacity-60 transition">
                        <span x-text="gateBusy ? '{{ __('در حال ارسال…') }}' : '{{ __('ساخت حساب و ارسال پیشنهاد') }}'"></span>
                    </button>
                </form>
            @endguest

            <p class="pt-3 border-t border-line text-center text-xs text-muted">
                {{ __('حساب دارید؟') }} <a :href="authUrl(config.loginUrl)" class="font-bold text-cinnabar hover:underline">{{ __('ورود') }}</a>
            </p>
        </div>
    </div>
</div>
