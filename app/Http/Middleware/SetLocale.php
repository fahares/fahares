<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of the page is that of its address (/ar/… is Arabic; backlog item 138). A beta language answers 404 to
 * everyone but staff and those who came with the preview key, and tells crawlers not to index it.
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

        $response = $next($request);
        if (! Locales::isPublic($code)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        return $response;
    }
}
