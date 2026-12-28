@php
    use App\Support\Num;
    use App\Support\LocalDate;
@endphp
{{-- 2e. Scribes and libraries --}}
@php
    $sb = $data['scribes'];
    $lb = $data['libraries'];
    // Known years, or else the centuries of the copies dated by their century alone
    $years = fn (array $row) => $row['from'] !== null
        ? ($row['from'] === $row['to'] ? Num::digits($row['from']) : __(':from تا :to', ['from' => Num::digits($row['from']), 'to' => Num::digits($row['to'])]))
        : ($row['centuries'] ? ($row['centuries'][0] === $row['centuries'][1] ? __('سدۀ :n', ['n' => Num::digits($row['centuries'][0])]) : __('سده‌های :from تا :to', ['from' => Num::digits($row['centuries'][0]), 'to' => Num::digits($row['centuries'][1])])) : '');
@endphp
@if(! $scope->get('scribe') && count($sb['items']) > 1)
<x-ui.section title="{{ __('کاتبان پرکار') }}" id="scribes">
    <x-ui.card class="!p-0 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-xs text-muted border-b border-line">
                <tr>
                    <th scope="col" class="px-3 py-2.5 text-start font-semibold">{{ __('کاتب') }}</th>
                    <th scope="col" class="px-3 py-2.5 text-start font-semibold">{{ __('سال‌ها و شهر') }}</th>
                    <th scope="col" class="px-3 py-2.5 text-end font-semibold">{{ __('نسخه') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach($sb['items'] as $row)
                    <tr class="border-b border-line last:border-0 hover:bg-paper">
                        <td class="px-3 py-2 align-top"><a href="{{ route('people.show', $row['key']) }}" class="text-ink hover:text-cinnabar">{{ \App\Support\InsightsShown::name($row['name']) }}</a></td>
                        <td class="px-3 py-2 align-top text-xs text-muted tabular-nums">{{ $years($row) }}@if($years($row) !== '' && $row['city']) · @endif{{ \App\Support\InsightsShown::name($row['city']) }}</td>
                        <td class="px-3 py-2 align-top text-end"><a href="{{ $search('manuscripts', ['scribe_id' => $row['id']]) }}" class="text-xs tabular-nums text-ink hover:text-cinnabar">{{ Num::num($row['count']) }}</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-ui.card>
    <p class="mt-3 text-xs text-muted leading-relaxed">
        {{ __('کاتب شناخته (پیوندشده به یک شخص) برای :n نسخه از :scribes کاتب ثبت است.', ['n' => Num::num($sb['with_scribe']), 'scribes' => Num::num($sb['scribes'])]) }}
        {{ __('سال‌ها، نخستین و واپسین سال نسخه‌های سال‌دار هر کاتب است (تاریخی که تا :n سال دامنه دارد، با میانه‌اش).', ['n' => Num::num(config('insights.exact_span'))]) }} {{ __('کاتبی که نسخۀ سال‌دار ندارد، سدۀ نسخه‌هایی را دارد که تنها سده‌شان آمده است.') }}
        {{ __('شهر، شهری است که بیشترین نسخه‌اش در آن کتابت شده است.') }}
    </p>
    @include('insights.explain', ['note' => $notes['scribes'], 'tables' => $tables['scribes']])
</x-ui.section>
@endif
