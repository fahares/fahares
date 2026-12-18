{{--
    A 5xx page, plain: it needs neither the database nor the built assets, since either may be what failed. The palette
    is that of resources/css/app.css, as in docker/down/index.html.
--}}
@php
    $status = isset($exception) && method_exists($exception, 'getStatusCode') ? $exception->getStatusCode() : 500;
    $locale = \App\Support\Locales::get();
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ $locale['dir'] ?? 'rtl' }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('heading') | {{ __('فهارس') }}</title>
<link rel="icon" type="image/png" sizes="32x32" href="/images/brand/shamseh-32.png">
<style>
    :root {
        color-scheme: light dark;
        --paper: #F4EFE4;
        --surface: #FBF8F1;
        --ink: #241F1A;
        --muted: #6B6257;
        --line: #DED4C2;
        --cinnabar: #A23A26;
        --on-cinnabar: #FBF8F1;
        --gold: #A8843F;
    }
    @media (prefers-color-scheme: dark) {
        :root {
            --paper: #171411;
            --surface: #211C18;
            --ink: #EDE6D8;
            --muted: #A89E8E;
            --line: #3A322A;
            --cinnabar: #E2826A;
            --on-cinnabar: #171411;
            --gold: #C9A45C;
        }
    }
    * { box-sizing: border-box; }
    html, body { min-height: 100%; margin: 0; }
    body {
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 16px;
        background: var(--paper);
        color: var(--ink);
        font-family: 'Vazirmatn', Tahoma, 'Segoe UI', system-ui, sans-serif;
        line-height: 1.9;
    }
    main {
        width: 100%;
        max-width: 540px;
        padding: 40px 32px 36px;
        background: var(--surface);
        border: 1px solid var(--line);
        border-top: 3px solid var(--gold);
        border-radius: 12px;
        text-align: center;
    }
    .brand { display: inline-flex; align-items: center; gap: 10px; color: inherit; text-decoration: none; }
    .brand img { width: 44px; height: 44px; }
    .logo { font-family: 'Noto Naskh Arabic', 'Vazirmatn', serif; font-size: 32px; font-weight: 700; line-height: 1.2; }
    .code { margin: 28px 0 4px; font-family: 'Noto Naskh Arabic', 'Vazirmatn', serif; font-size: 52px; font-weight: 700; line-height: 1; color: var(--cinnabar); }
    h1 { margin: 8px 0 0; font-size: 21px; }
    .jadval { width: 96px; height: 5px; margin: 18px auto; border-top: 1px solid var(--gold); border-bottom: 1px solid var(--gold); }
    p { margin: 0 0 10px; font-size: 15px; color: var(--muted); }
    .actions { margin-top: 24px; display: flex; flex-wrap: wrap; gap: 10px; justify-content: center; }
    .btn {
        display: inline-block;
        padding: 8px 20px;
        border: 1px solid var(--line);
        border-radius: 4px;
        background: transparent;
        color: var(--ink);
        font: inherit;
        font-size: 14px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
    }
    .btn:hover { border-color: var(--gold); }
    .btn.primary { background: var(--cinnabar); border-color: var(--cinnabar); color: var(--on-cinnabar); }
    .btn.primary:hover { opacity: .9; }
</style>
</head>
<body>
<main>
    <a class="brand" href="/{{ \App\Support\Locales::prefix() }}">
        <img src="/images/brand/shamseh-180.png" alt="" width="44" height="44">
        <span class="logo">{{ __('فهارس') }}</span>
    </a>
    <div class="code" aria-hidden="true">{{ \App\Support\Num::digits((string) $status) }}</div>
    <h1>@yield('heading')</h1>
    <div class="jadval" aria-hidden="true"></div>
    <p>@yield('message')</p>
    <div class="actions">
        <button type="button" class="btn primary" onclick="location.reload()">{{ __('تلاش دوباره') }}</button>
        <a class="btn" href="/{{ \App\Support\Locales::prefix() }}">{{ __('صفحۀ نخست') }}</a>
    </div>
</main>
</body>
</html>
