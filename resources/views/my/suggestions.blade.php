@extends('layouts.app')

@section('title', 'پیشنهادهای من | فهارس')
@section('meta_description', 'پیشنهادهای اصلاحی شما در فهارس و وضعیت داوری آن‌ها')

@section('content')
@php
    $date = fn ($d) => \App\Support\LocalDate::format($d, 'long');
    $pill = 'px-2.5 py-0.5 rounded-full text-[11px] font-bold border';
    $pills = [
        'awaiting' => ['منتظر پاسخ شما', 'bg-amber-100 dark:bg-amber-900/40 text-amber-900 dark:text-amber-200 border-amber-300 dark:border-amber-800'],
        'pending' => ['در انتظار داوری', 'bg-amber-50 dark:bg-amber-950/30 text-amber-800 dark:text-amber-300 border-amber-200 dark:border-amber-900/60'],
        'rejected' => ['رد شد', 'bg-red-50 dark:bg-red-950/30 text-red-700 dark:text-red-300 border-red-200 dark:border-red-900/60'],
        'adopted' => ['مقدار منتخب', 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
        'alternative' => ['قول دیگر', 'bg-sky-50 dark:bg-sky-950/30 text-sky-800 dark:text-sky-300 border-sky-200 dark:border-sky-900/60'],
        'superseded' => ['منسوخ', 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'edit' => ['ویرایش اعمال شد', 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'published' => ['منتشر شد', 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
        'converted' => ['تبدیل شد', 'bg-sky-50 dark:bg-sky-950/30 text-sky-800 dark:text-sky-300 border-sky-200 dark:border-sky-900/60'],
        'retracted' => ['پس گرفته‌اید', 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'withdrawn' => ['برداشته شد', 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'undone' => ['بازگردانده شد', 'bg-stone-100 dark:bg-stone-800 text-ink/80 border-line-strong'],
        'approved' => ['رسیدگی شد', 'bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border-emerald-200 dark:border-emerald-900/60'],
    ];
@endphp
<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

    <div class="bg-surface p-6 sm:p-8 rounded-sm border border-line shadow-sm space-y-5">
        <div class="flex items-center gap-3">
            <a href="{{ route('profile') }}" title="تصویر کاربر"><x-ui.avatar :user="auth()->user()" size="lg" /></a>
            <div class="min-w-0">
                <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">پیشنهادهای من</h1>
                <p class="mt-1 text-xs text-muted">پیشنهادهایی که با این حساب فرستاده‌اید، با وضعیت داوری هر کدام. اصلاحات تأییدشدۀ همۀ پژوهشگران در <a href="{{ route('contributions.index') }}" class="text-cinnabar hover:underline">{{ config('contributions.title') }}</a> آمده است.</p>
            </div>
        </div>
        <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-center">
            @foreach([['total', 'همۀ پیشنهادها'], ['approved', 'تأییدشده'], ['adopted', 'مقدار منتخب'], ['pending', 'در انتظار داوری']] as [$key, $label])
                <div class="p-3 rounded-sm bg-paper border border-line">
                    <dd class="text-xl font-bold text-cinnabar">{{ \App\Support\Num::num($stats[$key]) }}</dd>
                    <dt class="text-[11px] text-muted">{{ $label }}</dt>
                </div>
            @endforeach
        </dl>
    </div>


    @forelse($suggestions as $s)
        @php
            $record = $s->suggestable ? \App\Suggestions\SuggestionRegistry::describe($s->suggestable) : null;
            $pillKey = match (true) {
                $s->kind === 'note' && $s->status === 'approved' => 'published',
                $s->status === 'approved' => $s->standing ?? 'approved',
                $s->status === 'pending' && $s->awaiting_reply_since => 'awaiting',
                default => $s->status,
            };
            [$statusLabel, $statusClass] = $pills[$pillKey] ?? $pills['pending'];
        @endphp
        <article class="bg-surface p-5 sm:p-6 rounded-sm border border-line shadow-sm space-y-3 text-xs sm:text-sm">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="space-y-0.5 min-w-0">
                    @if($s->kind === 'feedback')
                        <a href="{{ $s->place_url ?? '#' }}" class="font-bold text-ink hover:text-cinnabar break-words">{{ $s->place_label }}</a>
                    @elseif($record)
                        <a href="{{ $record['url'] }}" class="font-bold text-ink hover:text-cinnabar break-words">{{ $record['label'] }}</a>
                    @else
                        <span class="font-bold text-muted">رکورد دیگر وجود ندارد (شاید ادغام شده است)</span>
                    @endif
                    <div class="text-[11px] text-muted">#{{ $s->id }} · {{ $s->field_label }} · فرستاده در {{ $date($s->created_at) }}@if($s->edited_at) · ویرایش در {{ $date($s->edited_at) }}@endif @if($s->reviewed_at) · داوری در {{ $date($s->reviewed_at) }}@endif</div>
                </div>
                <span class="{{ $pill }} {{ $statusClass }} shrink-0">{{ $statusLabel }}</span>
            </div>

            <div class="p-3 rounded-sm bg-paper text-ink whitespace-pre-line break-words">{{ \Illuminate\Support\Str::limit($s->suggested_label, 600) }}</div>

            @if($s->applied_value !== null && trim($s->applied_value) !== trim($s->suggested_value))
                <p class="text-ink/80"><span class="font-bold text-muted">مقدار ثبت‌شده:</span> {{ $s->display_value }}</p>
            @endif
            @if($s->standing === 'superseded' && $s->supersededBy)
                <p class="text-ink/80">این قول جای خود را به قول «{{ \Illuminate\Support\Str::limit($s->supersededBy->display_value, 120) }}» داد.</p>
            @elseif($s->standing === 'alternative' && $s->superseded_by)
                <p class="text-ink/80">این قول پیش‌تر مقدار منتخب بود و اکنون در کنار مقدار منتخب تازه به‌عنوان «قول دیگر» نمایش داده می‌شود.</p>
            @endif
            @if($s->status === 'converted')
                <p class="text-ink/80">داور این پیشنهاد را به شکل استاندارد درآورد{{ count($s->resolution['converted_to'] ?? []) > 1 ? ' و به چند پیشنهاد تفکیک کرد' : '' }}: {{ collect($s->resolution['converted_to'] ?? [])->map(fn ($id) => '#' . $id)->join('، ') }}. وضعیت {{ count($s->resolution['converted_to'] ?? []) > 1 ? 'آن‌ها' : 'آن' }} را در همین فهرست می‌بینید.</p>
            @endif
            @if(! empty($s->payload['derived_from']))
                <p class="text-[11px] text-muted">ساخته‌شده از پیشنهاد #{{ $s->payload['derived_from'] }} شما</p>
            @endif
            {{-- A note the reviewer saved before deciding is theirs until the decision (step 14.242) --}}
            @if($s->public_note && $s->status !== 'pending')
                <p class="text-ink/80 whitespace-pre-line"><span class="font-bold text-muted">یادداشت داور:</span> {{ $s->public_note }}</p>
            @endif
            {{-- The reviewers' questions and the answers (backlog item 91) --}}
            @if($s->thread)
                <div @class(['p-3 rounded-sm border space-y-1', 'border-amber-300 dark:border-amber-800 bg-amber-50 dark:bg-amber-950/20' => $s->awaiting_reply_since, 'border-line' => ! $s->awaiting_reply_since])>
                    @php $lastQuestion = $s->thread->messages->where('is_staff', true)->last(); @endphp
                    @if($lastQuestion)
                        <p class="text-ink/80 whitespace-pre-line break-words"><span class="font-bold text-muted">پرسش داور:</span> {{ \Illuminate\Support\Str::limit($lastQuestion->body, 300) }}</p>
                    @endif
                    <a href="{{ route('my.messages.show', $s->thread) }}" class="inline-block text-xs font-bold text-cinnabar hover:underline">{{ $s->awaiting_reply_since ? 'منتظر پاسخ شما؛ پاسخ دهید' : 'دیدن گفت‌وگو' }} ←</a>
                </div>
            @endif

            {{-- Until approval the submitter edits it, and takes it back while it waits (backlog item 33) --}}
            @if($s->editableBy(auth()->user()))
                @php $editUrl = \App\Http\Controllers\MySuggestionsController::editUrl($s); @endphp
                <div class="flex flex-wrap items-center gap-3 pt-2 border-t border-line text-xs" data-suggestion-actions x-data="{ editing: false }">
                    @if($editUrl)
                        <a href="{{ $editUrl }}" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar" data-edit-suggestion>{{ $s->status === 'pending' ? 'ویرایش' : 'ویرایش و ارسال دوباره' }}</a>
                    @elseif($s->kind === 'feedback')
                        <button type="button" @click="editing = !editing" class="px-3 py-1.5 rounded-sm border border-line-strong font-bold text-cinnabar hover:border-cinnabar cursor-pointer" data-edit-suggestion>{{ $s->status === 'pending' ? 'ویرایش' : 'ویرایش و ارسال دوباره' }}</button>
                    @endif
                    @if($s->retractableBy(auth()->user()))
                        <form action="{{ route('my.suggestions.retract', $s) }}" method="POST" onsubmit="return confirm('این پیشنهاد پس گرفته شود؟ بعداً با ویرایش می‌توانید دوباره بفرستیدش.')">
                            @csrf
                            <button type="submit" class="px-3 py-1.5 rounded-sm text-muted hover:text-ink hover:bg-paper font-bold cursor-pointer" data-retract-suggestion>پس گرفتن</button>
                        </form>
                    @endif
                    @if($s->kind === 'feedback')
                        <form x-show="editing" x-cloak action="{{ route('my.suggestions.update', $s) }}" method="POST" class="basis-full space-y-2">
                            @csrf
                            <textarea name="suggested_value" rows="4" required minlength="5" maxlength="5000" class="w-full p-2 rounded-lg border border-line-strong bg-paper text-ink">{{ old('suggested_value', $s->suggested_value) }}</textarea>
                            <button type="submit" class="px-3 py-2 rounded-sm bg-cinnabar text-on-cinnabar hover:opacity-90 font-bold">{{ $s->status === 'pending' ? 'ذخیرۀ ویرایش' : 'ذخیره و ارسال دوباره' }}</button>
                        </form>
                    @endif
                </div>
            @endif

            @if(in_array($s->kind, ['field', 'note'], true) && $s->status !== 'rejected')
                <form action="{{ route('my.suggestions.credit', $s) }}" method="POST" class="flex flex-wrap items-center gap-2 pt-2 border-t border-line text-xs">
                    @csrf
                    <label class="text-muted" for="credit-{{ $s->id }}">نام در صفحۀ عمومی:</label>
                    <input id="credit-{{ $s->id }}" type="text" name="credit_name" value="{{ $s->credit_name ?? $s->held_credit_name }}" maxlength="150" placeholder="خالی: بدون نام"
                        class="flex-1 min-w-40 p-2 rounded-lg border border-line-strong bg-paper text-ink">
                    <button type="submit" class="px-3 py-2 rounded-sm bg-cinnabar text-on-cinnabar hover:opacity-90 font-bold">ذخیره</button>
                    @if($s->held_credit_name)
                        <p class="basis-full text-[11px] text-amber-800 dark:text-amber-300">این نام پس از <a href="{{ route('verification.notice') }}" class="font-bold hover:underline">تأیید ایمیل</a> شما منتشر می‌شود.</p>
                    @endif
                </form>
            @endif
        </article>
    @empty
        <div class="p-8 rounded-sm bg-surface border border-line text-center text-sm text-muted">
            هنوز پیشنهادی با این حساب نفرستاده‌اید. در صفحۀ هر نسخه، اثر یا شخص، «مشارکت در این صفحه» را بزنید.
        </div>
    @endforelse

    {{ $suggestions->links() }}
</div>
@endsection
