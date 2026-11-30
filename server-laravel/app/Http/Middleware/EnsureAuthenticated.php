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

        $user = Auth::user();

        // A session created before suspension/deactivation stays in the
        // cookie store until it expires - this is the per-request check
        // that keeps it from being usable after status changes, not just at
        // the next login (see AAK Arbitration System Audit, A-06).
        if ($user->status !== 'active') {
            return $this->reject($request, 'This account is no longer active');
        }

        // Recommend-only mode: sessions opened by arbitrators/parties before
        // the switch end here, not just at their next login.
        if (config('app.recommend_only') && ! $user->isStaff()) {
            return $this->reject($request, 'Sign-in is limited to AAK staff for now.');
        }

        // Session stays open (unlike reject()), but nothing beyond enrolling
        // in two-step sign-in is reachable until it's set up.
        if ($user->needsMfaSetup() && ! $request->is('api/auth/me', 'api/auth/logout', 'api/auth/mfa/*')) {
            return response()->json(['error' => 'Set up two-step sign-in to continue.', 'mfaSetupRequired' => true], 403);
        }

        // Every other session this user has - on another device, or one an
        // attacker stole - must stop working the moment the password
        // changes, not just the one that changed it. There's no per-user
        // session list to delete from (sessions may be file-backed, not
        // database-backed), so login stamps this marker and every request
        // since is compared against the user's current password_changed_at;
        // a mismatch means this session predates the change (see AAK
        // Arbitration System Audit, A-11).
        $sessionMarker = $request->session()->get('pwd_changed_at');
        $currentMarker = optional($user->password_changed_at)->timestamp;
        if ($sessionMarker !== $currentMarker) {
            return $this->reject($request, 'Your password has changed - please sign in again');
        }

        return $next($request);
    }

    private function reject(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['error' => $message], 401);
    }
}
