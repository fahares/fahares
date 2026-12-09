<?php

/*
 * Prints what one address answers: status, the headers that matter and the HTML, with what changes from run to run
 * (CSRF tokens, the signed visit tag) blanked. One address per process, so no state passes from one page to the next.
 * Run by scripts/dev/html-snapshot.
 */
[, $base, $path] = $argv;
require $base . '/vendor/autoload.php';
$app = require $base . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
// as in the tests: pages render without a frontend build (a worktree has no public/build)
$app->instance(Illuminate\Foundation\Vite::class, new class extends Illuminate\Foundation\Vite
{
    public function __invoke($entrypoints, $buildDirectory = null)
    {
        return new Illuminate\Support\HtmlString('');
    }

    public function __call($method, $parameters)
    {
        return '';
    }

    public function __toString()
    {
        return '';
    }
});
$host = parse_url((string) (getenv('APP_URL') ?: 'http://localhost'), PHP_URL_HOST) ?: 'localhost';
$request = Illuminate\Http\Request::create($path, 'GET', server: [
    'HTTP_HOST' => $host, 'HTTP_ACCEPT_LANGUAGE' => 'fa-IR,fa;q=0.9', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (html-snapshot)',
]);
$response = $kernel->handle($request);
$html = (string) $response->getContent();
// the session's CSRF token, wherever the page carries it (meta tag, forms, JSON given to scripts)
if ($request->hasSession() && ($token = (string) $request->session()->token()) !== '') {
    $html = str_replace($token, '…', $html);
}
$html = preg_replace('#(data-search-log=")\d+#', '$1…', $html);
$html = preg_replace('#(name="fahares-view" content=")[^"]*#', '$1…', $html);
echo 'status: ' . $response->getStatusCode() . "\n";
foreach (['Location', 'X-Robots-Tag', 'Content-Type'] as $header) {
    echo $header . ': ' . $response->headers->get($header, '-') . "\n";
}
if (isset($response->exception) && $response->getStatusCode() >= 500) {
    echo 'exception: ' . $response->exception->getMessage() . "\n";
}
echo "\n" . $html;
