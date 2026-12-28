{{-- The hidden fields of App\Support\FormGuard: the time the form was made, and a honeypot people do not see --}}
<input type="hidden" name="started" value="{{ \App\Support\FormGuard::stamp() }}">
<div class="hidden" aria-hidden="true"><label>{{ __('وب‌سایت') }} <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
