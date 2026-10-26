<?php

namespace App\Http\Controllers;

use App\Mail\PasswordResetMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\AuditService;
use App\Services\UserProfileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    public function login(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'email' => ['required', 'email'],
                'password' => ['required', 'string'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'Email and password are required'], 400);
        }

        $invalidCredentials = fn () => response()->json(['error' => 'Invalid email or password'], 401);

        $user = User::where('email', $data['email'])->first();

        if (! $user) {
            // Deliberately not audited against a specific user record - there
            // is none to attribute it to, and logging the attempted email
            // here would itself accumulate a list of guessed addresses. The
            // route's rate limiter is the control for this case, not the log.
            return $invalidCredentials();
        }

        if ($user->locked_until && $user->locked_until->isFuture()) {
            AuditService::log($user->id, 'login_blocked_locked_account', 'user', $user->id, null, $request->ip());

            return response()->json(['error' => 'Account temporarily locked. Try again later.'], 423);
        }

        if ($user->status !== 'active') {
            return response()->json(['error' => 'Account is not active'], 403);
        }

        if (! Hash::check($data['password'], $user->password_hash)) {
            $failedCount = $user->failed_login_count + 1;
            $lockingOut = $failedCount >= self::MAX_FAILED_ATTEMPTS;

            $user->update([
                'failed_login_count' => $lockingOut ? 0 : $failedCount,
                'locked_until' => $lockingOut ? now()->addMinutes(self::LOCKOUT_MINUTES) : null,
            ]);

            AuditService::log(
                $user->id,
                $lockingOut ? 'login_failed_account_locked' : 'login_failed',
                'user',
                $user->id,
                ['failedCount' => $failedCount],
                $request->ip(),
            );

            return $invalidCredentials();
        }

        $user->update(['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()]);

        Auth::login($user);
        $request->session()->regenerate();
        // See EnsureAuthenticated - this session stays valid only as long
        // as it matches the password's current change marker.
        $request->session()->put('pwd_changed_at', optional($user->password_changed_at)->timestamp);

        AuditService::log($user->id, 'login', 'user', $user->id, null, $request->ip());

        $fullName = UserProfileService::resolveDisplayName($user->id, $user->role, $user->email);

        return response()->json([
            'id' => $user->public_id,
            'email' => $user->email,
            'role' => $user->role,
            'fullName' => $fullName,
        ]);
    }

    public function requestPasswordReset(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['email' => ['required', 'email']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'A valid email is required'], 400);
        }

        // Same response whether or not the account exists, and whether or
        // not sending actually succeeds - same enumeration reasoning as login.
        $genericResponse = fn () => response()->json(['message' => 'If that email is registered, a reset link has been sent.']);

        $user = User::where('email', $data['email'])->first();
        if (! $user || $user->status !== 'active') {
            return $genericResponse();
        }

        $token = Str::random(64);
        $tokenHash = hash('sha256', $token);

        PasswordResetToken::create([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'expires_at' => now()->addHour(),
        ]);

        $resetUrl = rtrim(config('app.frontend_url'), '/')."/reset-password?token={$token}";
        Mail::to($user->email)->send(new PasswordResetMail($resetUrl));

        AuditService::log($user->id, 'password_reset_requested', 'user', $user->id, null, $request->ip());

        return $genericResponse();
    }

    public function resetPassword(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'token' => ['required', 'string'],
                'newPassword' => ['required', 'string', 'min:8'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'token and a newPassword of at least 8 characters are required'], 400);
        }

        $tokenHash = hash('sha256', $data['token']);
        $invalidToken = fn () => response()->json(['error' => 'This reset link is invalid or has expired.'], 400);

        // Locked and consumed inside one transaction so two requests racing
        // on the same token can't both pass the used_at/expiry check before
        // either writes - only the first ever gets through (AAK Arbitration
        // System Audit, A-11).
        $userId = DB::transaction(function () use ($tokenHash, $data) {
            $resetRecord = PasswordResetToken::where('token_hash', $tokenHash)->lockForUpdate()->first();

            if (! $resetRecord || $resetRecord->used_at || $resetRecord->expires_at->isPast()) {
                return null;
            }

            $resetRecord->update(['used_at' => now()]);

            $user = User::findOrFail($resetRecord->user_id);
            $user->update([
                'password_hash' => Hash::make($data['newPassword']),
                'password_changed_at' => now(),
                'failed_login_count' => 0,
                'locked_until' => null,
            ]);

            return $user->id;
        });

        if ($userId === null) {
            return $invalidToken();
        }

        AuditService::log($userId, 'password_reset_completed', 'user', $userId, null, $request->ip());

        return response()->json(['message' => 'Password has been reset. You can now log in.']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'currentPassword' => ['required', 'string'],
                'newPassword' => ['required', 'string', 'min:8'],
            ]);
        } catch (ValidationException) {
            return response()->json(['error' => 'currentPassword and a newPassword of at least 8 characters are required'], 400);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! Hash::check($data['currentPassword'], $user->password_hash)) {
            return response()->json(['error' => 'Current password is incorrect'], 401);
        }

        $changedAt = now();
        $user->update(['password_hash' => Hash::make($data['newPassword']), 'password_changed_at' => $changedAt]);
        // Keep this session valid - without this, EnsureAuthenticated would
        // reject the very next request from the account that just changed
        // its own password, same as any other now-stale session.
        $request->session()->put('pwd_changed_at', $changedAt->timestamp);

        AuditService::log($user->id, 'password_changed', 'user', $user->id, null, $request->ip());

        return response()->json(['message' => 'Password updated']);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Logged out']);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        return response()->json($this->sessionUserPayload($user));
    }

    /**
     * The SPA's mount-time "is anyone signed in?" probe. Unlike /auth/me -
     * which stays 401-when-anonymous for API callers and its own tests - this
     * always answers 200, with {"user": null} for a visitor who isn't signed
     * in. A signed-out visitor is the normal case on the sign-in screen, and
     * answering it with an error status put a red "Failed to load resource:
     * 401" in every visitor's browser console on first load.
     */
    public function session(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::user();

        return response()->json(['user' => $user ? $this->sessionUserPayload($user) : null]);
    }

    private function sessionUserPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'role' => $user->role,
            'fullName' => UserProfileService::resolveDisplayName($user->id, $user->role, $user->email),
            'email' => $user->email,
        ];
    }

    /**
     * Self-service display-name update. Staff/admin/registrar only -
     * arbitrators and parties display their arbitrators/parties.full_name
     * instead (see UserProfileService), managed through those records, not
     * this endpoint. Accepting this from any role would silently update
     * users.full_name with no visible effect for the other roles, since
     * resolveDisplayName never reads it for them - so it's rejected outright.
     */
    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->isStaff()) {
            return response()->json([
                'error' => 'Your display name is managed through your arbitrator/party record, not here.',
            ], 403);
        }

        try {
            $data = $request->validate(['fullName' => ['required', 'string', 'max:255']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'fullName is required'], 400);
        }

        $user->update(['full_name' => $data['fullName']]);

        return response()->json(['message' => 'Profile updated']);
    }
}
