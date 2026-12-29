@extends('layouts.admin')

@section('title', $label)
@section('page_title', $label)
@section('breadcrumb')
    <a href="{{ route('admin.mail.emails.index') }}" class="hover:text-cinnabar">همۀ ایمیل‌ها</a>
    <span>/</span>
    <span>{{ $label }}</span>
@endsection

@php
    $editor = \App\Notifications\EmailTexts::class;
    $here = ['email' => $email, 'locale' => $locale];
@endphp

@section('content')
@if(count($locales) > 1)
    <x-admin.tabs :options="array_map(fn ($code) => ['label' => config('locales.supported')[$code]['name'], 'active' => $code === $locale,
        'url' => route('admin.mail.emails.show', ['email' => $email, 'locale' => $code])], $locales)" />
@endif

<div class="grid gap-6 text-[13px] {{ $texts ? 'xl:grid-cols-2' : '' }}">
    @if($texts)
        <x-ui.card class="self-start">
            <form action="{{ route('admin.mail.emails.update', $here) }}" method="POST" class="space-y-4">
                @csrf
                @method('PUT')
                @error('body')
                    <x-admin.notice tone="error">
                        @foreach($errors->get('body') as $error)<p>{{ $error }}</p>@endforeach
                    </x-admin.notice>
                @enderror
                @foreach($editor::fields($email) as $field)
                    @php $value = old($field, $texts['now'][$field]); @endphp
                    <x-admin.field :label="$editor::FIELD_LABELS[$field]" :for="$field" :error="$field === 'body' ? null : $field">
                        @if(in_array($field, ['body', 'after'], true))
                            <textarea name="{{ $field }}" id="{{ $field }}" rows="{{ $field === 'body' ? 7 : 3 }}" maxlength="{{ $editor::MAX[$field] }}" class="admin-field w-full leading-7">{{ $value }}</textarea>
                        @else
                            <input type="text" name="{{ $field }}" id="{{ $field }}" value="{{ $value }}" maxlength="{{ $editor::MAX[$field] }}" class="admin-field w-full">
                        @endif
                    </x-admin.field>
                @endforeach
                <div class="text-xs text-muted leading-6 space-y-1">
                    @if($tokens = $editor::EMAILS[$email]['tokens'])
                        <p>این نشانه‌ها هنگام فرستادن پر می‌شوند:
                            @foreach($tokens as $token => $meaning)<code class="px-1 bg-paper border border-line">{{ $token }}</code> {{ $meaning }}{{ in_array($token, $editor::EMAILS[$email]['required'], true) ? ' (باید بماند)' : '' }}{{ $loop->last ? '.' : '، ' }}@endforeach
                        </p>
                    @endif
                    <p>هر سطر یک بند ایمیل است. خانۀ خالی یعنی متن پیش‌فرض. نشانی دکمه را سایت می‌گذارد.</p>
                    @if($editor::EMAILS[$email]['kind'] === 'notice')
                        <p>عنوان، موضوع ایمیل هم هست، و همین متن در اعلان داخل سایت نیز می‌آید.</p>
                    @endif
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.btn type="submit" variant="primary">ذخیره</x-ui.btn>
                    <x-ui.btn type="submit" :formaction="route('admin.mail.emails.preview', $here)" formtarget="mail-preview">پیش‌نمایش بی ذخیره</x-ui.btn>
                    @if($texts['written'])
                        <x-ui.btn type="submit" name="reset" value="1" onclick="return confirm('متن ویرایش‌شدۀ این ایمیل پاک شود و متن پیش‌فرض برگردد؟')">بازگشت به پیش‌فرض</x-ui.btn>
                    @endif
                </div>
            </form>
        </x-ui.card>
    @endif

    <x-ui.card class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="rubric text-base">پیش‌نمایش با دادۀ نمونه</h2>
            <form action="{{ route('admin.mail.emails.test', $here) }}" method="POST">
                @csrf
                <x-ui.btn type="submit" size="sm">فرستادن آزمایشی به خودم</x-ui.btn>
            </form>
        </div>
        <p class="text-xs text-muted">ایمیل آزمایشی با متن ذخیره‌شده به <span dir="ltr">{{ auth()->user()->email }}</span> فرستاده می‌شود. پیوندهای شخصی آن (تأیید، بازیابی، لغو اشتراک) نمونه‌اند و کاری نمی‌کنند.</p>
        <iframe name="mail-preview" src="{{ route('admin.mail.emails.preview', $here) }}" title="پیش‌نمایش ایمیل" class="w-full h-[720px] border border-line bg-white"></iframe>
    </x-ui.card>
</div>
@endsection
