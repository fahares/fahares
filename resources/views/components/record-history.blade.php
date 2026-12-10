@props(['record'])
{{-- The record's approved corrections, newest first, each as one sentence with whose suggestion it was (backlog item 39, see Contributions::forRecord) --}}
@php
    $history = \App\Suggestions\Contributions::forRecord($record);
    $shown = 10;
@endphp
@if($history->isNotEmpty())
{{-- data-edit-refresh: the edit mode puts it back in place after an edit, the placeholder below when empty (step 14.466) --}}
<x-ui.section id="correction-history" title="{{ __('تاریخچۀ اصلاحات') }}" :count="$history->count()" x-data="{ all: false }" data-edit-refresh="history">
    <ol class="space-y-2.5 text-sm leading-7">
        @foreach($history as $i => $item)
            @php $c = $item['contributor']; @endphp
            <li class="flex items-start gap-2.5" data-history="{{ $item['suggestion']?->id ?? $item['key'] }}"
                @if($i >= $shown) x-show="all" style="display: none" @endif>
                @php $machine = $c['kind'] === 'machine'; @endphp
                <x-ui.avatar :user="$c['user']" :name="$machine ? null : $c['name']" :kind="$machine ? null : $c['kind']" size="sm" />
                @php
                    // one sentence without stray spaces between its parts: the name, then the change read from this record's side
                    $link = fn (string $label, ?string $url, string $class) => $url
                        ? '<a href="' . e($url) . '" class="' . $class . '">' . e($label) . '</a>'
                        : '<span class="' . $class . '">' . e($label) . '</span>';
                    // a reading a merge kept has no submitter: the sentence names the catalogue itself (step 14.74)
                    $name = $link($c['name'], $c['url'], $c['url'] ? 'font-bold text-ink hover:text-cinnabar' : ($c['kind'] === 'credited' ? 'font-bold text-ink' : 'font-bold text-muted'));
                    $line = collect($item['line'])->map(fn ($part) => is_array($part)
                        ? $link($part['label'], $part['url'], $part['url'] ? 'font-semibold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition' : 'font-semibold')
                        : e($part))->implode('');
                    // one key for the whole sentence; both values are escaped above
                    $sentence = match (true) {
                        $machine => $line,
                        $c['kind'] === 'staff' => __('به دست :name، :line', ['name' => $name, 'line' => $line]),
                        default => __('به پیشنهاد :name، :line', ['name' => $name, 'line' => $line]),
                    };
                @endphp
                <div class="min-w-0 break-words">
                    <p class="m-0">{!! $sentence !!}</p>
                    @if($item['children'] ?? [])
                        {{-- the readings that merge kept, under it (step 14.78) --}}
                        <ul class="m-0 mt-1 ps-4 list-disc text-[13px] text-ink/85 space-y-0.5" data-history-readings>
                            @foreach($item['children'] as $child)
                                <li>{{ implode('', array_map(fn ($p) => is_array($p) ? $p['label'] : $p, $child)) }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if($item['date'])<time datetime="{{ $item['date']->toIso8601String() }}" class="block text-[11px] text-muted">{{ \App\Support\LocalDate::format($item['date'], 'long') }}</time>@endif
                </div>
            </li>
        @endforeach
    </ol>
    @if($history->count() > $shown)
        <button type="button" x-show="! all" @click="all = true" class="mt-3 text-xs font-bold text-cinnabar hover:underline cursor-pointer">
            {{ __('نمایش همه (:n)', ['n' => \App\Support\Num::num($history->count())]) }}
        </button>
    @endif
</x-ui.section>
@else
    <div hidden data-edit-refresh="history"></div>
@endif
