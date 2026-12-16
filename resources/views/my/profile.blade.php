@extends('layouts.app')

@section('title', __('حساب من | فهارس'))

@section('content')
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
    <div>
        <h1 class="font-naskh text-2xl sm:text-3xl font-bold text-ink leading-relaxed">{{ __('حساب من') }}</h1>
        <p class="mt-1 text-xs text-muted">{{ $user->name }} · <span class="dir-ltr inline-block">{{ $user->email }}</span></p>
    </div>

    <x-ui.card class="space-y-5">
        <h2 class="rubric text-lg">{{ __('مشخصات') }}</h2>
        @php $field = 'w-full px-3 py-2.5 rounded-sm border border-line-strong bg-paper text-ink text-sm focus:border-cinnabar focus:ring-4 focus:ring-cinnabar/15 transition outline-none'; @endphp
        <form action="{{ route('profile.update') }}" method="POST" class="space-y-4">
            @csrf
            @include('auth.partials.name-field', ['value' => $user->name, 'inputClass' => $field])
            <div class="space-y-1">
                <label for="affiliation" class="block text-xs font-bold text-ink">{{ __('وابستگی دانشگاهی / حوزوی / پژوهشی') }} <span class="text-muted font-normal">{{ __('(اختیاری)') }}</span>:</label>
                <input type="text" id="affiliation" name="affiliation" value="{{ old('affiliation', $user->affiliation) }}" maxlength="255" class="{{ $field }}">
            </div>
            @include('auth.partials.phone-field', ['value' => $user->phone, 'inputClass' => $field])
            <x-ui.btn type="submit" variant="primary">{{ __('ذخیرۀ مشخصات') }}</x-ui.btn>
        </form>
    </x-ui.card>

    <x-ui.card class="space-y-5">
        <h2 class="rubric text-lg">{{ __('تصویر کاربر') }}</h2>
        <div class="flex flex-col sm:flex-row sm:items-center gap-5">
            <x-ui.avatar :user="$user" size="xl" />
            <div class="space-y-3 text-xs sm:text-sm text-ink/85 leading-6 min-w-0">
                <p class="m-0">
                    @switch($user->avatar_source)
                        @case('upload') {{ __('تصویری که خودتان بارگذاری کرده‌اید.') }} @break
                        @case('google') {{ __('رونوشت تصویر حساب گوگل شما؛ با هر ورود با گوگل تازه می‌شود.') }} @break
                        @default {{ __('هنوز تصویری ندارید و نشان سادۀ «بی‌تصویر» به‌جای آن می‌آید. می‌توانید تصویری بارگذاری کنید.') }}
                    @endswitch
                </p>
                <p class="m-0 text-muted text-xs">
                    {{ __('تصویر شما در صفحه‌های عمومی فقط کنار پیشنهادهایی می‌آید که اجازۀ نمایش نامتان را داده‌اید.') }}
                    {{ __('تصویر به‌شکل مربع از میانه برش داده و کوچک می‌شود.') }}
                </p>
            </div>
        </div>

        <form action="{{ route('profile.avatar') }}" method="POST" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2 pt-4 border-t border-line">
            @csrf
            <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif" required
                class="flex-1 min-w-0 text-xs text-ink file:me-3 file:px-3 file:py-2 file:rounded-sm file:border file:border-line-strong file:bg-surface file:text-ink file:font-semibold file:cursor-pointer">
            <x-ui.btn type="submit" variant="primary">{{ __('بارگذاری تصویر') }}</x-ui.btn>
        </form>
        @error('avatar')
            <p class="text-xs text-red-600 dark:text-red-400 -mt-3">{{ $message }}</p>
        @enderror
        <p class="text-[11px] text-muted -mt-3">{{ __('JPG، PNG، WebP یا GIF، تا ۵ مگابایت.') }}</p>

        @if($user->avatar_path)
            <form action="{{ route('profile.avatar.destroy') }}" method="POST" onsubmit="return confirm('{{ __('تصویر برداشته شود؟') }}')">
                @csrf
                @method('DELETE')
                <x-ui.btn type="submit" variant="ghost" class="!px-0">{{ __('برداشتن تصویر') }}</x-ui.btn>
            </form>
        @endif
    </x-ui.card>

    <x-ui.card id="search-history" class="space-y-3 scroll-mt-24">
        <h2 class="rubric text-lg">{{ __('سابقۀ جست‌وجو') }}</h2>
        <p class="text-xs sm:text-sm text-ink/85 leading-6 m-0">
            {{ __('جست‌وجوهایی که در فهارس می‌کنید، با حسابتان نگه داشته می‌شود تا ببینیم پژوهشگران چه می‌جویند و کجا جست‌وجو آن‌ها را به نتیجه نمی‌رساند، و جست‌وجو را بهتر کنیم.') }}
            {{ __('این سابقه فقط در آمار مدیران سایت دیده می‌شود و هیچ‌جا منتشر نمی‌شود. اگر خاموشش کنید، جست‌وجوهایتان بی‌نام شمرده می‌شود و سابقۀ پیشین هم از حسابتان جدا می‌شود.') }}
        </p>
        <form action="{{ route('profile.search-history') }}" method="POST" class="flex flex-wrap items-center gap-3">
            @csrf
            <input type="hidden" name="search_history" value="{{ $user->search_history ? 0 : 1 }}">
            <span class="text-xs text-muted">{{ __('اکنون:') }} <b class="text-ink">{{ __($user->search_history ? 'روشن' : 'خاموش') }}</b></span>
            <x-ui.btn type="submit" size="sm">{{ __($user->search_history ? 'خاموش کردن' : 'روشن کردن') }}</x-ui.btn>
        </form>
    </x-ui.card>

    <div class="flex flex-wrap gap-2 text-xs">
        <x-ui.btn :href="route('my.suggestions')">{{ __('پیشنهادهای من') }}</x-ui.btn>
        <x-ui.btn :href="route('notifications.settings')">{{ __('تنظیمات اعلان') }}</x-ui.btn>
    </div>
</div>
@endsection
