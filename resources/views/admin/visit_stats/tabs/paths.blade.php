@php
    use App\Support\Fa;
    use App\Support\PageViews;
    $share = fn (int $n, int $of) => Fa::digits((int) round(100 * $n / max(1, $of))) . '٪';
    $kinds = array_keys($paths);
@endphp
@if(! $paths)
    <x-admin.notice>مسیرها از روی نشست‌ها شمرده می‌شوند که از ۵ دی ۱۴۰۵ ثبت شده‌اند. در این بازه یا با این فیلتر داده‌ای نیست.</x-admin.notice>
@else
    <section class="space-y-2" data-visit-searching>
        <h2 class="rubric text-base">از جست‌وجو تا رکورد</h2>
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
            @foreach([
                ['نشست با جست‌وجو', Fa::num($searching['n']), Fa::num($searching['searches']) . ' بار جست‌وجو'],
                ['رسیده به رکورد', $share($searching['found'], $searching['n']), Fa::num($searching['found']) . ' نشست از نتیجه‌ها رکوردی باز کرده‌اند'],
                ['نرسیده به رکورد', $share($searching['n'] - $searching['found'], $searching['n']), Fa::num($searching['n'] - $searching['found']) . ' نشست چیزی از نتیجه‌ها باز نکرده‌اند'],
                ['پایان در جست‌وجو', $share($searching['ended'], $searching['n']), Fa::num($searching['ended']) . ' نشست با صفحۀ نتیجه‌ها تمام شده است'],
            ] as [$label, $value, $note])
                <x-ui.card class="!p-4">
                    <div class="text-xs text-muted">{{ $label }}</div>
                    <div class="text-xl font-bold text-ink tabular-nums mt-1">{{ $value }}</div>
                    <div class="text-[11px] text-muted mt-1">{{ $note }}</div>
                </x-ui.card>
            @endforeach
        </div>
    </section>

    <x-ui.card class="space-y-3" data-visit-paths>
        <h2 class="rubric text-base">پس از هر گونه صفحه چه باز می‌شود</h2>
        <p class="text-[11px] text-muted">هر سطر گونۀ صفحه‌ای است که باز بوده و هر ستون آنچه پس از آن در همان نشست باز شده است؛ درصدها از جمع سطرند. نشست با نیم ساعت بی صفحۀ تازه تمام می‌شود. ورق زدن نتیجه‌ها و عوض کردن فیلترشان هم جست‌وجوی تازه شمرده می‌شود.</p>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[820px] border-separate border-spacing-[2px] text-[11px] text-center tabular-nums">
                <thead class="text-muted"><tr>
                    <th scope="col" class="text-start font-normal">از</th><th scope="col" class="font-normal">بار</th>
                    <th scope="col" class="font-normal">پایان نشست</th>
                    @foreach($kinds as $kind)<th scope="col" class="font-normal">{{ PageViews::TYPE_LABELS[$kind] ?? $kind }}</th>@endforeach
                </tr></thead>
                <tbody>
                    @foreach($paths as $from => $next)
                        @php $all = array_sum($next); @endphp
                        <tr>
                            <th scope="row" class="text-start font-normal text-ink pe-2 whitespace-nowrap">{{ PageViews::TYPE_LABELS[$from] ?? $from }}</th>
                            <td class="text-muted">{{ Fa::num($all) }}</td>
                            @foreach(['', ...$kinds] as $to)
                                @php $n = $next[$to] ?? 0; $deep = (int) round(($to === '' ? 40 : 85) * $n / $all); @endphp
                                <td class="h-7 rounded-[2px] {{ $deep > 50 ? 'text-paper' : 'text-ink' }}" title="{{ Fa::num($n) }} بار"
                                    style="background: color-mix(in srgb, var({{ $to === '' ? '--muted' : '--cinnabar' }}) {{ $n ? $deep + 5 : 0 }}%, var(--paper))">{{ $n ? $share($n, $all) : '' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.card>
@endif
