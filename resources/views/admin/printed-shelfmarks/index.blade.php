@extends('layouts.admin')
@use('App\Support\Fa')
@use('App\Support\PrintedShelfmarkFix')

@section('title', 'شمارۀ نسخه از روی فهرست چاپی')
@section('page_title', 'شمارۀ نسخه از روی فهرست چاپی')

@section('content')
@php
    $tab = fn (string $v, string $label, int $n) => ['label' => $label, 'count' => $n, 'active' => $view === $v, 'url' => route('admin.printed-shelfmarks.index', array_filter(['view' => $v === 'open' ? null : $v, 'level' => $level]))];
    $page = fn (array $s, int $vol, int $p) => route('source-pages.show', [$s['source'], $vol, $p]);
    $clip = fn (?string $t, int $n = 260) => mb_strlen((string) $t) > $n ? mb_substr((string) $t, 0, $n) . ' …' : (string) $t;
@endphp
<div class="space-y-5 max-w-6xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        فهرست چاپیِ صفحه‌ای که فنخا به آن ارجاع داده، شمارۀ این نسخه‌ها را جور دیگری آورده است (گام ۱۴.۵۴۶، مورد ۶۴). هر مدخل پیشنهادی را با برگۀ چاپی بسنجید. «شمارۀ چاپ» آن را شمارۀ نسخه می‌کند و متن مدخل فهرست را از همان برگه دوباره برمی‌دارد. شمارۀ فنخا به‌صورت «شمارۀ دیگر (در فنخا)» روی نسخه می‌ماند. هر نوشتن در لاگ ممیزی است و بازگرداندنی است. گاهی خطا از خود چاپ است: آنگاه «شمارۀ فنخا درست است».
    </p>

    <x-admin.tabs :options="[
        $tab('open', 'در انتظار', (int) ($counts['open'] ?? 0)),
        $tab('deferred', 'بعداً', (int) ($counts['deferred'] ?? 0)),
        $tab('done', 'تصمیم‌گرفته', (int) (($counts['fixed'] ?? 0) + ($counts['kept'] ?? 0) + ($counts['gone'] ?? 0))),
    ]" />
    <div class="flex flex-wrap gap-3 text-xs">
        <a href="{{ route('admin.printed-shelfmarks.index', array_filter(['view' => $view === 'open' ? null : $view])) }}" class="{{ $level === null ? 'font-bold text-ink' : 'text-muted hover:text-ink' }}">همه</a>
        @foreach(PrintedShelfmarkFix::LEVELS as $l => $label)
            <a href="{{ route('admin.printed-shelfmarks.index', array_filter(['view' => $view === 'open' ? null : $view, 'level' => $l])) }}" class="{{ $level === $l ? 'font-bold text-ink' : 'text-muted hover:text-ink' }}">{{ $label }} ({{ Fa::digits((string) ($levelCounts[$l] ?? 0)) }})</a>
        @endforeach
    </div>

    @if($errors->any())
        <x-admin.notice tone="error">{{ $errors->first() }}</x-admin.notice>
    @endif

    @forelse($reviews as $review)
        @php $s = $review->suggestion; $m = $review->manuscript; $options = (array) ($s['options'] ?? []); @endphp
        <article id="shelfmark-review-{{ $review->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-3 scroll-mt-20">
            <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <span>شمارۀ نسخه (فنخا): <b class="text-base" dir="ltr">{{ \App\Support\ShownShelfmark::text($m?->shelfmark ?? $s['shelfmark'], $m?->library, $m?->city) }}</b></span>
                @if(count($options) === 1)
                    <span>چاپ: <b class="text-base text-cinnabar" dir="ltr">{{ \App\Support\ShownShelfmark::text($options[0]['shelfmark'], $m?->library, $m?->city) }}</b></span>
                @endif
                <span class="text-xs font-bold">{{ PrintedShelfmarkFix::LEVELS[$s['level']] ?? $s['level'] }}</span>
                <span class="text-muted">{{ PrintedShelfmarkFix::GROUPS[$s['group']] ?? $s['group'] }}</span>
            </div>
            <div>
                @if($m)
                    <a href="{{ route('manuscripts.permalink', $m->id) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $m->work?->primary_title ?? $s['title'] }}</a>
                    <span class="text-muted">{{ $m->work?->author_name ?? $s['author'] }} · {{ $m->libraryRecord?->display_name ?? $m->library }} · #{{ Fa::digits((string) $m->id) }}</span>
                @else
                    <span class="text-muted">نسخه دیگر وجود ندارد.</span>
                @endif
                @if($s['cited'] ?? null)
                    · <a href="{{ $page($s, $s['cited']['volume'], $s['cited']['page']) }}" target="_blank" class="text-cinnabar hover:underline">صفحۀ ارجاع (ج {{ Fa::digits((string) $s['cited']['volume']) }}، ص {{ Fa::digits((string) $s['cited']['page']) }}) ↗</a>
                @endif
            </div>

            <div class="grid gap-3 {{ count($options) > 1 ? 'lg:grid-cols-2' : '' }}">
                @foreach($options as $i => $o)
                    @php $holder = $holders[$review->id][$i] ?? null; $p = (int) ($o['shelf_page'] ?: $o['page']); @endphp
                    <div class="border border-line bg-paper p-3 space-y-1.5 min-w-0">
                        <div class="flex flex-wrap items-baseline gap-x-3">
                            <b class="text-base text-cinnabar" dir="ltr">{{ \App\Support\ShownShelfmark::text($o['shelfmark'], $m?->library, $m?->city) }}</b>
                            <a href="{{ $page($s, $o['volume'], $p) }}" target="_blank" class="text-xs text-cinnabar hover:underline">برگۀ چاپی ج {{ Fa::digits((string) $o['volume']) }}، ص {{ Fa::digits((string) $p) }} ↗</a>
                            <span class="text-xs text-muted">عنوان {{ Fa::digits((string) round($o['title_score'] * 100)) }}٪ · مؤلف {{ Fa::digits((string) round($o['author_score'] * 100)) }}٪</span>
                        </div>
                        <div class="font-semibold leading-6">{{ $clip(strtok($o['heading'], "\n"), 200) }}</div>
                        <div class="text-muted leading-6">{{ $clip(str_replace("\n", ' / ', $o['copy_text'])) }}</div>
                        @if($holder)
                            <div class="text-xs text-cinnabar">این شماره اکنون از آنِ نسخۀ <a href="{{ route('manuscripts.permalink', $holder->id) }}" target="_blank" class="underline">#{{ Fa::digits((string) $holder->id) }}</a> است{{ $holder->work_id === $m?->work_id ? '، از همین اثر: شاید یک نسخه دو رکورد دارد' : '' }}.</div>
                        @endif
                        @if($review->isOpen() && ! $holder)
                            <form method="POST" action="{{ route('admin.printed-shelfmarks.fix', $review) }}">@csrf
                                <input type="hidden" name="option" value="{{ $i }}">
                                <button class="px-3 py-1.5 bg-ink text-paper text-xs font-bold">شمارۀ چاپ: «<span dir="ltr">{{ \App\Support\ShownShelfmark::text($o['shelfmark'], $m?->library, $m?->city) }}</span>»</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>

            @if($review->isOpen())
                <div class="flex flex-wrap items-end gap-2 pt-1">
                    <form method="POST" action="{{ route('admin.printed-shelfmarks.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="kept">
                        <button class="px-3 py-1.5 border border-line text-xs">شمارۀ فنخا درست است</button>
                    </form>
                    <form method="POST" action="{{ route('admin.printed-shelfmarks.fix', $review) }}" class="flex flex-wrap items-center gap-2">@csrf
                        <input type="text" name="typed" placeholder="شمارۀ درست" class="admin-field w-40" dir="ltr">
                        <button class="px-3 py-1.5 border border-line text-xs">نوشتن</button>
                    </form>
                    <form method="POST" action="{{ route('admin.printed-shelfmarks.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="{{ $review->status === 'deferred' ? 'open' : 'deferred' }}">
                        <button class="px-3 py-1.5 border border-line text-xs">{{ $review->status === 'deferred' ? 'بازگشت به صف' : 'بعداً' }}</button>
                    </form>
                </div>
            @else
                <div class="text-xs text-muted">
                    {{ \App\Models\ManuscriptReview::STATUSES[$review->status] ?? $review->status }} @if($review->decider) · {{ $review->decider->name }} @endif
                    @if($review->status === 'fixed') · «<span dir="ltr">{{ $review->decision['reading'] ?? '' }}</span>» نوشته شد @endif
                    @if($review->decided_at) · {{ \App\Support\Jalali::ago($review->decided_at) }} @endif
                </div>
            @endif
        </article>
    @empty
        <p class="text-muted">موردی نیست.</p>
    @endforelse

    {{ $reviews->links('admin.partials.pagination') }}
</div>
@endsection
