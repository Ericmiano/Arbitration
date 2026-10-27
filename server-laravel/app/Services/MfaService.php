<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Standard TOTP (RFC 6238) second factor - the mfa_secret/mfa_enabled
 * columns existed but nothing ever turned this on (AAK Arbitration System
 * Audit, A-16). User-controlled (each account opts in from Settings),
 * not mandatory for any role yet - making it mandatory without a setup
 * grace period would lock out every existing account the moment it
 * shipped; that's a rollout policy decision, not a code one.
 */
class MfaService
{
    private const RECOVERY_CODE_COUNT = 8;

    private static function engine(): Google2FA
    {
        return new Google2FA;
    }

    /** A new secret, not yet persisted as the user's active one - callers store it on a pending column/field until confirm() verifies a real code against it. */
    public static function generateSecret(): string
    {
        return self::engine()->generateSecretKey();
    }

    /**
     * The otpauth:// URI an authenticator app (Google Authenticator, Authy,
     * 1Password, ...) needs to add the account - rendered client-side as a
     * QR code, or entered manually; no external QR-image service is called
     * from here (the package's own getQRCodeUrl() shells out to a Google
     * Charts endpoint that's been deprecated for years).
     */
    public static function otpAuthUri(string $secret, string $email): string
    {
        $issuer = rawurlencode(config('app.name', 'AAK Arbitration'));
        $label = rawurlencode($email);

        return "otpauth://totp/{$issuer}:{$label}?secret={$secret}&issuer={$issuer}&algorithm=SHA1&digits=6&period=30";
    }

    /** True if $code is a currently-valid TOTP code for $secret (small window for clock drift between server and phone). */
    public static function verifyCode(string $secret, string $code): bool
    {
        return self::engine()->verifyKey($secret, $code, 1) === true;
    }

    /** @return string[] plaintext codes, shown to the user exactly once - only their hashes are ever persisted. */
    public static function generateRecoveryCodes(): array
    {
        return array_map(
            fn () => Str::upper(Str::random(4).'-'.Str::random(4)),
            range(1, self::RECOVERY_CODE_COUNT),
        );
    }

    public static function hashRecoveryCodes(array $plaintextCodes): array
    {
        return array_map(fn (string $code) => Hash::make($code), $plaintextCodes);
    }

    /**
     * Checks $code against the user's remaining recovery codes and, if it
     * matches, removes that one (single-use, same discipline as
     * password_reset_tokens) and persists the shrunk list. Returns false
     * without consuming anything on no match.
     */
    public static function redeemRecoveryCode(User $user, string $code): bool
    {
        $hashes = $user->mfa_recovery_codes ?? [];
        foreach ($hashes as $index => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$index]);
                $user->update(['mfa_recovery_codes' => array_values($hashes)]);

                return true;
            }
        }

        return false;
    }
}
