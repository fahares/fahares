@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 2d. Features of the copies across the centuries --}}
<x-ui.section title="{{ __('ویژگی‌های نسخه‌ها در گذر سده‌ها') }}" id="features">
    <x-ui.card>
        @php $fg = $data['features']; @endphp
        @if($fg['counted'] < $min)
            @include('insights.thin', ['n' => $fg['counted'], 'what' => __('نسخۀ تاریخ‌دار')])
        @else
            @include('insights.small', ['n' => $fg['counted'], 'what' => __('نسخۀ تاریخ‌دار')])
            <p class="text-xs text-muted mb-4">{{ __('نسخه‌های مذهّب، تصحیح‌شده، مقابله‌شده، حاشیه‌دار و به خط مؤلف در هر سده: شمارشان، یا سهمشان از نسخه‌های آن سده.') }}</p>
            @include('insights.century-grid', ['grid' => array_merge($fg, ['rows' => array_map(fn ($row) => array_merge($row, ['name' => __($row['name'])]), $fg['rows'])]), 'label' => __('سهم ویژگی‌های نسخه در هر سده'),
                'href' => fn ($flag, $c) => $search('manuscripts', ['flags' => [$flag], 'century' => $c])])
            <p class="mt-4 text-xs text-muted leading-relaxed">
                {{ __('بر پایۀ :n نسخه که تاریخ کتابتشان در یک سده است.', ['n' => Num::num($fg['counted'])]) }}
                {{ __('این ویژگی‌ها همان‌اند که فهرست‌نگار یاد کرده است؛ یاد نشدن یک ویژگی همیشه به معنای نبودن آن نیست، و فهرست‌ها در یاد کردن آن یکسان نیستند.') }}
            </p>
            @include('insights.explain', ['note' => $notes['features'], 'tables' => $tables['features']])
        @endif
    </x-ui.card>
</x-ui.section>
