<?php

namespace App\Http\Controllers;

use App\Mail\LoginCodeMail;
use App\Mail\PasswordResetMail;
use App\Models\PasswordResetToken;
use App\Models\User;
use App\Services\AuditService;
use App\Services\MfaService;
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
    // Growing delays instead of a hard lockout (Nov 2026): a fixed 15-minute
    // lock let anyone who knew an email shut its owner out with 5 guesses.
    // The first FREE_ATTEMPTS failures cost nothing (typos), then each one
    // doubles the wait before the next attempt counts: 30s, 1m, 2m ... 15m.
    private const FREE_ATTEMPTS = 4;

    private const FIRST_DELAY_SECONDS = 30;

    private const MAX_DELAY_SECONDS = 900;

    // 10 minutes: long enough for an emailed code to arrive and be typed in.
    private const MFA_CHALLENGE_TTL_SECONDS = 600;

    /** Counts a failed password/MFA attempt and sets the wait before the next one; returns the new count. */
    private function recordFailedAttempt(User $user): int
    {
        $failed = $user->failed_login_count + 1;
        $delay = $failed > self::FREE_ATTEMPTS
            ? min(self::FIRST_DELAY_SECONDS * 2 ** ($failed - self::FREE_ATTEMPTS - 1), self::MAX_DELAY_SECONDS)
            : 0;
        $user->update(['failed_login_count' => $failed, 'locked_until' => $delay ? now()->addSeconds($delay) : null]);

        return $failed;
    }

    /**
     * Emails a fresh one-time sign-in code, replacing any earlier one and
     * restarting its 10 minutes. Only the hash is kept, in the server-side
     * session. Null on success, otherwise the error response to return.
     */
    private function sendLoginCode(Request $request, User $user): ?JsonResponse
    {
        $code = (string) random_int(100000, 999999);
        $request->session()->put('mfa_email_code_hash', hash('sha256', $code));
        $request->session()->put('mfa_pending_at', now()->timestamp);
        try {
            Mail::to($user->email)->send(new LoginCodeMail($code));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'Could not send your sign-in code. Try again in a moment.'], 503);
        }

        return null;
    }

    /** Null while the account may try again, otherwise the "wait N seconds" response. */
    private function waitResponse(User $user): ?JsonResponse
    {
        if (! $user->locked_until || ! $user->locked_until->isFuture()) {
            return null;
        }
        $seconds = max(1, (int) ceil(now()->diffInSeconds($user->locked_until)));

        return response()->json(['error' => "Too many failed attempts. Try again in {$seconds} seconds."], 429)
            ->header('Retry-After', (string) $seconds);
    }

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
            // One discarded bcrypt round so an unknown email takes as long as a
            // real wrong password (pentest, Nov 2026: ~60ms vs ~530ms let
            // anyone test which emails have accounts).
            Hash::make($data['password']);

            return $invalidCredentials();
        }

        // Checked before the password, so guesses made during the wait are
        // never evaluated (and don't extend it).
        if ($wait = $this->waitResponse($user)) {
            AuditService::log($user->id, 'login_blocked_wait', 'user', $user->id, null, $request->ip());

            return $wait;
        }

        if (! Hash::check($data['password'], $user->password_hash)) {
            $failedCount = $this->recordFailedAttempt($user);
            AuditService::log($user->id, 'login_failed', 'user', $user->id, ['failedCount' => $failedCount], $request->ip());

            return $invalidCredentials();
        }

        // Only after the password is proven - otherwise this told anyone
        // which emails belong to suspended accounts.
        if ($user->status !== 'active') {
            return response()->json(['error' => 'Account is not active'], 403);
        }

        if (config('app.recommend_only') && ! $user->isStaff()) {
            return response()->json(['error' => 'Sign-in is limited to AAK staff for now.'], 403);
        }

        // Staff without an authenticator app get an emailed one-time code instead.
        $emailCode = ! $user->mfa_enabled && config('app.staff_login_code') && $user->isStaff();

        if ($user->mfa_enabled || $emailCode) {
            // The failed-attempt counter is NOT reset here: re-entering a
            // known password must not wipe out failed MFA guesses, or the
            // lockout never triggers for MFA (pentest, Nov 2026). verifyMfa()
            // resets it on a successful code.
            // Password verified, but no session/auth is established yet -
            // the pending state lives in the (already-started regardless of
            // auth status) session itself, short-lived and cleared the
            // moment verifyMfa() succeeds or it expires (AAK Arbitration
            // System Audit, A-16).
            $request->session()->regenerate();
            $request->session()->put('mfa_pending_user_id', $user->id);
            $request->session()->put('mfa_pending_at', now()->timestamp);

            if ($emailCode && ($failed = $this->sendLoginCode($request, $user))) {
                return $failed;
            }

            AuditService::log($user->id, 'login_password_verified_mfa_pending', 'user', $user->id, ['method' => $emailCode ? 'email' : 'app'], $request->ip());

            return response()->json(['mfaRequired' => true, 'mfaMethod' => $emailCode ? 'email' : 'app']);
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

    /**
     * Step 2 of login for an account with MFA enabled - a TOTP code or one
     * of the account's recovery codes. Reuses the same failed-attempt
     * lockout as the password step: a stolen password without the second
     * factor is exactly the brute-force scenario MFA exists to stop, so
     * guessing codes here must cost the same as guessing passwords.
     */
    public function verifyMfa(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'A code is required'], 400);
        }

        $invalidSession = fn () => response()->json(['error' => 'This sign-in attempt has expired - please sign in again'], 401);

        $pendingKeys = ['mfa_pending_user_id', 'mfa_pending_at', 'mfa_email_code_hash'];
        $userId = $request->session()->get('mfa_pending_user_id');
        $pendingAt = $request->session()->get('mfa_pending_at');
        $emailCodeHash = $request->session()->get('mfa_email_code_hash');
        if (! $userId || ! $pendingAt || (now()->timestamp - (int) $pendingAt) > self::MFA_CHALLENGE_TTL_SECONDS) {
            $request->session()->forget($pendingKeys);

            return $invalidSession();
        }

        $user = User::find($userId);
        if (! $user || (! $user->mfa_enabled && ! $emailCodeHash) || $user->status !== 'active') {
            $request->session()->forget($pendingKeys);

            return $invalidSession();
        }

        if ($wait = $this->waitResponse($user)) {
            return $wait;
        }

        $code = trim($data['code']);
        $verified = $emailCodeHash
            ? hash_equals($emailCodeHash, hash('sha256', $code))
            : MfaService::verifyCode($user->mfa_secret, $code) || MfaService::redeemRecoveryCode($user, $code);

        if (! $verified) {
            $failedCount = $this->recordFailedAttempt($user);
            AuditService::log($user->id, 'mfa_verification_failed', 'user', $user->id, ['failedCount' => $failedCount], $request->ip());

            return response()->json(['error' => 'Invalid code'], 401);
        }

        $request->session()->forget($pendingKeys); // the code works once
        $user->update(['failed_login_count' => 0, 'locked_until' => null, 'last_login_at' => now()]);

        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('pwd_changed_at', optional($user->password_changed_at)->timestamp);

        AuditService::log($user->id, 'login', 'user', $user->id, ['mfa' => true], $request->ip());

        $fullName = UserProfileService::resolveDisplayName($user->id, $user->role, $user->email);

        return response()->json([
            'id' => $user->public_id,
            'email' => $user->email,
            'role' => $user->role,
            'fullName' => $fullName,
        ]);
    }

    /**
     * "Send a new code" on the sign-in code screen, for when the first email
     * never arrives. Only for a sign-in that already passed the password step
     * in this session; rate-limited with login (throttle:login).
     */
    public function resendLoginCode(Request $request): JsonResponse
    {
        $userId = $request->session()->get('mfa_pending_user_id');
        $user = $userId && $request->session()->has('mfa_email_code_hash') ? User::find($userId) : null;
        if (! $user || $user->status !== 'active') {
            return response()->json(['error' => 'This sign-in attempt has expired - please sign in again'], 401);
        }
        if ($wait = $this->waitResponse($user)) {
            return $wait;
        }
        if ($failed = $this->sendLoginCode($request, $user)) {
            return $failed;
        }

        AuditService::log($user->id, 'login_code_resent', 'user', $user->id, null, $request->ip());

        return response()->json(['message' => 'A new code has been sent.']);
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
