{{-- The filters of the search tab (backlog item 83, phase 5): the choices and counts come from
     SearchController::filterOptions, the meaning of each from App\Support\SearchFilters --}}
@php
    use App\Support\Num;
    use App\Support\SearchFilters;

    $v = fn ($param) => $filters->get($param);
    $n = fn ($count) => $count !== null ? ' (' . Num::num($count) . ')' : '';
    $field = 'w-full text-xs p-2.5 rounded-sm border border-line-strong bg-paper text-ink';
    $label = 'block text-xs font-bold text-ink/80';
    // A choice that would find nothing is left out, unless it is the one chosen (step 14.158); a count of null means
    // «not counted» and stays. A filter left with no choice hides whole ($hide).
    $picked = fn ($param, $key) => in_array((string) $key, array_map('strval', (array) $v($param)), true);
    $live = fn ($count, $param, $key) => $count === null || $count > 0 || $picked($param, $key);
    foreach (['sources' => 'source_id', 'languages' => 'language_id', 'scripts' => 'script_id', 'subjects' => 'subject_id', 'libraries' => 'library_id'] as $key => $param) {
        if (isset($options[$key])) {
            $options[$key] = $options[$key]->filter(fn ($o) => $live($o->matching_count, $param, $o->id))->values();
        }
    }
    foreach (['volumes' => 'volume', 'centuries' => 'century', 'copyCities' => 'copy_city', 'lifeCities' => 'life_city', 'lifeKinds' => 'life_kind', 'cities' => 'city', 'roles' => 'role', 'workForms' => 'work_form', 'flags' => 'flags', 'noteTypes' => 'note_types'] as $key => $param) {
        // a plain list (the copies' places of copying) carries no counts
        if (! empty($options[$key]) && ! array_is_list(collect($options[$key])->all())) {
            $options[$key] = collect($options[$key])->filter(fn ($o, $k) => $live(is_array($o) ? $o[1] : $o, $param, $k))->all();
        }
    }
    $hide = fn (string $key) => count($options[$key] ?? []) === 0 ? 'hidden' : '';
    $subjectItems = fn () => $options['subjects']->map(fn ($s) => ['id' => $s->id, 'name' => $s->title ?: $s->name, 'count' => $s->matching_count, 'hint' => $s->parent?->name])->values()->all();
@endphp
{{-- Every choice applies at once (step 14.158): a named field's change sends the form; the comboboxes send it themselves --}}
<form action="{{ route('search') }}" method="GET" class="bg-surface p-5 rounded-sm border border-line shadow-sm space-y-5 text-sm"
    x-data @change="$event.target.name && $el.requestSubmit()" data-search-filters>
    @foreach(['q' => $query, 'type' => $type, 'scope' => $scope, 'sort' => $sortKey ?: null, 'per_page' => $perPage !== 20 ? $perPage : null,
        'source_volume_id' => $v('source_volume_id'), 'work_id' => $v('work_id'), 'scribe_id' => $v('scribe_id'), 'author_id' => $v('author_id'), 'death_century' => $v('death_century')] as $key => $value)
        @if($value !== null && $value !== '')<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endif
    @endforeach

    <div class="flex items-center justify-between pb-3 border-b border-line">
        <span class="rubric text-base">پالایش نتایج</span>
        @if(! $filters->isEmpty())
            <a href="{{ route('search', array_filter(['q' => $query, 'type' => $type, 'scope' => $scope])) }}" class="text-xs text-cinnabar font-semibold hover:underline">پاک کردن فیلترها</a>
        @endif
    </div>

    @if($type === 'sources')
        <div class="space-y-2 {{ $hide('sources') }}">
            <label for="f-source" class="{{ $label }}">منبع</label>
            <select id="f-source" name="source_id" class="{{ $field }}">
                <option value="">همۀ منابع</option>
                @foreach($options['sources'] as $source)
                    <option value="{{ $source->id }}" @selected($v('source_id') === $source->id)>{{ $source->short_name ?: $source->title }}{{ $n($source->matching_count) }}</option>
                @endforeach
            </select>
        </div>
        @if($options['volumes'])
            <div class="space-y-2 {{ $hide('volumes') }}">
                <label for="f-volume" class="{{ $label }}">جلد</label>
                <select id="f-volume" name="volume" class="{{ $field }}">
                    <option value="">همۀ جلدها</option>
                    @foreach($options['volumes'] as $vol => $count)
                        <option value="{{ $vol }}" @selected($v('volume') === $vol)>جلد {{ Num::digits($vol) }}{{ $n($count) }}</option>
                    @endforeach
                </select>
            </div>
        @endif
    @endif

    @if($type === 'authors')
        <div class="space-y-2 {{ $hide('roles') }}">
            <label for="f-role" class="{{ $label }}">نقش</label>
            <select id="f-role" name="role" class="{{ $field }}">
                <option value="">همۀ نقش‌ها</option>
                @foreach($options['roles'] as $role => [$roleLabel, $count])
                    <option value="{{ $role }}" @selected($v('role') === $role)>{{ $role === 'scribe' ? 'کاتب هم بوده' : $roleLabel }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        <div class="space-y-2 {{ $hide('centuries') }}">
            <label for="f-century" class="{{ $label }}">سدۀ زندگی (قمری)</label>
            <select id="f-century" name="century" class="{{ $field }}">
                <option value="">همۀ سده‌ها</option>
                @foreach($options['centuries'] as $c => $count)
                    <option value="{{ $c }}" @selected($v('century') === $c)>سدۀ {{ Num::digits($c) }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        {{-- Those of no known century by the century a dated work or copy shows them alive in (step 14.198) --}}
        @if($type === 'authors')
            <label class="flex items-start gap-2 text-xs text-ink/80 cursor-pointer" title="اشخاصِ بی‌تاریخ وفات با سده‌ای که اثر یا نسخۀ تاریخ‌دارشان نشان می‌دهد در آن زنده بوده‌اند می‌آیند، و در ترتیب «کهن‌ترین / تازه‌ترین وفات» با همان سال. شمار کنار سده‌ها این‌ها را ندارد.">
                <input type="checkbox" name="estimates" value="1" @checked($v('estimates')) class="mt-0.5 w-4 h-4 rounded text-cinnabar focus:ring-cinnabar border-line-strong">
                <span>با سدۀ فعالیت اشخاصِ بی‌تاریخ وفات <span class="text-muted">(تخمینی)</span></span>
            </label>
        @endif
    @endif

    {{-- Where the person lived, studied, taught, was born or died: the approved periods of the life (backlog item 139, step 14.369) --}}
    @if(in_array($type, ['authors', 'scribes'], true))
        <div class="space-y-2 {{ $hide('lifeCities') }}">
            <label for="f-life-city" class="{{ $label }}">شهر زندگی <span class="font-normal text-muted">(دوره‌های زندگی)</span></label>
            <select id="f-life-city" name="life_city" class="{{ $field }}">
                <option value="">همۀ شهرها</option>
                @foreach($options['lifeCities'] as $city => $count)
                    <option value="{{ $city }}" @selected($v('life_city') === $city)>{{ $city }}{{ $n($count) }}</option>
                @endforeach
            </select>
            <label for="f-life-kind" class="sr-only">نوع دوره</label>
            <select id="f-life-kind" name="life_kind" class="{{ $field }} {{ $hide('lifeKinds') }}" title="با شهر: همان نوع دوره در همان شهر">
                <option value="">هر نوع دوره</option>
                @foreach($options['lifeKinds'] as $kind => [$kindLabel, $count])
                    <option value="{{ $kind }}" @selected($v('life_kind') === $kind)>{{ $kindLabel }}{{ $v('life_city') ? '' : $n($count) }}</option>
                @endforeach
            </select>
        </div>
    @endif

    {{-- A scribe is narrowed by the copies, not by a date of death, which almost none has (step 14.155) --}}
    @if($type === 'scribes')
        <div class="space-y-2 {{ $hide('centuries') }}">
            <label for="f-century" class="{{ $label }}">سدۀ کتابت (قمری) <span class="font-normal text-muted">(دست‌کم یک نسخه)</span></label>
            <select id="f-century" name="century" class="{{ $field }}">
                <option value="">همۀ سده‌ها</option>
                @foreach($options['centuries'] as $c => $count)
                    <option value="{{ $c }}" @selected($v('century') === $c)>سدۀ {{ Num::digits($c) }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        <div class="space-y-2 {{ $hide('copyCities') }}">
            <label for="f-copy-city" class="{{ $label }}">محل کتابت</label>
            <select id="f-copy-city" name="copy_city" class="{{ $field }}">
                <option value="">همه‌جا</option>
                @foreach($options['copyCities'] as $city => $count)
                    <option value="{{ $city }}" @selected($v('copy_city') === $city)>{{ $city }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        @if($options['roles'])
            <div class="space-y-2 {{ $hide('roles') }}">
                <label for="f-role" class="{{ $label }}">نقش دیگر</label>
                <select id="f-role" name="role" class="{{ $field }}">
                    <option value="">همۀ کاتبان</option>
                    @foreach($options['roles'] as $role => [$roleLabel, $count])
                        <option value="{{ $role }}" @selected($v('role') === $role)>{{ $roleLabel }} هم هست{{ $n($count) }}</option>
                    @endforeach
                </select>
            </div>
        @endif
    @endif

    @if($type === 'works')
        <x-search.combobox name="subject_id" label="موضوع" :items="$subjectItems()" :selected="$v('subject_id')" all="همۀ موضوعات" placeholder="مثلاً فقه، فلسفه…" unit="موضوع" />
        <div class="space-y-2 {{ $hide('languages') }}">
            <label for="f-language" class="{{ $label }}">زبان</label>
            <select id="f-language" name="language_id" class="{{ $field }}">
                <option value="">همۀ زبان‌ها</option>
                @foreach($options['languages'] as $lang)
                    <option value="{{ $lang->id }}" @selected($v('language_id') === $lang->id)>{{ $lang->name }}{{ $n($lang->matching_count) }}</option>
                @endforeach
            </select>
        </div>
        <div class="space-y-2 {{ $hide('centuries') }}">
            <label for="f-century" class="{{ $label }}">سده <span class="font-normal text-muted">(تألیف، یا وفات مؤلف)</span></label>
            <select id="f-century" name="century" class="{{ $field }}">
                <option value="">همۀ سده‌ها</option>
                @foreach($options['centuries'] as $c => $count)
                    <option value="{{ $c }}" @selected($v('century') === $c)>سدۀ {{ Num::digits($c) }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        {{-- Works of no date by their estimated composition, in the century and in the order by composition (step 14.197) --}}
        <label class="flex items-start gap-2 text-xs text-ink/80 cursor-pointer" title="آثار بی‌تاریخ با تاریخ تألیف تخمینی‌شان در سده و در ترتیب «کهن‌ترین / تازه‌ترین تألیف» می‌آیند. شمار کنار سده‌ها تخمینی‌ها را ندارد.">
            <input type="checkbox" name="estimates" value="1" @checked($v('estimates')) class="mt-0.5 w-4 h-4 rounded text-cinnabar focus:ring-cinnabar border-line-strong">
            <span>با تاریخ‌های تخمینی تألیف</span>
        </label>
        <div class="space-y-2 {{ $hide('workForms') }}">
            <label for="f-form" class="{{ $label }}">قالب اثر</label>
            <select id="f-form" name="work_form" class="{{ $field }}">
                <option value="">همۀ قالب‌ها</option>
                @foreach($options['workForms'] as $form => [$formLabel, $count])
                    <option value="{{ $form }}" @selected($v('work_form') === $form)>{{ $formLabel }}{{ $n($count) }}</option>
                @endforeach
            </select>
        </div>
        <div class="space-y-2 {{ $hide('sources') }}">
            <label for="f-source" class="{{ $label }}">یادشده در</label>
            <select id="f-source" name="source_id" class="{{ $field }}">
                <option value="">همۀ آثار</option>
                @foreach($options['sources'] as $source)
                    <option value="{{ $source->id }}" @selected($v('source_id') === $source->id)>{{ $source->short_name ?: $source->title }}{{ $n($source->matching_count) }}</option>
                @endforeach
            </select>
        </div>
        <label class="flex items-center justify-between gap-2 text-xs text-ink/80 cursor-pointer {{ $options['autographs'] === 0 && ! $v('has_autograph') ? 'hidden' : '' }}">
            <span class="flex items-center gap-2">
                <input type="checkbox" name="has_autograph" value="1" @checked($v('has_autograph')) class="w-4 h-4 rounded text-cinnabar focus:ring-cinnabar border-line-strong">
                دارای نسخۀ دستخط مؤلف
            </span>
            @if($options['autographs'] !== null)<span class="text-[10px] text-muted">{{ Num::num($options['autographs']) }}</span>@endif
        </label>
    @endif

    @if($type === 'manuscripts')
        <x-search.combobox name="library_id" label="کتابخانه" :selected="$v('library_id') ?? []" multiple all="همۀ کتابخانه‌ها" placeholder="نام کتابخانه یا شهر؛ چند تا هم می‌شود…" unit="کتابخانه"
            :items="$options['libraries']->map(fn ($l) => ['id' => $l->id, 'name' => $l->short_name, 'count' => $l->matching_count, 'hint' => $l->city])->values()->all()" />
        <x-search.combobox name="city" label="شهر کتابخانه" :selected="$v('city')" all="همۀ شهرها" placeholder="نام شهر…" unit="شهر"
            :items="collect($options['cities'])->map(fn ($count, $city) => ['id' => $city, 'name' => $city, 'count' => $count, 'hint' => null])->values()->all()" />
        <x-search.combobox name="subject_id" label="موضوع اثر" :items="$subjectItems()" :selected="$v('subject_id')" all="همۀ موضوعات" placeholder="مثلاً فقه، فلسفه…" unit="موضوع" />

        <div class="space-y-2">
            <label for="f-century" class="{{ $label }}">سدۀ کتابت (قمری)</label>
            <select id="f-century" name="century" class="{{ $field }}">
                <option value="">همۀ سده‌ها</option>
                @foreach($options['centuries'] as $c => $count)
                    <option value="{{ $c }}" @selected($v('century') === $c)>سدۀ {{ Num::digits($c) }}{{ $n($count) }}</option>
                @endforeach
            </select>
            <div class="flex items-center gap-2 text-xs text-muted">
                <span>یا سال</span>
                <input type="text" inputmode="numeric" name="year_from" value="{{ $v('year_from') }}" placeholder="از" aria-label="سال کتابت، از" class="{{ $field }} !p-2 tabular-nums">
                <input type="text" inputmode="numeric" name="year_to" value="{{ $v('year_to') }}" placeholder="تا" aria-label="سال کتابت، تا" class="{{ $field }} !p-2 tabular-nums">
            </div>
        </div>

        <div class="space-y-2 {{ $hide('scripts') }}">
            <label for="f-script" class="{{ $label }}">خط</label>
            <select id="f-script" name="script_id" class="{{ $field }}">
                <option value="">همۀ خطوط</option>
                @foreach($options['scripts'] as $sc)
                    <option value="{{ $sc->id }}" @selected($v('script_id') === $sc->id)>{{ $sc->name }}{{ $n($sc->matching_count) }}</option>
                @endforeach
            </select>
        </div>

        <fieldset class="space-y-2 {{ $hide('flags') }}">
            <legend class="{{ $label }} mb-2">ویژگی‌های نسخه</legend>
            @foreach($options['flags'] as $flag => [$flagLabel, $count])
                <label class="flex items-center justify-between gap-2 text-xs text-ink/80 cursor-pointer">
                    <span class="flex items-center gap-2">
                        <input type="checkbox" name="flags[]" value="{{ $flag }}" @checked(in_array($flag, $v('flags') ?? [], true)) class="w-4 h-4 rounded text-cinnabar focus:ring-cinnabar border-line-strong">
                        {{ $flagLabel }}
                    </span>
                    @if($count)<span class="text-[10px] text-muted tabular-nums">{{ Num::num($count) }}</span>@endif
                </label>
            @endforeach
        </fieldset>

        {{-- The copies with a note of each chosen type: a seal, an ownership note, an endowment… (step 14.269) --}}
        <details class="group space-y-3 {{ $hide('noteTypes') }}" @if($v('note_types')) open @endif data-note-types>
            <summary class="cursor-pointer text-xs font-bold text-cinnabar list-none">
                <span class="group-open:hidden">+ یادداشت‌های نسخه</span><span class="hidden group-open:inline">− یادداشت‌های نسخه</span>
            </summary>
            <fieldset class="space-y-2 pt-3">
                <legend class="sr-only">یادداشت‌های نسخه</legend>
                @foreach($options['noteTypes'] ?? [] as $noteType => [$noteLabel, $count])
                    <label class="flex items-center justify-between gap-2 text-xs text-ink/80 cursor-pointer">
                        <span class="flex items-center gap-2">
                            <input type="checkbox" name="note_types[]" value="{{ $noteType }}" @checked(in_array($noteType, $v('note_types') ?? [], true)) class="w-4 h-4 rounded text-cinnabar focus:ring-cinnabar border-line-strong">
                            {{ $noteLabel }}
                        </span>
                        @if($count)<span class="text-[10px] text-muted tabular-nums">{{ Num::num($count) }}</span>@endif
                    </label>
                @endforeach
            </fieldset>
        </details>

        {{-- Used less often; open when one of them is set --}}
        <details class="group space-y-3" @if($v('language_id') || $v('copy_city') || $v('facsimile') !== null || $v('folios_from') !== null || $v('folios_to') !== null) open @endif>
            <summary class="cursor-pointer text-xs font-bold text-cinnabar list-none">
                <span class="group-open:hidden">+ فیلترهای بیشتر</span><span class="hidden group-open:inline">− فیلترهای بیشتر</span>
            </summary>
            <div class="space-y-4 pt-3">
                <div class="space-y-2 {{ $hide('languages') }}">
                    <label for="f-language" class="{{ $label }}">زبان اثر</label>
                    <select id="f-language" name="language_id" class="{{ $field }}">
                        <option value="">همۀ زبان‌ها</option>
                        @foreach($options['languages'] as $lang)
                            <option value="{{ $lang->id }}" @selected($v('language_id') === $lang->id)>{{ $lang->name }}{{ $n($lang->matching_count) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="space-y-2 {{ $hide('copyCities') }}">
                    <label for="f-copy-city" class="{{ $label }}">محل کتابت</label>
                    <select id="f-copy-city" name="copy_city" class="{{ $field }}">
                        <option value="">همه‌جا</option>
                        @foreach($options['copyCities'] as $city)
                            <option value="{{ $city }}" @selected($v('copy_city') === $city)>{{ $city }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="space-y-2">
                    <label for="f-facsimile" class="{{ $label }}">اصل یا عکسی</label>
                    <select id="f-facsimile" name="facsimile" class="{{ $field }}">
                        <option value="">هر دو</option>
                        <option value="0" @selected($v('facsimile') === '0')>فقط نسخۀ اصل{{ $n($options['facsimile']['0']) }}</option>
                        <option value="1" @selected($v('facsimile') === '1')>فقط عکسی و میکروفیلم{{ $n($options['facsimile']['1']) }}</option>
                    </select>
                </div>
                <div class="space-y-2">
                    <span class="{{ $label }}">شمار برگ</span>
                    <div class="flex items-center gap-2">
                        <input type="text" inputmode="numeric" name="folios_from" value="{{ $v('folios_from') }}" placeholder="از" aria-label="شمار برگ، از" class="{{ $field }} !p-2 tabular-nums">
                        <input type="text" inputmode="numeric" name="folios_to" value="{{ $v('folios_to') }}" placeholder="تا" aria-label="شمار برگ، تا" class="{{ $field }} !p-2 tabular-nums">
                    </div>
                </div>
            </div>
        </details>
    @endif

    {{-- Without scripts nothing applies by itself --}}
    <noscript>
        <button type="submit" class="w-full py-2.5 bg-cinnabar hover:opacity-90 text-on-cinnabar font-semibold rounded-sm text-xs transition shadow">اعمال فیلترها</button>
    </noscript>
</form>
