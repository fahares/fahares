{{-- A group of namesakes (NamesakeQueue::card): each record with its dates and a sample of its works and copies.
     The boxes join the answer form for «برخی یک نفرند». --}}
@use('App\Support\Num')
<div class="space-y-1">
    <h2 class="font-naskh text-lg sm:text-xl font-bold text-ink leading-relaxed m-0">{{ __('آیا این‌ها یک نفرند؟') }}</h2>
    <p class="text-xs sm:text-sm text-muted leading-6 m-0">
        {{ trans_choice(':count رکورد با نام یکسان یا نزدیک. تاریخ‌ها، آثار و نسخه‌ها را بسنجید و اگر لازم شد صفحۀ هر شخص را باز کنید.', count($people), ['count' => Num::num(count($people))]) }}
        @if($reason) {{ $reason }} @endif
    </p>
</div>

@php $marked = old('people', $previous?->payload['merge_ids'] ?? []); @endphp
<div class="grid gap-3 {{ count($people) > 1 ? 'sm:grid-cols-2' : '' }}">
    @foreach($people as $m)
        @php $p = $m['person']; @endphp
        <section class="p-3 border border-line bg-paper space-y-1.5 min-w-0">
            <div class="flex items-start gap-2">
                <input type="checkbox" form="review-answer" name="people[]" value="{{ $p->id }}" x-show="answer === 'some'" x-cloak
                       @checked(in_array($p->id, array_map('intval', (array) $marked), true)) aria-label="{{ __('یک نفر با دیگر رکوردهای علامت‌خورده: :name', ['name' => $p->name]) }}"
                       class="mt-1.5 rounded border-line-strong text-cinnabar focus:ring-cinnabar">
                <div class="min-w-0">
                    <a href="{{ route('people.show', $p) }}" target="_blank" class="font-bold text-ink hover:text-cinnabar break-words leading-7">{{ $p->name }}</a>
                    <p class="m-0 text-[11px] text-muted">
                        {{ implode(' · ', array_filter([
                            $p->death_year_hijri ? __('درگذشت :year ق', ['year' => Num::digits((string) $p->death_year_hijri)]) : $p->centuriesText(__('سدۀ'), ''),
                            $m['span'] ? __('کتابت :years ق', ['years' => Num::digits($m['span'][0] . ($m['span'][1] !== $m['span'][0] ? '–' . $m['span'][1] : ''))]) : null,
                            $p->works_count ? trans_choice(':count اثر', $p->works_count, ['count' => Num::num($p->works_count)]) : null,
                            $p->manuscripts_count ? trans_choice(':count نسخه', $p->manuscripts_count, ['count' => Num::num($p->manuscripts_count)]) : null,
                        ])) }}
                    </p>
                </div>
            </div>
            @if($m['works']->isNotEmpty() || $m['copies']->isNotEmpty())
                <ul class="m-0 ps-4 text-xs text-ink/85 leading-6 list-disc">
                    @foreach($m['works'] as $w)<li>{{ __('تألیف:') }} {{ $w->title }}</li>@endforeach
                    @foreach($m['copies'] as $c)<li>{{ __('کتابت:') }} {{ $c->title }} <span class="text-muted">({{ implode('، ', array_filter([\App\Support\Vocab::term($c->city), $c->year ? Num::digits((string) $c->year) . ' ' . __('ق') : null])) }})</span></li>@endforeach
                </ul>
            @endif
        </section>
    @endforeach
</div>
