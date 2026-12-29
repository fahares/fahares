@extends('layouts.admin')

@section('title', 'هویت سایت')
@section('page_title', 'هویت سایت')
@section('page_actions')
    <x-ui.btn :href="route('home')" target="_blank" size="sm">دیدن سایت ↗</x-ui.btn>
@endsection

@php
    use App\Support\SiteIdentity;
    $input = 'admin-field w-full';
@endphp

@section('content')
<div class="space-y-6 text-[13px]">

    <p class="text-muted max-w-3xl leading-7">عنوان، معرفی، لوگو و راه‌های تماسی که سایت همه‌جا خود را با آن‌ها نشان می‌دهد. تغییرها بی‌درنگ روی سایت دیده می‌شوند، ولی گوگل و پیام‌رسان‌ها ممکن است تا مدتی نسخۀ پیشین را نشان دهند.</p>

    @if($errors->any())
        <x-admin.notice tone="error" class="space-y-1">
            @foreach($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </x-admin.notice>
    @endif
    @if($staleShareImage)
        <x-admin.notice tone="warn">عنوان را عوض کرده‌اید، ولی عنوان پیشین روی تصویر اشتراک‌گذاری نوشته شده است. تصویر تازه‌ای بارگذاری کنید.</x-admin.notice>
    @endif

    <form action="{{ route('admin.identity.update') }}" method="POST" enctype="multipart/form-data" class="space-y-6">
        @csrf
        @method('PUT')

        <x-ui.card class="space-y-4">
            <h2 class="rubric text-lg">عنوان و معرفی</h2>
            <p class="text-xs text-muted leading-6">عنوان در زبانۀ مرورگر، کنار لوگو، صفحۀ خانه، پانویس، ورود، ایمیل‌ها و نتیجۀ گوگل می‌آید؛ جملۀ معرفی در پانویس و توضیح نتیجۀ گوگل. خانۀ خالی یعنی متن پیش‌فرض (که کم‌رنگ نشان داده شده). اگر عنوان را عوض کنید و جملۀ معرفی خالی باشد، عنوان تازه خودبه‌خود در آن می‌نشیند. عنوان هر زبان را جدا عوض کنید.</p>
            @foreach($locales as $code => $locale)
                <div class="grid gap-4 {{ $loop->first ? '' : 'border-t border-line pt-4' }}">
                    <x-admin.field :label="'عنوان، ' . $locale['name']" :for="'tagline_' . $code" :error="'texts.' . $code . '.tagline'">
                        <input type="text" name="texts[{{ $code }}][tagline]" id="tagline_{{ $code }}" maxlength="100" lang="{{ $code }}" dir="{{ $locale['dir'] }}" class="{{ $input }}" placeholder="{{ $locale['tagline']['default'] }}" value="{{ old("texts.$code.tagline", $locale['tagline']['value']) }}">
                    </x-admin.field>
                    <x-admin.field :label="'جملۀ معرفی، ' . $locale['name']" :for="'introduction_' . $code" :error="'texts.' . $code . '.introduction'">
                        <textarea name="texts[{{ $code }}][introduction]" id="introduction_{{ $code }}" rows="3" maxlength="400" lang="{{ $code }}" dir="{{ $locale['dir'] }}" class="{{ $input }} leading-7" placeholder="{{ $locale['introduction']['default'] }}">{{ old("texts.$code.introduction", $locale['introduction']['value']) }}</textarea>
                    </x-admin.field>
                </div>
            @endforeach
        </x-ui.card>

        <x-ui.card class="space-y-4">
            <h2 class="rubric text-lg">تصویرها</h2>
            <div class="grid gap-6 md:grid-cols-2">
                <div class="space-y-3">
                    <x-admin.field label="لوگو" for="logo" error="logo" hint="تصویر مربع، ۵۱۲ تا ۴۰۹۶ پیکسل، PNG با زمینۀ شفاف بهتر است؛ حداکثر ۴ مگابایت. اندازه‌های لازم برای سربرگ، نماد مرورگر، ایمیل و اعلان‌ها خودکار ساخته می‌شود.">
                        <input type="file" name="logo" id="logo" accept="image/png,image/webp,image/jpeg" class="{{ $input }}">
                    </x-admin.field>
                    <div class="flex items-end gap-4" data-logo-preview>
                        @foreach([256 => 96, 64 => 48, 32 => 24] as $size => $shown)
                            <img src="{{ SiteIdentity::logo($size) }}" alt="لوگوی کنونی" width="{{ $shown }}" height="{{ $shown }}">
                        @endforeach
                        <span class="bg-[#2A2420] p-2"><img src="{{ SiteIdentity::logo(64) }}" alt="لوگوی کنونی روی زمینۀ تیره" width="48" height="48"></span>
                    </div>
                    @if(SiteIdentity::hasOwnLogo())
                        <label class="inline-flex items-center gap-2"><input type="checkbox" name="reset_logo" value="1"> بازگشت به لوگوی پیش‌فرض (شمسه)</label>
                    @endif
                </div>
                <div class="space-y-3">
                    <x-admin.field label="تصویر اشتراک‌گذاری" for="share_image" error="share_image" hint="تصویری که تلگرام، واتساپ و شبکه‌های اجتماعی کنار پیوند سایت نشان می‌دهند. دست‌کم ۱۲۰۰ در ۶۳۰ پیکسل؛ تصویر با نسبت دیگر از میانه بریده می‌شود. حداکثر ۴ مگابایت.">
                        <input type="file" name="share_image" id="share_image" accept="image/png,image/webp,image/jpeg" class="{{ $input }}">
                    </x-admin.field>
                    <img src="{{ SiteIdentity::shareImage() }}" alt="تصویر اشتراک‌گذاری کنونی" width="1200" height="630" class="w-full max-w-sm h-auto border border-line">
                    @if(SiteIdentity::stored('share_image'))
                        <label class="inline-flex items-center gap-2"><input type="checkbox" name="reset_share_image" value="1"> بازگشت به تصویر پیش‌فرض</label>
                    @endif
                </div>
            </div>
        </x-ui.card>

        <x-ui.card class="space-y-4">
            <h2 class="rubric text-lg">راه‌های تماس</h2>
            <x-admin.field label="ایمیل سایت" for="email" error="email" hint="در پانویس، «تماس با ما» و پیام‌های خطا نشان داده می‌شود. این خانه صندوق نامه را جابه‌جا نمی‌کند: نشانی تازه باید از پیش روی سرور ایمیل ساخته شده باشد.">
                <input type="email" name="email" id="email" dir="ltr" maxlength="100" class="{{ $input }} max-w-md" placeholder="{{ config('contact.email') }}" value="{{ old('email', $email) }}">
            </x-admin.field>
            <div class="space-y-3">
                <p class="font-bold text-ink">تلفن‌های «تماس با ما»</p>
                <p class="text-xs text-muted leading-6">شماره با + و کد کشور. برای برداشتن یک شماره خانه‌اش را خالی کنید؛ اگر همه خالی باشند، شماره‌های پیش‌فرض برمی‌گردند.</p>
                @foreach($phones as $i => $phone)
                    @php $row = old("phones.$i", $phone); @endphp
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-[1.3fr_1fr_1fr_auto] items-center {{ $loop->first ? '' : 'border-t border-line pt-3 lg:border-0 lg:pt-0' }}">
                        <input type="text" name="phones[{{ $i }}][number]" dir="ltr" class="{{ $input }}" placeholder="+98…" aria-label="شمارۀ تلفن" value="{{ $row['number'] ?? '' }}">
                        <input type="text" name="phones[{{ $i }}][label]" maxlength="50" class="{{ $input }}" placeholder="نام، مانند «ایران»" aria-label="نام شماره" value="{{ $row['label'] ?? '' }}">
                        <input type="text" name="phones[{{ $i }}][eitaa]" dir="ltr" maxlength="41" class="{{ $input }}" placeholder="نام کاربری ایتا" aria-label="نام کاربری ایتا" value="{{ $row['eitaa'] ?? '' }}">
                        <span class="flex gap-4">
                            <label class="inline-flex items-center gap-1.5"><input type="checkbox" name="phones[{{ $i }}][whatsapp]" value="1" @checked($row['whatsapp'] ?? false)> واتساپ</label>
                            <label class="inline-flex items-center gap-1.5"><input type="checkbox" name="phones[{{ $i }}][telegram]" value="1" @checked($row['telegram'] ?? false)> تلگرام</label>
                        </span>
                    </div>
                @endforeach
            </div>
            <p class="text-xs text-muted">کانال تلگرام سایت در <a href="{{ route('admin.announcements.index') }}" class="text-cinnabar hover:underline">اعلان‌های سایت</a> تعیین می‌شود.</p>
        </x-ui.card>

        <x-ui.btn type="submit" variant="primary">ذخیره</x-ui.btn>
    </form>

    <x-ui.card class="space-y-2">
        <h2 class="rubric text-base">آنچه از اینجا عوض نمی‌شود</h2>
        <ul class="list-disc ps-5 leading-7 text-muted">
            <li>نام «فهارس»، که در صدها جملۀ سایت آمده است.</li>
            <li>متن <a href="{{ route('admin.pages.edit', 'about') }}" class="text-cinnabar hover:underline">«دربارۀ ما»</a> و امضا و پانویس <a href="{{ route('admin.mail.index') }}" class="text-cinnabar hover:underline">ایمیل‌ها</a>، که صفحۀ خود را دارند.</li>
            <li>صفحه‌های خطای سرور و «موقتاً در دسترس نیست»، راهنمای ربات‌ها (<code dir="ltr">llms.txt</code>) و توضیح گیت‌هاب و کانال تلگرام.</li>
        </ul>
    </x-ui.card>
</div>
@endsection
