import { apiClient } from './client';
import { SessionUser } from '../types';

// The login response's `id` is the user's public_id (UUID), not the numeric
// session id `/auth/me` returns - so callers should re-fetch the current user
// afterwards rather than trust this return value as a SessionUser.
export async function login(email: string, password: string): Promise<{ email: string; role: string }> {
  const { data } = await apiClient.post('/auth/login', { email, password });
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
