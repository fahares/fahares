<?php

namespace App\Http\Middleware;

use App\Support\SiteMetrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signed-in member's day of activity (step 14.535): written by the first request of the day only, from the user
 * the request has already loaded.
 */
class TouchMemberActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (($user = $request->user()) instanceof \App\Models\User && \App\Support\Visitors::isPerson($request)) {
            SiteMetrics::touchMember($user);
        }

        return $response;
    }
}
