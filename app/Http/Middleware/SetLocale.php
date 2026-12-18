<?php

namespace App\Http\Middleware;

use App\Support\LocaleGuess;
use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of the page is that of its address (/ar/… is Arabic; backlog item 138). A beta language answers 404 to
 * everyone but staff and those who came with the preview key, and tells crawlers not to index it. The guess of a
 * visitor's language is App\Support\LocaleGuess.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $code = Locales::ofRoute($request->route());
        if (! Locales::isPublic($code)) {
            $key = (string) config('locales.preview_key');
            if ($key !== '' && hash_equals($key, (string) $request->query('preview'))) {
                $request->session()->put('locale_preview', true);
            }
            abort_unless($request->user()?->canAccessAdmin() || $request->session()->get('locale_preview'), 404);
        }
        app()->setLocale($code);

        // A member's language follows the one they chose with the language switch (step 14.646): what the site sends
        // them goes out in it. Written without touching updated_at or the user's observers.
        $user = $request->user();
        $chosen = $user ? LocaleGuess::chosen($request) : null;
        if ($chosen !== null && $user->locale !== $chosen) {
            \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->update(['locale' => $chosen]);
            $user->setAttribute('locale', $chosen)->syncOriginalAttribute('locale');
        }

        // An address without a language prefix is an old one (step 14.719): the home page goes to the visitor's
        // language, any other page for good to the default language's copy, with its query string
        if (Locales::isBare($request->route()) && $request->isMethodSafe()) {
            if (Locales::routeName($request->route()) === 'home') {
                return redirect()->to(Locales::route(LocaleGuess::root($request), 'home'), 302,
                    ['Vary' => 'Accept-Language, Cookie', 'Cache-Control' => 'private, no-store']);
            }

            return redirect()->to(Locales::url($code, $request, query: true), 301);
        }

        // A visitor who came to the home page from outside goes on to the language they chose or their browser asks
        // for (step 14.641); never a crawler, and never from any other page
        if ($to = LocaleGuess::redirect($request)) {
            return redirect()->to($to, 302, ['Vary' => 'Accept-Language, Cookie', 'Cache-Control' => 'private, no-store']);
        }

        $response = $next($request);
        if (! Locales::isPublic($code)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
