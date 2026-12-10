@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 2b. From the place of copying to the present library --}}
<x-ui.section title="{{ __('از محل کتابت تا کتابخانۀ امروز') }}" id="movement">
    <x-ui.card>
        @if($mv['mapped'] < $min)
            @include('insights.thin', ['n' => $mv['mapped'], 'what' => __('نسخه با محل کتابت شناخته')])
        @else
        @include('insights.small', ['n' => $mv['mapped'], 'what' => __('نسخه با محل کتابت شناخته')])
        @php
            // The cities in the page's language for what is shown (`label`); `name` stays the Persian value of the searches
            $labelled = fn (array $list) => app()->getLocale() === config('locales.default') ? $list
                : array_map(fn ($c) => $c + ['label' => \App\Support\Vocab::term($c['name']), 'items' => array_map(fn ($r) => $r + ['label' => \App\Support\Vocab::term($r['name'])], $c['items'])], $list);
        @endphp
        <div x-data="{
            {{-- A scope of one library or city has one city of today: where its copies came from is the question --}}
            dir: '{{ $scope->get('library') || $scope->get('city') ? 'to' : 'from' }}', sel: 0,
            lists: { from: @js($labelled($mv['origins'])), to: @js($labelled($mv['destinations'])) },
            get city() { return this.lists[this.dir][this.sel] },
            get max() { return Math.max(1, ...this.city.items.map(r => r.count)) },
            href(row) {
                const [from, to] = this.dir === 'from' ? [this.city.name, row.name] : [row.name, this.city.name];
                return `{{ $search('manuscripts') }}&amp;copy_city=${encodeURIComponent(from)}&amp;city=${encodeURIComponent(to)}`;
            },
            share(v) { return (Math.round(v * 1000 / Math.max(1, this.city.total)) / 10).toLocaleString('{{ \App\Support\JsStrings::locale() }}') + '٪' },
        }">
        <p class="text-xs text-muted mb-3">{{ __('نسخه‌هایی که در یک شهر کتابت شده‌اند امروز در کتابخانه‌های کدام شهرها هستند، یا نسخه‌های کتابخانه‌های یک شهر از کجا آمده‌اند.') }}</p>
        <div class="flex flex-wrap items-center gap-1.5 text-xs mb-3">
            @foreach(['from' => __('از محل کتابت'), 'to' => __('به شهر امروز')] as $key => $name)
                <button type="button" @click="dir = '{{ $key }}'; sel = 0" :aria-pressed="(dir === '{{ $key }}').toString()"
                        :class="dir === '{{ $key }}' ? 'bg-cinnabar text-on-cinnabar border-cinnabar' : 'bg-surface text-ink border-line hover:border-cinnabar'"
                        class="px-2.5 py-0.5 rounded-full border transition cursor-pointer">{{ $name }}</button>
            @endforeach
        </div>
        <div class="flex flex-wrap gap-1.5 text-xs mb-4">
            <template x-for="(c, i) in lists[dir]" :key="dir + c.name">
                <button type="button" @click="sel = i" :aria-pressed="(sel === i).toString()"
                        :class="sel === i ? 'border-cinnabar text-cinnabar bg-paper' : 'border-line text-ink bg-surface hover:border-cinnabar'"
                        class="px-2 py-0.5 border rounded-sm transition cursor-pointer">
                    <span x-text="c.label ?? c.name"></span> <span class="text-muted tabular-nums" x-text="c.total.toLocaleString('{{ \App\Support\JsStrings::locale() }}')"></span>
                </button>
            </template>
        </div>
        <div x-show="city" x-cloak>
            <p class="text-sm text-ink mb-2">
                <span x-text="dir === 'from' ? '{{ __(':n نسخۀ کتابت‌شده در :city، امروز در این شهرها:') }}'.replace(':n', city.total.toLocaleString('{{ \App\Support\JsStrings::locale() }}')).replace(':city', city.label ?? city.name) : '{{ __(':n نسخۀ دارای محل کتابت در کتابخانه‌های :city، کتابت‌شده در این شهرها:') }}'.replace(':n', city.total.toLocaleString('{{ \App\Support\JsStrings::locale() }}')).replace(':city', city.label ?? city.name)"></span>
            </p>
            <ul class="space-y-2 text-sm">
                <template x-for="row in city.items" :key="row.name">
                    <li>
                        <a :href="href(row)" class="group block">
                            <span class="flex items-baseline gap-2">
                                <span class="text-ink group-hover:text-cinnabar transition" x-text="row.label ?? row.name"></span>
                                <span x-show="row.name === city.name" class="text-[11px] text-gold" x-text="dir === 'from' ? '{{ __('(در همان شهر مانده)') }}' : '{{ __('(کتابت‌شده در همین شهر)') }}'"></span>
                                <span class="leader" aria-hidden="true"></span>
                                <span class="text-xs text-muted tabular-nums" x-text="`${row.count.toLocaleString('{{ \App\Support\JsStrings::locale() }}')} · ${share(row.count)}`"></span>
                            </span>
                            <span class="mt-1 block h-1.5 bg-line rounded-full overflow-hidden" aria-hidden="true">
                                <span class="block h-full rounded-full" :class="row.name === city.name ? 'bg-gold/80' : 'bg-cinnabar/70 group-hover:bg-cinnabar'" :style="`width: max(2px, ${row.count * 100 / max}%)`"></span>
                            </span>
                        </a>
                    </li>
                </template>
                <li x-show="city.other > 0" class="text-muted text-sm flex items-baseline gap-2">
                    <span x-text="'{{ __('سایر (:n شهر)') }}'.replace(':n', city.other_kinds.toLocaleString('{{ \App\Support\JsStrings::locale() }}'))"></span>
                    <span class="leader" aria-hidden="true"></span>
                    <span class="text-xs tabular-nums" x-text="`${city.other.toLocaleString('{{ \App\Support\JsStrings::locale() }}')} · ${share(city.other)}`"></span>
                </li>
            </ul>
        </div>
        <p class="mt-5 text-xs text-muted leading-relaxed">
            {{ __('بر پایۀ :n نسخه که محل کتابتشان به یکی از شهرهای نقشه رسید و کتابخانه‌شان شهر دارد.', ['n' => Num::num($mv['mapped'])]) }}
            {{ __(':pct آن‌ها امروز در همان شهری‌اند که کتابت شده‌اند.', ['pct' => $pct($mv['stayed_share'])]) }}
            {{ __('شهر امروز، شهر کتابخانۀ دارندۀ نسخه است.') }}
        </p>
        @include('insights.explain', ['note' => $notes['movement'], 'tables' => $tables['movement']])
        </div>
        @endif
    </x-ui.card>
</x-ui.section>
