@php
    use App\Support\Num;
@endphp
{{-- The copies in their author's hand, and the authors who copied the works of others (backlog item 162, step 14.336) --}}
@php $ag = $data['autographs']; @endphp
@if(! $scope->get('author') && ! $scope->get('work') && ! $scope->get('scribe') && count($ag['items']) > 1)
<x-ui.section title="{{ __('نسخه‌های خط مؤلف و مؤلفان کاتب') }}" id="autographs">
    <div class="grid lg:grid-cols-2 gap-6">
        <x-ui.card class="!p-0 overflow-x-auto" data-autographs="own">
            <table class="w-full text-sm">
                <caption class="px-3 pt-3 pb-1 text-start text-xs font-semibold text-ink">{{ __('بیشترین نسخه به خط خود مؤلف') }}</caption>
                <thead class="text-xs text-muted border-b border-line">
                    <tr>
                        <th scope="col" class="px-3 py-2.5 text-start font-semibold">{{ __('مؤلف') }}</th>
                        <th scope="col" class="px-3 py-2.5 text-end font-semibold">{{ __('نسخه') }}</th>
                        <th scope="col" class="px-3 py-2.5 text-end font-semibold">{{ __('اثر') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($ag['items'] as $row)
                        <tr class="border-b border-line last:border-0 hover:bg-paper">
                            <td class="px-3 py-2 align-top">
                                <a href="{{ route('people.show', $row['key']) }}" class="text-ink hover:text-cinnabar">{{ \App\Support\InsightsShown::name($row['name']) }}</a>
                                @if($row['death'])<span class="text-xs text-muted tabular-nums whitespace-nowrap"> · {{ __('د.') }} {{ Num::digits($row['death']) }}</span>@endif
                            </td>
                            <td class="px-3 py-2 align-top text-end"><a href="{{ $search('manuscripts', ['author_id' => $row['id'], 'scribe_id' => $row['id']]) }}" class="text-xs tabular-nums text-ink font-semibold hover:text-cinnabar">{{ Num::num($row['copies']) }}</a></td>
                            <td class="px-3 py-2 align-top text-end text-xs text-muted tabular-nums whitespace-nowrap" data-tip="{{ __(':n اثر از :m اثر این مؤلف نسخۀ خط او را دارد', ['n' => Num::num($row['works']), 'm' => Num::num($row['of_works'])]) }}">{{ __(':n از :m', ['n' => Num::num($row['works']), 'm' => Num::num($row['of_works'])]) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-ui.card>
        @if(count($ag['others']) > 1)
            <x-ui.card class="!p-0 overflow-x-auto" data-autographs="others">
                <table class="w-full text-sm">
                    <caption class="px-3 pt-3 pb-1 text-start text-xs font-semibold text-ink">{{ __('مؤلفانی که آثار دیگران را کتابت کرده‌اند') }}</caption>
                    <thead class="text-xs text-muted border-b border-line">
                        <tr>
                            <th scope="col" class="px-3 py-2.5 text-start font-semibold">{{ __('شخص') }}</th>
                            <th scope="col" class="px-3 py-2.5 text-end font-semibold">{{ __('از دیگران') }}</th>
                            <th scope="col" class="px-3 py-2.5 text-end font-semibold">{{ __('از خود') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($ag['others'] as $row)
                            <tr class="border-b border-line last:border-0 hover:bg-paper">
                                <td class="px-3 py-2 align-top">
                                    <a href="{{ route('people.show', $row['key']) }}" class="text-ink hover:text-cinnabar">{{ \App\Support\InsightsShown::name($row['name']) }}</a>
                                    @if($row['death'])<span class="text-xs text-muted tabular-nums whitespace-nowrap"> · {{ __('د.') }} {{ Num::digits($row['death']) }}</span>@endif
                                </td>
                                <td class="px-3 py-2 align-top text-end"><a href="{{ $search('manuscripts', ['scribe_id' => $row['id']]) }}" class="text-xs tabular-nums text-ink font-semibold hover:text-cinnabar">{{ Num::num($row['others']) }}</a></td>
                                <td class="px-3 py-2 align-top text-end text-xs text-muted tabular-nums">{{ Num::num($row['own']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </x-ui.card>
        @endif
    </div>
    <p class="mt-3 text-xs text-muted leading-relaxed">
        {{ __(':n نسخه از :m اثر به خط مؤلف خود است.', ['n' => Num::num($ag['copies']), 'm' => Num::num($ag['works'])]) }} {{ __('فهرست‌ها روی هم :n نسخه را «خط مؤلف» خوانده‌اند؛ نسخه‌ای که کاتبش از مؤلفان همان اثر است نیز شمرده شده، هرچند فهرست این را نگفته باشد.', ['n' => Num::num($ag['flagged'])]) }}
        {{ __('فهرست دوم تنها کسانی را می‌آورد که دست‌کم :n اثر از خود دارند.', ['n' => Num::digits(config('insights.author_scribe_min_works'))]) }}
        {{ __('در ستون «اثر»، عدد نخست آثاری است که نسخۀ خط مؤلف دارند و عدد دوم همۀ آثار او در این دامنه.') }}
    </p>
    @include('insights.explain', ['note' => $notes['autographs'], 'tables' => $tables['autographs']])
</x-ui.section>
@endif
