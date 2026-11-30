<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Switches a route off while the system runs in recommend-only mode (config app.recommend_only). */
class EnsureFullMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.recommend_only')) {
            return response()->json(['error' => 'Not found'], 404);
        }

        return $next($request);
    }
}
