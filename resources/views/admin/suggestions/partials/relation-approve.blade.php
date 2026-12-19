{{-- Approval controls for a relational suggestion (move a manuscript, merge duplicates) --}}
<div class="space-y-4">
    @if($errors->any())
        <div class="px-4 py-3 bg-surface border border-s-4 border-cinnabar/50 text-cinnabar font-bold">
            {{ $errors->first() }}
        </div>
    @endif

    @php
        $apply = $relation['apply'] ?? null;
        // The admin's direct action (backlog item 45) posts the same form to its own route, with the tool's choices
        $formAction ??= route('admin.suggestions.approve', $suggestion);
        $directFields ??= [];
    @endphp
    @if($apply === 'person_period' && $target)
        {{-- A suggested period of a person's life (step 14.219): the reviewer reads the text and enters the place and the years --}}
        <p class="leading-relaxed text-ink">مکان و سال‌ها را از متن پیشنهاد در فرم بنویسید. دوره در صفحۀ «{{ $target->name }}» نمایش داده می‌شود و از همان‌جا ویرایش‌شدنی است.</p>
        @php
            ob_start();
        @endphp
        <label class="grid gap-1 sm:col-span-2"><span class="text-xs text-muted">یادداشت عمومی (پیشنهاددهنده می‌بیند؛ اختیاری)</span><textarea name="public_note" rows="2" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea></label>
        <label class="grid gap-1 sm:col-span-2"><span class="text-xs text-muted">یادداشت داخلی (فقط داوران)</span><input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" class="admin-field w-full"></label>
        @php
            $periodExtra = new \Illuminate\Support\HtmlString(ob_get_clean());
        @endphp
        @include('people.partials.period-form', ['action' => $formAction, 'period' => null, 'formKey' => 's' . $suggestion->id, 'submitLabel' => $relation['action'], 'extra' => $periodExtra,
            'defaults' => ['kind' => $suggestion->payload['role'] ?? null, 'source_text' => mb_substr((string) $suggestion->suggested_value, 0, 500)]])
    @elseif($apply === 'record_relation' && $target && $relationTarget)
        @php $relInput = 'admin-field w-full'; @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">رابطه در صفحۀ هر دو رکورد نمایش داده می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.</p>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">نوع رابطه:</span>
                {{-- each option names both records, so the direction reads without working out «این» and «انتخاب‌شده» (step 14.290) --}}
                <select name="role" class="{{ $relInput }}" data-relation-options>
                    @foreach(\App\Suggestions\SuggestionRegistry::relationOptions($suggestion->suggestable_type, $relation) as $key => $label)
                        <option value="{{ $key }}" @selected(old('role', $suggestion->payload['role'] ?? '') === $key)>{{ \App\Suggestions\RecordRelations::sentence($target, $relationTarget, $key) ?? $label }}</option>
                    @endforeach
                </select>
            </label>
            {{-- Two notes that were taken for each other (step 14.292): the relation's own is shown with it on both records' pages, the public one is the reviewer's word to the submitter --}}
            <label class="block space-y-1" data-relation-note>
                <span class="block font-bold text-ink">یادداشت رابطه <span class="font-normal text-xs text-muted">(در صفحۀ هر دو رکورد، زیر همین رابطه نمایش داده می‌شود؛ اختیاری)</span></span>
                <textarea name="contributor_note" rows="2" maxlength="500" placeholder="مثلاً «فقط جلد اول»، یا مستند رابطه" class="{{ $relInput }}">{{ old('contributor_note') }}</textarea>
            </label>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-xs text-muted">(پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)</span></span>
                <textarea name="public_note" rows="2" class="{{ $relInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            </label>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $relInput }}">
            <button type="submit" class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'person_period_fix' && $target)
        {{-- A wrong period of a person's life (step 14.689): its own form, to save corrected, or a removal --}}
        @php $fixPeriod = $target->periods()->find($suggestion->payload['row_id'] ?? 0); @endphp
        @if(! $fixPeriod)
            <p class="text-muted">این دوره دیگر وجود ندارد؛ پیشنهاد را رد یا بایگانی کنید.</p>
        @else
            <p class="leading-relaxed text-ink" data-period-fix>دورۀ «{{ trim($fixPeriod->kind_label . ' ' . ($fixPeriod->place_name ?? '') . ' ' . $fixPeriod->date_text) }}» را به‌خواست پیشنهاد اصلاح کنید یا حذف کنید. این تغییر از «گزارش ممیزی» بازگرداندنی است.</p>
            @php ob_start(); @endphp
            <label class="grid gap-1 sm:col-span-2"><span class="text-xs text-muted">یادداشت عمومی (پیشنهاددهنده می‌بیند؛ اختیاری)</span><textarea name="public_note" rows="2" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea></label>
            <label class="grid gap-1 sm:col-span-2"><span class="text-xs text-muted">یادداشت داخلی (فقط داوران)</span><input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" class="admin-field w-full"></label>
            @php $fixExtra = new \Illuminate\Support\HtmlString(ob_get_clean()); @endphp
            @include('people.partials.period-form', ['action' => $formAction, 'period' => $fixPeriod, 'post' => true, 'formKey' => 's' . $suggestion->id, 'submitLabel' => 'اصلاح دوره', 'extra' => $fixExtra])
            <form action="{{ $formAction }}" method="POST" onsubmit="return confirm('این دوره حذف شود؟')">
                @csrf
                <input type="hidden" name="period_action" value="delete">
                <button type="submit" class="w-full py-2 px-4 rounded-sm border border-cinnabar text-cinnabar font-bold hover:bg-cinnabar/5 transition cursor-pointer">حذف این دوره</button>
            </form>
        @endif
    @elseif($apply === 'remove_text_relation' && $target)
        {{-- A wrong relation with a work that has no record (step 14.689) --}}
        @php $textRow = \Illuminate\Support\Facades\DB::table('work_text_relations')->where('id', $suggestion->payload['row_id'] ?? 0)->where('work_id', $target->id)->first(); @endphp
        @if(! $textRow)
            <p class="text-muted">این رابطه دیگر در این اثر نیست؛ پیشنهاد را رد یا بایگانی کنید.</p>
        @else
            <form action="{{ $formAction }}" method="POST" class="space-y-4" data-remove-text-relation>
                @csrf
                @include('admin.suggestions.partials.revision-field')
                @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
                <p class="leading-relaxed text-ink">رابطۀ «{{ \App\Suggestions\RecordRelations::WORK_TYPES[$textRow->type][$textRow->side === 'related' ? 0 : 1] ?? $textRow->type }}: {{ $textRow->text }}» از صفحۀ اثر حذف می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.</p>
                <label class="block space-y-1">
                    <span class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-xs text-muted">(پیام به پیشنهاددهنده؛ اختیاری)</span></span>
                    <textarea name="public_note" rows="2" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea>
                </label>
                <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="admin-field w-full">
                <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')" class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
            </form>
        @endif
    @elseif($apply === 'source_link' && $target)
        {{-- a source's library or the source it is a printing of (step 14.689) --}}
        @php
            $slColumn = $relation['column'];
            $slNow = $slColumn === 'library_id' ? $target->library : $target->editionOf;
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4" data-source-link>
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                {{ $slColumn === 'library_id' ? 'کتابخانۀ منبع' : 'منبعی که این منبع یکی از چاپ‌های آن است' }}:
                اکنون <b>{{ $slNow ? ($slNow->name ?? $slNow->title) : 'ثبت نشده' }}</b>،
                پس از تأیید <b>{{ $relationTarget ? ($relationTarget->name ?? $relationTarget->title) : 'خالی' }}</b>.
                این تغییر از «گزارش ممیزی» بازگرداندنی است.
            </p>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-xs text-muted">(پیام به پیشنهاددهنده؛ اختیاری)</span></span>
                <textarea name="public_note" rows="2" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea>
            </label>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="admin-field w-full">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')" class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'remove_relation' && $target && $relationTarget)
        {{-- A wrong relation (step 14.689): the rows between the two records, all ticked --}}
        @php $betweenRows = \App\Suggestions\RecordRelations::between($target, $relationTarget); @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">رابطه‌هایی که علامت می‌زنید از صفحۀ هر دو رکورد حذف می‌شوند. این تغییر از «گزارش ممیزی» بازگرداندنی است و سطرها با یادداشتشان برمی‌گردند.</p>
            @if($betweenRows->isEmpty())
                <p class="text-muted">میان این دو رکورد اکنون رابطه‌ای نیست؛ پیشنهاد را رد یا بایگانی کنید.</p>
            @else
                <div class="space-y-1.5 p-3 bg-paper border border-line" data-remove-relation-rows>
                    <span class="block font-bold text-ink">رابطه‌ای که حذف می‌شود:</span>
                    @foreach($betweenRows as $row)
                        <label class="flex items-center gap-2"><input type="checkbox" name="relation_ids[]" value="{{ $row->id }}" @checked(in_array($row->id, array_map('intval', old('relation_ids', $betweenRows->pluck('id')->all())), true)) class="accent-cinnabar">
                            {{ \App\Suggestions\RecordRelations::rowLabel($target, $row) }}: {{ \App\Suggestions\SuggestionRegistry::describe($relationTarget)['label'] }} @if($row->note)<span class="text-muted">— {{ $row->note }}</span>@endif</label>
                    @endforeach
                </div>
                <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                    class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
            @endif
        </form>
    @elseif($apply === 'text_relation' && $target)
        {{-- A relation with a work the site has no record of (step 14.280): the reviewer may correct its title and author --}}
        @php $relInput = 'admin-field w-full'; @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">اثر دیگر در فهارس رکوردی ندارد؛ رابطه فقط در صفحۀ اثر #{{ \App\Support\Fa::digits($target->id) }} و به‌صورت متن نمایش داده می‌شود. اگر آن اثر در فهارس هست، پیشنهاد را رد کنید و «رابطۀ دو اثر» ثبت کنید. این تغییر از «گزارش ممیزی» بازگرداندنی است.</p>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">نوع رابطه:</span>
                <select name="role" class="{{ $relInput }}">
                    @foreach(\App\Suggestions\SuggestionRegistry::relationOptions($suggestion->suggestable_type, $relation) as $key => $label)
                        <option value="{{ $key }}" @selected(old('role', $suggestion->payload['role'] ?? '') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">عنوان و پدیدآور آن اثر:</span>
                <input type="text" name="alias" value="{{ old('alias', \Illuminate\Support\Str::limit((string) $suggestion->suggested_value, 590, '')) }}" maxlength="600" required class="{{ $relInput }}">
            </label>
            {{-- Two notes that were taken for each other (step 14.292): the relation's own is shown with it on both records' pages, the public one is the reviewer's word to the submitter --}}
            <label class="block space-y-1" data-relation-note>
                <span class="block font-bold text-ink">یادداشت رابطه <span class="font-normal text-xs text-muted">(در صفحۀ هر دو رکورد، زیر همین رابطه نمایش داده می‌شود؛ اختیاری)</span></span>
                <textarea name="contributor_note" rows="2" maxlength="500" placeholder="مثلاً «فقط جلد اول»، یا مستند رابطه" class="{{ $relInput }}">{{ old('contributor_note') }}</textarea>
            </label>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-xs text-muted">(پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)</span></span>
                <textarea name="public_note" rows="2" class="{{ $relInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            </label>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $relInput }}">
            <button type="submit" class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'person_role' && $target && ! empty($relation['remove']))
        @php
            $payload = $suggestion->payload ?? [];
            $removeRows = \App\Suggestions\ContributorRelations::roleRows($target)->with('person')->get();
            $ofCopy = $target instanceof \App\Models\Manuscript;
            // The row the suggestion was sent from, else the first that matches its role and person or name
            $suggestedRow = $removeRows->firstWhere('id', $payload['row_id'] ?? 0)
                ?? $removeRows->first(fn ($r) => $r->role === ($payload['role'] ?? null) && ($relationTarget ? $r->person_id === $relationTarget->id : $r->name === ($payload['name'] ?? null)));
            $pickedRow = (int) old('role_row_id', $suggestedRow?->id);
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">سطری که انتخاب می‌کنید از بخش «{{ $ofCopy ? 'اشخاص مرتبط با نسخه' : 'اشخاص مرتبط با اثر' }}» حذف می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است و سطر با همۀ اطلاعاتش برمی‌گردد.</p>
            @if($removeRows->isEmpty())
                <p class="text-muted">این {{ $ofCopy ? 'نسخه' : 'اثر' }} اکنون شخص مرتبطی ندارد؛ پیشنهاد را رد یا بایگانی کنید.</p>
            @else
                <div class="space-y-1.5 p-3 bg-paper border border-line">
                    <span class="block font-bold text-ink">شخص مرتبطی که حذف می‌شود:</span>
                    @foreach($removeRows as $row)
                        <label class="flex items-center gap-2"><input type="radio" name="role_row_id" value="{{ $row->id }}" @checked($pickedRow === $row->id) class="accent-cinnabar">
                            {{ $row->role_label }}: {{ $row->display_name }}@if($row->hedge_label) ({{ $row->hedge_label }})@endif @if($row->note)<span class="text-muted">— {{ $row->note }}</span>@endif</label>
                    @endforeach
                </div>
                <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                    class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
            @endif
        </form>
    @elseif($apply === 'person_role' && $target)
        @php
            $roleInput = 'admin-field w-full';
            $payload = $suggestion->payload ?? [];
            $defaultLink = old('role_link', $relationTarget ? 'target' : 'name');
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            @php $roleRecord = $target instanceof \App\Models\Work ? 'اثر' : 'نسخه'; @endphp
            <p class="leading-relaxed text-ink">شخص با نقشی که تعیین می‌کنید در بخش «اشخاص مرتبط با {{ $roleRecord }}» در صفحۀ {{ $roleRecord }}، و اگر به جدول اشخاص پیوند بخورد در صفحۀ آن شخص هم، نمایش داده می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.</p>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">نقش:</span>
                <select name="role" class="{{ $roleInput }}">
                    @foreach(\App\Suggestions\SuggestionRegistry::relationOptions($suggestion->suggestable_type, $relation) as $key => $label)
                        <option value="{{ $key }}" @selected(old('role', $payload['role'] ?? '') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <div class="space-y-1.5 p-3 bg-paper border border-line">
                <span class="block font-bold text-ink">شخص:</span>
                @if($relationTarget)
                    <label class="flex items-center gap-2"><input type="radio" name="role_link" value="target" @checked($defaultLink === 'target') class="accent-cinnabar"> پیوند به «<a href="{{ route('people.show', $relationTarget) }}" target="_blank" class="text-cinnabar hover:underline">{{ $relationTarget->name }}</a>» (انتخاب پیشنهاددهنده)</label>
                @endif
                <label class="flex items-center gap-2"><input type="radio" name="role_link" value="manual" @checked($defaultLink === 'manual') class="accent-cinnabar"> پیوند به شخص با شناسۀ <input type="number" name="role_person_id" value="{{ old('role_person_id') }}" class="admin-field w-28 tabular-nums"></label>
                <label class="flex items-center gap-2"><input type="radio" name="role_link" value="name" @checked($defaultLink === 'name') class="accent-cinnabar"> فقط نام، بدون پیوند:</label>
                <input type="text" name="role_name" value="{{ old('role_name', $payload['name'] ?? $relationTarget?->name) }}" class="{{ $roleInput }}">
            </div>
            @if($target instanceof \App\Models\Work)
                <label class="block space-y-1">
                    <span class="block font-bold text-ink">قطعیت انتساب (اختیاری):</span>
                    <select name="certainty" class="{{ $roleInput }}">
                        <option value="">نامشخص (فهرست چیزی نگفته است)</option>
                        @foreach(\App\Models\WorkPerson::CERTAINTIES as $key => $label)
                            <option value="{{ $key }}" @selected(old('certainty') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label class="block space-y-1">
                <span class="block font-bold text-ink">یادداشت (اختیاری؛ مثلاً «مهر بیضی به تاریخ ۱۲۴۰ق در برگ نخست»):</span>
                <input type="text" name="contributor_note" value="{{ old('contributor_note', $suggestion->suggested_value !== $relation['label'] ? $suggestion->suggested_value : '') }}" class="{{ $roleInput }}">
            </label>
            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $roleInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $roleInput }}">
            <button type="submit" class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif(in_array($apply, ['contributor_set', 'contributor_add', 'alias'], true) && $target && ($relationTarget || ! $relation['target']))
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                @switch($apply)
                    @case('contributor_set')
                        «{{ $relationTarget->name }}» {{ $relation['key'] === 'scribe_is' ? 'کاتب اصلی این نسخه' : 'پدیدآور اصلی این اثر' }} می‌شود{{ $relation['key'] === 'scribe_is' ? ($target->scribe_id ? ' و کاتب فعلی از فهرست کاتبان برداشته می‌شود' : '') : ($target->author_id ? ' و پدیدآور فعلی از فهرست پدیدآوران برداشته می‌شود' : '') }}. نامی که فهرست چاپی آورده، دست نمی‌خورد.
                        @break
                    @case('contributor_add')
                        «{{ $relationTarget->name }}» پس از {{ $relation['key'] === 'scribe_also' ? 'کاتبان' : 'پدیدآوران' }} فعلی به فهرست افزوده می‌شود.
                        @break
                    @default
                        این نام به نام‌ها و شهرت‌های «{{ $target->name }}» افزوده می‌شود و در جست‌وجو هم پیدا می‌شود.
                @endswitch
                این تغییر از «گزارش ممیزی» بازگرداندنی است.
            </p>
            @if($apply === 'contributor_add')
                <div class="space-y-1">
                    <label class="block font-bold text-ink">سهم او (اختیاری؛ مثلاً «جلد دوم» یا «از برگ ۴۰ تا پایان»):</label>
                    <input type="text" name="contributor_note" value="{{ old('contributor_note') }}" class="admin-field w-full">
                </div>
            @elseif($apply === 'alias')
                <div class="space-y-1">
                    <label class="block font-bold text-ink">نام دیگر (می‌توانید پیش از تأیید ویرایش کنید):</label>
                    <input type="text" name="alias" value="{{ old('alias', $suggestion->suggested_value) }}" class="admin-field w-full font-bold">
                </div>
            @endif
            <div class="space-y-1">
                <label class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-muted">(پیشنهاددهنده می‌بیند؛ اختیاری)</span>:</label>
                <textarea name="public_note" rows="2" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea>
            </div>
            <div class="space-y-1">
                <label class="block font-bold text-ink">یادداشت داخلی <span class="font-normal text-muted">(فقط داوران)</span>:</label>
                <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" class="admin-field w-full">
            </div>
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'relocate' && $target)
        @php
            $locInput = 'admin-field w-full';
            $choice = old('library_choice', $relationTarget ? 'target' : 'keep');
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                نشانی کنونی: <strong>{{ $target->libraryRecord?->name ?? $target->library ?? '—' }}</strong>{{ $target->city ? '، ' . $target->city : '' }}، @if($target->shelfmark !== null)شمارۀ <strong>{{ \App\Support\ShownShelfmark::text($target->shelfmark, $target->library, $target->city) }}</strong>@else<strong>بی‌شماره</strong>@endif.
                نشانی پیشین در شناسنامۀ نسخه با عنوان «نشانی پیشین» می‌ماند و شمار نسخه‌های هر دو کتابخانه به‌روز می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.
            </p>
            <div class="space-y-1.5 p-3 bg-paper border border-line">
                <span class="block font-bold text-ink">کتابخانه:</span>
                @if($relationTarget)
                    <label class="flex items-center gap-2"><input type="radio" name="library_choice" value="target" @checked($choice === 'target') class="accent-cinnabar"> «<a href="{{ route('libraries.show', $relationTarget) }}" target="_blank" class="text-cinnabar hover:underline">{{ $relationTarget->name }}</a>»، {{ $relationTarget->city }} (انتخاب پیشنهاددهنده)</label>
                @endif
                <label class="flex items-center gap-2"><input type="radio" name="library_choice" value="keep" @checked($choice === 'keep') class="accent-cinnabar"> کتابخانه عوض نشده است (فقط شماره)</label>
                <label class="flex items-center gap-2"><input type="radio" name="library_choice" value="manual" @checked($choice === 'manual') class="accent-cinnabar"> کتابخانه با شناسۀ <input type="number" name="library_id" value="{{ old('library_id') }}" class="admin-field w-28 tabular-nums"></label>
                <label class="flex items-center gap-2"><input type="radio" name="library_choice" value="new" @checked($choice === 'new') class="accent-cinnabar"> کتابخانۀ تازه (در فهارس نیست):</label>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <input type="text" name="library_name" value="{{ old('library_name') }}" placeholder="نام کتابخانه" class="{{ $locInput }}">
                    <input type="text" name="library_city" value="{{ old('library_city') }}" placeholder="شهر" class="{{ $locInput }}">
                    <input type="text" name="library_country" value="{{ old('library_country') }}" placeholder="کشور (پیش‌فرض: ایران)" class="{{ $locInput }}">
                </div>
            </div>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">شمارۀ نسخه:</span>
                <input type="text" name="shelfmark" value="{{ old('shelfmark', $suggestion->payload['shelfmark'] ?? $target->shelfmark) }}" class="{{ $locInput }} font-bold">
            </label>
            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $locInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $locInput }}">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'volume_cataloger' && $target)
        @php
            // the volumes and their people now; the submitter's volume, or all, ticked (step 14.58)
            $vcInput = 'admin-field w-full';
            $vcVolumes = \App\Suggestions\VolumeCatalogers::volumes($target);
            $vcAsked = $suggestion->payload['volume_id'] ?? null;
            // a part of a volume asked about (step 14.689): that part ticked, and no volume
            $vcPartAsked = $suggestion->payload['part_id'] ?? null;
            $vcParts = $vcPartAsked ? \App\Suggestions\VolumeCatalogers::parts($target) : [];
            $vcPicked = array_map('intval', (array) old('volume_ids', $vcAsked ? [$vcAsked] : ($vcPartAsked ? [] : array_column($vcVolumes, 'id'))));
            $vcPickedParts = array_map('intval', (array) old('part_ids', $vcPartAsked ? [$vcPartAsked] : []));
            $vcChoice = old('cataloger_choice', $relationTarget ? 'target' : 'new');
            $vcRole = old('role', $suggestion->payload['role'] ?? 'cataloger');
            $vcMode = old('mode', ! empty($relation['replace']) ? 'replace' : 'add');
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                فهرست‌نگاران جلدهای انتخاب‌شده از راه همان ویرایشگر جلد (پنل منابع) تغییر می‌کنند، و فهرست‌نگار نسخه‌های آن جلدها و شمارها به‌روز می‌شود.
                با «بازگرداندن» این تأیید، فهرست‌نگاران پیشین برمی‌گردند.
            </p>
            @if(! $vcVolumes)
                <p class="p-3 bg-red-50 dark:bg-red-950/30 border border-red-200 text-red-700 dark:text-red-300">این منبع جلدی با فهرست‌نگار (جلد فهرست) ندارد؛ این پیشنهاد را با ابزار پنل منابع یا دستی رسیدگی کنید.</p>
            @endif
            <div class="space-y-1.5 p-3 bg-paper border border-line">
                <span class="block font-bold text-ink">جلدها:</span>
                @foreach($vcVolumes as $v)
                    <label class="flex items-center gap-2"><input type="checkbox" name="volume_ids[]" value="{{ $v['id'] }}" @checked(in_array($v['id'], $vcPicked, true)) class="accent-cinnabar">
                        <span>{{ $v['label'] }}@if($v['id'] === $vcAsked) <span class="text-cinnabar">(جلد مورد نظر پیشنهاددهنده)</span>@endif — <span class="text-muted">{{ $v['people'] ?: 'فهرست‌نگار ثبت نشده' }}</span>
                        <a href="{{ route('admin.sources.volume', [$target->id, $v['id']]) }}" target="_blank" class="text-cinnabar hover:underline">ویرایشگر جلد ↗</a></span></label>
                @endforeach
            </div>
            @if($vcParts)
                <div class="space-y-1.5 p-3 bg-paper border border-line" data-volume-parts-choice>
                    <span class="block font-bold text-ink">بخش‌ها:</span>
                    @foreach($vcParts as $vp)
                        <label class="flex items-center gap-2"><input type="checkbox" name="part_ids[]" value="{{ $vp['part'] }}" @checked(in_array($vp['part'], $vcPickedParts, true)) class="accent-cinnabar">
                            <span>{{ $vp['label'] }}@if($vp['part'] === $vcPartAsked) <span class="text-cinnabar">(بخش مورد نظر پیشنهاددهنده)</span>@endif — <span class="text-muted">{{ $vp['people'] ?: 'فهرست‌نگار ثبت نشده' }}</span>
                            <a href="{{ route('admin.sources.volume', [$target->id, $vp['volume']]) }}" target="_blank" class="text-cinnabar hover:underline">ویرایشگر جلد ↗</a></span></label>
                    @endforeach
                </div>
            @endif
            <div class="space-y-1.5 p-3 bg-paper border border-line">
                <span class="block font-bold text-ink">فهرست‌نگار:</span>
                @if($relationTarget)
                    <label class="flex items-center gap-2"><input type="radio" name="cataloger_choice" value="target" @checked($vcChoice === 'target') class="accent-cinnabar"> «<a href="{{ route('catalogers.show', $relationTarget->getRouteKey()) }}" target="_blank" class="text-cinnabar hover:underline">{{ $relationTarget->name }}</a>» (انتخاب پیشنهاددهنده)</label>
                @endif
                <label class="flex items-center gap-2"><input type="radio" name="cataloger_choice" value="manual" @checked($vcChoice === 'manual') class="accent-cinnabar"> فهرست‌نگار با شناسۀ <input type="number" name="cataloger_id" value="{{ old('cataloger_id') }}" class="admin-field w-28 tabular-nums"></label>
                <label class="flex items-center gap-2"><input type="radio" name="cataloger_choice" value="new" @checked($vcChoice === 'new') class="accent-cinnabar"> فهرست‌نگار تازه (در فهارس نیست):</label>
                <input type="text" name="cataloger_name" value="{{ old('cataloger_name', $suggestion->payload['name'] ?? '') }}" placeholder="نام فهرست‌نگار" class="{{ $vcInput }}">
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label class="block space-y-1">
                    <span class="block font-bold text-ink">نقش:</span>
                    <select name="role" class="{{ $vcInput }}">
                        @foreach(\App\Suggestions\VolumeCatalogers::ROLES as $key => $label)<option value="{{ $key }}" @selected($vcRole === $key)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <div class="space-y-1">
                    <span class="block font-bold text-ink">با فهرست‌نگاران کنونی:</span>
                    <label class="flex items-center gap-2"><input type="radio" name="mode" value="replace" @checked($vcMode === 'replace') class="accent-cinnabar"> جای همان نقش را بگیرد</label>
                    <label class="flex items-center gap-2"><input type="radio" name="mode" value="add" @checked($vcMode === 'add') class="accent-cinnabar"> کنار آن‌ها بیاید</label>
                </div>
            </div>
            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $vcInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $vcInput }}">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'split' && $target)
        @php
            $splitInput = 'admin-field w-full';
            $picked = fn ($name) => array_map('intval', (array) old($name, []));
            $isWork = $target instanceof \App\Models\Work;
            $copyLabel = fn ($m) => trim(($m->libraryRecord?->name ?? $m->library ?? '—') . ' ' . (\App\Support\ShownShelfmark::text($m->shelfmark, $m->library, $m->city) ?? '') . ($m->scribe_name ? ' · کاتب: ' . $m->scribe_name : '') . ($m->copy_date_raw ? ' · ' . $m->copy_date_raw : ''));
            if ($isWork) {
                $splitCopies = $target->manuscripts()->with('libraryRecord')->orderBy('id')->limit(2000)->get();
            } else {
                $splitWorks = $target->authoredWorks()->orderBy('works.id')->limit(2000)->get();
                $splitCopies = $target->scribedManuscripts()->with(['work', 'libraryRecord'])->orderBy('manuscripts.id')->limit(2000)->get();
                $splitRoles = $target->manuscriptRoles()->with('manuscript.work')->orderBy('id')->get();
                $splitWorkRoles = $target->workRoles()->with('work')->orderBy('id')->get();
            }
        @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                {{ $isWork ? 'اثر' : 'شخص' }} تازه‌ای ساخته می‌شود و موارد تیک‌خورده به آن منتقل می‌شوند. بقیه در رکورد کنونی (#{{ \App\Support\Fa::digits($target->id) }}) می‌مانند. این تغییر از «گزارش ممیزی» بازگرداندنی است.
            </p>
            @if($isWork)
                <label class="block space-y-1">
                    <span class="block font-bold text-ink">عنوان اثر تازه:</span>
                    <input type="text" name="new_title" value="{{ old('new_title') }}" required class="{{ $splitInput }} font-bold">
                </label>
                <div class="space-y-1.5 p-3 bg-paper border border-line">
                    <span class="block font-bold text-ink">پدیدآور اثر تازه:</span>
                    <label class="flex items-center gap-2"><input type="radio" name="author" value="same" @checked(old('author', 'same') === 'same') class="accent-cinnabar"> همان پدیدآور اثر کنونی ({{ $target->author_name ?? '—' }})</label>
                    <label class="flex items-center gap-2"><input type="radio" name="author" value="person" @checked(old('author') === 'person') class="accent-cinnabar"> شخص با شناسۀ <input type="number" name="author_id" value="{{ old('author_id') }}" class="admin-field w-28 tabular-nums"></label>
                    <label class="flex items-center gap-2"><input type="radio" name="author" value="none" @checked(old('author') === 'none') class="accent-cinnabar"> بدون پدیدآور</label>
                </div>
                <label class="flex items-center gap-2"><input type="hidden" name="copy_subjects" value="0"><input type="checkbox" name="copy_subjects" value="1" @checked(old('copy_subjects', '1') === '1') class="accent-cinnabar"> موضوع‌ها و زبان‌های اثر کنونی به اثر تازه هم داده شود</label>
            @else
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                    <label class="sm:col-span-2 block space-y-1">
                        <span class="block font-bold text-ink">نام شخص تازه:</span>
                        <input type="text" name="new_name" value="{{ old('new_name') }}" required class="{{ $splitInput }} font-bold">
                    </label>
                    <label class="block space-y-1">
                        <span class="block font-bold text-ink">سال وفات (قمری، اختیاری):</span>
                        <input type="number" name="death_year_hijri" value="{{ old('death_year_hijri') }}" class="{{ $splitInput }}">
                    </label>
                </div>
            @endif

            @foreach(array_filter([
                ! $isWork && $splitWorks->isNotEmpty() ? ['work_ids', 'آثاری که از شخص تازه‌اند', $splitWorks->map(fn ($w) => [$w->id, $w->primary_title . ($w->composition_date_raw ? ' · ' . $w->composition_date_raw : ''), route('works.show', $w)])] : null,
                $splitCopies->isNotEmpty() ? ['manuscript_ids', $isWork ? 'نسخه‌هایی که از اثر تازه‌اند' : 'نسخه‌هایی که کاتبشان شخص تازه است', $splitCopies->map(fn ($m) => [$m->id, ($isWork ? '' : ($m->work?->primary_title . ' — ')) . $copyLabel($m), route('manuscripts.show', $m)])] : null,
                ! $isWork && $splitRoles->isNotEmpty() ? ['role_ids', 'نقش‌های دیگری که از شخص تازه‌اند', $splitRoles->map(fn ($r) => [$r->id, (\App\Models\ManuscriptPerson::ROLES[$r->role] ?? $r->role) . ' — ' . ($r->manuscript?->work?->primary_title ?? 'نسخه') . ' #' . $r->manuscript_id, $r->manuscript ? route('manuscripts.show', $r->manuscript) : null])] : null,
                ! $isWork && $splitWorkRoles->isNotEmpty() ? ['work_role_ids', 'نقش‌هایی در آثار که از شخص تازه‌اند', $splitWorkRoles->map(fn ($r) => [$r->id, $r->role_label . ' — ' . ($r->work?->primary_title ?? 'اثر') . ' #' . $r->work_id, $r->work ? route('works.show', $r->work) : null])] : null,
            ]) as [$field, $caption, $items])
                <div class="space-y-1">
                    <span class="block font-bold text-ink">{{ $caption }} ({{ \App\Support\Fa::num($items->count()) }} مورد):</span>
                    <div class="max-h-72 overflow-y-auto p-2 rounded-sm border border-line space-y-1">
                        @foreach($items as [$id, $label, $url])
                            <label class="flex items-start gap-2"><input type="checkbox" name="{{ $field }}[]" value="{{ $id }}" @checked(in_array($id, $picked($field), true)) class="mt-1 accent-cinnabar">
                                <span>#{{ \App\Support\Fa::digits($id) }} {{ $label }} @if($url)<a href="{{ $url }}" target="_blank" class="text-cinnabar hover:underline">↗</a>@endif</span></label>
                        @endforeach
                    </div>
                </div>
            @endforeach

            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $splitInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $splitInput }}">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'remove' && $target)
        @php
            $removeInput = 'admin-field w-full';
            $blockers = app(\App\Suggestions\RecordRemover::class)->blockers($target);
        @endphp
        @if($blockers)
            <p class="px-4 py-3 bg-surface border border-s-4 border-cinnabar/50 text-cinnabar font-bold leading-relaxed">
                این رکورد هنوز به {{ implode('، ', array_map(fn ($label, $n) => \App\Support\Fa::num($n) . ' ' . $label, array_keys($blockers), $blockers)) }} پیوند دارد.
                نخست آن‌ها را به رکورد درست منتقل یا ادغام کنید، سپس این پیشنهاد را تأیید کنید.
            </p>
        @else
            <form action="{{ $formAction }}" method="POST" class="space-y-4">
                @csrf
                @include('admin.suggestions.partials.revision-field')
                @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
                <div class="px-4 py-3 bg-surface border border-s-4 border-amber-600/50 text-amber-800 dark:text-amber-300 leading-relaxed">
                    رکورد #{{ \App\Support\Fa::digits($target->id) }} حذف می‌شود و نشانی‌اش صفحۀ «این رکورد حذف شده است» را نشان می‌دهد{{ $target instanceof \App\Models\Manuscript ? '، و به صفحۀ اثرش هدایت می‌شود' : '' }}.
                    اطلاعات کامل آن در گزارش ممیزی می‌ماند و از همان‌جا با همان شناسه بازگرداندنی است.
                </div>
                <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $removeInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
                <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $removeInput }}">
                <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                    class="w-full py-2.5 px-4 rounded-sm bg-cinnabar hover:opacity-90 text-on-cinnabar font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
            </form>
        @endif
    @elseif($apply === 'rename_library' && $target)
        @php $libInput = 'admin-field w-full'; @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <p class="leading-relaxed text-ink">
                نام کنونی: <strong>{{ $target->name }}</strong>، {{ $target->city }}.
                نام کتابخانه در همۀ {{ \App\Support\Fa::num($target->manuscripts_count) }} نسخه‌اش هم به‌روز می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.
            </p>
            <label class="block space-y-1">
                <span class="block font-bold text-ink">نام تازه:</span>
                <input type="text" name="name" value="{{ old('name', $suggestion->suggested_value) }}" required class="{{ $libInput }} font-bold">
            </label>
            <label class="flex items-center gap-2"><input type="hidden" name="keep_former_name" value="0"><input type="checkbox" name="keep_former_name" value="1" @checked(old('keep_former_name', '1') === '1') class="accent-cinnabar"> نام کنونی در «نام‌های دیگر» کتابخانه بماند (اگر فقط غلط املایی بوده، تیک را بردارید)</label>
            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $libInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $libInput }}">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif($apply === 'merge_library' && $target && $relationTarget)
        @php $libInput = 'admin-field w-full'; @endphp
        <form action="{{ $formAction }}" method="POST" class="space-y-4" x-data="{ keep: @js(old('keep', 'target')) }">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach
            <div class="space-y-1.5">
                <span class="block font-bold text-ink">کدام کتابخانه بماند؟</span>
                <label class="flex items-center gap-2"><input type="radio" name="keep" value="target" x-model="keep" @checked(old('keep', 'target') === 'target') class="accent-cinnabar"> «{{ $relationTarget->name }}»، {{ $relationTarget->city }} (#{{ \App\Support\Fa::digits($relationTarget->id) }}، {{ \App\Support\Fa::num($relationTarget->manuscripts_count) }} نسخه) بماند</label>
                <label class="flex items-center gap-2"><input type="radio" name="keep" value="source" x-model="keep" @checked(old('keep') === 'source') class="accent-cinnabar"> «{{ $target->name }}»، {{ $target->city }} (#{{ \App\Support\Fa::digits($target->id) }}، {{ \App\Support\Fa::num($target->manuscripts_count) }} نسخه) بماند</label>
            </div>
            <div class="px-4 py-3 bg-surface border border-s-4 border-amber-600/50 text-amber-800 dark:text-amber-300 leading-relaxed">
                نسخه‌ها و جلدهای فهرست کتابخانۀ حذف‌شونده به کتابخانۀ ماندنی منتقل می‌شوند و نام و شهر کتابخانۀ ماندنی را می‌گیرند.
                نام کتابخانۀ حذف‌شونده در «نام‌های دیگر» کتابخانۀ ماندنی می‌ماند و نشانی‌اش با ریدایرکت دائمی به آن می‌رود.
                این ادغام از «گزارش ممیزی» بازگرداندنی است.
            </div>
            @include('admin.suggestions.partials.merge-directions')
            <textarea name="public_note" rows="2" placeholder="یادداشت عمومی (پیام به پیشنهاددهنده؛ در صفحۀ رکورد نمایش داده نمی‌شود؛ اختیاری)" class="{{ $libInput }}">{{ old('public_note', $suggestion->public_note) }}</textarea>
            <input type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" placeholder="یادداشت داخلی (فقط داوران)" class="{{ $libInput }}">
            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer">{{ $relation['action'] }}</button>
        </form>
    @elseif(! $target || ! $relationTarget)
        <p class="px-4 py-3 bg-surface border border-s-4 border-cinnabar/50 text-cinnabar font-bold">یکی از دو رکورد وجود ندارد و این پیشنهاد قابل اعمال نیست. آن را رد کنید.</p>
    @elseif($apply === 'merge_people')
        <p class="leading-relaxed text-ink">
            ادغام اشخاص با ابزار ادغام اشخاص انجام می‌شود. در آنجا مقایسۀ کامل دو شخص را می‌بینید و می‌توانید جای مبدأ و مقصد را عوض کنید. با انجام ادغام، این پیشنهاد خودکار «تأییدشده» ثبت می‌شود و با بازگردانی ادغام، دوباره «در انتظار» می‌شود.
        </p>
        <a href="{{ route('admin.people.merge', ['source_id' => $target->id, 'target_id' => $relationTarget->id, 'suggestion_id' => $suggestion->id ?: null]) }}"
           class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer flex items-center justify-center gap-2">
            رفتن به ابزار ادغام اشخاص
        </a>
    @else
        <form action="{{ $formAction }}" method="POST" class="space-y-4" x-data="{ keep: @js(old('keep', 'target')) }">
            @csrf
            @include('admin.suggestions.partials.revision-field')
            @foreach($directFields as $directName => $directValue)<input type="hidden" name="{{ $directName }}" value="{{ $directValue }}">@endforeach

            @if($relation['key'] === 'move_to_work')
                <p class="leading-relaxed text-ink">
                    نسخه از اثر کنونی‌اش به اثر پیشنهادی منتقل می‌شود و شمار نسخه‌های هر دو اثر به‌روز می‌شود. این تغییر از «گزارش ممیزی» بازگرداندنی است.
                </p>
            @else
                <div class="space-y-1.5">
                    <span class="block font-bold text-ink">کدام رکورد بماند؟</span>
                    <label class="flex items-center gap-2"><input type="radio" name="keep" value="target" x-model="keep" class="accent-cinnabar"> رکورد مقصد (#{{ \App\Support\Fa::digits($relationTarget->id) }}) بماند و این رکورد (#{{ \App\Support\Fa::digits($target->id) }}) در آن ادغام شود</label>
                    <label class="flex items-center gap-2"><input type="radio" name="keep" value="source" x-model="keep" class="accent-cinnabar"> این رکورد (#{{ \App\Support\Fa::digits($target->id) }}) بماند و رکورد مقصد (#{{ \App\Support\Fa::digits($relationTarget->id) }}) در آن ادغام شود</label>
                </div>
                <div class="px-4 py-3 bg-surface border border-s-4 border-amber-600/50 text-amber-800 dark:text-amber-300 leading-relaxed">
                    @if($relation['target'] === 'work')
                        نسخه‌های اثر حذف‌شونده به اثر ماندنی منتقل می‌شوند و نسخه‌هایی که با همان کتابخانه و شماره در اثر ماندنی هست، ادغام می‌شوند. عنوان اثر حذف‌شونده به عناوین دیگر، و موضوع‌ها و زبان‌هایش به اثر ماندنی افزوده می‌شود.
                    @else
                        کاتبان و اشخاص مرتبط نسخۀ حذف‌شونده به نسخۀ ماندنی افزوده می‌شوند.
                    @endif
                    ارجاع مأخذ رکورد حذف‌شونده روی رکورد ماندنی ثبت می‌شود و نشانی‌اش با ریدایرکت دائمی به آن می‌رود.
                    این ادغام از «گزارش ممیزی» بازگرداندنی است: رکورد حذف‌شده با همان شناسه بازمی‌گردد.
                </div>
                @include('admin.suggestions.partials.merge-directions')
            @endif

            <div class="space-y-1">
                <label for="relation_public_note" class="block font-bold text-ink">یادداشت عمومی <span class="font-normal text-xs text-muted">(مستند داور؛ پیشنهاددهنده آن را می‌بیند؛ اختیاری)</span></label>
                <textarea id="relation_public_note" name="public_note" rows="3" class="admin-field w-full">{{ old('public_note', $suggestion->public_note) }}</textarea>
            </div>
            <div class="space-y-1">
                <label for="relation_admin_notes" class="block font-bold text-ink">یادداشت داخلی <span class="font-normal text-xs text-muted">(فقط داوران؛ اختیاری)</span></label>
                <input id="relation_admin_notes" type="text" name="admin_notes" value="{{ old('admin_notes', $suggestion->admin_notes) }}" class="admin-field w-full">
            </div>

            <button type="submit" onclick="return confirm('{{ $relation['action'] }} انجام شود؟')"
                class="w-full py-2.5 px-4 rounded-sm bg-emerald-700 hover:bg-emerald-800 text-white font-bold transition cursor-pointer flex items-center justify-center gap-2">
                {{ $relation['action'] }}
            </button>
        </form>
    @endif
</div>
