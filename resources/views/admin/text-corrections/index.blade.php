@extends('layouts.admin')

@section('title', 'اصلاح متن منابع')
@section('page_title', 'پیشنهادهای خوانندگان برای اصلاح متن منابع')

@section('content')
{{-- Readers' corrections of the sources' text (step 14.598, backlog items 131 and 62), the oldest waiting first: each
     with the change in its place, its kind and words open to the reviewer. --}}
<div class="space-y-5 max-w-4xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        خوانندگان تکه‌ای از متن صفحه‌ها و مدخل‌های منابع را برمی‌گزینند و درستش را می‌نویسند. «غلط تایپی یا خطای اسکن» در خود متن اصلاح می‌شود: در متن صفحه، در متن مدخل‌هایی که از آن بریده شده‌اند، و در «متن مأخذ» رکوردها. «غلط چاپی در خود منبع» متن را دست نمی‌زند و به شکل «[کذا؛ درست: …]» کنار متن می‌آید. پیش از پذیرفتن، برگۀ چاپی را ببینید. اصلاح شما و هر کس با دسترسی «اصلاح متن مأخذ» بی‌درنگ اعمال می‌شود و از برگۀ «اعمال‌شده» برمی‌گردد.
    </p>
    <x-admin.tabs :options="collect(\App\Models\TextCorrection::STATUSES)->map(fn ($label, $key) => [
        'label' => $key === 'pending' ? 'در انتظار' : $label, 'count' => $counts[$key] ?? 0, 'active' => $status === $key,
        'url' => route('admin.text-corrections.index', $key === 'pending' ? [] : ['status' => $key]),
    ])->values()->all()" />

    @forelse($corrections as $c)
        @php([$url, $label] = $c->place())
        @php($change = $preview($c))
        <article class="bg-surface border border-line p-4 space-y-2" data-review-correction="{{ $c->id }}">
            <p class="text-[11px] text-muted">
                <b class="text-ink">{{ $c->user?->name }}</b> با نام «{{ $c->publicName() }}»@if($c->held_credit_name) (نام تا تأیید ایمیل نگه داشته شده)@endif
                · {{ \App\Support\Jalali::format($c->created_at, 'long_time') }}
                @if($c->reviewer) · داور: {{ $c->reviewer->name }}@endif
            </p>
            <p class="text-xs">در <a href="{{ $url }}" class="text-cinnabar hover:underline" target="_blank">{{ $label }}</a> · <b>{{ \App\Models\TextCorrection::KINDS[$c->kind] }}</b></p>
            @if(is_array($change))
                <p class="font-lotus text-[15px] leading-8 text-ink" data-correction-preview>
                    <span class="text-muted">{{ $change[0] }}</span><del class="bg-red-100 text-red-800 dark:bg-red-950/40 dark:text-red-200">{{ $change[1] }}</del><ins class="bg-emerald-100 text-emerald-900 no-underline dark:bg-emerald-950/40 dark:text-emerald-200">{{ $change[2] }}</ins><span class="text-muted">{{ $change[3] }}</span>
                </p>
            @else
                <p class="font-lotus leading-7">«{{ $c->quote }}» ← «{{ $c->replacement }}»</p>
                @if($c->kind === 'typo' && $change)<p class="text-xs text-red-600">{{ \App\Support\TextCorrector::ERRORS[$change] }}</p>@endif
            @endif
            @if($c->kind === 'print' && ($cited = $records($c)))
                <p class="text-xs text-muted" data-correction-records>اگر این غلط در فیلدی از رکورد هم آمده (سال، شماره…)، آن را در صفحۀ رکورد درست کنید:
                    @foreach($cited as $r)<a href="{{ $r['url'] }}" class="text-cinnabar hover:underline" target="_blank">{{ $r['type'] }}: {{ $r['label'] }}</a>@if(! $loop->last)، @endif @endforeach
                </p>
            @endif
            @if($c->reason)<p class="text-xs text-ink"><span class="text-muted">توضیح:</span> {{ $c->reason }}</p>@endif
            @if($c->review_note)<p class="text-xs text-muted">یادداشت داور: {{ $c->review_note }}</p>@endif

            @if(in_array($c->status, ['pending', 'rejected'], true))
                <form method="POST" action="{{ route('admin.text-corrections.review', $c) }}" class="space-y-2 pt-2 border-t border-line">@csrf
                    <div class="flex flex-wrap items-center gap-2">
                        <select name="kind" class="border border-line px-2 py-1 text-xs">
                            @foreach(\App\Models\TextCorrection::KINDS as $key => $kindLabel)<option value="{{ $key }}" @selected($c->kind === $key)>{{ $kindLabel }}</option>@endforeach
                        </select>
                        <input name="replacement" value="{{ $c->replacement }}" maxlength="1000" class="flex-1 min-w-[14rem] border border-line px-2 py-1 text-sm font-lotus" aria-label="متن درست">
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <input name="review_note" maxlength="500" placeholder="یادداشت برای پیشنهاددهنده (اختیاری)" class="flex-1 min-w-[14rem] border border-line px-2 py-1 text-xs">
                        <button name="decision" value="accept" class="px-3 py-1.5 bg-cinnabar text-white text-xs font-bold">پذیرفتن</button>
                        @if($c->status === 'pending')<button name="decision" value="reject" class="px-3 py-1.5 border border-line text-xs">رد</button>@endif
                    </div>
                </form>
            @elseif(in_array($c->status, ['applied', 'published'], true))
                <form method="POST" action="{{ route('admin.text-corrections.revert', $c) }}" class="pt-2 border-t border-line" onsubmit="return confirm('این اصلاح برگردانده شود؟')">@csrf
                    <button class="px-3 py-1.5 border border-line text-xs">{{ $c->status === 'applied' ? 'برگرداندن متن به پیش از اصلاح' : 'برداشتن از کنار متن' }}</button>
                    @if($c->status === 'applied')<span class="text-[11px] text-muted">{{ \App\Support\Num::digits(count((array) $c->applied) . ' متن اصلاح شد') }}</span>@endif
                </form>
            @endif
        </article>
    @empty
        <p class="bg-surface border border-line p-8 text-center text-muted">پیشنهادی در این فهرست نیست.</p>
    @endforelse
    {{ $corrections->links() }}
</div>
@endsection
