@extends('layouts.app')

@section('title', __('پیشنهادهای من') . ' | ' . __('فهارس'))
@section('meta_description', __('پیشنهادهای اصلاحی شما در فهارس و وضعیت داوری آن‌ها'))

@section('content')
@php
    $date = fn ($d) => \App\Support\LocalDate::format($d, 'long');
    $pill = 'px-2.5 py-0.5 rounded-full text-[11px] font-bold border';
    $pills = [
        'awaiting' => [__('منتظر پاسخ شما'), 'bg-amber-100 dark:bg-amber-900/40 text-amber-900 dark:text-amber-200 border-amber-300 dark:border-amber-800'],
        'pending' => [__('در انتظار داوری'), 'bg-amber-50 dark:bg-amber-950/30 text-amber-800 dark:text-amber-300 border-amber-200 dark:border-amber-900/60'],
        'rejected' => [__('رد شد'), 'bg-red-50 dark:bg-red-950/30 text-red-700 dark:text-red-300 border-red-200 dark:border-red-900/60'],
        'adopted' => [__('مقدار منتخب'), 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
        'alternative' => [__('قول دیگر'), 'bg-sky-50 dark:bg-sky-950/30 text-sky-800 dark:text-sky-300 border-sky-200 dark:border-sky-900/60'],
        'superseded' => [__('منسوخ'), 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'edit' => [__('ویرایش اعمال شد'), 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'published' => [__('منتشر شد'), 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
        'converted' => [__('تبدیل شد'), 'bg-sky-50 dark:bg-sky-950/30 text-sky-800 dark:text-sky-300 border-sky-200 dark:border-sky-900/60'],
        'retracted' => [__('پس گرفته‌اید'), 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'withdrawn' => [__('برداشته شد'), 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'undone' => [__('بازگردانده شد'), 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'approved' => [__('رسیدگی شد'), 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
    ];
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <div class="bg-surface p-6 sm:p-8 rounded-sm border border-line shadow-sm space-y-5">
        <div class="flex items-center gap-3">
            <a href="{{ route('profile') }}" title="{{ __('تصویر کاربر') }}"><x-ui.avatar :user="auth()->user()" size="lg" /></a>
            <div class="min-w-0">
                <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ __('پیشنهادهای من') }}</h1>
                <p class="mt-1 text-xs text-muted">{!! __('پیشنهادهایی که با این حساب فرستاده‌اید، با وضعیت داوری هر کدام. اصلاحات تأییدشدۀ همۀ پژوهشگران در :link آمده است.', ['link' => '<a href="' . e(route('contributions.index')) . '" class="text-cinnabar hover:underline">' . e(__(config('contributions.title'))) . '</a>']) !!}</p>
            </div>
        </div>
        <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center">
            @foreach([['total', __('همۀ پیشنهادها')], ['approved', __('تأییدشده')], ['adopted', __('مقدار منتخب')], ['pending', __('در انتظار داوری')]] as [$key, $label])
                <div class="p-3 rounded-sm bg-paper border border-line">
                    <dd class="text-xl font-bold text-cinnabar">{{ \App\Support\Num::num($stats[$key]) }}</dd>
                    <dt class="text-[11px] text-muted">{{ $label }}</dt>
                </div>
            @endforeach
        </dl>
    </div>


    @forelse($suggestions as $s)
        @php
            // a correction of a name's writing in one language leads to that language's page, where it shows (step 14.659)
            $record = $s->suggestable ? ($s->changedItsLanguageAlone() && in_array($s->locale, \App\Support\Locales::visible(), true)
                ? \App\Support\Locales::in($s->locale, fn () => \App\Suggestions\SuggestionRegistry::describe($s->suggestable))
                : \App\Suggestions\SuggestionRegistry::describe($s->suggestable)) : null;
            $pillKey = match (true) {
                $s->kind === 'note' && $s->status === 'approved' => 'published',
                $s->status === 'approved' => $s->standing ?? 'approved',
                $s->status === 'pending' && $s->awaiting_reply_since => 'awaiting',
                default => $s->status,
            };
            [$statusLabel, $statusClass] = $pills[$pillKey] ?? $pills['pending'];
            // The registry keeps its labels and the stored values in Persian: they are said in the page's language here
            $def = $s->fieldDefinition();
            $relationDef = $s->relationDefinition();
            $fieldLabel = $def ? \App\Suggestions\SuggestionRegistry::displayLabel(['name' => $s->field_name] + $def) : __($s->field_label);
            $isBool = ($def['input'] ?? null) === 'boolean';
            $suggested = match (true) {
                ! empty($s->payload['clear']) => __(\App\Suggestions\SuggestionRegistry::CLEAR_LABEL),
                $relationDef && $s->suggested_value === $relationDef['label'] => __($relationDef['label']),
                $isBool => __($s->suggested_label),
                default => $s->shownValue($s->suggested_label),
            };
        @endphp
        <article class="bg-surface p-5 sm:p-6 rounded-sm border border-line shadow-sm space-y-3 text-xs sm:text-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="space-y-0.5 min-w-0">
                    @if($s->kind === 'feedback')
                        <a href="{{ $s->place_url ?? '#' }}" class="font-bold text-ink hover:text-cinnabar break-words">{{ __('صفحه: :title', ['title' => $s->payload['title'] ?? $s->payload['url'] ?? __('نامشخص')]) }}</a>
                    @elseif($record)
                        <a href="{{ $record['url'] }}" class="font-bold text-ink hover:text-cinnabar break-words">{{ \App\Support\Bidi::isolateCodes($record['label']) }}</a>
                    @else
                        <span class="font-bold text-muted">{{ __('رکورد دیگر وجود ندارد (شاید ادغام شده است)') }}</span>
                    @endif
                    <div class="text-[11px] text-muted">#{{ $s->id }} · {{ $fieldLabel }} · {{ __('فرستاده در :date', ['date' => $date($s->created_at)]) }}@if($s->edited_at) · {{ __('ویرایش در :date', ['date' => $date($s->edited_at)]) }}@endif @if($s->reviewed_at) · {{ __('داوری در :date', ['date' => $date($s->reviewed_at)]) }}@endif</div>
                </div>
                <span class="{{ $pill }} {{ $statusClass }} shrink-0">{{ $statusLabel }}</span>
            </div>

            <div class="p-3 rounded-sm bg-paper text-ink whitespace-pre-line break-words">{{ \App\Support\Bidi::isolateCodes(\Illuminate\Support\Str::limit($suggested, 600)) }}</div>

            @if($s->applied_value !== null && trim($s->applied_value) !== trim($s->suggested_value))
                <p class="text-ink/80"><span class="font-bold text-muted">{{ __('مقدار ثبت‌شده:') }}</span> {{ $isBool ? __($s->display_value) : $s->shownValue($s->display_value) }}</p>
            @endif
            @if($s->status === 'approved' && $s->changedItsLanguageAlone())
                <p class="text-ink/80" data-own-language>{{ __('این اصلاح در صفحه‌های عربی سایت دیده می‌شود.') }}</p>
            @endif
            @if($s->standing === 'superseded' && $s->supersededBy)
                <p class="text-ink/80">{{ __('این قول جای خود را به قول «:value» داد.', ['value' => \Illuminate\Support\Str::limit($s->supersededBy->display_value, 120)]) }}</p>
            @elseif($s->standing === 'alternative' && $s->superseded_by)
                <p class="text-ink/80">{{ __('این قول پیش‌تر مقدار منتخب بود و اکنون در کنار مقدار منتخب تازه به‌عنوان «قول دیگر» نمایش داده می‌شود.') }}</p>
            @endif
            @if($s->status === 'converted')
                @php $many = count($s->resolution['converted_to'] ?? []) > 1; @endphp
                <p class="text-ink/80">{{ __($many ? 'داور این پیشنهاد را به شکل استاندارد درآورد و به چند پیشنهاد تفکیک کرد: :ids. وضعیت آن‌ها را در همین فهرست می‌بینید.' : 'داور این پیشنهاد را به شکل استاندارد درآورد: :ids. وضعیت آن را در همین فهرست می‌بینید.',
                    ['ids' => collect($s->resolution['converted_to'] ?? [])->map(fn ($id) => '#' . $id)->join('، ')]) }}</p>
            @endif
            @if(! empty($s->payload['derived_from']))
                <p class="text-[11px] text-muted">{{ __('ساخته‌شده از پیشنهاد #:id شما', ['id' => $s->payload['derived_from']]) }}</p>
            @endif
            {{-- A note the reviewer saved before deciding is theirs until the decision (step 14.242) --}}
            @if($s->public_note && $s->status !== 'pending')
                <p class="text-ink/80 whitespace-pre-line"><span class="font-bold text-muted">{{ __('یادداشت داور:') }}</span> {{ \App\Support\Bidi::isolateCodes($s->public_note) }}</p>
            @endif
            {{-- The reviewers' questions and the answers (backlog item 91) --}}
            @if($s->thread)
                <div @class(['p-3 rounded-sm border space-y-1', 'border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/20' => $s->awaiting_reply_since, 'border-line' => ! $s->awaiting_reply_since])>
                    @php $lastQuestion = $s->thread->messages->where('is_staff', true)->last(); @endphp
                    @if($lastQuestion)
                        <p class="text-ink/80 whitespace-pre-line break-words"><span class="font-bold text-muted">{{ __('پرسش داور:') }}</span> {{ \Illuminate\Support\Str::limit($lastQuestion->body, 300) }}</p>
                    @endif
                    <a href="{{ route('my.messages.show', $s->thread) }}" class="inline-block text-xs font-bold text-cinnabar hover:underline">{{ $s->awaiting_reply_since ? __('منتظر پاسخ شما؛ پاسخ دهید') : __('دیدن گفت‌وگو') }} ←</a>
                </div>
            @endif

            {{-- Until approval the submitter edits it, and takes it back while it waits (backlog item 33) --}}
            @if($s->editableBy(auth()->user()))
                @php $editUrl = \App\Http\Controllers\MySuggestionsController::editUrl($s); @endphp
                <div class="flex flex-wrap items-center gap-3 pt-2 border-t border-line text-xs" data-suggestion-actions x-data="{ editing: false }">
                    @if($editUrl)
                        <a href="{{ $editUrl }}" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar" data-edit-suggestion>{{ $s->status === 'pending' ? __('ویرایش') : __('ویرایش و ارسال دوباره') }}</a>
                    @elseif($s->kind === 'feedback')
                        <button type="button" @click="editing = !editing" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar cursor-pointer" data-edit-suggestion>{{ $s->status === 'pending' ? __('ویرایش') : __('ویرایش و ارسال دوباره') }}</button>
                    @endif
                    @if($s->retractableBy(auth()->user()))
                        <form action="{{ route('my.suggestions.retract', $s) }}" method="POST" onsubmit="return confirm('{{ __('این پیشنهاد پس گرفته شود؟ بعداً با ویرایش می‌توانید دوباره بفرستیدش.') }}')">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-sm text-muted hover:text-ink hover:bg-paper font-bold cursor-pointer" data-retract-suggestion>{{ __('پس گرفتن') }}</button>
                        </form>
                    @endif
                    @if($s->kind === 'feedback')
                        <form x-show="editing" x-cloak action="{{ route('my.suggestions.update', $s) }}" method="POST" class="basis-full space-y-2">
                            @csrf
                            <textarea name="suggested_value" rows="4" required minlength="5" maxlength="5000" class="w-full p-2 rounded-lg border border-line-strong bg-paper text-ink">{{ old('suggested_value', $s->suggested_value) }}</textarea>
                            <button type="submit" class="px-3 py-2 rounded-sm bg-cinnabar text-on-cinnabar hover:opacity-90 font-bold">{{ $s->status === 'pending' ? __('ذخیرۀ ویرایش') : __('ذخیره و ارسال دوباره') }}</button>
                        </form>
                    @endif
                </div>
            @endif

            @if(in_array($s->kind, ['field', 'note'], true) && $s->status !== 'rejected')
                <form action="{{ route('my.suggestions.credit', $s) }}" method="POST" class="flex flex-wrap items-center gap-2 pt-2 border-t border-line text-xs">
                    @csrf
                    <label class="text-muted" for="credit-{{ $s->id }}">{{ __('نام در صفحۀ عمومی:') }}</label>
                    <input id="credit-{{ $s->id }}" type="text" name="credit_name" value="{{ $s->credit_name ?? $s->held_credit_name }}" maxlength="150" placeholder="{{ __('خالی: بدون نام') }}"
                        class="flex-1 min-w-40 p-2 rounded-lg border border-line-strong bg-paper text-ink">
                    <button type="submit" class="px-3 py-2 rounded-sm bg-cinnabar text-on-cinnabar hover:opacity-90 font-bold">{{ __('ذخیره') }}</button>
                    @if($s->held_credit_name)
                        <p class="basis-full text-[11px] text-amber-800 dark:text-amber-300">{!! __('این نام پس از :link شما منتشر می‌شود.', ['link' => '<a href="' . e(route('verification.notice')) . '" class="font-bold hover:underline">' . e(__('تأیید ایمیل')) . '</a>']) !!}</p>
                    @endif
                </form>
            @endif
        </article>
    @empty
        <div class="p-8 rounded-sm bg-surface border border-line text-center text-sm text-muted">
            {{ __('هنوز پیشنهادی با این حساب نفرستاده‌اید. در صفحۀ هر نسخه، اثر یا شخص، «مشارکت در این صفحه» را بزنید.') }}
        </div>
    @endforelse

    {{ $suggestions->links() }}
</div>
@endsection
