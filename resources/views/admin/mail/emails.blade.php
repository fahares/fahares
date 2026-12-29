@extends('layouts.admin')

@section('title', 'همۀ ایمیل‌ها')
@section('page_title', 'قالب ایمیل‌ها')

@section('content')
@include('admin.mail.tabs')
<div class="space-y-6 text-[13px]">
    <p class="text-muted max-w-3xl leading-7">هر ایمیلی که سایت می‌فرستد. همه پیش‌نمایش و ارسال آزمایشی دارند. متن آن‌ها که «ویرایش‌پذیر» است، همین‌جا عوض می‌شود؛ متن بقیه از داده ساخته می‌شود و در کد است.</p>

    @foreach(\App\Notifications\EmailSamples::GROUPS as $group => $title)
        <section class="space-y-2">
            <h2 class="rubric text-base">{{ $title }}</h2>
            <x-admin.table>
                <x-slot:head>
                    <x-admin.th class="w-1/2">ایمیل</x-admin.th>
                    <x-admin.th>فرستادن</x-admin.th>
                    <x-admin.th>متن</x-admin.th>
                </x-slot:head>
                @foreach($emails[$group] as $email => $e)
                    <x-admin.row>
                        <x-admin.cell main>
                            <a href="{{ route('admin.mail.emails.show', $email) }}" class="font-bold text-ink hover:text-cinnabar">{{ $e['label'] }}</a>
                        </x-admin.cell>
                        <x-admin.cell label="فرستادن">{{ match ($e['default']) { null => 'همیشه', true => 'روشن، تا کاربر خاموشش کند', false => 'خاموش، تا کاربر روشنش کند' } }}</x-admin.cell>
                        <x-admin.cell label="متن">
                            @if($e['edited'])
                                <x-ui.chip tone="accent">ویرایش‌شده</x-ui.chip>
                            @elseif($e['editable'])
                                <x-ui.chip tone="good">ویرایش‌پذیر</x-ui.chip>
                            @else
                                <span class="text-muted">فقط پیش‌نمایش</span>
                            @endif
                        </x-admin.cell>
                    </x-admin.row>
                @endforeach
            </x-admin.table>
        </section>
    @endforeach
</div>
@endsection
