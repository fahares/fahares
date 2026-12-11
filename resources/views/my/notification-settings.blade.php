@extends('layouts.app')

@section('title', __('تنظیمات اعلان | فهارس'))

@section('content')
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-4">
    <div>
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ __('تنظیمات اعلان') }}</h1>
        <p class="mt-1 text-xs text-muted">{{ __('برای هر نوع اعلان، راه دریافت آن را انتخاب کنید. ایمیل‌ها به :email فرستاده می‌شوند.', ['email' => auth()->user()->email]) }}</p>
    </div>

    <x-web-push context="settings" />

    @if(isset($channels['telegram']))
        <div class="bg-surface rounded-sm border border-line p-4 text-sm flex flex-wrap items-center justify-between gap-3">
            @if(auth()->user()->telegram_chat_id)
                <p class="text-ink">{{ __('تلگرام شما وصل است. ستون «تلگرام» تعیین می‌کند کدام اعلان‌ها به آن برسد.') }}</p>
                <form action="{{ route('telegram.unlink') }}" method="POST">@csrf @method('DELETE')
                    <button type="submit" class="px-4 py-2 rounded-sm text-sm font-bold border border-line hover:bg-paper transition">{{ __('برداشتن اتصال تلگرام') }}</button>
                </form>
            @else
                <p class="text-ink">{{ __('اعلان‌ها را در تلگرام خودتان بگیرید: پس از زدن دکمه، در تلگرام «Start» را بزنید.') }}</p>
                <form action="{{ route('telegram.link') }}" method="POST" target="_blank">@csrf
                    <button type="submit" class="px-4 py-2 rounded-sm text-sm font-bold border border-line hover:bg-paper transition">{{ __('اتصال تلگرام') }}</button>
                </form>
            @endif
        </div>
    @endif

    <form action="{{ route('notifications.settings.save') }}" method="POST" class="bg-surface rounded-sm border border-line shadow-sm overflow-hidden">
        @csrf
        @if(count($languages) > 1)
            <div class="p-4 border-b border-line flex flex-wrap items-center gap-3 text-sm">
                <label for="locale" class="font-bold text-ink">{{ __('زبان ایمیل‌ها و اعلان‌ها') }}</label>
                <select name="locale" id="locale" class="rounded-sm border border-line bg-paper px-3 py-1.5 text-sm">
                    @foreach($languages as $code => $name)
                        <option value="{{ $code }}" lang="{{ $code }}" @selected(auth()->user()->preferredLocale() === $code)>{{ $name }}</option>
                    @endforeach
                </select>
                <span class="text-xs text-muted">{{ __('زبان سایت هم با آن عوض می‌شود.') }}</span>
            </div>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-paper text-xs text-muted">
                    <tr>
                        <th class="p-4 text-start font-bold">{{ __('نوع اعلان') }}</th>
                        @foreach($channels as $key => $label)
                            <th class="p-4 text-center font-bold whitespace-nowrap">{{ __($label) }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach($types as $type => $definition)
                        <tr>
                            <td class="p-4 text-ink">{{ __($definition['label']) }}@if(! empty($definition['locked']))<span class="block text-xs text-muted">{{ __('اعلان امنیتی؛ خاموش نمی‌شود.') }}</span>@elseif(! empty($definition['required']))<span class="block text-xs text-muted">{{ __('در «پیام‌ها»ی سایت همیشه می‌رسد.') }}</span>@endif</td>
                            @foreach($channels as $key => $label)
                                <td class="p-4 text-center">
                                    @if(array_key_exists($key, $definition['channels']))
                                        <input type="checkbox" name="enabled[{{ $type }}][{{ $key }}]" value="1" @checked($enabled[$type][$key]) @disabled(! empty($definition['locked']) || in_array($key, $definition['required'] ?? [], true)) aria-label="{{ __($definition['label']) }}: {{ __($label) }}"
                                            class="w-4 h-4 rounded border-stone-300 dark:border-stone-600 text-cinnabar focus:ring-cinnabar">
                                    @else
                                        <span class="text-stone-300 dark:text-stone-600">—</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="p-4 border-t border-line flex justify-end">
            <button type="submit" class="px-5 py-2.5 bg-cinnabar text-on-cinnabar hover:opacity-90 rounded-sm text-sm font-bold transition">{{ __('ذخیره') }}</button>
        </div>
    </form>
</div>
@endsection
