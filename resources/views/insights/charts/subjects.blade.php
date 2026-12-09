@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 2c. Subjects across the centuries --}}
<x-ui.section title="{{ __('موضوع‌ها در گذر سده‌ها') }}" id="subjects">
    <x-ui.card>
        @php $sg = $data['subjects']; @endphp
        @if($sg['counted'] < $min || count($sg['rows']) < 2)
            @include('insights.thin', ['n' => $sg['counted'], 'what' => count($sg['rows']) < 2 && $sg['counted'] >= $min ? __('موضوع جدا') : __('نسخۀ موضوع‌دار و تاریخ‌دار')])
        @else
            @include('insights.small', ['n' => $sg['counted'], 'what' => __('نسخۀ موضوع‌دار و تاریخ‌دار')])
            <p class="text-xs text-muted mb-4">
                {{ __('نسخه‌های هر :kind در هر سده: شمارشان، یا سهمشان از نسخه‌های آن سده (برای نمونه، از نسخه‌های سدۀ ۱۱ چند درصد فقه است). روی هر خانه بزنید تا نسخه‌های آن در جست‌وجو باز شود.', ['kind' => $sg['children'] ? __('زیرموضوع') : __('موضوع اصلی')]) }}
            </p>
            @include('insights.century-grid', ['grid' => $sg, 'label' => __('سهم موضوع‌ها در نسخه‌های هر سده'),
                'href' => fn ($id, $c) => $search('manuscripts', ['subject_id' => $id, 'century' => $c])])
            <p class="mt-4 text-xs text-muted leading-relaxed">
                {{ __('بر پایۀ :n نسخه که اثرشان موضوع دارد و تاریخ کتابتشان در یک سده است؛ نسخه‌ای که بازۀ تاریخش دو سده را می‌گیرد در این جدول نیامده است.', ['n' => Num::num($sg['counted'])]) }}
                {{ __($sg['children'] ? ':n زیرموضوع پرنسخه از :kinds آمده است.' : ':n موضوع پرنسخه از :kinds آمده است.', ['n' => Num::num(count($sg['rows'])), 'kinds' => Num::num($sg['kinds'])]) }}
                {{ __('اثری که چند موضوع دارد در هر موضوعش شمرده شده است، پس جمع یک ستون می‌تواند از ۱۰۰ بیشتر شود.') }}
            </p>
            @include('insights.explain', ['note' => $notes['subjects'], 'tables' => $tables['subjects']])
        @endif
    </x-ui.card>
</x-ui.section>
