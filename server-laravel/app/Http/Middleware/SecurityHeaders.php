<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applied globally (every /api/* JSON response and the SPA shell served by
 * routes/web.php's fallback) - this app had no security headers at all
 * before this. script-src stays strict ('self' only, no unsafe-inline/eval)
 * since every script the app loads - the built Vite bundle, the JSON-LD
 * structured-data block in index.html (a non-executable data block, not
 * governed by script-src) - is same-origin or non-executable. style-src
 * allows 'unsafe-inline' deliberately: Reports.tsx sets two chart bars'
 * height/width from computed numbers via the style attribute, and Tailwind
 * can't express a continuous runtime value as a static utility class: the
 * risk this accepts (inline CSS injection) is far narrower than the
 * inline-script injection script-src actually guards against.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // PHP adds this at the SAPI level (expose_php), advertising the exact
        // PHP version to anyone scanning for known-vulnerable builds.
        header_remove('X-Powered-By');

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=(), payment=()');
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]));

        // Only over a connection that's actually HTTPS - sending this over
        // plain HTTP in local dev would make a browser remember and force
        // HTTPS for that origin (e.g. localhost) well beyond this session.
        if ($request->secure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
