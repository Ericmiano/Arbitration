<?php

use Illuminate\Support\Facades\Route;

/**
 * Single-domain cPanel hosting: the built React SPA's static files
 * (index.html + assets/*) are deployed straight into this app's public/
 * alongside Laravel's own index.php (see DEPLOYMENT.md). Apache serves any
 * real file - the SPA's JS/CSS, favicons, robots.txt, llms.txt - directly
 * with no PHP involved; only paths that don't match a real file reach here.
 *
 * /api/* is handled entirely by routes/api.php and never reaches this
 * fallback, since Laravel only falls through to it once nothing else -
 * including every defined api.php route - matched. The explicit is('api/*')
 * guard below is just a safety net for a request whose METHOD doesn't match
 * any defined api route (e.g. DELETE on a GET-only endpoint): it should
 * still 404 as an API caller expects, not get handed the SPA's HTML.
 *
 * Every other path gets the SPA, but only the routes the React router
 * actually renders get a 200. Anything else still receives index.html - so
 * the app's own "Page not found" screen shows - with a real 404 status, so
 * crawlers, link checkers and uptime monitors see a typo'd URL as missing
 * instead of as one more copy of the app. Keep this list in step with
 * client/src/App.tsx.
 *
 * In local dev the frontend isn't built into public/ at all - it runs on
 * its own Vite dev server (port 5173) - so this route is production-only in
 * practice, and harmlessly 404s if hit before a build exists.
 */
Route::fallback(function () {
    if (request()->is('api/*')) {
        abort(404);
    }

    $indexPath = public_path('index.html');
    if (! is_file($indexPath)) {
        abort(404);
    }

    // Defined inside the closure, not as a file-level constant: .cpanel.yml
    // runs `php artisan route:cache`, after which this file is never loaded
    // again and only the serialized closure survives.
    $knownSpaRoutes = [
        '#^/$#',
        '#^/(login|forgot-password|reset-password|dashboard|cases|cases/new|documents|hearings|notifications|settings|arbitrators|parties|organizations|projects|reports|users|audit-log)$#',
        '#^/cases/[^/]+$#',
        '#^/arbitrators/[^/]+$#',
    ];

    $path = request()->path() === '/' ? '/' : '/'.trim(request()->path(), '/');
    $isKnownRoute = collect($knownSpaRoutes)->contains(fn (string $pattern) => preg_match($pattern, $path) === 1);

    // A plain response rather than response()->file(): Symfony's
    // BinaryFileResponse only streams its file for 2xx statuses, so a 404
    // built that way arrives with an empty body - a blank page instead of
    // the app's "Page not found" screen. index.html is a few KB.
    return response(file_get_contents($indexPath), $isKnownRoute ? 200 : 404, [
        'Content-Type' => 'text/html; charset=UTF-8',
        // index.html names the current hashed bundles - never let a browser
        // or proxy keep an old copy that points at assets a deploy removed.
        'Cache-Control' => 'no-cache, must-revalidate',
    ]);
});
