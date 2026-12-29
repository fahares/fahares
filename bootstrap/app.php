<?php

ini_set('memory_limit', '512M');

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Every public route once more under each language's prefix, e.g. /ar/works/{id} (backlog item 138)
        then: fn () => \App\Support\Locales::localizeRoutes(app('router')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        // www.fahares.net moves for good to fahares.net, before anything else runs (step 14.538)
        $middleware->prepend(\App\Http\Middleware\RedirectWwwHost::class);
        // The visitor's address while Cloudflare proxies the site in an outage (backlog item 136)
        $middleware->append(\App\Http\Middleware\CloudflareClientIp::class);
        // An address the bot trap caught is refused for a day, before anything else is done for it (step 14.789)
        $middleware->append(\App\Http\Middleware\BlockTrappedClients::class);
        // search/click only records which rank of an anonymous search was opened (SearchController::click)
        $middleware->validateCsrfTokens(except: ['telegram/webhook', 'search/click', 'messages/inbound']);
        // The language a visitor chose is set by the page's own script (App\Support\LocaleGuess), so it is read plain
        $middleware->encryptCookies(except: [\App\Support\LocaleGuess::COOKIE]);
        // Visit stats (backlog item 103): the signed tag a counted page carries (step 14.473)
        // The page's language is that of its address; before the visit is recorded (backlog item 138)
        $middleware->web(append: [\App\Http\Middleware\SetLocale::class]);
        // …and before the sign-in check, whose redirect to the sign-in page must be in that language
        $middleware->prependToPriorityList(\Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, \App\Http\Middleware\SetLocale::class);
        $middleware->web(append: [\App\Http\Middleware\RecordPageView::class]);
        // Members and the site's health (step 14.535): a member's day of activity; and, for every request, how long it
        // took and a reader's 404, noted after the response is sent
        $middleware->web(append: [\App\Http\Middleware\TouchMemberActivity::class]);
        $middleware->append(\App\Http\Middleware\RecordSiteMetrics::class);
        // What a member did on their desk, by the route's name (step 14.876)
        $middleware->web(append: [\App\Http\Middleware\RecordDeskUse::class]);
        // Private and form pages say noindex (backlog item 72); global, so a sign-in redirect says it too
        $middleware->append(\App\Http\Middleware\RobotsHeader::class);
        $middleware->alias([
            'admin' => \App\Http\Middleware\AdminMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A database that restarts or refuses connections answers 503 with the fahares-down page (backlog item 136)
        $exceptions->render(fn (\Throwable $e, Request $request) => \App\Support\DatabaseUnavailable::render($e, $request));
        // The admins hear of search index errors, at most once an hour (backlog item 25); the error is still logged
        $exceptions->report(function (\Meilisearch\Exceptions\ApiException|\Meilisearch\Exceptions\CommunicationException|\Meilisearch\Exceptions\TimeOutException $e) {
            \App\Notifications\SystemNotices::searchFailed($e);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
