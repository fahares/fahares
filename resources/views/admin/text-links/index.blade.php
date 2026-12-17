@extends('layouts.admin')

@section('title', 'پیوندهای خوانندگان')
@section('page_title', 'پیوندهای خوانندگان از متن منابع به رکوردها')

@section('content')
{{-- Readers' links from pieces of the sources' text to records (step 14.591, backlog item 119), the oldest waiting first. --}}
<div class="space-y-5 max-w-4xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        خوانندگان تکه‌ای از متن صفحه‌ها و مدخل‌های منابع را به شخص، اثر، نسخه، کتابخانه، منبع یا صفحه‌ای از منبعی در سایت پیوند می‌دهند. پیوند کسی که دسترسی «انتشار یادداشت و پیوند بی‌داوری» ندارد، پیش از نمایش این‌جا داوری می‌شود. پیوند منتشرشده در متن صفحه به رکورد می‌رود، و صفحۀ رکورد هم آن را در «یادکرد در منابع، به پیوند خوانندگان» نشان می‌دهد.
    </p>
    <x-admin.tabs :options="[
        ['label' => 'در انتظار', 'count' => $counts['pending'] ?? 0, 'active' => $status === 'pending', 'url' => route('admin.text-links.index')],
        ['label' => 'منتشرشده', 'count' => $counts['published'] ?? 0, 'active' => $status === 'published', 'url' => route('admin.text-links.index', ['status' => 'published'])],
        ['label' => 'ردشده', 'count' => $counts['rejected'] ?? 0, 'active' => $status === 'rejected', 'url' => route('admin.text-links.index', ['status' => 'rejected'])],
    ]" />

    @forelse($links as $link)
        @php($at = $place($link))
        @php($target = $link->targetRow())
        <article class="bg-surface border border-line p-4 space-y-2" data-review-link="{{ $link->id }}">
            <p class="text-[11px] text-muted">
                <b class="text-ink">{{ $link->user?->name }}</b> با نام «{{ $link->publicName() }}»@if($link->held_credit_name) (نام تا تأیید ایمیل نگه داشته شده)@endif
                · {{ \App\Support\Jalali::format($link->created_at, 'long_time') }}
                @if($link->reviewer) · داور: {{ $link->reviewer->name }}@endif
            </p>
            @if($at)
                <p class="text-xs">در <a href="{{ $at['url'] }}" class="text-cinnabar hover:underline" target="_blank">{{ $at['title'] }}@if(! empty($at['sub']))، {{ $at['sub'] }}@endif</a>@if($link->lost) <span class="text-red-600">(تکۀ متن دیگر پیدا نمی‌شود)</span>@endif</p>
            @endif
            <div class="flex flex-wrap items-center gap-2">
                <blockquote class="border-s-2 border-gold ps-2 font-lotus leading-6 text-ink">«{{ \Illuminate\Support\Str::limit($link->quote, 300) }}»</blockquote>
                <span class="text-muted">←</span>
                @if($target)
                    <span><span class="text-muted">{{ $target['type'] }}:</span> <a href="{{ $target['url'] }}" class="font-bold text-ink hover:text-cinnabar" target="_blank">{{ $target['label'] }}</a>
                        @if($target['sub'])<span class="text-[11px] text-muted">{{ $target['sub'] }}</span>@endif</span>
                @else
                    <span class="text-red-600">رکورد دیگر نیست</span>
                @endif
            </div>
            @if($link->review_note)<p class="text-xs text-muted">یادداشت داور: {{ $link->review_note }}</p>@endif
            <form method="POST" action="{{ route('admin.text-links.review', $link) }}" class="flex flex-wrap items-center gap-2 pt-2 border-t border-line">@csrf
                <input name="review_note" maxlength="500" placeholder="یادداشت برای پیونددهنده (اختیاری)" class="flex-1 min-w-[14rem] border border-line px-2 py-1 text-xs">
                @if($status !== 'published' && $target)<button name="decision" value="publish" class="px-3 py-1.5 bg-cinnabar text-white text-xs font-bold">انتشار</button>@endif
                @if($status !== 'rejected')<button name="decision" value="reject" class="px-3 py-1.5 border border-line text-xs">{{ $status === 'published' ? 'برداشتن از نمایش' : 'رد' }}</button>@endif
            </form>
        </article>
    @empty
        <p class="bg-surface border border-line p-8 text-center text-muted">پیوندی در این فهرست نیست.</p>
    @endforelse
    {{ $links->links() }}
</div>
@endsection
