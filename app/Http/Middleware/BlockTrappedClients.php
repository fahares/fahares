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
            // The same text nginx gives those it refuses: where the whole data can be downloaded (step 14.816)
            return response((string) @file_get_contents(public_path('refused.txt')) ?: 'Too many requests.', 429, ['Retry-After' => '3600', 'Content-Type' => 'text/plain; charset=utf-8', 'X-Robots-Tag' => 'noindex']);
        }

        return $next($request);
    }
}
