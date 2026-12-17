@extends('errors.layout')

@section('heading', __('این صفحه پیدا نشد'))
@section('message', __('نشانی‌ای که باز کرده‌اید در فهارس نیست: شاید نادرست نوشته شده، یا رکوردی که به آن اشاره می‌کرد با رکورد دیگری یکی شده یا برداشته شده است. نام اثر، مؤلف یا کتابخانه را جست‌وجو کنید.'))
@section('search', '1')
@section('footnote')
    {!! __('اگر این نشانی را از جایی در خود فهارس گرفته‌اید، از راه :link خبر دهید تا درستش کنیم.', ['link' => '<a href="' . e(route('contact')) . '" class="text-cinnabar hover:underline">' . e(__('صفحۀ تماس')) . '</a>']) !!}
@endsection
