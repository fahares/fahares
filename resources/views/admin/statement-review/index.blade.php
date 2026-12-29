@extends('layouts.admin')
@use('App\Support\Fa')
@use('App\Statements\ReviewList')
@use('App\Models\Judgement')

{{-- «بازبینی کاتبان» (step 14.853): what the statements of the scribe leave for a reviewer --}}
@php
    $url = fn (array $change) => route('admin.statement-review.index', array_filter(array_merge(['reason' => $reason, 'view' => $closed ? 'closed' : null], $change)));
    $statusLabels = ['candidate' => 'داوری‌نشده', 'accepted' => 'پذیرفته', 'alternative' => 'قول دیگر', 'rejected' => 'ردشده'];
    $methodLabels = ['record' => 'رکورد', 'rule' => 'خوانده از فهرست', 'manual' => 'بازبین یا کاربر', 'merged_record' => 'رکورد ادغام‌شده'];
    $whyLabels = [Judgement::WHY_NEW_SUPPORT => 'منبع تازه‌ای همین را می‌گوید', Judgement::WHY_SPLIT => 'گواهی‌هایش از هم جدا شده‌اند', Judgement::WHY_CONFLICT => 'دو داوری ناسازگار بر آن است',
        Judgement::WHY_WITHDRAWN => 'عبارت منبع اصلاح شده و گفتۀ پیشین پس گرفته شده است'];
    $verdicts = [Judgement::ACCEPT => 'پذیرش', Judgement::ALTERNATIVE => 'قول دیگر', Judgement::REJECT => 'رد'];
@endphp

@section('title', 'بازبینی کاتبان')
@section('page_title', 'بازبینی کاتبان: آنچه منابع دربارۀ کاتب می‌گویند')

@section('content')
<div class="space-y-5 max-w-5xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        هر مورد نسخه‌ای است که گفته‌های منابع دربارۀ کاتبش داور می‌خواهد. زیر هر نسخه همۀ گفته‌ها آمده است، هر کدام با منبعش.
        گفتۀ درست را بپذیرید، گفته‌ای را که باید کنارش بماند «قول دیگر» کنید و گفتۀ نادرست را رد کنید؛ اگر چیزی برای داوری نیست، مورد را ببندید.
        @if($stage !== \App\Statements\PropertyDefinition::STAGE_LIVE)
            <b class="text-ink">داوری این صفحه فعلاً فقط در مدل گزاره‌ها ثبت می‌شود و صفحۀ نسخه تا چرخش تغییری نمی‌کند.</b>
        @endif
        @if($lastSweep) <span class="whitespace-nowrap">آخرین اجرا: {{ Fa::digits(\App\Support\Jalali::format($lastSweep)) }}</span> @endif
    </p>

    <div class="flex flex-wrap items-start gap-x-6">
        <x-admin.tabs :options="[
            ['label' => 'باز', 'count' => (int) ($totals[0] ?? 0), 'active' => ! $closed, 'url' => $url(['view' => null, 'reason' => null])],
            ['label' => 'بسته', 'count' => (int) ($totals[1] ?? 0), 'active' => $closed, 'url' => $url(['view' => 'closed', 'reason' => null])],
        ]" />
    </div>
    @php
        $tabs = [];
        foreach (ReviewList::REASONS as $key => $one) {
            if ($counts->get($key) || $key === $reason) {
                $tabs[] = ['label' => $one['label'], 'count' => (int) $counts->get($key), 'active' => $key === $reason, 'url' => $url(['reason' => $key])];
            }
        }
    @endphp
    <x-admin.tabs :options="$tabs" />
    <p class="text-muted leading-7 max-w-3xl">{{ ReviewList::REASONS[$reason]['hint'] }}</p>

    @forelse($items as $item)
        @php $card = $cards[$item->entity_id] ?? null; $copy = $card['copy'] ?? null; @endphp
        <article id="statement-review-{{ $item->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-3 scroll-mt-20" data-review-item="{{ $item->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                @if($copy)
                    <h3 class="font-bold text-ink">
                        <a href="{{ route('manuscripts.permalink', $copy->id) }}" target="_blank" class="hover:text-cinnabar">{{ $card['work']->primary_title ?? 'نسخه' }}</a>
                    </h3>
                    <span class="text-xs text-muted tabular-nums">نسخۀ #{{ Fa::digits((string) $copy->id) }}</span>
                @else
                    <h3 class="font-bold text-muted">رکورد این نسخه دیگر وجود ندارد.</h3>
                @endif
            </div>
            @if($copy)
                <div class="text-muted leading-6">
                    {{ Fa::digits(implode('، ', array_filter([$card['work']->author_name ?? null, $copy->city, $copy->library, $copy->shelfmark ? 'ش ' . $copy->shelfmark : null, $copy->copy_date_raw ? 'کتابت: ' . $copy->copy_date_raw : null]))) }}
                </div>
                <div class="text-xs px-3 py-2 leading-6 bg-paper border border-s-4 border-gold">
                    <b>اکنون در رکورد:</b>
                    {{ $card['now'] ?: ($copy->is_bika ? 'بی‌کا' : 'کاتبی ثبت نشده') }}@if($card['now'] && $copy->is_bika) · بی‌کا@endif @if($copy->has_other_scribes) · نشان «و دیگران» روشن@endif
                    @if($item->why)<span class="text-muted"> · {{ Fa::digits($whyLabels[$item->why] ?? $item->why) }}</span>@endif
                </div>
            @endif

            <div class="space-y-2">
                @foreach($card['statements'] ?? [] as $statement)
                    <div class="border border-line p-3 space-y-2 {{ $statement['in_effect'] ? 'bg-paper' : '' }}" data-statement="{{ $statement['id'] }}">
                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <b class="text-ink">{{ $statement['value'] }}</b>
                            @if($statement['person'])
                                <a href="{{ route('people.permalink', $statement['person']->person) }}" target="_blank" class="text-xs text-muted hover:text-cinnabar">شخص: {{ $statement['person']->name }}</a>
                            @endif
                            <span class="text-xs px-1.5 py-0.5 border border-line">{{ $statusLabels[$statement['status']] ?? $statement['status'] }}</span>
                            @if($statement['in_effect'])<span class="text-xs text-emerald-700">در اثر</span>@endif
                            @if($statement['waiting'])<span class="text-xs text-cinnabar">داوری پیشین نیازمند بازبینی: {{ $whyLabels[$statement['waiting']] ?? $statement['waiting'] }}</span>@endif
                        </div>
                        <ul class="text-xs text-muted leading-6 list-disc ps-5">
                            @forelse($statement['said'] as $saying)
                                <li>
                                    <span class="text-ink">{{ $saying->short_name ?: ($saying->title ?: ($methodLabels[$saying->method] ?? $saying->method)) }}</span>
                                    · {{ $methodLabels[$saying->method] ?? $saying->method }}
                                    @if($saying->raw_text) · عبارت: «{{ Fa::digits(\Illuminate\Support\Str::limit($saying->raw_text, 160)) }}»@endif
                                    @if($saying->hedge_raw) · با تردید («{{ $saying->hedge_raw }}»)@endif
                                </li>
                            @empty
                                <li>گواهیِ ایستاده‌ای پشت این گفته نیست.</li>
                            @endforelse
                        </ul>
                        @if(! $closed && $statement['said'])
                            <form method="POST" action="{{ route('admin.statement-review.judge', $item->id) }}" class="flex flex-wrap items-center gap-2">@csrf
                                <input type="hidden" name="statement" value="{{ $statement['id'] }}">
                                <input type="text" name="reason" maxlength="500" placeholder="دلیل (اختیاری)" class="flex-1 min-w-40 px-2 py-1.5 border border-line bg-paper text-xs">
                                @foreach($verdicts as $verdict => $label)
                                    <button name="verdict" value="{{ $verdict }}" class="px-3 py-1.5 border border-line text-xs {{ $verdict === Judgement::ACCEPT ? 'text-ink font-bold' : '' }}">{{ $label }}</button>
                                @endforeach
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>

            @if($item->closed_at)
                <div class="flex flex-wrap items-center gap-3 text-xs text-muted">
                    <span>بسته شد · {{ $closers[$item->closed_by] ?? '—' }} · {{ Fa::digits(\App\Support\Jalali::format(\Illuminate\Support\Carbon::parse($item->closed_at))) }}@if($item->close_note) · «{{ $item->close_note }}»@endif</span>
                    <form method="POST" action="{{ route('admin.statement-review.reopen', $item->id) }}">@csrf
                        <button class="px-3 py-1.5 border border-line text-xs text-ink">بازگرداندن به فهرست</button>
                    </form>
                </div>
            @else
                <form method="POST" action="{{ route('admin.statement-review.close', $item->id) }}" class="flex flex-wrap items-center gap-2">@csrf
                    <input type="text" name="note" maxlength="500" placeholder="چرا داوری نمی‌خواهد؟ (اختیاری)" class="flex-1 min-w-48 px-2 py-1.5 border border-line bg-paper text-xs">
                    <button class="px-3 py-1.5 border border-line text-xs">بستن بی داوری</button>
                </form>
            @endif
        </article>
    @empty
        <p class="text-muted">موردی نیست.</p>
    @endforelse

    {{ $items->links('admin.partials.pagination') }}
</div>
@endsection
