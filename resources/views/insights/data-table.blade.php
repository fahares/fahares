{{--
    The figures of a chart as folded tables (InsightsTables, backlog item 152), each with an Excel and a CSV file built
    on the server under the page's filters (route «insights.export», backlog item 204). $tables; $scope. The links sit
    on the line of the fold, so they are seen with the table closed.
--}}
@php
    use App\Support\Num;

    $show = fn ($value, string $type) => match (true) {
        $value === null || $value === '' => '',
        $type === 'num' => Num::num($value),
        $type === 'year' => Num::digits($value),
        $type === 'dec' => Num::digits(str_replace('.', '٫', (string) $value)),
        $type === 'pct' => Num::digits(str_replace('.', '٫', (string) $value)) . '٪',
        default => $value,
    };
    // a name the cached figures hold in Persian, as this page's language shows it (step 14.734)
    $shownNames = \App\Support\InsightsTables::shownNames($tables);
    $cell = fn ($value, string $type) => $type === 'name' ? ($shownNames[$value] ?? $value) : $value;
    $exportScope = isset($scope) ? $scope->query() : [];
@endphp
@foreach($tables as $table)
    <details class="mt-4 text-xs group" data-insights-table="{{ $table['file'] }}">
        <summary class="cursor-pointer select-none text-cinnabar font-semibold hover:underline">
            {{ __('جدول داده‌ها') }}{{ count($tables) > 1 ? ': ' . $table['title'] : '' }}
            <span class="text-muted font-normal tabular-nums">({{ trans_choice(':count ردیف', count($table['rows']), ['count' => Num::num(count($table['rows']))]) }})</span>
            <span class="ms-2 inline-flex items-center gap-1.5 font-normal" data-insights-export>
                <span class="text-muted">{{ __('خروجی') }}:</span>
                @foreach(['xlsx' => __('اکسل (xlsx)'), 'csv' => 'CSV'] as $format => $label)
                    <a href="{{ route('insights.export', [...$exportScope, 'table' => $table['file'], 'format' => $format]) }}" rel="nofollow"
                       class="px-2 py-0.5 border border-line-strong bg-surface text-ink hover:border-cinnabar hover:text-cinnabar transition">{{ $label }}</a>
                @endforeach
            </span>
        </summary>
        <div class="mt-2 max-h-96 overflow-auto border border-line bg-surface">
            <table class="w-full text-xs tabular-nums">
                <caption class="sr-only">{{ $table['title'] }}</caption>
                <thead class="sticky top-0 bg-paper text-muted">
                    <tr>
                        @foreach($table['columns'] as [$label, $type])
                            <th scope="col" class="px-2.5 py-1.5 font-semibold whitespace-nowrap {{ in_array($type, ['text', 'name'], true) ? 'text-start' : 'text-end' }}">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach($table['rows'] as $row)
{{-- A row on one line, without the indent of the template: the tables are most of a page's bytes (step 14.377) --}}
<tr class="border-t border-line">@foreach($row as $i => $value)<td class="px-2.5 py-1 {{ in_array($table['columns'][$i][1], ['text', 'name'], true) ? 'text-start text-ink' : 'text-end text-ink whitespace-nowrap' }}">{{ $show($cell($value, $table['columns'][$i][1]), $table['columns'][$i][1]) }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
@endforeach
