<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\DeskUsage;
use App\Support\Locales;
use App\Support\Visitors;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Notes what a member did on their desk (step 14.876, App\Support\DeskUsage), after the response is sent. */
class RecordDeskUse
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $route = Locales::routeName($request->route());
        if (! $route || ! str_starts_with($route, 'desk')) {
            return;
        }
        if (($user = $request->user()) instanceof User && Visitors::isPerson($request)) {
            DeskUsage::count($user, DeskUsage::eventsOf($route, $request, $response));
        }
    }
}
