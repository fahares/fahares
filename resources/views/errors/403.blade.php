@extends('errors.layout')

@section('heading', __('دسترسی به این صفحه نیست'))
@section('message', __('این صفحه برای حساب شما باز نیست. اگر گمان می‌کنید باید باشد، با حساب دیگری وارد شوید یا با ما تماس بگیرید.'))
@section('actions')
    @guest
        <x-ui.btn :href="route('login')">{{ __('ورود') }}</x-ui.btn>
    @endguest
@endsection
