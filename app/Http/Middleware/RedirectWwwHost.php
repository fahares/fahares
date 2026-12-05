<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * www.fahares.net answers with a permanent redirect to the same address on fahares.net (step 14.538).
 *
 * It served every page itself before, so Google crawled each record twice and spent the young site's crawl budget on
 * the copy (Search Console listed www pages as "Crawled - currently not indexed"). The site's own host is APP_URL's.
 */
class RedirectWwwHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $site = parse_url((string) config('app.url'));
        $host = $site['host'] ?? null;
        if ($host !== null && strcasecmp($request->getHost(), 'www.'.$host) === 0) {
            $port = isset($site['port']) ? ':'.$site['port'] : '';
            $target = ($site['scheme'] ?? 'https').'://'.$host.$port.$request->getRequestUri();

            // 308 keeps a form's method and body; a GET or HEAD gets the 301 crawlers know best
            return redirect()->away($target, $request->isMethodSafe() ? 301 : 308);
        }

        return $next($request);
    }
}
