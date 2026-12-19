@extends('layouts.admin')

@section('title', 'یادداشت‌های عمومی')
@section('page_title', 'یادداشت‌های عمومی روی متن منابع')

@section('content')
{{-- Readers' public notes on the sources' text (step 14.582, backlog item 118): the waiting ones, oldest first. --}}
<div class="space-y-5 max-w-4xl text-[13px]">
    <p class="text-muted leading-7 max-w-3xl">
        پژوهشگران روی تکه‌ای از متن صفحه‌ها و مدخل‌های منابع یادداشت می‌نویسند و می‌توانند آن را عمومی کنند. یادداشت کسی که دسترسی «انتشار یادداشت بی‌داوری» ندارد، پیش از نمایش در این‌جا داوری می‌شود. نویسنده از نتیجه آگاه می‌شود و یادداشت دیگر از نظر داور را در میز کارش می‌بیند. یادداشت منتشرشده‌ای که ویرایش شود، دوباره به این صف می‌آید.
    </p>
    <x-admin.tabs :options="[
        ['label' => 'در انتظار', 'count' => $counts['pending'] ?? 0, 'active' => $status === 'pending', 'url' => route('admin.notes.index')],
        ['label' => 'منتشرشده', 'count' => $counts['published'] ?? 0, 'active' => $status === 'published', 'url' => route('admin.notes.index', ['status' => 'published'])],
        ['label' => 'ردشده', 'count' => $counts['rejected'] ?? 0, 'active' => $status === 'rejected', 'url' => route('admin.notes.index', ['status' => 'rejected'])],
        ['label' => 'نیازمند نگاه داور', 'count' => $unsureCount, 'active' => $unsure, 'url' => route('admin.notes.index', ['status' => 'published', 'triage' => 'unsure'])],
    ]" />
    @if($unsure)
        <p class="text-muted leading-7 max-w-3xl">یادداشت‌های منتشرشده‌ای که مدل زبانی نتوانست بگوید اصلاحی در داده می‌خواهند یا نه، یا خواندنشان شکست خورد. پس از رسیدگی، «کنار گذاشتن» آن را از این فهرست برمی‌دارد.</p>
    @endif

    @forelse($notes as $note)
        @php $link = $note->links->firstWhere(fn ($l) => $l->quote); @endphp
        <article id="note-{{ $note->id }}" class="bg-surface border border-line p-4 space-y-2" data-review-note="{{ $note->id }}">
            <p class="text-[11px] text-muted">
                <b class="text-ink">{{ $note->user?->name }}</b> با نام «{{ $note->publicName() }}»@if($note->held_credit_name) (نام تا تأیید ایمیل نگه داشته شده)@endif
                · {{ \App\Support\Jalali::format($note->updated_at, 'long_time') }}
                @if($note->reviewer) · داور: {{ $note->reviewer->name }}@endif
            </p>
            @if($link)
                <p class="text-xs">روی <a href="{{ ($link->row['url'] ?? '#') . '#note-' . $note->id }}" class="text-cinnabar hover:underline" target="_blank">{{ $link->title }}@if(! empty($link->row['sub']))، {{ $link->row['sub'] }}@endif</a>@if($link->lost) <span class="text-red-600">(تکۀ متن دیگر پیدا نمی‌شود)</span>@endif</p>
                <blockquote class="border-s-2 border-gold ps-2 text-xs font-lotus leading-6 text-muted">«{{ \Illuminate\Support\Str::limit($link->quote, 400) }}»</blockquote>
            @endif
            @if($note->title)<h2 class="font-bold text-ink">{{ $note->title }}</h2>@endif
            <div class="text-sm text-ink leading-loose break-words">{!! $note->html() !!}</div>
            @if($note->review_note)<p class="text-xs text-muted">یادداشت داور: {{ $note->review_note }}</p>@endif
            <form method="POST" action="{{ route('admin.notes.review', $note) }}" class="flex flex-wrap items-center gap-2 pt-2 border-t border-line">@csrf
                <input name="review_note" maxlength="500" placeholder="یادداشت برای نویسنده (اختیاری)" class="flex-1 min-w-[14rem] border border-line px-2 py-1 text-xs">
                @if($status !== 'published')<button name="decision" value="publish" class="px-3 py-1.5 bg-cinnabar text-white text-xs font-bold">انتشار</button>@endif
                @if($status !== 'rejected')<button name="decision" value="reject" class="px-3 py-1.5 border border-line text-xs">{{ $status === 'published' ? 'برداشتن از نمایش' : 'رد' }}</button>@endif
            </form>
            {{-- the language model's reading of the note (step 14.760) --}}
            @if($note->triage && $note->public_status === 'published')
                @php $tr = $note->triage_result ?? []; @endphp
                <div class="text-xs bg-paper border border-line p-2 space-y-1" data-note-triage="{{ $note->triage }}">
                    <p><b>بررسی مدل زبانی:</b>
                        {{ ['pending' => 'در انتظار خواندن', 'none' => 'اصلاحی در داده نمی‌خواهد', 'suggested' => 'پیشنهاد ساخته شد', 'unsure' => 'روشن نیست؛ داور ببیند', 'failed' => 'خواندن شکست خورد', 'dismissed' => 'کنار گذاشته شد'][$note->triage] ?? $note->triage }}
                        @if($note->triaged_at) · {{ \App\Support\Jalali::format($note->triaged_at, 'long_time') }}@endif
                    </p>
                    @if(! empty($tr['summary']))<p class="leading-6">{{ $tr['summary'] }}</p>@endif
                    @if(! empty($tr['error']))<p class="text-red-600" dir="ltr">{{ $tr['error'] }}</p>@endif
                    @if(in_array($note->triage, ['unsure', 'suggested'], true))
                        @foreach($tr['proposals'] ?? [] as $i => $p)
                            @php $rel = ($p['kind'] ?? 'field') !== 'field'; @endphp
                            @if($note->triage === 'unsure' || $rel)
                                <p class="text-muted" data-triage-proposal="{{ $p['kind'] ?? 'field' }}">{{ $note->triage === 'unsure' ? 'پیشنهاد نامطمئن' : 'پیشنهاد' }}: {{ $p['record'] ?? '' }} ·
                                    @if(($p['kind'] ?? 'field') === 'move_to_work') از اثر دیگر: «{{ $p['target_title'] ?? '' }}»@if(! empty($p['target_author'])) از {{ $p['target_author'] }}@endif
                                    @elseif(($p['kind'] ?? '') === 'duplicate') همان نسخۀ {{ $p['target_place'] ?? '' }} {{ $p['target_shelfmark'] ?? '' }}
                                    @else {{ $p['field'] ?? '' }} → «{{ $p['value'] ?? '' }}»@endif
                                    @if(! empty($p['target_ref'])) ({{ $p['target_ref'] }})@endif — {{ $p['reason'] ?? '' }}</p>
                                {{-- the records the target could be, when it was not one (step 14.764): the reviewer picks --}}
                                @if(! empty($tr['targets'][$i]))
                                    <ul class="ps-4 list-disc" data-triage-targets>
                                        @foreach($tr['targets'][$i] as $t)
                                            <li><a href="{{ $t['url'] ?? '#' }}" class="text-cinnabar hover:underline" target="_blank">{{ $t['label'] ?? $t['id'] }}</a>@if(! empty($t['sub'])) <span class="text-muted">· {{ $t['sub'] }}</span>@endif</li>
                                        @endforeach
                                    </ul>
                                @endif
                            @endif
                        @endforeach
                    @endif
                    @foreach($tr['refused'] ?? [] as $r)<p class="text-muted">ساخته نشد: {{ $r }}</p>@endforeach
                    <form method="POST" action="{{ route('admin.notes.triage', $note) }}" class="flex gap-2 pt-1">@csrf
                        <button name="action" value="again" class="px-2 py-1 border border-line">خواندن دوباره</button>
                        @if($note->triage !== 'dismissed')<button name="action" value="dismiss" class="px-2 py-1 border border-line">کنار گذاشتن</button>@endif
                    </form>
                </div>
            @endif
            {{-- a suggestion on a record, from the note (step 14.589), by hand or by the language model (step 14.760) --}}
            @can('suggestions.review')
                @foreach($made[$note->id] ?? [] as $s)
                    <p class="text-xs">از این یادداشت <a href="{{ route('admin.suggestions.show', $s->id) }}" class="text-cinnabar hover:underline">پیشنهاد {{ \App\Support\Fa::digits($s->id) }}</a>@if(isset($s->payload['triage'])) (پیش‌نویس مدل زبانی، {{ $s->field_name }}، {{ $s->status }})@endif ساخته شده است.</p>
                @endforeach
                <details class="text-xs" data-note-suggest>
                    <summary class="cursor-pointer text-muted hover:text-cinnabar">ساختن پیشنهاد «مشاهده و نکتۀ پژوهشی» از روی این یادداشت</summary>
                    <form method="POST" action="{{ route('admin.notes.suggest', $note) }}" class="flex flex-wrap items-center gap-2 mt-2">@csrf
                        <select name="type" class="border border-line px-2 py-1">
                            <option value="source">منبع همین صفحه</option>
                            <option value="manuscript">نسخه</option>
                            <option value="work">اثر</option>
                            <option value="person">شخص</option>
                        </select>
                        <input name="ref" required maxlength="500" placeholder="پیوند یا شناسۀ رکورد" dir="ltr"
                               value="{{ $link?->linkable?->source?->code ?? '' }}"
                               class="flex-1 min-w-[14rem] border border-line px-2 py-1">
                        <button class="px-3 py-1.5 border border-line">ساختن پیشنهاد</button>
                    </form>
                    <p class="mt-1 text-muted">پیشنهاد به نام نویسندۀ یادداشت، با همان نامی که یادداشت با آن عمومی است، ساخته می‌شود و مانند هر پیشنهاد دیگری داوری می‌شود.</p>
                </details>
            @endcan
            @error('ref')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
        </article>
    @empty
        <p class="bg-surface border border-line p-8 text-center text-muted">یادداشتی در این فهرست نیست.</p>
    @endforelse
    {{ $notes->links() }}
</div>
@endsection
