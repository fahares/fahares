@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 3b. The most-copied works of each century (backlog item 146) --}}
@php $cw = $data['century_works']; @endphp
@php $centuryCols = array_values(array_filter($cw['centuries'], fn ($c) => count($c['items']) > 0 && $c['count'] >= config('insights.min_sample'))); @endphp
{{-- One work a century, as in the scope of a single work, says no more than the timeline --}}
@if($centuryCols && max(array_map(fn ($c) => count($c['items']), $centuryCols)) > 1)
<x-ui.section title="{{ __('پرنسخه‌ترین آثار هر سده') }}" id="century-works">
    <x-ui.card>
        <p class="text-xs text-muted mb-4">{{ __('در هر سده از کدام آثار بیشتر نسخه برداشته‌اند. عدد کنار هر اثر شمار نسخه‌های آن است که در همان سده کتابت شده‌اند.') }}</p>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-x-8 gap-y-6">
            @foreach($centuryCols as $col)
                <div class="min-w-0">
                    <h3 class="flex items-baseline gap-2 border-b border-line-strong pb-1 mb-2">
                        <span class="font-naskh font-bold text-ink">{{ __('سدۀ :n', ['n' => Num::digits($col['century'])]) }}</span>
                        <span class="text-[11px] text-muted tabular-nums">{{ trans_choice(':count نسخه', $col['count'], ['count' => Num::num($col['count'])]) }}</span>
                    </h3>
                    <ol class="space-y-1.5 text-sm">
                        @foreach($col['items'] as $work)
                            <li class="flex items-baseline gap-2">
                                <a href="{{ route('works.show', $work['key']) }}" class="text-ink hover:text-cinnabar transition truncate min-w-0" title="{{ \App\Support\InsightsShown::title($work) }}{{ $work['author'] ? ' — ' . $work['author'] : '' }}">{{ \App\Support\InsightsShown::title($work) }}</a>
                                <span class="leader" aria-hidden="true"></span>
                                <a href="{{ $search('manuscripts', ['work_id' => $work['id'], 'century' => $col['century']]) }}" class="text-xs text-muted tabular-nums hover:text-cinnabar">{{ Num::num($work['count']) }}</a>
                            </li>
                        @endforeach
                    </ol>
                </div>
            @endforeach
        </div>
        <p class="mt-5 text-xs text-muted leading-relaxed">
            {{ __('بر پایۀ :n نسخه که تاریخ کتابتشان در یک سده است.', ['n' => Num::num($cw['counted'])]) }} {{ __('رکوردهای بی‌پدیدآوری که عنوانشان نام یک گونۀ متن است («اشعار»، «جنگ») نیامده‌اند.') }}
        </p>
        @include('insights.explain', ['note' => $notes['centuryWorks'], 'tables' => $tables['centuryWorks']])
    </x-ui.card>
</x-ui.section>
@endif
