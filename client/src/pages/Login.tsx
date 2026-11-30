import { FormEvent, useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { resendLoginCode, type MfaMethod } from '../api/auth';
import aakMark from '../assets/aak-logo-mark.webp';
import { usePageTitle } from '../lib/usePageTitle';

// The server's own wording (e.g. "Try again in 30 seconds"), when it sent one.
function serverMessage(err: unknown): string | null {
  const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
  return typeof message === 'string' ? message : null;
}

export function Login() {
  usePageTitle('Sign in', { indexable: true });
  const { user, loading, login, verifyMfa } = useAuth();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [mfaCode, setMfaCode] = useState('');
  const [awaitingMfa, setAwaitingMfa] = useState<MfaMethod | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [resending, setResending] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);

  if (!loading && user) {
    return <Navigate to="/dashboard" replace />;
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      const { mfaMethod } = await login(email, password);
      setAwaitingMfa(mfaMethod);
    } catch (err) {
      // 503 = password accepted but the code email failed - go to the code
      // screen anyway so "Send a new code" can retry it.
      if ((err as { response?: { status?: number } }).response?.status === 503) setAwaitingMfa('email');
      setError(serverMessage(err) ?? 'Invalid email or password');
    } finally {
      setSubmitting(false);
    }
  }

  async function handleResendCode() {
    setError(null);
    setNotice(null);
    setResending(true);
    try {
      await resendLoginCode();
      setNotice(`A new code is on its way to ${email}. Only the newest code works.`);
    } catch (err) {
      setError(serverMessage(err) ?? 'Could not send a new code. Try again in a moment.');
    } finally {
      setResending(false);
    }
  }

  async function handleVerifyMfa(event: FormEvent) {
    event.preventDefault();
    setError(null);
    setSubmitting(true);
    try {
      await verifyMfa(mfaCode);
    } catch (err) {
      setError(serverMessage(err) ?? 'Invalid code');
      setMfaCode('');
    } finally {
      setSubmitting(false);
    }
  }

  if (awaitingMfa) {
    return (
      <div className="min-h-screen bg-app-bg flex items-center justify-center px-16">
        <div className="w-full max-w-[360px] bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] px-30 py-34">
          {awaitingMfa === 'email' ? (
            <>
              <h1 className="m-0 text-20 font-semibold tracking-[-0.02em]">Check your email</h1>
              <p className="mt-8 mb-0 text-15 text-ink-2 leading-[1.5]">
                We sent a 6-digit sign-in code to <strong>{email}</strong>. It expires in 10 minutes. Not there? Check
                spam, or send a new code below.
              </p>
            </>
          ) : (
            <>
              <h1 className="m-0 text-20 font-semibold tracking-[-0.02em]">Enter your authenticator code</h1>
              <p className="mt-8 mb-0 text-15 text-ink-2 leading-[1.5]">
                Open your authenticator app and enter the current 6-digit code, or one of your recovery codes.
              </p>
            </>
          )}

          <form onSubmit={handleVerifyMfa} className="mt-20 flex flex-col gap-16">
            <label className="flex flex-col gap-6">
              <span className="font-mono text-13 tracking-[0.11em] text-muted uppercase">Code</span>
              <input
                id="mfaCode"
                type="text"
                inputMode="numeric"
                autoFocus
                value={mfaCode}
                onChange={(e) => setMfaCode(e.target.value)}
                required
                className="border-0 border-b border-rule bg-transparent py-6 text-15 outline-none tracking-[0.1em]"
              />
            </label>

            {error && (
              <p role="alert" className="text-15 text-red">
                {error}
              </p>
            )}

            {notice && (
              <p role="status" className="text-15 text-green">
                {notice}
              </p>
            )}

            <button
              type="submit"
              disabled={submitting}
              className="mt-4 min-h-[31px] px-14 py-6 bg-red border-0 text-white text-15 font-medium cursor-pointer whitespace-nowrap hover:bg-red-hover disabled:opacity-60"
            >
              {submitting ? 'Verifying...' : 'Verify'}
            </button>

            {awaitingMfa === 'email' && (
              <button
                type="button"
                onClick={handleResendCode}
                disabled={resending}
                className="bg-transparent border-0 p-0 text-15 text-ink cursor-pointer underline hover:text-red text-left disabled:opacity-60 disabled:cursor-wait"
              >
                {resending ? 'Sending...' : 'Send a new code'}
              </button>
            )}

            <button
              type="button"
              onClick={() => {
                setNotice(null);
                setAwaitingMfa(null);
                setMfaCode('');
                setError(null);
              }}
              className="bg-transparent border-0 p-0 text-15 text-ink-2 cursor-pointer hover:text-red text-left"
            >
              Back to sign in
            </button>
          </form>
        </div>
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-app-bg flex items-center justify-center px-16">
      <div className="w-full max-w-[360px] bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] px-30 py-34">
        <img src={aakMark} alt="The Architectural Association of Kenya" className="w-54 h-54" />
        {/* The wordmark doubles as the page's single H1; the sr-only suffix says which screen this is. */}
        <h1 className="mt-14 font-normal">
          <span className="block font-mono text-17 font-semibold tracking-[0.16em] text-ink">
            A<span className="text-red">A</span>K
          </span>{' '}
          <span className="block mt-5 font-mono text-13 tracking-[0.14em] text-muted">ARBITRATION REGISTER</span>
          <span className="sr-only"> - Sign in</span>
        </h1>

        <form onSubmit={handleSubmit} className="mt-24 flex flex-col gap-16">
          <label className="flex flex-col gap-6">
            <span className="font-mono text-13 tracking-[0.11em] text-muted uppercase">Email</span>
            <input
              id="email"
              type="email"
              value={email}
              onChange={(e) => setEmail(e.target.value)}
              required
              className="border-0 border-b border-rule bg-transparent py-6 text-15 outline-none"
            />
          </label>
          <label className="flex flex-col gap-6">
            <span className="font-mono text-13 tracking-[0.11em] text-muted uppercase">Password</span>
            <input
              id="password"
              type="password"
              value={password}
              onChange={(e) => setPassword(e.target.value)}
              required
              className="border-0 border-b border-rule bg-transparent py-6 text-15 outline-none"
            />
          </label>

          {error && (
            <p role="alert" className="text-15 text-red">
              {error}
            </p>
          )}

          <button
            type="submit"
            disabled={submitting}
            className="mt-4 min-h-[31px] px-14 py-6 bg-red border-0 text-white text-15 font-medium cursor-pointer whitespace-nowrap hover:bg-red-hover disabled:opacity-60"
          >
            {submitting ? 'Signing in...' : 'Log in'}
          </button>

          <Link to="/forgot-password" className="text-15 text-ink-2 hover:text-red">
            Forgot password?
          </Link>
        </form>
      </div>
    </div>
  );
}
