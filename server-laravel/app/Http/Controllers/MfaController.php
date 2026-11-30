<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditService;
use App\Services\MfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Self-service MFA enrollment from Settings. Required for staff accounts
 * (config app.staff_mfa_required, enforced in EnsureAuthenticated), optional
 * for everyone else. See AuthController for the login-time challenge this
 * enables. AAK Arbitration System Audit, A-16.
 */
class MfaController extends Controller
{
    /**
     * Starts enrollment: generates a secret and returns it (plus the
     * otpauth:// URI for a QR code) without turning MFA on yet - confirm()
     * must prove the authenticator app actually has it before it's live.
     */
    public function setup(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        if ($user->mfa_enabled) {
            return response()->json(['error' => 'MFA is already enabled - disable it first to set up a new authenticator'], 400);
        }

        $secret = MfaService::generateSecret();
        $user->update(['mfa_secret' => $secret]);

        return response()->json([
            'secret' => $secret,
            'otpAuthUri' => MfaService::otpAuthUri($secret, $user->email),
        ]);
    }

    /**
     * Proves the authenticator app was set up correctly before MFA starts
     * being enforced at login. Returns the recovery codes in plaintext -
     * the only time they're ever visible; only their hashes are stored.
     */
    public function confirm(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'A code is required'], 400);
        }

        if (! $user->mfa_secret) {
            return response()->json(['error' => 'Start setup first'], 400);
        }
        if (! MfaService::verifyCode($user->mfa_secret, trim($data['code']))) {
            return response()->json(['error' => 'That code is not valid - check your authenticator app and try again'], 400);
        }

        $recoveryCodes = MfaService::generateRecoveryCodes();
        $user->update([
            'mfa_enabled' => true,
            'mfa_recovery_codes' => MfaService::hashRecoveryCodes($recoveryCodes),
        ]);

        AuditService::log($user->id, 'mfa_enabled', 'user', $user->id, null, $request->ip());

        return response()->json(['message' => 'MFA enabled', 'recoveryCodes' => $recoveryCodes]);
    }

    /** Requires the current password - MFA is exactly the control that shouldn't be removable by a stolen session alone. */
    public function disable(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            $data = $request->validate(['currentPassword' => ['required', 'string']]);
        } catch (ValidationException) {
            return response()->json(['error' => 'currentPassword is required'], 400);
        }
        if (! Hash::check($data['currentPassword'], $user->password_hash)) {
            return response()->json(['error' => 'Current password is incorrect'], 401);
        }
        if (config('app.staff_mfa_required') && $user->isStaff()) {
            return response()->json(['error' => 'Two-step sign-in is required for AAK staff accounts.'], 400);
        }

        $user->update(['mfa_enabled' => false, 'mfa_secret' => null, 'mfa_recovery_codes' => null]);

        AuditService::log($user->id, 'mfa_disabled', 'user', $user->id, null, $request->ip());

        return response()->json(['message' => 'MFA disabled']);
    }

    public function status(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();

        return response()->json(['enabled' => $user->mfa_enabled]);
    }
}
