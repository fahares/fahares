<?php

use App\Mcp\Servers\ReviewServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
 * The review connector (step 14.892). Signing in is the site's own (OAuth through Passport); the server answers only
 * a signed-in user who may review suggestions, and each tool asks for its own permission again.
 */
Route::middleware('throttle:20,1')->group(function () {
    Mcp::oauthRoutes();
});

Mcp::web('/mcp/review', ReviewServer::class)
    ->middleware(['auth:api', 'can:suggestions.review', 'throttle:120,1']);
