<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ \App\Support\Locales::get()['dir'] }}" @if($localeFont = \App\Support\Locales::get()['font'] ?? null)style="--font-sans: '{{ $localeFont['family'] }}', 'Vazirmatn', ui-sans-serif, system-ui, sans-serif" @endif x-data="{ darkMode: document.documentElement.classList.contains('dark') }" :class="{ 'dark': darkMode }">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', \App\Support\SiteIdentity::title())</title>
    <meta name="description" content="@yield('meta_description', \App\Support\SiteIdentity::introduction())">
    @php
        // A page its language does not ask search engines to index says so, unless the page said more itself (step 14.641)
        $robots = $__env->yieldContent('robots');
        if ($robots === '' && ! \App\Support\Indexing::inLanguage(app()->getLocale())) {
            $robots = 'noindex, follow';
        }
        $indexed = ! str_contains($robots, 'noindex');
    @endphp
    @if($robots !== '')<meta name="robots" content="{!! $robots !!}">@endif
    {{-- One address per page for search engines (backlog item 72): none on a page that is not indexed --}}
    @if($indexed)<link rel="canonical" href="@yield('canonical', \App\Support\Indexing::canonical())">@endif
    @if($indexed)
        {{-- The same page in the other languages that index it; a noindex page is in no group --}}
        @foreach(\App\Support\Indexing::hreflangs() as $hreflang => $href)
    <link rel="alternate" hreflang="{{ $hreflang }}" href="{{ $href }}">
        @endforeach
    @endif

    <!-- Open Graph / Facebook -->
    <meta property="og:site_name" content="{{ \App\Support\SiteIdentity::name() }}">
    <meta property="og:title" content="@yield('title', \App\Support\SiteIdentity::title())">
    <meta property="og:description" content="@yield('meta_description', \App\Support\SiteIdentity::introduction())">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:image" content="@yield('og_image', \App\Support\SiteIdentity::shareImage())">
    @hasSection('og_image')@else
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    @endif
    <meta property="og:locale" content="{{ \App\Support\Locales::get()['og_locale'] }}">

    <!-- Twitter Card -->
    <meta name="twitter:card" content="{{ $__env->hasSection('og_image') ? 'summary' : 'summary_large_image' }}">
    <meta name="twitter:title" content="@yield('title', \App\Support\SiteIdentity::title())">
    <meta name="twitter:description" content="@yield('meta_description', \App\Support\SiteIdentity::introduction())">
    <meta name="twitter:image" content="@yield('og_image', \App\Support\SiteIdentity::shareImage())">

    @stack('structured_data')
    
    <!-- Theme Initialization (Prevent FOUC and honor user/system preference) -->
    <script>
        if (localStorage.getItem('theme') === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark');
        } else {
            document.documentElement.classList.remove('dark');
        }
    </script>

    <!-- Favicon -->
    @unless(\App\Support\SiteIdentity::hasOwnLogo())<link rel="icon" type="image/x-icon" href="{{ \App\Support\VersionedAsset::url('favicon.ico') }}">@endunless

    <link rel="icon" type="image/png" sizes="32x32" href="{{ \App\Support\SiteIdentity::logo(32) }}">
    <link rel="icon" type="image/png" sizes="256x256" href="{{ \App\Support\SiteIdentity::logo(256) }}">
    <link rel="apple-touch-icon" href="{{ \App\Support\SiteIdentity::logo(180) }}">
    {{-- Lets iPhone and iPad add the site to the home screen, where browser notifications work (backlog item 25) --}}
    <link rel="manifest" href="{{ \App\Support\SiteIdentity::hasOwnLogo() ? route('manifest') : '/manifest.json' }}">
    <meta name="contact-email" content="{{ \App\Support\SiteIdentity::email() }}">
    <meta name="theme-color" content="#A23A26">
    @auth
        {{-- The edit mode of the record pages (backlog item 67), see the «edit» store in app.js --}}
        @if(\App\Support\EditMode::allowed(auth()->user()))<meta name="edit-mode" content="1">@endif
        @if(config('webpush.vapid.public_key'))
            <meta name="vapid-public-key" content="{{ config('webpush.vapid.public_key') }}">
        @endif
    @endauth
    
    <!-- Google Fonts: Vazirmatn for text, Noto Naskh Arabic for headings and work titles; a language may bring its own interface font (config/locales.php) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Noto+Naskh+Arabic:wght@500;700{!! $localeFont ? '&family=' . e($localeFont['google']) : '' !!}&family=Vazirmatn:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    
    @if($jsStrings = \App\Support\JsStrings::table())
        {{-- the scripts' text and digits in the page's language (resources/js/i18n.js) --}}
        <script>window.faharesI18n = @json($jsStrings, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);</script>
    @endif
    {{-- The overflow watch (step 14.881): a page that scrolls sideways on a phone reports itself; with its text for a guest only --}}
    <meta name="fahares-overflow" content="{{ route('visits.overflow', [], false) }}"@guest data-text @endguest>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')
</head>
<body class="bg-parchment-pattern min-h-screen flex flex-col font-sans selection:bg-cinnabar/20 selection:text-cinnabar">

    <!-- Advance notice of a planned maintenance (backlog item 136) -->
    <x-maintenance-notice />

    <!-- Main Navigation Header (Glassmorphic) -->
    <header class="sticky top-0 z-40 bg-surface/95 backdrop-blur-md border-b border-line transition-colors duration-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-20">
                
                <!-- Logo & Brand -->
                <div class="flex items-center gap-4">
                    {{-- The way home on wide screens, where the nav has no «صفحه نخست» link --}}
                    <a href="{{ route('home') }}" class="flex items-center gap-2 sm:gap-3 group shrink-0" title="{{ __('صفحه نخست') }}" aria-label="{{ __('فهارس، صفحه نخست') }}">
                        <img src="{{ \App\Support\SiteIdentity::logo(180) }}" alt="" width="48" height="48" class="h-10 w-10 sm:h-12 sm:w-12">
                        <div class="flex flex-col">
                            <div class="flex items-center gap-2">
                                <span class="font-naskh text-[28px] font-bold text-ink leading-none group-hover:text-cinnabar transition-colors">{{ __('فهارس') }}</span>
                            </div>
                            {{-- Under 34rem the buttons leave no room for the line (step 14.872): it was cut short, and in Arabic the name with it --}}
                            <span class="text-[11px] text-muted font-medium mt-1 max-[34rem]:hidden lg:hidden roomy:inline">{{ \App\Support\SiteIdentity::tagline() }}</span>
                        </div>
                    </a>
                </div>

                <!-- Desktop Navigation Links -->
                {{-- below «roomy» (resources/css/app.css: from xl, never in Arabic) the links sit closer, the actions are icons and the brand loses its second line: with the language button and «جریده» the bar ran under the logo (step 14.734) --}}
                <nav class="hidden lg:flex items-center gap-1 lg:gap-0 roomy:gap-1 text-sm lg:text-[13px] xl:text-sm font-semibold text-ink">
                    <a href="{{ route('search') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('search') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('جست‌وجو') }}
                    </a>
                    <a href="{{ route('subjects.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('subjects.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('موضوعات') }}
                    </a>
                    <a href="{{ route('libraries.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('libraries.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('کتابخانه‌ها و مراکز') }}
                    </a>
                    <a href="{{ route('catalogers.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('catalogers.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('فهرست‌نگاران') }}
                    </a>
                    <a href="{{ route('sources.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('sources.*', 'source-pages.*', 'source-items.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('منابع') }}
                    </a>
                    @if (config('app.posts_public'))
                    <a href="{{ route('posts.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('posts.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('جریده') }}
                    </a>
                    @endif
                    <a href="{{ route('contributions.index') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('contributions.*', 'contributors.*') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __(config('contributions.title')) }}
                    </a>
                    <a href="{{ route('insights') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('insights', 'insights.topic') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('آمار') }}
                    </a>
                    <a href="{{ route('about') }}" class="px-3 lg:px-1 xl:px-2 roomy:px-3 py-2 rounded-lg whitespace-nowrap hover:text-cinnabar hover:bg-paper transition {{ request()->routeIs('about') ? 'text-cinnabar bg-amber-50/60 dark:bg-amber-950/20' : '' }}">
                        {{ __('درباره ما') }}
                    </a>
                </nav>

                <!-- Actions: Dark Mode Toggle & Account -->
                {{-- From lg the nav takes the bar; below xl the actions shrink to icons so all the links fit (no «صفحه نخست»: the logo is the way home). The quick search has no button; Ctrl+K still opens it --}}
                <div class="flex items-center gap-2 sm:gap-3">
                    
                    {{-- Below lg the nav folds into the menu; the search page stays one tap away --}}
                    <a href="{{ route('search') }}"
                       class="lg:hidden inline-flex p-2 rounded-full border border-line-strong bg-paper text-ink/80 hover:border-gold hover:text-cinnabar transition shadow-sm {{ request()->routeIs('search') ? 'text-cinnabar border-gold' : '' }}"
                       title="{{ __('جست‌وجو') }}" aria-label="{{ __('جست‌وجو') }}">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    </a>

                    <x-ui.language-switch class="inline-flex items-center px-2.5 py-1.5 rounded-full border border-line-strong bg-paper text-xs font-bold text-ink/80 hover:border-gold hover:text-cinnabar transition shadow-sm whitespace-nowrap" />

                    <!-- Dark Mode Toggle Button -->
                    <button 
                        type="button" 
                        @click="darkMode = !darkMode; localStorage.setItem('theme', darkMode ? 'dark' : 'light'); document.documentElement.classList.toggle('dark', darkMode)" 
                        class="hidden sm:inline-flex p-2 rounded-full border border-line-strong bg-stone-100 dark:bg-stone-800 text-stone-600 dark:text-amber-300 hover:text-cinnabar transition shadow-sm cursor-pointer"
                        title="{{ __('تغییر حالت شب/روز') }}">
                        <!-- Sun Icon (Dark Mode active) -->
                        <svg x-show="darkMode" x-cloak class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="4"/>
                            <path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/>
                        </svg>
                        <!-- Moon Icon (Light Mode active) -->
                        <svg x-show="!darkMode" x-cloak class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>
                        </svg>
                    </button>

                    <!-- User Account / Auth Actions -->
                    @auth
                        @php
                            $unreadNotifications = auth()->user()->unreadNotifications()->count();
                            $unreadMessages = \App\Models\MessageThread::where('user_id', auth()->id())->unreadByUser()->count();
                        @endphp
                        <div x-data="{ userMenuOpen: false }" class="relative">
                            <button @click="userMenuOpen = !userMenuOpen" aria-label="{{ __('حساب کاربری: :name', ['name' => auth()->user()->name]) }}"
                                    class="relative flex items-center gap-2 p-1 sm:ps-1 sm:pe-3 lg:p-1 roomy:ps-1 roomy:pe-3 rounded-full border border-gold/40 bg-cinnabar/10 text-ink text-xs font-bold hover:border-gold transition cursor-pointer">
                                <x-ui.avatar :user="auth()->user()" size="sm" class="!w-7 !h-7" />
                                <span class="hidden sm:inline lg:hidden roomy:inline max-w-[120px] truncate">{{ auth()->user()->name }}</span>
                                @if($unreadNotifications)
                                    <span class="absolute -top-1 -end-1 sm:static lg:absolute roomy:static px-1.5 min-w-[1.25rem] text-center rounded-full bg-amber-500 text-stone-950 text-[10px] font-bold" title="{{ __('اعلان خوانده‌نشده') }}">{{ $unreadNotifications }}</span>
                                @endif
                                <svg class="hidden sm:block lg:hidden roomy:block w-3.5 h-3.5 text-stone-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                </svg>
                            </button>

                            <div x-show="userMenuOpen" @click.away="userMenuOpen = false" x-cloak x-transition
                                 class="absolute end-0 mt-2 w-52 bg-surface rounded-2xl shadow-xl border border-line-strong py-2 z-50 text-xs divide-y divide-line">
                                <a href="{{ route('profile') }}" class="flex items-center gap-2.5 px-4 py-2 hover:bg-paper transition" title="{{ __('حساب من و تصویر کاربر') }}">
                                    <x-ui.avatar :user="auth()->user()" size="md" />
                                    <span class="min-w-0">
                                        <span class="block font-bold text-ink truncate">{{ auth()->user()->name }}</span>
                                        <span class="block text-[10px] text-stone-400 truncate dir-ltr text-start">{{ auth()->user()->email }}</span>
                                    </span>
                                </a>
                                <div class="py-1">
                                    <a href="{{ route('desk') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 4a2 2 0 012-2h10a2 2 0 012 2v17l-7-4-7 4V4z"/>
                                        </svg>
                                        <span>{{ __('میز کار') }}</span>
                                    </a>
                                    <a href="{{ route('my.suggestions') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/>
                                        </svg>
                                        <span>{{ __('پیشنهادهای من') }}</span>
                                    </a>
                                    <a href="{{ route('my.messages') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                                        </svg>
                                        <span>{{ __('پیام‌ها') }}</span>
                                        @if($unreadMessages)
                                            <span class="ms-auto px-1.5 rounded-full bg-amber-500 text-stone-950 text-[10px] font-bold">{{ $unreadMessages }}</span>
                                        @endif
                                    </a>
                                    <a href="{{ route('contributions.index') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/>
                                        </svg>
                                        <span>{{ __(config('contributions.title')) }}</span>
                                    </a>
                                    <a href="{{ route('notifications.index') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9"/>
                                        </svg>
                                        <span>{{ __('اعلان‌ها') }}</span>
                                        @if($unreadNotifications)
                                            <span class="ms-auto px-1.5 rounded-full bg-amber-500 text-stone-950 text-[10px] font-bold">{{ $unreadNotifications }}</span>
                                        @endif
                                    </a>
                                    <a href="{{ route('notifications.settings') }}" class="flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/>
                                        </svg>
                                        <span>{{ __('تنظیمات اعلان') }}</span>
                                    </a>
                                    <button type="button" @click="userMenuOpen = false; $dispatch('open-feedback')" class="w-full text-start flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition cursor-pointer">
                                        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/>
                                        </svg>
                                        <span>{{ __('گزارش اشکال یا پیشنهاد') }}</span>
                                    </button>
                                </div>
                                @if(auth()->user()->canAccessAdmin())
                                    <div class="py-1">
                                        <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 px-4 py-2 text-cinnabar hover:bg-amber-50 dark:hover:bg-amber-950/20 font-bold transition">
                                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/>
                                            </svg>
                                            <span>{{ __('پنل مدیریت و داوری') }}</span>
                                        </a>
                                        @if(\App\Support\EditMode::allowed(auth()->user()))
                                            <button type="button" @click="userMenuOpen = false; $store.edit.toggle()" data-edit-mode-toggle role="menuitemcheckbox" :aria-checked="$store.edit.on"
                                                class="w-full text-start flex items-center gap-2 px-4 py-2 text-ink hover:bg-paper font-medium transition cursor-pointer">
                                                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/>
                                                </svg>
                                                <span>{{ __('حالت ویرایش') }}</span>
                                                <span class="ms-auto px-1.5 rounded-full text-[10px] font-bold" :class="$store.edit.on ? 'bg-emerald-600 text-white' : 'bg-paper text-muted border border-line-strong'" x-text="$store.edit.on ? '{{ __('روشن') }}' : '{{ __('خاموش') }}'">{{ __('خاموش') }}</span>
                                            </button>
                                        @endif
                                    </div>
                                @endif
                                <div class="py-1">
                                    <form action="{{ route('logout') }}" method="POST">
                                        @csrf
                                        <button type="submit" class="w-full text-start flex items-center gap-2 px-4 py-2 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/20 font-medium transition cursor-pointer">
                                            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
                                            </svg>
                                            <span>{{ __('خروج از حساب') }}</span>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    @else
                        {{-- A narrow phone has no room for this button beside the name (step 14.872): the menu has the same link. The
                             Arabic label is the longer one, so it goes sooner --}}
                        <a href="{{ route('register') }}" class="sm:hidden {{ app()->getLocale() === 'ar' ? 'max-[26rem]:hidden' : 'max-[22rem]:hidden' }} inline-flex items-center px-2.5 min-[26rem]:px-3.5 py-1.5 rounded-full bg-cinnabar hover:opacity-90 text-white text-xs font-bold whitespace-nowrap shadow-sm transition">{{ __('عضویت') }}</a>
                        <a href="{{ route('login') }}" title="{{ __('ورود / عضویت') }}" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 whitespace-nowrap rounded-full border border-line-strong bg-paper text-xs font-bold text-ink hover:border-gold hover:text-cinnabar transition shadow-sm">
                            <svg class="w-3.5 h-3.5 text-stone-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"/>
                            </svg>
                            <span class="lg:hidden roomy:inline">{{ __('ورود / عضویت') }}</span>
                        </a>
                    @endauth

                    <!-- Mobile Menu Button (Alpine) -->
                    <div x-data="{ open: false }" class="lg:hidden relative">
                        <button @click="open = !open" class="p-2 rounded-lg border border-line-strong text-ink/80">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
                        </button>
                        <div x-show="open" @click.away="open = false" x-transition class="absolute end-0 mt-2 w-48 bg-surface rounded-xl shadow-xl border border-line-strong py-2 z-50 text-sm">
                            <a href="{{ route('home') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('home') ? 'text-cinnabar font-bold' : '' }}">{{ __('صفحه نخست') }}</a>
                            <a href="{{ route('search') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('search') ? 'text-cinnabar font-bold' : '' }}">{{ __('جست‌وجو') }}</a>
                            <a href="{{ route('subjects.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('subjects.*') ? 'text-cinnabar font-bold' : '' }}">{{ __('موضوعات') }}</a>
                            <a href="{{ route('libraries.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('libraries.*') ? 'text-cinnabar font-bold' : '' }}">{{ __('کتابخانه‌ها و مراکز') }}</a>
                            <a href="{{ route('catalogers.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('catalogers.*') ? 'text-cinnabar font-bold' : '' }}">{{ __('فهرست‌نگاران') }}</a>
                            <a href="{{ route('sources.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('sources.*', 'source-pages.*', 'source-items.*') ? 'text-cinnabar font-bold' : '' }}">{{ __('منابع') }}</a>
                            @if (config('app.posts_public'))
                            <a href="{{ route('posts.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('posts.*') ? 'text-cinnabar font-bold' : '' }}">{{ __('جریده') }}</a>
                            @endif
                            <a href="{{ route('contributions.index') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('contributions.*', 'contributors.*') ? 'text-cinnabar font-bold' : '' }}">{{ __(config('contributions.title')) }}</a>
                            <a href="{{ route('insights') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('insights', 'insights.topic') ? 'text-cinnabar font-bold' : '' }}">{{ __('آمار') }}</a>
                            <a href="{{ route('about') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('about') ? 'text-cinnabar font-bold' : '' }}">{{ __('درباره ما') }}</a>
                            <a href="{{ route('contact') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('contact') ? 'text-cinnabar font-bold' : '' }}">{{ __('تماس با ما') }}</a>
                            <div class="my-1 border-t border-line-strong sm:hidden"></div>
                            <button type="button" @click="darkMode = !darkMode; localStorage.setItem('theme', darkMode ? 'dark' : 'light'); document.documentElement.classList.toggle('dark', darkMode)" class="sm:hidden w-full text-start px-4 py-2 hover:bg-paper">
                                <span x-show="darkMode" x-cloak>{{ __('حالت روز') }}</span>
                                <span x-show="!darkMode" x-cloak>{{ __('حالت شب') }}</span>
                            </button>
                            @guest
                                <div class="my-1 border-t border-line-strong"></div>
                                <a href="{{ route('login') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('login') ? 'text-cinnabar font-bold' : '' }}">{{ __('ورود') }}</a>
                                <a href="{{ route('register') }}" class="block px-4 py-2 hover:bg-paper {{ request()->routeIs('register') ? 'text-cinnabar font-bold' : '' }}">{{ __('عضویت') }}</a>
                            @endguest
                        </div>
                    </div>

                </div>

            </div>
        </div>
    </header>

    {{-- Offers the language the visitor's browser asks for, once (App\Support\LocaleGuess, step 14.641) --}}
    @if($suggested = \App\Support\LocaleGuess::suggestion(request()))
        @php
            $suggestedName = \App\Support\Locales::get($suggested)['name'];
            $suggestedUrl = \App\Support\Locales::alternates([$suggested], request(), true)[$suggested] ?? \App\Support\Locales::route($suggested, 'home');
        @endphp
        <div x-data="{ show: true, keep(code) { document.cookie = '{{ \App\Support\LocaleGuess::COOKIE }}=' + code + '; path=/; max-age=31536000; samesite=lax' } }" x-show="show"
             lang="{{ $suggested }}" dir="{{ \App\Support\Locales::get($suggested)['dir'] }}" data-locale-suggestion="{{ $suggested }}"
             class="bg-amber-50 dark:bg-amber-950/30 border-b border-gold/30">
            <div class="max-w-7xl mx-auto px-4 py-2 flex items-center gap-3 text-xs sm:text-sm">
                <p class="flex-1 leading-6 text-ink">{{ __('این سایت به زبان :language نیز در دسترس است.', ['language' => $suggestedName], $suggested) }}</p>
                <a href="{{ $suggestedUrl }}" @click="keep('{{ $suggested }}')" class="shrink-0 px-3 py-1 rounded-full bg-cinnabar hover:opacity-90 text-white font-bold">{{ __('نمایش به :language', ['language' => $suggestedName], $suggested) }}</a>
                <button type="button" aria-label="{{ __('بستن', [], $suggested) }}" @click="keep('{{ app()->getLocale() }}'); show = false"
                        class="shrink-0 p-1 text-stone-400 hover:text-stone-600 dark:hover:text-stone-200 cursor-pointer">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
        </div>
    @endif

    @guest
        @if(request()->routeIs('home'))
            <div x-data="{ show: (() => { try { return localStorage.getItem('join-bar-dismissed') !== '1' } catch (e) { return true } })() }"
                 x-show="show" x-cloak @announcement-shown.window="show = false"
                 class="md:hidden bg-cinnabar/10 dark:bg-cinnabar/15 border-b border-gold/30">
                <div class="px-4 py-2.5 flex items-center gap-3 text-xs">
                    <p class="flex-1 leading-5 text-ink">{{ __('برای ثبت پیشنهاد، یادداشت و اصلاح فهرست‌ها عضو شوید.') }}</p>
                    <a href="{{ route('register') }}" class="shrink-0 px-3 py-1.5 rounded-full bg-cinnabar hover:opacity-90 text-white font-bold">{{ __('عضویت') }}</a>
                    <a href="{{ route('login') }}" class="shrink-0 font-bold text-cinnabar ">{{ __('ورود') }}</a>
                    <button type="button" aria-label="{{ __('بستن') }}"
                            @click="show = false; try { localStorage.setItem('join-bar-dismissed', '1') } catch (e) {}"
                            class="shrink-0 p-1 text-stone-400 hover:text-stone-600 dark:hover:text-stone-200">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>
        @endif
    @endguest

    <!-- Flash Messages (Notifications) -->
    @if(session('success'))
        <div class="max-w-4xl mx-auto mt-4 px-4">
            <div class="bg-emerald-50 dark:bg-emerald-950/40 border border-emerald-300 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200 px-4 py-3 rounded-xl shadow-sm flex items-center justify-between">
                <div class="flex items-center gap-2">
                    <svg class="w-5 h-5 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span>{{ session('success') }}</span>
                </div>
            </div>
        </div>
    @endif

    {{-- words for a reviewer about what an edit left for them to decide (step 14.926, App\Statements\AutographWarning) --}}
    @if(session('warning'))
        <div class="max-w-4xl mx-auto mt-4 px-4" data-flash-warning>
            <div class="bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-800 text-amber-900 dark:text-amber-200 px-4 py-3 rounded-xl shadow-sm text-sm leading-7 whitespace-pre-line">{{ session('warning') }}</div>
        </div>
    @endif

    {{-- the day's export rows are used up (backlog item 202, App\Support\ExportQuota) --}}
    @if(session('export_quota'))
        <div class="max-w-4xl mx-auto mt-4 px-4" data-export-quota>
            <div class="bg-amber-50 dark:bg-amber-950/40 border border-amber-300 dark:border-amber-800 text-amber-900 dark:text-amber-200 px-4 py-3 rounded-xl shadow-sm text-sm leading-7">
                {!! trans_choice('سهمیۀ خروجی امروز (:count ردیف) تمام شده است و فردا دوباره می‌توانید خروجی بگیرید. همۀ دادۀ فهارس یکجا در :link هست.', (int) session('export_quota'), ['count' => e(\App\Support\Num::num((int) session('export_quota'))), 'link' => '<a href="' . e(route('open-data')) . '" class="text-cinnabar font-bold hover:underline">' . e(__('دادۀ باز فهارس')) . '</a>']) !!}
            </div>
        </div>
    @endif

    <!-- Main Content Slot -->
    <main class="flex-grow">
        @auth
            @unless(auth()->user()->hasVerifiedEmail() || request()->routeIs('verification.*'))
                {{-- Suggestions do not wait for it, but the name beside them is published only after it (backlog item 76) --}}
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-4">
                    <div class="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-900 dark:text-amber-200 flex flex-wrap items-center justify-between gap-2">
                        <span>{{ __('ایمیل حساب شما هنوز تأیید نشده است. پیشنهادهای شما ثبت می‌شوند، ولی نامتان پس از تأیید ایمیل کنار آن‌ها منتشر می‌شود.') }}</span>
                        <a href="{{ route('verification.notice') }}" class="font-bold text-cinnabar hover:underline shrink-0">{{ __('تأیید ایمیل') }}</a>
                    </div>
                </div>
            @endunless
            @if(auth()->user()->shouldWriteNameInPersian() && ! request()->routeIs('profile', 'account.complete'))
                {{-- The account name is published beside corrections; a Latin one may be kept, e.g. by a scholar outside Iran (backlog item 75) --}}
                <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-4" data-persian-name-bar>
                    <div class="p-3 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-900 dark:text-amber-200 flex flex-wrap items-center justify-between gap-2">
                        <span>{!! __('نام حساب شما «:name» با حروف لاتین است. این نام کنار اصلاحات شما منتشر می‌شود؛ لطفاً آن را به فارسی بنویسید.', ['name' => '<bdi>' . e(auth()->user()->name) . '</bdi>']) !!}</span>
                        <span class="flex items-center gap-3 shrink-0">
                            <a href="{{ route('profile') }}" class="font-bold text-cinnabar hover:underline">{{ __('ویرایش نام') }}</a>
                            <form action="{{ route('profile.keep-name') }}" method="POST">
                                @csrf
                                <button type="submit" class="text-muted hover:text-ink hover:underline cursor-pointer">{{ __('نامم همین بماند') }}</button>
                            </form>
                        </span>
                    </div>
                </div>
            @endif
        @endauth
        @yield('content')
    </main>

    <!-- Footer -->
    <footer class="bg-[#221C17] text-stone-300 border-t-2 border-gold mt-16 pt-12 pb-8">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">

            <!-- Scholarly Collaboration Callout Banner -->
            <div class="bg-black/20 border border-gold/30 rounded-2xl p-5 sm:p-6 mb-10 flex flex-col md:flex-row items-center justify-between gap-5 shadow-inner">
                <div class="space-y-2 text-justify md:text-start">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 class="text-sm font-bold text-amber-100">{{ __('فراخوان همیاری علمی پژوهشگران و نسخه‌شناسان') }}</h4>
                    </div>
                    <p class="text-xs text-stone-300/90 leading-relaxed max-w-4xl">
                        {{ __('از آنجا که پردازش و ساختاردهی صدها هزار رکورد نسخه‌شناسی و کتاب‌شناسی همواره با خطاهای ناگزیر چاپی، پردازشی یا داده‌ای همراه است، از عموم استادان، نسخه‌پژوهان و محققان ارجمند صمیمانه تقاضا داریم با بازبینی داده‌ها و گزارش نارسایی‌های محتوایی یا فنی، ما را در ارتقای دقت و غنای این مرجع علمی یاری فرمایند.') }}
                    </p>
                </div>
                <div class="shrink-0 flex flex-col sm:flex-row items-center gap-2.5 w-full md:w-auto">
                    <a href="mailto:{{ \App\Support\SiteIdentity::email() }}" class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-cinnabar hover:opacity-90 text-on-cinnabar font-bold text-xs transition duration-150 shadow whitespace-nowrap">
                        <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                        </svg>
                        <span>{{ __('مکاتبه:') }} {{ \App\Support\SiteIdentity::email() }}</span>
                    </a>
                    @guest
                        <a href="{{ route('register') }}" class="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl border border-gold/60 hover:bg-cinnabar/15 text-amber-200 font-bold text-xs transition duration-150 whitespace-nowrap">
                            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" />
                            </svg>
                            <span>{{ __('ثبت‌نام پژوهشگران') }}</span>
                        </a>
                    @endguest
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-4 gap-8 mb-12">
                
                <!-- Col 1: About Platform -->
                <div class="md:col-span-2 space-y-4">
                    <div class="flex items-center gap-3">
                        <img src="{{ \App\Support\SiteIdentity::logo(64) }}" alt="" width="40" height="40" class="h-10 w-10">
                        <span class="font-naskh text-3xl font-bold text-amber-100">{{ __('فهارس') }}</span>
                    </div>
                    <p class="text-stone-400 text-sm leading-relaxed text-justify">
                        {{ \App\Support\SiteIdentity::introduction() }} {{ __('منابع تازه به‌تدریج افزوده می‌شوند.') }}
                    </p>
                    <div class="flex flex-wrap items-center gap-3 pt-2 text-xs text-amber-200/80">
                        <a href="mailto:{{ \App\Support\SiteIdentity::email() }}" class="hover:text-amber-300 flex items-center gap-1.5 text-amber-300 font-sans font-medium">
                            <svg class="w-3.5 h-3.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                            </svg>
                            <span class="font-mono">{{ \App\Support\SiteIdentity::email() }}</span>
                        </a>
                        @if($telegramUrl = \App\Support\AnnouncementTelegram::channelUrl(app()->getLocale()) ?? \App\Support\AnnouncementTelegram::channelUrl())
                            <span>•</span>
                            <a href="{{ $telegramUrl }}" target="_blank" rel="noopener" class="hover:text-amber-300 underline flex items-center gap-1.5" data-telegram-channel>
                                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M21.94 4.3a1.2 1.2 0 0 0-1.62-1.1L2.9 10.02c-1.17.47-1.15 1.13-.2 1.42l4.47 1.4 1.72 5.35c.21.58.4.8.82.8.4 0 .58-.18.8-.4l2.15-2.08 4.47 3.3c.82.45 1.41.22 1.62-.76l2.95-13.9a1.4 1.4 0 0 0 .24-.85ZM17.6 7.36l-8.04 7.27-.31 3.35-1.6-4.98 9.4-5.93c.43-.27.83-.12.55.29Z"/></svg>
                                <span>{{ __('کانال تلگرام') }}</span>
                            </a>
                        @endif
                    </div>

                    <!-- Scientific sponsor and project director -->
                    <div class="pt-6 flex items-end gap-3" data-footer-sponsor>
                        <a href="https://mtif.org" target="_blank" rel="noopener" class="shrink-0 opacity-90 hover:opacity-100 transition" title="{{ __('بنیاد محقق طباطبائی') }}">
                            <img src="{{ \App\Support\VersionedAsset::url('images/partners/mtif-160.png') }}"
                                 srcset="{{ \App\Support\VersionedAsset::url('images/partners/mtif-320.png') }} 2x"
                                 alt="{{ __('بنیاد محقق طباطبائی') }}" width="68" height="120" loading="lazy" class="h-[120px] w-auto">
                        </a>
                        {{-- mb-[8px]: the last line's baseline sits on the bottom of the logo's square, 14px above the image's foot --}}
                        <div class="mb-[8px] text-[13px] leading-5 text-stone-400">
                            <p>{{ __('مدیر و مجری پروژه: سید محسن حائری') }}</p>
                            <p>
                                {{ __('با حمایت علمی') }}
                                <a href="https://mtif.org" target="_blank" rel="noopener" class="hover:text-amber-300 transition">{{ __('بنیاد محقق طباطبائی') }}</a>
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Col 2: Quick Links -->
                <div>
                    <p class="text-sm font-bold text-amber-200 tracking-wider mb-4 border-s-2 border-gold ps-2">{{ __('دسترسی سریع') }}</p>
                    <ul class="space-y-2 text-sm text-stone-400">
                        <li><a href="{{ route('search', ['type' => 'works']) }}" class="hover:text-amber-100 transition">{{ __('فهرست آثار و عناوین') }}</a></li>
                        <li><a href="{{ route('subjects.index') }}" class="hover:text-amber-100 transition">{{ __('درختواره موضوعات و علوم') }}</a></li>
                        <li><a href="{{ route('search', ['type' => 'manuscripts']) }}" class="hover:text-amber-100 transition">{{ __('کاوش نسخه‌های کهن خطی') }}</a></li>
                        <li><a href="{{ route('search', ['type' => 'authors']) }}" class="hover:text-amber-100 transition">{{ __('پدیدآوران و شارحان') }}</a></li>
                        <li><a href="{{ route('search', ['type' => 'scribes']) }}" class="hover:text-amber-100 transition">{{ __('کاتبان نسخه‌ها') }}</a></li>
                        <li><a href="{{ route('libraries.index') }}" class="hover:text-amber-100 transition">{{ __('مراکز نگهداری و کتابخانه‌ها') }}</a></li>
                        <li><a href="{{ route('sources.index') }}" class="hover:text-amber-100 transition">{{ __('منابع و مراجع: فهرست‌ها و کتاب‌شناسی‌ها') }}</a></li>
                        @if (config('app.posts_public'))
                        <li><a href="{{ route('posts.index') }}" class="hover:text-amber-100 transition">{{ __('جریده: گزارش‌ها و یادداشت‌ها') }}</a></li>
                        @endif
                        <li><a href="{{ route('insights') }}" class="hover:text-amber-100 transition">{{ __('آمار: نسخه‌ها در گذر سده‌ها') }}</a></li>
                        <li><a href="{{ route('contributions.index') }}" class="hover:text-amber-100 transition">{{ __(config('contributions.title')) }}</a></li>
                        <li><a href="{{ route('lists.index') }}" class="hover:text-amber-100 transition">{{ __('فهرست‌های پژوهشگران') }}</a></li>
                        <li><a href="{{ route('about') }}" class="hover:text-amber-100 transition">{{ __('درباره فهارس') }}</a></li>
                        <li><a href="{{ route('thanks') }}" class="hover:text-amber-100 transition">{{ __('سپاس‌گزاری') }}</a></li>
                        <li><a href="{{ route('guide.contribute') }}" class="hover:text-amber-100 transition">{{ __('راهنمای مشارکت') }}</a></li>
                        <li><a href="{{ route('open-data') }}" class="hover:text-amber-100 transition">{{ __('دادۀ باز فهارس') }}</a></li>
                        <li><a href="{{ route('contact') }}" class="hover:text-amber-100 transition">{{ __('تماس با ما') }}</a></li>
                        <li x-data><button type="button" @click="$dispatch('open-feedback')" class="hover:text-amber-100 transition cursor-pointer text-start">{{ __('گزارش اشکال یا پیشنهاد') }}</button></li>
                    </ul>
                </div>

                <!-- Col 3: Research & Features -->
                <div>
                    <p class="text-sm font-bold text-amber-200 tracking-wider mb-4 border-s-2 border-gold ps-2">{{ __('امکانات پژوهشی') }}</p>
                    <ul class="space-y-2 text-sm text-stone-400">
                        <li>{{ __('جست‌وجوی بلادرنگ با Meilisearch') }}</li>
                        <li>{{ __('فیلترهای کالبدشناسی (تذهیب، خط، سده)') }}</li>
                        <li>{{ __('سیستم مشارکت و ثبت تصحیحات پژوهشگران') }}</li>
                        <li>{{ __('داده‌های ساختاریافته و دسترسی باز') }}</li>
                    </ul>
                </div>

            </div>

            <!-- Bottom Copyright -->
            <div class="border-t border-stone-700/60 pt-6 flex flex-col sm:flex-row items-center justify-between text-xs text-stone-400 gap-3">
                <p>© @jdate(now(), 'year') {{ \App\Support\SiteIdentity::name() }} (fahares.net) • {{ \App\Support\SiteIdentity::tagline() }}</p>
                <x-ui.language-switch class="font-bold text-stone-300 hover:text-amber-100 transition" />
                <p class="text-stone-400">Laravel 13 & Meilisearch</p>
            </div>
        </div>
        {{-- The bot trap (step 14.789, App\Support\BotTrap): no reader sees or reaches this link, robots.txt forbids it --}}
        <a href="{{ route('bot-trap', ['shelf' => \App\Support\BotTrap::shelf(request())]) }}" rel="nofollow" tabindex="-1" aria-hidden="true" class="hidden" data-bot-trap>{{ __('فهرست') }}</a>
    </footer>

    <!-- Site feedback: report a problem or suggest, from any page -->
    <x-feedback />

    <!-- Public notice of the site, once per visitor -->
    <x-announcement />

    <!-- Global Spotlight Quick Search Modal (Ctrl+K) -->
    <div 
        x-data="{
            openSearchModal: false,
            query: '',
            loading: false,
            selectedIndex: 0,
            results: { works: [], people: [], manuscripts: [] },
            init() {
                window.addEventListener('keydown', e => { 
                    if ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K' || e.code === 'KeyK')) { 
                        e.preventDefault(); 
                        this.openModal();
                    } 
                });
                window.addEventListener('open-spotlight-modal', () => {
                    this.openModal();
                });
                this.$watch('openSearchModal', value => {
                    document.body.classList.toggle('overflow-hidden', value);
                });
            },
            openModal() {
                this.openSearchModal = true;
                this.selectedIndex = 0;
                this.$nextTick(() => {
                    this.$refs.spotlightInput?.focus();
                    this.$refs.spotlightInput?.select();
                });
            },
            closeModal() {
                this.openSearchModal = false;
            },
            clearQuery() {
                this.query = '';
                this.results = { works: [], people: [], manuscripts: [] };
                this.selectedIndex = 0;
                this.$nextTick(() => {
                    this.$refs.spotlightInput?.focus();
                });
            },
            fetchResults() {
                const q = this.query.trim();
                if (q.length < 2) {
                    this.results = { works: [], people: [], manuscripts: [] };
                    this.selectedIndex = 0;
                    this.loading = false;
                    return;
                }
                this.loading = true;
                fetch('{{ route('search.api', [], false) }}?q=' + encodeURIComponent(q) + '&type=all')
                    .then(res => res.json())
                    .then(data => {
                        this.results = data;
                        this.selectedIndex = 0;
                        this.loading = false;
                    })
                    .catch(() => {
                        this.loading = false;
                    });
            },
            hasResults() {
                return (this.results.works && this.results.works.length > 0) ||
                       (this.results.people && this.results.people.length > 0) ||
                       (this.results.manuscripts && this.results.manuscripts.length > 0);
            },
            totalCount() {
                return (this.results.works?.length || 0) +
                       (this.results.people?.length || 0) +
                       (this.results.manuscripts?.length || 0);
            },
            getAllItems() {
                const items = [];
                if (this.results.works) this.results.works.forEach(w => items.push(w));
                if (this.results.people) this.results.people.forEach(p => items.push(p));
                if (this.results.manuscripts) this.results.manuscripts.forEach(m => items.push(m));
                return items;
            },
            nextItem() {
                const total = this.totalCount();
                if (total === 0) return;
                this.selectedIndex = (this.selectedIndex + 1) % total;
                this.scrollToActive();
            },
            prevItem() {
                const total = this.totalCount();
                if (total === 0) return;
                this.selectedIndex = (this.selectedIndex - 1 + total) % total;
                this.scrollToActive();
            },
            scrollToActive() {
                this.$nextTick(() => {
                    const activeEl = this.$refs.resultsContainer?.querySelector('[data-active=\'true\']');
                    if (activeEl) {
                        activeEl.scrollIntoView({ block: 'nearest' });
                    }
                });
            },
            selectCurrentItem() {
                const items = this.getAllItems();
                if (this.hasResults() && this.selectedIndex >= 0 && this.selectedIndex < items.length) {
                    window.location.href = items[this.selectedIndex].url;
                } else {
                    this.goToFullSearch();
                }
            },
            goToFullSearch() {
                const q = this.query.trim();
                if (q.length > 0) {
                    window.location.href = '{{ route('search', [], false) }}?q=' + encodeURIComponent(q);
                }
            }
        }"
        @keydown.escape.window="closeModal()"
        class="relative z-50">

        <template x-teleport="body">
            <div 
                x-show="openSearchModal" 
                x-cloak
                class="fixed inset-0 z-50 overflow-y-auto p-4 sm:p-6 md:p-20"
                role="dialog" 
                aria-modal="true">

                <!-- Backdrop -->
                <div 
                    x-show="openSearchModal" 
                    x-transition:enter="ease-out duration-200"
                    x-transition:enter-start="opacity-0"
                    x-transition:enter-end="opacity-100"
                    x-transition:leave="ease-in duration-150"
                    x-transition:leave-start="opacity-100"
                    x-transition:leave-end="opacity-0"
                    @click="closeModal()"
                    class="fixed inset-0 bg-black/60 dark:bg-black/85 backdrop-blur-sm transition-opacity"></div>

                <!-- Modal Window Container -->
                <div 
                    x-show="openSearchModal"
                    x-transition:enter="ease-out duration-200"
                    x-transition:enter-start="opacity-0 scale-95 translate-y-2"
                    x-transition:enter-end="opacity-100 scale-100 translate-y-0"
                    x-transition:leave="ease-in duration-150"
                    x-transition:leave-start="opacity-100 scale-100 translate-y-0"
                    x-transition:leave-end="opacity-0 scale-95 translate-y-2"
                    class="mx-auto max-w-2xl transform overflow-hidden rounded-2xl bg-surface shadow-2xl border border-stone-200 dark:border-line transition-all relative z-10">

                    <!-- Search Input Header -->
                    <div class="relative flex items-center border-b border-stone-200 dark:border-line px-4 py-3.5 bg-stone-50/70 dark:bg-paper">
                        <svg class="w-5 h-5 text-cinnabar shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                        <input 
                            type="text" 
                            x-ref="spotlightInput"
                            x-model="query"
                            @input.debounce.200ms="fetchResults()"
                            @keydown.down.prevent="nextItem()"
                            @keydown.up.prevent="prevItem()"
                            @keydown.enter.prevent="selectCurrentItem()"
                            placeholder="{{ __('کاوش سریع اثر، مؤلف، کاتب یا نسخه... (با ↑ و ↓ انتخاب کنید، Enter برای رفتن)') }}"
                            class="w-full bg-transparent ps-3 pe-16 text-sm text-ink placeholder-stone-400 focus:outline-none border-none focus:ring-0">
                        
                        <!-- Actions inside search bar -->
                        <div class="absolute end-3 flex items-center gap-1.5">
                            <button 
                                type="button" 
                                x-show="query.length > 0" 
                                @click="clearQuery()" 
                                class="p-1 rounded-md text-stone-400 hover:text-stone-600 dark:hover:text-stone-200 hover:bg-stone-200 dark:hover:bg-stone-700 transition cursor-pointer"
                                title="{{ __('پاک کردن متن') }}">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                            <button 
                                type="button" 
                                @click="closeModal()" 
                                class="px-1.5 py-0.5 text-[10px] font-mono bg-stone-200 dark:bg-line text-ink/80 rounded hover:bg-stone-300 dark:hover:bg-stone-600 transition cursor-pointer"
                                title="{{ __('بستن پنجره') }}">
                                Esc
                            </button>
                        </div>
                    </div>

                    <!-- Subtle Loading Progress Indicator -->
                    <div x-show="loading" class="h-0.5 w-full bg-amber-100 dark:bg-stone-800 overflow-hidden">
                        <div class="h-full bg-cinnabar animate-pulse w-full"></div>
                    </div>

                    <!-- Results & State Body -->
                    <div x-ref="resultsContainer" class="max-h-[60vh] overflow-y-auto divide-y divide-stone-100 dark:divide-line p-2">

                        <!-- State: Initial Empty Prompt -->
                        <div x-show="query.trim().length < 2" class="p-8 text-center text-xs text-muted">
                            <div class="inline-flex items-center justify-center w-10 h-10 rounded-full bg-amber-500/10 text-cinnabar mb-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            </div>
                            <p class="font-medium text-ink/80 text-sm mb-1">{{ __('جست‌وجوی بلادرنگ در آثار، اشخاص و نسخه‌ها') }}</p>
                            <p>{{ __('دست‌کم ۲ حرف تایپ کنید؛ سپس با کلیدهای ↑ و ↓ میان گزینه‌ها حرکت کرده و با Enter وارد شوید.') }}</p>
                        </div>

                        <!-- State: No Results -->
                        <div x-show="query.trim().length >= 2 && !loading && !hasResults()" class="p-8 text-center text-xs text-muted">
                            <p class="text-sm font-medium mb-1">{!! __('موردی منطبق با «:query» در عناوین اصلی یافت نشد.', ['query' => '<span class="text-ink font-semibold" x-text="query"></span>']) !!}</p>
                            <p class="mb-3 text-[11px] text-stone-400">{{ __('می‌توانید همین عبارت را در کل فیلدها و کالبدشناسی نسخه‌ها جست‌وجو کنید.') }}</p>
                            <button 
                                type="button" 
                                @click="goToFullSearch()" 
                                class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl bg-cinnabar hover:opacity-90 text-on-cinnabar text-xs font-semibold transition cursor-pointer shadow-sm">
                                <span>{{ __('جست‌وجوی پیشرفته در کل پایگاه (Enter)') }}</span>
                                <svg class="w-3.5 h-3.5 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"></path></svg>
                            </button>
                        </div>

                        <!-- Group: Works (آثار و عناوین) -->
                        <template x-if="results.works && results.works.length > 0">
                            <div class="py-2">
                                <div class="flex items-center justify-between px-3 py-1.5 text-[11px] font-bold text-cinnabar uppercase tracking-wider">
                                    <span>{{ __('آثار و عناوین') }}</span>
                                    <span class="text-[10px] text-stone-400 font-normal" x-text="results.works.length + ' {{ __('مورد') }}'"></span>
                                </div>
                                <template x-for="(item, index) in results.works" :key="'w-' + item.id">
                                    <a :href="item.url" 
                                       @mouseenter="selectedIndex = index"
                                       :data-active="selectedIndex === index"
                                       :class="selectedIndex === index ? 'bg-amber-100/80 dark:bg-amber-950/60 ring-1 ring-cinnabar/50 shadow-xs' : 'hover:bg-stone-50 dark:hover:bg-paper'"
                                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition group">
                                        <div class="min-w-0 ps-1">
                                            <div class="text-sm font-bold text-ink group-hover:text-cinnabar truncate" x-text="item.title"></div>
                                            <div class="text-xs text-muted truncate mt-0.5" x-text="item.author"></div>
                                        </div>
                                        <div class="shrink-0 flex items-center gap-2 ms-3">
                                            <span class="text-xs px-2.5 py-0.5 rounded-full bg-amber-50 dark:bg-amber-950/60 text-cinnabar dark:text-amber-300 font-semibold border border-amber-200/50 dark:border-amber-800/50" x-text="item.manuscripts_count + ' {{ __('نسخه') }}'"></span>
                                            <span :class="selectedIndex === index ? 'text-cinnabar font-bold translate-x-[-2px]' : 'text-stone-400 group-hover:text-cinnabar'" class="text-sm rtl:rotate-180 transition-transform">←</span>
                                        </div>
                                    </a>
                                </template>
                            </div>
                        </template>

                        <!-- Group: People (پدیدآوران و کاتبان) -->
                        <template x-if="results.people && results.people.length > 0">
                            <div class="py-2">
                                <div class="flex items-center justify-between px-3 py-1.5 text-[11px] font-bold text-indigo-600 dark:text-indigo-400 uppercase tracking-wider">
                                    <span>{{ __('پدیدآوران و کاتبان') }}</span>
                                    <span class="text-[10px] text-stone-400 font-normal" x-text="results.people.length + ' {{ __('مورد') }}'"></span>
                                </div>
                                <template x-for="(item, index) in results.people" :key="'p-' + item.id">
                                    <a :href="item.url" 
                                       @mouseenter="selectedIndex = (results.works?.length || 0) + index"
                                       :data-active="selectedIndex === ((results.works?.length || 0) + index)"
                                       :class="selectedIndex === ((results.works?.length || 0) + index) ? 'bg-indigo-100/80 dark:bg-indigo-950/60 ring-1 ring-indigo-500/50 shadow-xs' : 'hover:bg-stone-50 dark:hover:bg-paper'"
                                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition group">
                                        <div class="min-w-0 ps-1">
                                            <div class="text-sm font-bold text-ink group-hover:text-indigo-600 dark:group-hover:text-indigo-400 truncate" x-text="item.name"></div>
                                            <div class="text-xs text-muted truncate mt-0.5" x-show="item.death_hijri" x-text="item.death_hijri"></div>
                                        </div>
                                        <div class="shrink-0 flex items-center gap-2 ms-3">
                                            <span class="text-xs px-2.5 py-0.5 rounded-full bg-indigo-50 dark:bg-indigo-950/60 text-indigo-700 dark:text-indigo-300 font-semibold border border-indigo-200 dark:border-indigo-800/60" x-show="item.works_count" x-text="item.works_count + ' {{ __('اثر') }}'"></span>
                                            <span :class="selectedIndex === ((results.works?.length || 0) + index) ? 'text-indigo-600 dark:text-indigo-400 font-bold translate-x-[-2px]' : 'text-stone-400 group-hover:text-indigo-500'" class="text-sm rtl:rotate-180 transition-transform">←</span>
                                        </div>
                                    </a>
                                </template>
                            </div>
                        </template>

                        <!-- Group: Manuscripts (نسخه‌های خطی) -->
                        <template x-if="results.manuscripts && results.manuscripts.length > 0">
                            <div class="py-2">
                                <div class="flex items-center justify-between px-3 py-1.5 text-[11px] font-bold text-emerald-600 dark:text-emerald-400 uppercase tracking-wider">
                                    <span>{{ __('نسخه‌های خطی') }}</span>
                                    <span class="text-[10px] text-stone-400 font-normal" x-text="results.manuscripts.length + ' {{ __('مورد') }}'"></span>
                                </div>
                                <template x-for="(item, index) in results.manuscripts" :key="'m-' + item.id">
                                    <a :href="item.url" 
                                       @mouseenter="selectedIndex = (results.works?.length || 0) + (results.people?.length || 0) + index"
                                       :data-active="selectedIndex === ((results.works?.length || 0) + (results.people?.length || 0) + index)"
                                       :class="selectedIndex === ((results.works?.length || 0) + (results.people?.length || 0) + index) ? 'bg-emerald-100/80 dark:bg-emerald-950/60 ring-1 ring-emerald-500/50 shadow-xs' : 'hover:bg-stone-50 dark:hover:bg-paper'"
                                       class="flex items-center justify-between px-3.5 py-2.5 rounded-xl transition group">
                                        <div class="min-w-0 ps-1">
                                            <div class="text-sm font-bold text-ink group-hover:text-emerald-600 dark:group-hover:text-emerald-400 flex items-center gap-1.5 flex-wrap truncate">
                                                <span class="truncate" x-text="item.work_title"></span>
                                                <span x-show="item.author_name" class="text-xs font-normal text-muted" x-text="'({{ __('پدیدآور:') }} ' + item.author_name + ')'"></span>
                                            </div>
                                            <div class="text-xs text-muted truncate mt-0.5" x-text="item.library + (item.shelfmark || item.accession_number ? ' • {{ __('بازیابی:') }} ' + (item.shelfmark || item.accession_number) : '')"></div>
                                        </div>
                                        <div class="shrink-0 flex items-center gap-2 ms-3">
                                            <span class="text-xs text-stone-400 group-hover:text-emerald-600 dark:group-hover:text-emerald-400 font-medium">{{ __('مشاهده نسخه') }}</span>
                                            <span :class="selectedIndex === ((results.works?.length || 0) + (results.people?.length || 0) + index) ? 'text-emerald-600 dark:text-emerald-400 font-bold translate-x-[-2px]' : 'text-stone-400 group-hover:text-emerald-600'" class="text-sm rtl:rotate-180 transition-transform">←</span>
                                        </div>
                                    </a>
                                </template>
                            </div>
                        </template>

                    </div>

                    <!-- Footer Bar with navigation keys guide -->
                    <div class="flex items-center justify-between px-4 py-2.5 bg-stone-100/70 dark:bg-paper border-t border-stone-200 dark:border-line text-[11px] text-muted">
                        <div class="flex items-center gap-3">
                            <span class="flex items-center gap-1">
                                <kbd class="px-1.5 py-0.5 bg-white dark:bg-stone-800 border border-line-strong rounded text-[10px] font-mono">↑</kbd>
                                <kbd class="px-1.5 py-0.5 bg-white dark:bg-stone-800 border border-line-strong rounded text-[10px] font-mono">↓</kbd>
                                <span>{{ __('ناوبری') }}</span>
                            </span>
                            <span class="flex items-center gap-1">
                                <kbd class="px-1.5 py-0.5 bg-white dark:bg-stone-800 border border-line-strong rounded text-[10px] font-mono">↵ Enter</kbd>
                                <span>{{ __('انتخاب') }}</span>
                            </span>
                            <span class="flex items-center gap-1">
                                <kbd class="px-1.5 py-0.5 bg-white dark:bg-stone-800 border border-line-strong rounded text-[10px] font-mono">Esc</kbd>
                                <span>{{ __('بستن') }}</span>
                            </span>
                        </div>
                        
                        <button 
                            type="button"
                            x-show="query.trim().length > 0" 
                            @click="goToFullSearch()" 
                            class="text-cinnabar hover:underline font-medium inline-flex items-center gap-1 cursor-pointer">
                            <span>{{ __('کاوش جامع در کل پایگاه') }}</span>
                            <span class="rtl:rotate-180">←</span>
                        </button>
                    </div>

                </div>
            </div>
        </template>
    </div>

    <!-- Global Catalog Facsimile Viewer Modal -->
    <x-catalog-viewer />

    @if(auth()->user()?->can('catalog_refs.review'))
        <x-ui.machine-review-toast />
    @endif

    {{-- the edit mode's editor of the columns outside the record pages' registry (backlog item 67, phase 3) --}}
    @auth
        {{-- the desk's quick note, on every page (step 14.561) --}}
        <x-quick-note />
        @if(\App\Support\EditMode::allowed(auth()->user()))<x-edit.inline-desk />@endif
    @endauth
    @stack('scripts')
</body>
</html>
