<?php

namespace App\Http\Middleware;

use App\Support\SiteMetrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global (step 14.535): after the response is sent, notes how long the request took and, for a reader's 404, the
 * path and where its link was. Global, so a path no route matches is seen too.
 */
class RecordSiteMetrics
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        SiteMetrics::noteRequest($request, $response);
    }
}
