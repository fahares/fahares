{{-- One record whose copies span more than a lifetime (MixedRecordQueue::card): the copies in date order, the scribe's
     name as each catalogue wrote it. The boxes join the answer form for «برخی از نفر دیگری است»; with no answer of the
     reader's yet, they hold the machine's suggestion (MixedRecordQueue::suggestedSplit, step 14.430). --}}
@use('App\Support\Num')
@use('App\Services\PersonReviewQueue')
@php
    $p = $profile['person'] ?? null;
    $suggested = $suggested ?? [];
    $mine = old('copies', $previous?->payload['manuscript_ids'] ?? null);
    $marked = array_map('intval', (array) ($mine ?? $suggested));
@endphp
<div class="space-y-1">
    <h2 class="font-naskh text-lg sm:text-xl font-bold text-ink leading-relaxed m-0">{{ __('آیا همۀ این نسخه‌ها را یک نفر نوشته است؟') }}</h2>
    <p class="text-xs sm:text-sm text-muted leading-6 m-0">
        @if($profile['span'] ?? null)
            {{ __('این نسخه‌ها به نام یک کاتب ثبت شده‌اند، ولی تاریخ کتابتشان از :from تا :to ق است؛ بیش از عمر یک نفر. شاید دو کاتب هم‌نام در یک رکورد آمده‌اند.', ['from' => Num::digits((string) $profile['span'][0]), 'to' => Num::digits((string) $profile['span'][1])]) }}
        @else
            {{ __('این نسخه‌ها به نام یک کاتب ثبت شده‌اند، ولی تاریخ کتابتشان است؛ بیش از عمر یک نفر. شاید دو کاتب هم‌نام در یک رکورد آمده‌اند.') }}
        @endif
    </p>
</div>

@if($p)
    <p class="m-0">
        <a href="{{ route('people.show', $p) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar">{{ $p->name }}</a>
        <span class="text-xs text-muted">· {{ trans_choice(':count نسخه', $p->manuscripts_count, ['count' => Num::num($p->manuscripts_count)]) }}@if($p->death_year_hijri) · {{ __('درگذشت :year ق', ['year' => Num::digits((string) $p->death_year_hijri)]) }}@endif</span>
    </p>
@endif

@if($suggested && $mine === null)
    <p class="text-xs text-muted leading-6 m-0" x-show="answer === 'split'" x-cloak>
        {{ trans_choice(':count نسخه از پیش علامت خورده است: پیشنهاد ماشین در بزرگ‌ترین فاصلۀ تاریخ‌ها. آن را بسنجید و اگر نادرست است، علامت‌ها را عوض کنید.', count($suggested), ['count' => Num::num(count($suggested))]) }}
    </p>
@endif

<ol class="m-0 p-0 list-none border border-line divide-y divide-line max-h-[28rem] overflow-y-auto text-xs sm:text-sm">
    @foreach($copies as $c)
        <li class="flex items-start gap-2 px-3 py-2">
            <input type="checkbox" form="review-answer" name="copies[]" value="{{ $c->id }}" id="copy-{{ $c->id }}" x-show="answer === 'split'" x-cloak
                   @checked(in_array((int) $c->id, $marked, true)) class="mt-1 rounded border-line-strong text-cinnabar focus:ring-cinnabar">
            <label for="copy-{{ $c->id }}" class="w-20 shrink-0 tabular-nums font-bold text-ink">{{ PersonReviewQueue::copyWhen($c) ?? '—' }}</label>
            <span class="min-w-0">
                <a href="{{ route('manuscripts.permalink', $c->id) }}" target="_blank" class="text-ink hover:text-cinnabar">{{ $c->title }}</a>
                <span class="block text-[11px] text-muted">{{ implode('، ', array_filter([\App\Support\Vocab::term($c->city), \App\Support\Vocab::term($c->library), $c->shelfmark ? \App\Support\ShownShelfmark::of($c->shelfmark, $c->library, $c->city) : null])) }}@if($c->scribe_name) · {{ __('در فهرست:') }} {{ $c->scribe_name }}@endif</span>
            </span>
        </li>
    @endforeach
</ol>
