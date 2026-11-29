<?php

namespace App\Http\Middleware;

use App\Support\PageViews;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Visit stats (backlog item 103): gives a page that may be counted its signed tag, which the browser sends back
 * once it has run the page (step 14.473; see PageViews::recordBeacon and the «view» beacon in app.js).
 */
class RecordPageView
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $content = $response->getContent();
        if (is_string($content) && ($tag = PageViews::tag($request, $response))) {
            $meta = '<meta name="fahares-view" content="' . e($tag) . '" data-url="' . e(route('visits.beacon', [], false)) . '">';
            $at = stripos($content, '</head>');
            if ($at !== false) {
                $response->setContent(substr_replace($content, $meta . "\n", $at, 0));
            }
        }

        return $response;
    }
}
