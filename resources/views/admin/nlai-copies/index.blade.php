@extends('layouts.admin')
@use('App\Support\Fa')
@use('App\Suggestions\NlaiCopyDecision')
@use('App\Suggestions\SuggestionRegistry')

{{-- «نسخه‌های ترکیه» (step 14.973): records of «حافظۀ ملی» whose work, library or shelfmark a reviewer settles --}}
@section('title', 'نسخه‌های ترکیه')
@section('page_title', 'نسخه‌های ترکیه: رکوردهای «حافظۀ ملی» که وارد نشده‌اند')

@section('content')
@php
    $tab = fn (string $v, string $label, int $n) => ['label' => $label, 'count' => $n, 'active' => $view === $v, 'url' => route('admin.nlai-copies.index', $v === 'open' ? [] : ['view' => $v])];
    $short = fn (?string $text, int $n = 220) => Fa::digits(\Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $text)), $n));
    $fieldLabels = ['copy_date_raw' => 'تاریخ', 'folios' => 'برگ', 'pages' => 'صفحه', 'range' => 'جای نسخه', 'scribe_name' => 'کاتب', 'script_names' => 'خط', 'copy_place' => 'محل کتابت'];
    $lookup = route('suggestions.lookup');
@endphp
<div class="space-y-5 max-w-5xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        نسخه‌های کتابخانه‌های ترکیه در فهرست برخط کتابخانۀ ملی که هنوز در سایت نیستند، چون روشن نبود از کدام اثرند یا در کدام کتابخانه‌اند. رکوردهای یک عنوان و یک پدیدآور یک پرسش‌اند.
        اثر را انتخاب کنید و «وارد شود» را بزنید: نسخه‌های تیک‌دار همان دم ساخته می‌شوند و از لاگ ممیزی بازگرداندنی‌اند. نسخه‌های بی‌تیک در صف می‌مانند.
    </p>

    <x-admin.tabs :options="[
        $tab('open', 'در انتظار', (int) ($counts['open'] ?? 0)),
        $tab('deferred', 'بعداً', (int) ($counts['deferred'] ?? 0)),
        $tab('done', 'تصمیم‌گرفته', (int) (($counts['fixed'] ?? 0) + ($counts['kept'] ?? 0))),
    ]" />

    @if($errors->any())
        <x-admin.notice tone="error">{{ $errors->first() }}</x-admin.notice>
    @endif

    @forelse($reviews as $review)
        @php
            $s = $review->suggestion;
            $pending = NlaiCopyDecision::pending($review);
            $done = $review->decision['copies'] ?? [];
            // after a refusal the form comes back as it was filled
            $mine = (int) old('review') === $review->id;
            $val = fn (string $field, $default = null) => $mine ? old($field) : $default;
            $person = $people[$val('author_id', $s['new']['person_id'] ?? null)] ?? null;
            $pick = fn (string $type, $record) => ['url' => $lookup, 'type' => $type, 'picked' => $record ? SuggestionRegistry::describe($record) : null];
        @endphp
        <article id="nlai-copy-{{ $review->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-4 scroll-mt-20" data-kind="{{ $s['kind'] }}">
            <header class="space-y-1">
                <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <h2 class="text-base font-bold text-ink">{{ $s['title'] }}</h2>
                    @if($s['author'])<span>{{ Fa::digits($s['author']) }}</span>@endif
                    <span class="text-muted">{{ Fa::digits((string) count($s['copies'])) }} نسخه · {{ NlaiCopyDecision::KINDS[$s['kind']] }}</span>
                </div>
                @if($review->reason)<p class="text-muted leading-6">چرا روشن نیست: {{ Fa::digits($review->reason) }}</p>@endif
                @isset($s['advice'])<p class="px-3 py-2 bg-paper border border-s-4 border-gold leading-7">{{ Fa::digits($s['advice']) }}</p>@endisset
            </header>

            <form method="POST" action="{{ route('admin.nlai-copies.decide', $review) }}" class="space-y-4" x-data="{ work: @js((string) $val('work', $s['advised'] ?? '')) }">@csrf
                <input type="hidden" name="review" value="{{ $review->id }}">
                <ul class="border border-line divide-y divide-line">
                    @foreach($s['copies'] as $copy)
                        @php
                            $f = $copy['fields'];
                            $library = $libraries[$copy['library']] ?? null;
                            $row = $s['libraries'][$copy['library']];
                            $was = $done[$copy['record']] ?? null;
                            $there = $s['kind'] === 'library' || $was ? [] : ($taken[($library?->id) . '|' . $copy['shelfmark']] ?? []);
                            $known = isset($copy['work_id']) ? ($works[$copy['work_id']] ?? null) : null;
                        @endphp
                        <li class="flex gap-3 px-3 py-2" data-record="{{ $copy['record'] }}">
                            @if($review->isOpen() && ! $was)
                                <input type="checkbox" name="copies[]" value="{{ $copy['record'] }}" @checked(! $mine || in_array($copy['record'], (array) old('copies'), true)) aria-label="نسخۀ {{ $copy['shelfmark'] }}" class="mt-1.5 accent-cinnabar">
                            @endif
                            <div class="min-w-0 flex-1 space-y-0.5 leading-6">
                                <div class="flex flex-wrap items-baseline gap-x-3">
                                    <b class="text-ink">{{ $s['kind'] === 'library' ? 'کتابخانۀ قونیه' : $row['name'] . '، ' . $row['city'] }}، ش <span dir="ltr">{{ $copy['shelfmark'] }}</span></b>
                                    @if($known)<a href="{{ route('works.show', $known) }}" target="_blank" class="text-ink hover:text-cinnabar">{{ $known->primary_title }}</a>@endif
                                    <a href="{{ $copy['source_url'] }}" target="_blank" rel="noopener" class="text-xs text-cinnabar hover:underline">رکورد کتابخانۀ ملی ↗</a>
                                    @if($was)
                                        @if($m = $made[$was['manuscript_id'] ?? 0] ?? null)
                                            <a href="{{ route('manuscripts.show', $m->id) }}" target="_blank" class="text-xs font-bold text-ink hover:text-cinnabar">وارد شد: {{ $m->work?->primary_title }} (#{{ Fa::digits((string) $m->id) }})</a>
                                        @else
                                            <span class="text-xs font-bold">{{ isset($was['left_out']) ? 'وارد نشد' : 'وارد شد و سپس برداشته شد' }}</span>
                                        @endif
                                    @endif
                                </div>
                                <div class="text-muted">{{ Fa::digits(collect($fieldLabels)->filter(fn ($l, $k) => isset($f[$k]))->map(fn ($l, $k) => "{$l}: {$f[$k]}")->implode(' · ')) }}</div>
                                @isset($f['incipit_text'])<div>آغاز: <span class="font-naskh">{{ $short($f['incipit_text']) }}</span></div>@endisset
                                @isset($f['explicit_text'])<div>انجام: <span class="font-naskh">{{ $short($f['explicit_text'], 140) }}</span></div>@endisset
                                @foreach($copy['notes'] as $note)<div class="text-muted">{{ $short($note['text']) }}</div>@endforeach
                                <div class="text-xs text-muted">{{ Fa::digits($copy['source_text']) }}</div>
                                @foreach($there as $t)
                                    <div class="text-cinnabar">این شماره در سایت هست: <a href="{{ route('manuscripts.show', $t->id) }}" target="_blank" class="font-bold hover:underline">{{ $t->work?->primary_title }}</a>{{ $t->folios ? '، ' . Fa::digits((string) $t->folios) . ' برگ' : '' }} (#{{ Fa::digits((string) $t->id) }})</div>
                                @endforeach
                            </div>
                        </li>
                    @endforeach
                </ul>

                @if($review->isOpen() && $pending)
                    @if($s['kind'] === 'work')
                        <fieldset class="space-y-2">
                            <legend class="font-bold text-ink mb-1">از کدام اثر است؟</legend>
                            @foreach($s['candidates'] as $id)
                                @continue(! $w = $works[$id] ?? null)
                                <label class="flex gap-3 px-3 py-2 border border-line cursor-pointer hover:border-ink">
                                    <input type="radio" name="work" value="{{ $id }}" x-model="work" class="mt-1.5 accent-cinnabar">
                                    <span class="min-w-0 flex-1 leading-6">
                                        <a href="{{ route('works.show', $w) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $w->primary_title }}</a>
                                        <span>{{ $w->author_name ? Fa::digits($w->author_name) : 'بی‌نام' }}</span>
                                        <span class="text-muted">· {{ Fa::digits(collect([$w->manuscripts_count . ' نسخه', $w->subject_summary, $w->language_summary])->filter()->implode(' · ')) }} · #{{ Fa::digits((string) $id) }}</span>
                                        @if($w->description)<span class="block text-muted">{{ $short($w->description) }}</span>@endif
                                        @if($openings[$id] ?? null)<span class="block">آغاز: <span class="font-naskh">{{ $short($openings[$id]) }}</span></span>@endif
                                    </span>
                                </label>
                            @endforeach
                            <div class="px-3 py-2 border border-line space-y-2">
                                <label class="flex items-center gap-3"><input type="radio" name="work" value="other" x-model="work" class="accent-cinnabar"> <b class="text-ink">اثر دیگری از سایت</b></label>
                                <div x-show="work === 'other'" x-cloak><x-admin.record-picker name="work_id" :setup="$pick('work', $mine && old('work_id') ? \App\Models\Work::find(old('work_id')) : null)" placeholder="عنوان، نشانی یا شناسۀ اثر…" /></div>
                            </div>
                            <div class="px-3 py-2 border border-line space-y-3">
                                <label class="flex items-center gap-3"><input type="radio" name="work" value="new" x-model="work" class="accent-cinnabar"> <b class="text-ink">اثر تازه</b></label>
                                <div x-show="work === 'new'" x-cloak class="grid gap-3 sm:grid-cols-2">
                                    <x-admin.field label="عنوان" :for="'title-' . $review->id">
                                        <input type="text" id="title-{{ $review->id }}" name="work_title" value="{{ $val('work_title', $s['title']) }}" maxlength="255" class="admin-field w-full">
                                    </x-admin.field>
                                    <x-admin.field label="نام پدیدآور" :for="'author-' . $review->id">
                                        <input type="text" id="author-{{ $review->id }}" name="author_name" value="{{ $val('author_name', $s['author']) }}" maxlength="500" class="admin-field w-full">
                                    </x-admin.field>
                                    <x-admin.field label="پدیدآور در سایت" hint="اگر شخص در سایت هست.">
                                        <x-admin.record-picker name="author_id" :setup="$pick('person', $person)" placeholder="نام شخص…" />
                                    </x-admin.field>
                                    <div class="space-y-1 self-end text-xs">
                                        <label class="flex items-center gap-2"><input type="checkbox" name="author_new" value="1" @checked($val('author_new')) class="accent-cinnabar"> رکورد شخص تازه با این نام ساخته شود</label>
                                        @if($mine && old('author_new'))<label class="flex items-center gap-2"><input type="checkbox" name="confirm_people" value="1" class="accent-cinnabar"> شخص دیگری است، نه هم‌نامش در سایت</label>@endif
                                    </div>
                                </div>
                            </div>
                        </fieldset>
                    @elseif($s['kind'] === 'library')
                        <x-admin.field label="کتابخانه" hint="نسخه‌های تیک‌دار در این کتابخانه و زیر اثری که کنارشان آمده ساخته می‌شوند.">
                            <x-admin.record-picker name="library_id" :setup="$pick('library', $mine && old('library_id') ? \App\Models\Library::find(old('library_id')) : null)" placeholder="نام کتابخانه یا شهر…" />
                        </x-admin.field>
                    @else
                        <x-admin.field label="شمارۀ نسخه" :for="'shelfmark-' . $review->id">
                            <input type="text" id="shelfmark-{{ $review->id }}" name="shelfmark" value="{{ $val('shelfmark', $s['copies'][0]['shelfmark']) }}" maxlength="100" dir="ltr" class="admin-field w-full sm:w-1/2">
                        </x-admin.field>
                    @endif
                    @if($mine)<label class="flex items-center gap-2 text-xs"><input type="checkbox" name="confirm_duplicate" value="1" @checked(old('confirm_duplicate')) class="accent-cinnabar"> نسخۀ دیگری است؛ با همان شماره ساخته شود</label>@endif
                    <div class="flex flex-wrap gap-2">
                        <button name="do" value="make" class="px-3 py-1.5 bg-ink text-paper text-xs font-bold cursor-pointer">وارد شود</button>
                        <button name="do" value="leave_out" class="px-3 py-1.5 border border-line text-xs cursor-pointer hover:border-ink">وارد نشود</button>
                        <button form="nlai-copy-status-{{ $review->id }}" class="px-3 py-1.5 border border-line text-xs cursor-pointer hover:border-ink">{{ $review->status === 'deferred' ? 'بازگشت به صف' : 'بعداً' }}</button>
                    </div>
                @endif
            </form>
            <form id="nlai-copy-status-{{ $review->id }}" method="POST" action="{{ route('admin.nlai-copies.status', $review) }}">@csrf
                <input type="hidden" name="status" value="{{ $review->status === 'open' ? 'deferred' : 'open' }}">
            </form>
            @if(! $review->isOpen())
                <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
                    <span>{{ $review->status === 'fixed' ? 'وارد شد' : 'وارد نشد' }}@if($review->decider) · {{ $review->decider->name }}@endif</span>
                    <button form="nlai-copy-status-{{ $review->id }}" class="text-cinnabar hover:underline cursor-pointer">بازگشت به صف</button>
                </div>
            @endif
        </article>
    @empty
        <p class="text-muted">موردی نیست.</p>
    @endforelse

    {{ $reviews->links('admin.partials.pagination') }}
</div>
@endsection
