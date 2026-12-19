@extends('layouts.admin')
@use('App\Support\Fa')
@use('App\Support\FankhaOcrFix')

@section('title', 'خطاهای OCR فنخا')
@section('page_title', 'خطاهای OCR فنخا: سنجش با تصویر برگه')

@section('content')
@php
    $base = array_filter(['kind' => $kind === 'word' ? null : $kind, 'list' => $list]);
    $tab = fn (string $v, string $label, int $n) => ['label' => $label, 'count' => $n, 'active' => $view === $v, 'url' => route('admin.fankha-ocr.index', $base + ($v === 'open' ? [] : ['view' => $v]))];
    $kindTab = fn (string $k) => ['label' => \App\Http\Controllers\Admin\FankhaOcrReviewController::KINDS[$k], 'count' => (int) ($kindCounts['fankha_' . $k] ?? 0), 'active' => $kind === $k, 'url' => route('admin.fankha-ocr.index', $k === 'word' ? [] : ['kind' => $k])];
    $image = fn (int $vol, int $page) => asset('storage/catalogs/fankha/v' . str_pad($vol, 2, '0', STR_PAD_LEFT) . '/p' . str_pad($page, 4, '0', STR_PAD_LEFT) . '.webp');
    $pageText = fn (int $vol, int $page) => route('source-pages.show', ['fankha', $vol, $page]);
    // the text around one place of the word, the word marked
    $snippet = function (string $value, int $at, string $word) {
        $before = mb_strcut($value, max(0, $at - 160), min($at, 160));
        $after = mb_strcut($value, $at + strlen($word), 160);

        return e(($at > 160 ? '… ' : '') . preg_replace('/\s+/u', ' ', $before)) . '<mark class="bg-gold/30 text-ink px-0.5">' . e($word) . '</mark>' . e(preg_replace('/\s+/u', ' ', $after) . (strlen($value) > $at + strlen($word) + 160 ? ' …' : ''));
    };
    $entryPage = fn ($record) => $record?->fankhaEntry && $record->fankhaEntry->volume_number && $record->fankhaEntry->page_start ? [(int) $record->fankhaEntry->volume_number, (int) $record->fankhaEntry->page_start] : null;
@endphp
<div class="space-y-5 max-w-6xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        متن فنخا در گام‌های ۱۴.۴۴۹ تا ۱۴.۴۵۲ با لایۀ متنی PDF چاپ سنجیده شد. آنچه ماشین نتوانست داوری کند اینجاست: هر مورد را با تصویر برگه بسنجید. «خوانش چاپ» یا خوانشی که می‌نویسید در همۀ جاهای سایت که آن واژه را دارند نوشته می‌شود (متن صفحه، مدخل، و فیلدهای اثر و نسخه)، در لاگ ممیزی می‌ماند و بازگرداندنی است. «متن درست است» متن کنونی را نگه می‌دارد. تصمیم‌ها برای پیکره هم نگه داشته می‌شود.
    </p>

    <x-admin.tabs :options="[$kindTab('word'), $kindTab('name'), $kindTab('shelfmark')]" />
    <x-admin.tabs :options="[
        $tab('open', 'در انتظار', (int) ($counts['open'] ?? 0)),
        $tab('deferred', 'بعداً', (int) ($counts['deferred'] ?? 0)),
        $tab('done', 'تصمیم‌گرفته', (int) (($counts['fixed'] ?? 0) + ($counts['kept'] ?? 0) + ($counts['gone'] ?? 0))),
    ]" />
    @if($kind === 'word')
        <div class="flex flex-wrap gap-3 text-xs">
            @foreach([null => 'همه', 'unsure' => 'واژه‌های نامطمئن متن', 'heading' => 'واژه‌های سرعنوان'] as $l => $label)
                <a href="{{ route('admin.fankha-ocr.index', array_filter(['view' => $view === 'open' ? null : $view, 'list' => $l])) }}" class="{{ $list === $l ? 'font-bold text-ink' : 'text-muted hover:text-ink' }}">{{ $label }}</a>
            @endforeach
        </div>
    @endif

    @if($errors->any())
        <x-admin.notice tone="error">{{ $errors->first() }}</x-admin.notice>
    @endif

    @forelse($reviews as $review)
        @php $s = $review->suggestion; @endphp
        <article id="ocr-review-{{ $review->id }}" class="bg-surface border border-line p-4 sm:p-5 space-y-3 scroll-mt-20">
            @if($kind === 'word')
                @php $pl = (array) ($s['places'] ?? []); $first = $pl[0] ?? null; @endphp
                <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                    <span>متن: <b class="text-base">{{ $s['text'] }}</b></span>
                    <span>چاپ (PDF): <b class="text-base text-cinnabar">{{ $s['print'] }}</b></span>
                    <span class="text-muted">{{ $s['list'] === 'heading' ? 'سرعنوان' : 'نامطمئن' }} · {{ $review->reason }}</span>
                    @if(count($pl) > 1)<span class="text-xs font-bold">{{ Fa::digits((string) count($pl)) }} جا</span>@endif
                </div>
                <div class="grid gap-4 lg:grid-cols-2">
                    <div class="space-y-2">
                        @foreach(array_slice($pl, 0, 2) as $p)
                            <figure class="border border-line bg-paper">
                                <a href="{{ $image($p['vol'], $p['page']) }}" target="_blank"><img src="{{ $image($p['vol'], $p['page']) }}" loading="lazy" alt="فنخا ج {{ $p['vol'] }} ص {{ $p['page'] }}" class="w-full"></a>
                                <figcaption class="px-2 py-1 text-xs flex gap-3">ج {{ Fa::digits((string) $p['vol']) }}، ص {{ Fa::digits((string) $p['page']) }}
                                    <a href="{{ $pageText($p['vol'], $p['page']) }}" target="_blank" class="text-cinnabar hover:underline">متن صفحه ↗</a></figcaption>
                            </figure>
                        @endforeach
                        @if(count($pl) > 2)
                            <div class="text-xs leading-6">برگه‌های دیگر:
                                @foreach(array_slice($pl, 2) as $p)<a href="{{ $image($p['vol'], $p['page']) }}" target="_blank" class="text-cinnabar hover:underline">{{ Fa::digits($p['vol'] . ':' . $p['page']) }}</a>{{ $loop->last ? '' : '، ' }}@endforeach
                            </div>
                        @endif
                    </div>
                    <div class="space-y-2 min-w-0">
                        @if($first && ! isset($first['line']))
                            <div class="px-3 py-2 bg-paper border border-s-4 border-gold leading-7">متن پیکره: {{ $first['left'] }}<mark class="bg-gold/30 text-ink px-0.5">{{ $s['text'] }}</mark>{{ $first['right'] }}</div>
                        @endif
                        @foreach(array_slice(array_filter($pl, fn ($p) => isset($p['line'])), 0, 4) as $p)
                            <div class="px-3 py-2 bg-paper border border-s-4 border-gold leading-7">{{ $p['line'] }}</div>
                        @endforeach
                        @if($review->isOpen())
                            @php $found = $places[$review->id] ?? []; @endphp
                            <div class="text-xs text-muted">جاهای این واژه در سایت ({{ Fa::digits((string) count($found)) }} فیلد):</div>
                            @forelse(array_slice($found, 0, 12) as $f)
                                <div class="text-xs leading-6 border-b border-line pb-1">
                                    <a href="{{ $f['url'] }}" target="_blank" class="font-semibold {{ isset($f['why']) ? 'text-muted' : 'text-ink' }} hover:text-cinnabar">{{ $f['label'] }}{{ $f['kind'] === 'page' ? '' : ' #' . Fa::digits((string) $f['id']) }}</a>
                                    @if(isset($f['why']))<span class="text-cinnabar">({{ $f['why'] }}؛ نوشته نمی‌شود)</span>@endif:
                                    {!! $snippet($f['value'], $f['hits'][0], $s['text']) !!}
                                </div>
                            @empty
                                <div class="text-xs text-muted">در سایت پیدا نشد؛ تصمیم تنها برای پیکره ثبت می‌شود.</div>
                            @endforelse
                            @if(count($found) > 12)<div class="text-xs text-muted">و {{ Fa::digits((string) (count($found) - 12)) }} فیلد دیگر</div>@endif
                        @endif
                    </div>
                </div>
            @elseif($kind === 'name')
                @php $record = $extra[$review->id]['record'] ?? null; $person = $extra[$review->id]['person'] ?? null; $ep = $entryPage($record); $column = $s['record'] === 'copy' ? 'scribe_name' : 'author_name'; @endphp
                <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                    <span>متن: <b class="text-base">{{ $s['old'] }}</b></span>
                    <span>چاپ (PDF): <b class="text-base text-cinnabar">{{ $s['new'] }}</b></span>
                    <span class="text-muted">{{ $s['record'] === 'copy' ? 'کاتب نسخه' : 'مؤلف اثر' }} · {{ $review->reason }}@if($s['note']) · {{ $s['note'] }}@endif</span>
                </div>
                <div class="grid gap-4 lg:grid-cols-2">
                    <div>
                        @if($ep)
                            <figure class="border border-line bg-paper">
                                <a href="{{ $image(...$ep) }}" target="_blank"><img src="{{ $image(...$ep) }}" loading="lazy" alt="" class="w-full"></a>
                                <figcaption class="px-2 py-1 text-xs flex gap-3">ج {{ Fa::digits((string) $ep[0]) }}، ص {{ Fa::digits((string) $ep[1]) }} <a href="{{ $pageText(...$ep) }}" target="_blank" class="text-cinnabar hover:underline">متن صفحه ↗</a></figcaption>
                            </figure>
                        @endif
                    </div>
                    <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[7rem_1fr] content-start">
                        <dt class="text-muted">رکورد</dt>
                        <dd>@if($record)<a href="{{ route($s['record'] === 'copy' ? 'manuscripts.permalink' : 'works.permalink', $record->id) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $s['record'] === 'copy' ? 'نسخۀ' : 'اثر' }} #{{ Fa::digits((string) $record->id) }}</a>@else<span class="text-muted">دیگر وجود ندارد</span>@endif</dd>
                        <dt class="text-muted">نام در رکورد</dt>
                        <dd><b>{{ $record?->$column ?? '—' }}</b></dd>
                        <dt class="text-muted">شخص</dt>
                        <dd>@if($person)<a href="{{ route('people.permalink', $person->id) }}" target="_blank" class="text-ink hover:text-cinnabar">{{ $person->name }}</a> <span class="text-muted">#{{ Fa::digits((string) $person->id) }}</span>@else — @endif</dd>
                    </dl>
                </div>
            @else
                @php $m = $review->manuscript; $other = $extra[$review->id]['other'] ?? null; $holder = $extra[$review->id]['holder'] ?? null; @endphp
                <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                    <span>شمارۀ نسخه در سایت: <b class="text-base" dir="ltr">{{ \App\Support\ShownShelfmark::text($m?->shelfmark ?? $s['shelfmark'], $m?->library, $m?->city) }}</b></span>
                    <span>چاپ (PDF): <b class="text-base text-cinnabar" dir="ltr">{{ $s['printed'] }}</b></span>
                    <span class="text-muted">{{ $s['city'] }}، {{ $s['library'] }}</span>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    @foreach([['این نسخه', $m], ['نسخه‌ای که شمارۀ چاپی را دارد', $other]] as [$label, $copy])
                        @php $ep = $entryPage($copy); @endphp
                        <div class="space-y-1 min-w-0">
                            <div class="text-xs text-muted">{{ $label }}</div>
                            @if($copy)
                                <div><a href="{{ route('manuscripts.permalink', $copy->id) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $copy->work?->primary_title ?? 'نسخۀ #' . $copy->id }}</a>
                                    <span class="text-muted">#{{ Fa::digits((string) $copy->id) }} · ش <span dir="ltr">{{ \App\Support\ShownShelfmark::text($copy->shelfmark, $copy->library, $copy->city) }}</span></span></div>
                                @if($ep)
                                    <figure class="border border-line bg-paper">
                                        <a href="{{ $image(...$ep) }}" target="_blank"><img src="{{ $image(...$ep) }}" loading="lazy" alt="" class="w-full"></a>
                                        <figcaption class="px-2 py-1 text-xs flex gap-3">ج {{ Fa::digits((string) $ep[0]) }}، ص {{ Fa::digits((string) $ep[1]) }} <a href="{{ $pageText(...$ep) }}" target="_blank" class="text-cinnabar hover:underline">متن صفحه ↗</a></figcaption>
                                    </figure>
                                @endif
                            @else
                                <div class="text-muted">—</div>
                            @endif
                        </div>
                    @endforeach
                </div>
                @if($review->isOpen() && $holder && $holder->id !== $other?->id)
                    <div class="text-xs text-cinnabar">شمارۀ چاپی اکنون از آنِ نسخۀ #{{ Fa::digits((string) $holder->id) }} است.</div>
                @elseif($review->isOpen() && ! $holder)
                    <div class="text-xs text-emerald-700 dark:text-emerald-300">شمارۀ چاپی اکنون آزاد است و نوشتنی است.</div>
                @endif
            @endif

            @if($review->isOpen())
                @php $printed = $kind === 'word' ? $s['print'] : ($kind === 'name' ? $s['new'] : $s['printed']); @endphp
                <div class="flex flex-wrap items-end gap-2 pt-1">
                    <form method="POST" action="{{ route('admin.fankha-ocr.fix', $review) }}" class="flex flex-wrap items-center gap-2">@csrf
                        <input type="hidden" name="reading" value="print">
                        @if($kind === 'name')
                            <label class="text-xs flex items-center gap-1"><input type="checkbox" name="person" value="1"> نام شخص هم</label>
                        @endif
                        <button class="px-3 py-1.5 bg-ink text-paper text-xs font-bold">خوانش چاپ: «{{ $printed }}»</button>
                    </form>
                    <form method="POST" action="{{ route('admin.fankha-ocr.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="kept">
                        <button class="px-3 py-1.5 border border-line text-xs">متن درست است</button>
                    </form>
                    <form method="POST" action="{{ route('admin.fankha-ocr.fix', $review) }}" class="flex flex-wrap items-center gap-2">@csrf
                        <input type="hidden" name="reading" value="typed">
                        @if($kind === 'name')<input type="hidden" name="person" value="0">@endif
                        <input type="text" name="typed" placeholder="خوانش درست" class="admin-field w-40" @if($kind === 'shelfmark') dir="ltr" @endif>
                        <button class="px-3 py-1.5 border border-line text-xs">نوشتن</button>
                    </form>
                    <form method="POST" action="{{ route('admin.fankha-ocr.status', $review) }}">@csrf
                        <input type="hidden" name="status" value="{{ $review->status === 'deferred' ? 'open' : 'deferred' }}">
                        <button class="px-3 py-1.5 border border-line text-xs">{{ $review->status === 'deferred' ? 'بازگشت به صف' : 'بعداً' }}</button>
                    </form>
                </div>
            @else
                <div class="text-xs text-muted">
                    {{ \App\Models\ManuscriptReview::STATUSES[$review->status] ?? $review->status }} @if($review->decider) · {{ $review->decider->name }} @endif
                    @if($review->status === 'fixed') · «{{ $review->decision['reading'] ?? '' }}»، در {{ Fa::digits((string) count($review->decision['written'] ?? [])) }} فیلد نوشته شد @endif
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
