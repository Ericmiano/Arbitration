import { apiClient } from './client';
import { SessionUser } from '../types';

// The login response's `id` is the user's public_id (UUID), not the numeric
// session id `/auth/me` returns - so callers should re-fetch the current user
// afterwards rather than trust this return value as a SessionUser.
// A staff or MFA-enabled account doesn't sign in here at all - {mfaRequired: true}
// means the password was correct but verifyMfa() below still has to
// succeed before any session exists. mfaMethod says where the code comes
// from: 'email' (sent just now) or 'app' (authenticator).
export type MfaMethod = 'email' | 'app';

export async function login(
  email: string,
  password: string,
): Promise<{ mfaRequired: true; mfaMethod: MfaMethod } | { mfaRequired?: false; email: string; role: string }> {
  const { data } = await apiClient.post('/auth/login', { email, password });
  if (data.mfaRequired) return { mfaRequired: true, mfaMethod: data.mfaMethod === 'email' ? 'email' : 'app' };
  return { email: data.email, role: data.role };
}

/** Emails a fresh sign-in code (replacing the last one) for the sign-in in progress. */
export async function resendLoginCode(): Promise<void> {
  await apiClient.post('/auth/mfa/resend');
}

/** Step 2 of login - the emailed 6-digit code, or an authenticator code / recovery code. */
export async function verifyMfa(code: string): Promise<{ email: string; role: string }> {
  const { data } = await apiClient.post('/auth/mfa/verify', { code });
  return { email: data.email, role: data.role };
}

export async function logout(): Promise<void> {
  await apiClient.post('/auth/logout');
}

export async function fetchCurrentUser(): Promise<SessionUser | null> {
  try {
    const { data } = await apiClient.get('/auth/me');
    return data;
  } catch {
    return null;
  }
}

/**
 * Mount-time "who is signed in?" probe. /auth/session always answers 200 -
 * {user: null} for an anonymous visitor - so a signed-out visitor's first
 * page load doesn't put a failed request (a red 401) in the console the way
 * calling /auth/me, which correctly 401s for API callers, would.
 */
export async function fetchSessionUser(): Promise<SessionUser | null> {
  try {
    const { data } = await apiClient.get<{ user: SessionUser | null }>('/auth/session');
    return data?.user ?? null;
  } catch {
    return null;
  }
}

export async function changePassword(currentPassword: string, newPassword: string): Promise<void> {
  await apiClient.post('/auth/change-password', { currentPassword, newPassword });
}

export async function updateProfile(fullName: string): Promise<void> {
  await apiClient.patch('/auth/profile', { fullName });
}

export async function requestPasswordReset(email: string): Promise<void> {
  await apiClient.post('/auth/request-password-reset', { email });
}

export async function resetPassword(token: string, newPassword: string): Promise<void> {
  await apiClient.post('/auth/reset-password', { token, newPassword });
}

export async function fetchMfaStatus(): Promise<boolean> {
  const { data } = await apiClient.get('/auth/mfa/status');
  return data.enabled;
}

/** Starts MFA enrollment - returns the secret and an otpauth:// URI for a QR code; MFA isn't enabled until mfaConfirm() proves the authenticator app actually has it. */
export async function mfaSetup(): Promise<{ secret: string; otpAuthUri: string }> {
  const { data } = await apiClient.post('/auth/mfa/setup');
  return data;
}

/** Enables MFA and returns the recovery codes in plaintext - the only time they're ever shown; save them now. */
export async function mfaConfirm(code: string): Promise<{ recoveryCodes: string[] }> {
  const { data } = await apiClient.post('/auth/mfa/confirm', { code });
  return data;
}

export async function mfaDisable(currentPassword: string): Promise<void> {
  await apiClient.post('/auth/mfa/disable', { currentPassword });
}
