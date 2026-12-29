{{-- The review connector's sign-in (step 14.892): the reviewer lets an assistant act in their name, or refuses --}}
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>اجازۀ اتصال دستیار — فهارس</title>
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-stone-100 p-4 text-stone-900">
    <main class="mx-auto mt-16 max-w-md rounded-lg border border-stone-300 bg-white p-6">
        <h1 class="text-xl font-bold">اجازۀ اتصال «{{ $client->name }}»</h1>
        <p class="mt-4 leading-7">
            این برنامه می‌خواهد به نام شما ({{ $user->name }}) به میز داوری پیشنهادهای فهارس وصل شود. با این اجازه می‌تواند
            پیشنهادها و رکوردها را بخواند و، پس از تأیید شما در هر مورد، پیشنهادی را تأیید یا رد کند، رکوردی را ویرایش یا
            دو رکورد را ادغام کند.
        </p>
        @php($redirectUri = request()->query('redirect_uri', $client->redirect_uris[0] ?? null))
        @if ($redirectUri)
            <p class="mt-3 break-all text-sm text-stone-600" dir="ltr">{{ $redirectUri }}</p>
        @endif
        <p class="mt-3 text-sm text-stone-600">اگر خودتان این اتصال را آغاز نکرده‌اید، رد کنید.</p>

        <div class="mt-6 flex gap-3">
            <form method="POST" action="{{ route('passport.authorizations.approve') }}" class="flex-1">
                @csrf
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit" class="w-full rounded bg-stone-900 px-4 py-2 text-white">اجازه می‌دهم</button>
            </form>
            <form method="POST" action="{{ route('passport.authorizations.deny') }}" class="flex-1">
                @csrf
                @method('DELETE')
                <input type="hidden" name="state" value="{{ $request->state }}">
                <input type="hidden" name="client_id" value="{{ $client->id }}">
                <input type="hidden" name="auth_token" value="{{ $authToken }}">
                <button type="submit" class="w-full rounded border border-stone-400 px-4 py-2">رد می‌کنم</button>
            </form>
        </div>
    </main>
</body>
</html>
