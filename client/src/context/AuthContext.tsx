import { createContext, ReactNode, useContext, useEffect, useState } from 'react';
import * as authApi from '../api/auth';
import { SessionUser } from '../types';

interface AuthContextValue {
  user: SessionUser | null;
  loading: boolean;
  /** Resolves to true if the account has MFA enabled - no session exists yet in that case; call verifyMfa() to finish signing in. */
  login: (email: string, password: string) => Promise<{ mfaRequired: boolean }>;
  verifyMfa: (code: string) => Promise<void>;
  logout: () => Promise<void>;
  /** Re-reads the signed-in user, e.g. after finishing two-step sign-in setup. */
  refreshUser: () => Promise<void>;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const [user, setUser] = useState<SessionUser | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    authApi
      .fetchSessionUser()
      .then(setUser)
      .finally(() => setLoading(false));
  }, []);

  async function login(email: string, password: string) {
    const result = await authApi.login(email, password);
    if (result.mfaRequired) return { mfaRequired: true };
    const current = await authApi.fetchCurrentUser();
    setUser(current);
    return { mfaRequired: false };
  }

  async function verifyMfa(code: string) {
    await authApi.verifyMfa(code);
    const current = await authApi.fetchCurrentUser();
    setUser(current);
  }

  async function logout() {
    await authApi.logout();
    setUser(null);
  }

  async function refreshUser() {
    setUser(await authApi.fetchCurrentUser());
  }

  return <AuthContext.Provider value={{ user, loading, login, verifyMfa, logout, refreshUser }}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used within an AuthProvider');
  return context;
}
