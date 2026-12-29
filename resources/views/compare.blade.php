@extends('layouts.app')

@section('title', __('مقایسۀ نسخه‌های یک اثر') . ($copies->first()?->work ? ': ' . $copies->first()->work->primary_title : '') . ' | ' . __('فهارس'))
@section('robots', 'noindex, nofollow')

@section('content')
{{-- Two to five manuscripts side by side (step 14.570): the features in rows, the differing rows marked (and alone
     at a click), the incipit and explicit compared word by word with the first column, and the work's other copies
     to add. --}}
@php
    use App\Support\Num;
    $ids = $copies->pluck('id');
    // Adding and removing a copy are buttons of a GET form, not links (step 14.788): as links every page led to every
    // other set of copies, and a crawler that followed them all took the site down on 20 Dec 2026.
    $with = fn ($id) => $ids->concat([$id])->unique()->implode(',');
    $without = fn ($id) => $ids->reject(fn ($x) => $x === $id)->implode(',');
    $label = fn ($m) => implode('، ', array_filter([$m->libraryRecord?->tr('name') ?? (is_string($m->library) ? \App\Support\Vocab::term($m->library) : null), $m->shelfmark ? __('ش :no', ['no' => $m->shownShelfmark()]) : null]));
@endphp
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6"
     x-data="{
        differing: false,
        // the column the incipit and explicit of the others are measured against, chosen in its heading (step 14.596)
        base: 0,
        esc(s) { return s.replace(/[&amp;<>]/g, c => ({ '&amp;': '&amp;amp;', '<': '&amp;lt;', '>': '&amp;gt;' })[c]) },
        cell(cells, i) {
            if (cells[i] === null) return '—';
            return i === this.base || cells[this.base] === null ? this.esc(cells[i]) : this.diff(cells[this.base], cells[i]);
        },
        // the words of $b, marked where they are not in $a in order (a longest common subsequence of words)
        diff(a, b) {
            const esc = s => this.esc(s);
            const fold = w => w.replace(/[ً-ْٰـ]/g, '').replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/[^\p{L}\p{N}]/gu, '');
            const x = a.split(/\s+/).filter(Boolean).slice(0, 400), y = b.split(/\s+/).filter(Boolean).slice(0, 400);
            const fx = x.map(fold), fy = y.map(fold);
            const L = Array.from({ length: x.length + 1 }, () => new Array(y.length + 1).fill(0));
            for (let i = x.length - 1; i >= 0; i--) for (let j = y.length - 1; j >= 0; j--)
                L[i][j] = fx[i] === fy[j] ? L[i + 1][j + 1] + 1 : Math.max(L[i + 1][j], L[i][j + 1]);
            let i = 0, j = 0, out = [];
            while (j < y.length) {
                if (i < x.length && fx[i] === fy[j]) { out.push(esc(y[j])); i++; j++; }
                else if (i < x.length && L[i + 1][j] >= L[i][j + 1]) i++;
                else { out.push('<mark class=\'desk-mark cursor-text\'>' + esc(y[j]) + '</mark>'); j++; }
            }
            return out.join(' ');
        },
     }">
    <header class="space-y-1">
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink">{{ __('مقایسۀ نسخه‌های یک اثر') }}</h1>
        <p class="text-xs text-muted">
            {{ __('دو تا :max نسخه در ستون‌ها. ردیف‌هایی که نسخه‌ها در آن جدا می‌شوند نشان خورده‌اند، و در آغاز و انجام، واژه‌هایی که در ستون پایه نیستند. ستون نخست پایه است؛ پایه را از سر هر ستون می‌توان دیگر کرد.', ['max' => Num::num($max)]) }}
        </p>
    </header>

    @if($copies->isEmpty())
        <p class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
            {{ __('نسخه‌ای برای مقایسه برگزیده نشده است. در صفحۀ هر نسخه، دکمۀ «مقایسه» را بزنید.') }}
        </p>
    @else
        <div class="flex flex-wrap items-center gap-3 text-xs">
            <label class="inline-flex items-center gap-1.5 text-muted"><input type="checkbox" x-model="differing"> {{ __('فقط ردیف‌هایی که فرق دارند') }}</label>
            @if($copies->count() < 2)
                <span class="text-cinnabar">{{ __('نسخۀ دیگری از فهرست پایین بیفزایید.') }}</span>
            @endif
        </div>

        <div class="overflow-x-auto bg-surface border border-line rounded-sm" data-compare>
            <table class="w-full text-sm border-collapse">
                <thead>
                    <tr class="bg-paper">
                        <th class="sticky start-0 bg-paper w-28 min-w-[7rem] p-3 text-start text-xs text-muted font-normal"></th>
                        @foreach($copies as $m)
                            <th class="p-3 text-start align-top min-w-[14rem] border-s border-line" data-compare-column="{{ $m->id }}" :class="base === {{ $loop->index }} &amp;&amp; 'bg-gold/10'">
                                <a href="{{ route('manuscripts.show', $m) }}" class="font-bold text-ink hover:text-cinnabar">{{ $label($m) ?: __('نسخۀ :id', ['id' => Num::digits($m->id)]) }}</a>
                                @if($copies->count() > 1)
                                    <form method="get" action="{{ route('compare') }}" class="inline"><input type="hidden" name="ms" value="{{ $without($m->id) }}"><button type="submit" class="ms-1 text-xs text-muted hover:text-red-600" title="{{ __('برداشتن از مقایسه') }}" data-compare-remove>×</button></form>
                                    <label class="mt-1 flex items-center gap-1 text-[11px] font-normal text-muted cursor-pointer" title="{{ __('آغاز و انجام نسخه‌های دیگر با این ستون سنجیده شود') }}">
                                        <input type="radio" name="compare-base" value="{{ $loop->index }}" :checked="base === {{ $loop->index }}" @change="base = {{ $loop->index }}" data-compare-base> {{ __('پایۀ سنجش') }}
                                    </label>
                                @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($table as $row)
                        <tr class="border-t border-line {{ $row['differs'] ? '' : 'text-muted' }}" @if(! $row['differs']) x-show="! differing" @endif data-compare-row @if($row['differs']) data-differs @endif>
                            <th class="sticky start-0 bg-surface p-3 text-start text-xs font-bold align-top {{ $row['differs'] ? 'text-cinnabar' : 'text-muted' }}">{{ $row['label'] }}</th>
                            @foreach($row['cells'] as $cell)
                                <td class="p-3 align-top border-s border-line">{{ $cell ?? '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                    @foreach($texts as $name => $cells)
                        @if(array_filter($cells))
                            <tr class="border-t border-line" data-compare-text x-data="{ cells: @js(array_values($cells)) }">
                                <th class="sticky start-0 bg-surface p-3 text-start text-xs font-bold text-cinnabar align-top">{{ $name }}</th>
                                @foreach($cells as $i => $cell)
                                    <td class="p-3 align-top border-s border-line font-lotus text-[1.05rem] leading-8">
                                        <span x-html="cell(cells, {{ $loop->index }})">{{ $cell ?? '—' }}</span>
                                    </td>
                                @endforeach
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>

        @if($others->isNotEmpty())
            <section class="space-y-2" x-data="{ q: '' }" data-compare-others>
                <div class="flex flex-wrap items-center gap-2">
                    <h2 class="text-sm font-bold text-ink">{{ __('نسخه‌های دیگر «:title»', ['title' => $copies->first()->work?->shown_title]) }}</h2>
                    <input x-model="q" placeholder="{{ __('پالایش با کتابخانه، شماره یا تاریخ…') }}" class="ms-auto w-64 max-w-full text-xs border border-line-strong rounded-sm px-2 py-1 bg-paper">
                </div>
                <ul class="bg-surface rounded-sm border border-line divide-y divide-line max-h-96 overflow-y-auto text-sm">
                    @foreach($others as $m)
                        @php $line = implode('، ', array_filter([$label($m), \App\Support\Vocab::term($m->city), $m->copy_date_raw ? Num::digits($m->shown_copy_date) : null])); @endphp
                        <li class="flex items-center gap-3 px-4 py-2" x-show="! q || faMatches(@js($line), q)">
                            <a href="{{ route('manuscripts.show', $m) }}" class="flex-1 min-w-0 truncate text-ink hover:text-cinnabar">{{ $line ?: __('نسخۀ :id', ['id' => Num::digits($m->id)]) }}</a>
                            <form method="get" action="{{ route('compare') }}" class="shrink-0"><input type="hidden" name="ms" value="{{ $with($m->id) }}"><button type="submit" class="text-xs font-bold text-cinnabar hover:underline" data-compare-add>{{ __('+ افزودن') }}</button></form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif
</div>
@endsection
