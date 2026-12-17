@props(['record'])
@use('App\Support\Num')
{{-- Relations with other works or manuscripts in both directions, grouped by the label for this page (see RecordRelations) --}}
@php
    $groups = \App\Suggestions\RecordRelations::for($record);
    $isManuscript = $record instanceof \App\Models\Manuscript;
    $isWork = $record instanceof \App\Models\Work;
    // A work's related works the catalogue records as text (step 14.277, backlog item 6): the entries tied to no work
    // stand in this section as text, under the label of their type; a tied one shows the catalogue's words where
    // they are not its work's title and author. So do the relations with works that have no record, added by hand
    // (work_text_relations, step 14.280).
    $printed = $notes = [];
    if ($isWork) {
        $rows = \App\Support\WorkCatalogueEntries::page($record);
        $printed = $rows['printed'];
        $notes = $rows['notes'];
        foreach (\App\Suggestions\RecordRelations::texts($record) as $label => $items) {
            $groups->put($label, ($groups->get($label) ?? collect())->concat($items->map(fn ($item) => $item + ['manual' => true])));
        }
        // a row of «وابسته به» that is only the name of the base text's author (step 14.337): tied to the person, no work
        if ($rows['authors']) {
            $people = \App\Models\Person::whereIn('id', array_filter(array_column($rows['authors'], 'person')))->get()->keyBy('id');
            $groups->put('پدیدآور متن اصلی', collect($rows['authors'])->map(fn ($row) => ['text' => $row['text'], 'person' => $people[$row['person']] ?? null]));
        }
        foreach ($rows['unlinked'] as $row) {
            $label = \App\Suggestions\RecordRelations::WORK_TYPES[$row['type']][$row['side'] === 'related' ? 0 : 1] ?? null;
            if ($label) {
                $groups->put($label, ($groups->get($label) ?? collect())->push(['text' => $row['text']] + array_intersect_key($row, ['search' => 0])));
            }
        }
        // the kinds in their own order, «وابسته» (the kind not told) last
        $order = collect(\App\Suggestions\RecordRelations::WORK_TYPES)->flatMap(fn ($labels) => $labels)->values()->flip();
        $groups = $groups->sortBy(fn ($items, $label) => $label === 'پدیدآور متن اصلی' ? -1 : ($order[$label] ?? 99));
    }
@endphp
@php
    // a copy that may be of another work (step 14.460) names works too
    $title = $isManuscript ? ($groups->has(\App\Suggestions\RecordRelations::CROSS_TYPES['possibly_of'][0]) ? __('رابطه با نسخه‌ها و آثار دیگر') : __('رابطه با نسخه‌های دیگر')) : __('رابطه با آثار دیگر');
    $payload = ['general' => true, 'relation' => $isManuscript ? 'manuscript_relation' : 'work_relation'];
    $textPayload = ['general' => true, 'relation' => 'work_relation_text'];
@endphp
{{-- Empty: a row of the contribution box instead of an empty heading (step 14.132) --}}
@if($groups->isEmpty())
    <x-suggest.contribute-item :title="$title" label="{{ __('افزودن رابطه') }}" :payload="$payload"
        :hint="$isManuscript ? __('اگر این نسخه از روی نسخۀ دیگری استنساخ شده، با نسخه‌ای مقابله شده، مجلد دیگری از همان دوره است یا نسخۀ عکسی یا میکروفیلمی از آن هست.') : __('اگر این اثر شرح، حاشیه، ترجمه، تلخیص یا گزیده، نظم، تکمله یا ردیۀ اثر دیگری است، بخشی از آن است، یا اثر دیگری بر آن نوشته شده.')" />
@else
<x-ui.section x-data :title="$title" id="relations">
    <x-slot:actions>
        <button type="button" @click="$dispatch('suggest-field', @js($payload))"
            class="font-bold text-cinnabar hover:underline cursor-pointer">{{ __('+ افزودن رابطه') }}</button>
        @if($isWork)
            {{-- the other work has no record on the site: its title and author as text (step 14.280) --}}
            <button type="button" @click="$dispatch('suggest-field', @js($textPayload))"
                class="ms-3 font-bold text-cinnabar hover:underline cursor-pointer">{{ __('+ اثری که در فهارس نیست') }}</button>
        @endif
    </x-slot:actions>
        <dl class="space-y-3 text-sm">
            @foreach($groups as $label => $items)
                {{-- a long list (the commentaries of a much-read text) opens on its first twelve --}}
                <div class="space-y-1" x-data="{ all: false }">
                    <dt class="text-[13px] text-muted">{{ __($label) }}:@if($items->count() > 12) <span class="tabular-nums">({{ Num::num($items->count()) }})</span>@endif</dt>
                    <dd class="space-y-1">
                        @foreach($items as $item)
                            <div @if($loop->index >= 12) x-show="all" x-cloak @endif>
                                @if(isset($item['record']))
                                    @php $info = \App\Suggestions\SuggestionRegistry::describe($item['record']); @endphp
                                    <a href="{{ $info['url'] }}" class="font-semibold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ $info['label'] }}</a>
                                    @if($info['sub'])<span class="text-[11px] text-muted"> · {{ $info['sub'] }}</span>@endif
                                    @if($item['note'])<span class="text-[11px] text-muted"> ({{ $item['note'] }})</span>@endif
                                    @if($words = $printed[$item['record']->id] ?? null)<span class="block text-[11px] text-muted">{{ __('در فهرست:') }} {{ Num::digits($words) }}</span>@endif
                                    @if($item['own'] ?? false)
                                        {{-- a relation wrongly recorded: its removal is suggested from the row itself (step 14.689) --}}
                                        <button type="button" x-show="$store.suggest.on" x-cloak data-remove-relation="{{ $item['record']->id }}"
                                            @click="$dispatch('suggest-field', @js(['general' => true, 'relation' => $isManuscript ? 'manuscript_relation_removed' : 'work_relation_removed', 'target' => ['id' => $item['record']->id, 'label' => $info['label'], 'url' => $info['url']]]))"
                                            class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد حذف') }}</button>
                                    @endif
                                    @if($item['credit'] ?? null)<span class="block text-[10px] text-muted">{{ __('به پیشنهاد :name', ['name' => $item['credit']]) }}</span>@endif
                                @elseif(array_key_exists('person', $item))
                                    @if($item['person'])
                                        <a href="{{ route('people.show', $item['person']) }}" class="font-semibold text-ink border-b border-line-strong hover:text-cinnabar hover:border-cinnabar transition">{{ Num::digits($item['text']) }}</a>
                                    @else
                                        <span class="text-ink">{{ Num::digits($item['text']) }}</span>
                                    @endif
                                @elseif(isset($item['search']))
                                    {{-- an entry that stands for several works (step 14.345): no one work's, so a search of its title --}}
                                    <span class="text-ink">{{ Num::digits($item['text']) }}</span>
                                    <a href="{{ route('search', ['type' => 'works', 'scope' => 'titles', 'q' => $item['search']]) }}" class="text-[11px] text-cinnabar hover:underline whitespace-nowrap"> {{ __('· جستجوی این عنوان') }}</a>
                                @else
                                    {{-- a work with no record on the site: an entry of the catalogue tied to no work, or a relation added by hand --}}
                                    <span class="text-ink">{{ Num::digits($item['text']) }}</span>
                                    @if($item['note'] ?? null)<span class="text-[11px] text-muted"> ({{ $item['note'] }})</span>@endif
                                    <span class="text-[11px] text-muted whitespace-nowrap"> {{ __('· بی پیوند به رکورد اثر') }}</span>
                                    @if($item['manual'] ?? false)
                                        {{-- a wrong one: its removal is suggested from the row (step 14.689) --}}
                                        <button type="button" x-show="$store.suggest.on" x-cloak data-remove-text-relation="{{ $item['id'] }}"
                                            @click="$dispatch('suggest-field', @js(['general' => true, 'relation' => 'work_relation_text_removed', 'roleRowId' => $item['id']]))"
                                            class="ms-1 text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('پیشنهاد حذف') }}</button>
                                        @can('structure.link')
                                            <form method="POST" action="{{ route('admin.work-text-relations.destroy', $item['id']) }}" class="inline" onsubmit="return confirm('{{ __('این رابطه برداشته شود؟') }}')">
                                                @csrf @method('DELETE')
                                                <button class="text-[11px] text-cinnabar hover:underline cursor-pointer">{{ __('برداشتن') }}</button>
                                            </form>
                                        @endcan
                                        @if($item['credit'] ?? null)<span class="block text-[10px] text-muted">{{ __('به پیشنهاد :name', ['name' => $item['credit']]) }}</span>@endif
                                    @endif
                                @endif
                            </div>
                        @endforeach
                        @if($items->count() > 12)
                            <button type="button" x-show="! all" @click="all = true" class="text-xs font-semibold text-cinnabar hover:underline cursor-pointer">{{ trans_choice('نمایش همۀ :count مورد', $items->count(), ['count' => Num::num($items->count())]) }}</button>
                        @endif
                    </dd>
                </div>
            @endforeach
        </dl>
        {{-- what the catalogue says after the works it names («وابسته به» of several entries) --}}
        @foreach($notes as $note)
            <p class="mt-3 text-[13px] text-muted leading-relaxed max-w-[72ch]">{{ __('یادداشت فهرست:') }} {{ Num::digits($note) }}</p>
        @endforeach
</x-ui.section>
@endif
