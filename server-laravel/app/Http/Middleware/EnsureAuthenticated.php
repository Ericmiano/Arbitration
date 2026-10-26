<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAuthenticated
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return response()->json(['error' => 'Authentication required'], 401);
        }

        // A session created before suspension/deactivation stays in the
        // cookie store until it expires - this is the per-request check
        // that keeps it from being usable after status changes, not just at
        // the next login (see AAK Arbitration System Audit, A-06).
        if (Auth::user()->status !== 'active') {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['error' => 'This account is no longer active'], 401);
        }

        return $next($request);
    }
}
