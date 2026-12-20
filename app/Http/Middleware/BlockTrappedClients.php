<?php

namespace App\Http\Middleware;

use App\Support\BotTrap;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuses an address the bot trap caught, for a day (App\Support\BotTrap, step 14.789) */
class BlockTrappedClients
{
    public function handle(Request $request, Closure $next): Response
    {
        if (BotTrap::banned((string) $request->ip())) {
            return response('Too many requests.', 429, ['Retry-After' => '3600', 'Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
        }

        return $next($request);
    }
}
