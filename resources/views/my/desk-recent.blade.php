{{-- The desk's recent views (step 14.561): the last hundred records and source pages the reader opened, by day. --}}
@php
    use App\Support\Num;
    use App\Support\LocalDate;
    $types = \App\Models\Bookmark::TYPES;
    $day = function ($at) {
        $at = $at->copy()->timezone(LocalDate::TIMEZONE);
        $today = now(LocalDate::TIMEZONE)->startOfDay();

        return match (true) {
            $at >= $today => __('امروز'),
            $at >= $today->copy()->subDay() => __('دیروز'),
            default => LocalDate::format($at, 'long'),
        };
    };
@endphp
<div class="space-y-4" data-desk-recent>
    @if($views->isNotEmpty())
        <div class="flex items-center gap-2 text-xs text-muted">
            <p>{{ __('صفحه‌های نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و منابع که دیده‌اید؛ :count بازدید آخر نگه داشته می‌شود.', ['count' => Num::num(\App\Models\RecentView::KEEP)]) }}</p>
            <form method="post" action="{{ route('desk.recent.clear') }}" class="ms-auto" onsubmit="return confirm('{{ __('تاریخچۀ بازدیدها پاک شود؟') }}')">
                @csrf @method('DELETE')
                <button class="hover:text-red-600 whitespace-nowrap">{{ __('پاک کردن تاریخچه') }}</button>
            </form>
        </div>
        @foreach($views->groupBy(fn ($v) => $day($v->viewed_at)) as $label => $group)
            <section class="space-y-1.5">
                <h2 class="text-xs font-bold text-muted">{{ $label }}</h2>
                <ul class="bg-surface rounded-sm border border-line divide-y divide-line">
                    @foreach($group as $v)
                        <li class="flex items-center gap-3 px-4 py-2.5" data-recent-row>
                            <span class="text-[11px] text-cinnabar font-bold w-20 shrink-0">{{ __($types[$v->type()][1]) }}</span>
                            <div class="min-w-0 flex-1">
                                <a href="{{ $v->row['url'] }}" class="block text-sm font-bold text-ink hover:text-cinnabar truncate">{{ $v->row['title'] }}</a>
                                @if($v->row['sub'])<p class="text-xs text-muted truncate">{{ $v->row['sub'] }}</p>@endif
                            </div>
                            <span class="text-[11px] text-muted shrink-0">{{ Num::digits($v->viewed_at->copy()->timezone(LocalDate::TIMEZONE)->format('H:i')) }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    @else
        <p class="bg-surface p-8 rounded-sm border border-line text-center text-sm text-muted">
            {{ __('هنوز بازدیدی ثبت نشده است. صفحه‌های نسخه‌ها، آثار، اشخاص، کتابخانه‌ها و منابع که ببینید، اینجا می‌آیند.') }}
        </p>
    @endif
</div>
