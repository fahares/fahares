@props(['popover' => true])

{{-- What the search box understands, which no one finds by chance (backlog item 83, phase 8); on the search page a
     popover at the end of the hint line under the box, placed by that line (relative) so that on a phone it starts at
     the line's right edge and stays on the screen (step 14.472); on the home page a panel that opens under the examples --}}
<details {{ $attributes->class(['text-ink/80']) }}>
    <summary class="cursor-pointer list-none text-cinnabar hover:underline">{{ __('راهنمای جست‌وجو') }}</summary>
    <div @class([
        'bg-surface border border-line text-start leading-6',
        'absolute z-30 mt-2 w-[min(22rem,85vw)] start-0 shadow-xl p-4 space-y-2' => $popover,
        'mt-3 p-4 sm:p-5 grid gap-x-8 gap-y-2 sm:grid-cols-2 text-xs sm:text-sm' => ! $popover,
    ])>
        <p><b>{{ __('عبارت دقیق') }}</b> {{ __('در گیومه:') }} <code dir="rtl">"{{ __('شرح لمعه') }}"</code>، <code dir="rtl">«{{ __('شرح لمعه') }}»</code> {{ __('یا هر گیومۀ دیگر') }}</p>
        <p><b>{{ __('بی این واژه') }}</b> {{ __('با خط تیره پیش از آن:') }} <code dir="rtl">{{ __('شرح -حاشیه') }}</code></p>
        <p><b>{{ __('این یا آن') }}</b> {{ __('با خط عمودی:') }} <code dir="rtl">{{ __('کافی | شافی') }}</code></p>
        <p><b>{{ __('با هم:') }}</b> <code dir="rtl">"{{ __('شرح لمعه') }}" -{{ __('حاشیه') }}</code></p>
        <p><b>{{ __('شمارۀ نسخه:') }}</b> <code dir="rtl">{{ __('مجلس ۱۱۸۹') }}</code></p>
        <p><b>{{ __('صفحۀ فهرست:') }}</b> <code dir="rtl">{{ __('مرعشی ج ۳۳ ص ۲۹۴') }}</code>، <code dir="rtl">{{ __('ذریعه ج ۳ ص ۴۰۲') }}</code></p>
        <p><b>{{ __('فقط یک فیلد') }}</b> {{ __('(کاتب، پدیدآور، آغاز و انجام…): از «جست‌وجوی عبارت در»:where.', ['where' => $popover ? '' : ' ' . __('در صفحۀ نتایج')]) }}</p>
        <p><b>{{ __('چند فیلد با هم') }}</b> {{ __('(کاتب «محمد» و محل کتابت «اصفهان»): از «جست‌وجو در چند فیلد با هم»:where.', ['where' => $popover ? '' : ' ' . __('در همان صفحه')]) }}</p>
        <p @class(['text-muted', 'sm:col-span-2' => ! $popover])>{{ __('ارقام فارسی و لاتین، «ي/ی» و «ك/ک»، و «ال» یکسان شمرده می‌شوند.') }}</p>
    </div>
</details>
