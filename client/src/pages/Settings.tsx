import { FormEvent, useEffect, useState } from 'react';
import { changePassword, fetchMfaStatus, mfaConfirm, mfaDisable, mfaSetup, updateProfile } from '../api/auth';
import { useAuth } from '../context/AuthContext';
import { usePageTitle } from '../lib/usePageTitle';

export function Settings() {
  usePageTitle('Settings');
  const { user, refreshUser } = useAuth();
  const isStaff = user?.role === 'admin' || user?.role === 'registrar' || user?.role === 'staff';
  const [nameError, setNameError] = useState<string | null>(null);
  const [nameSaved, setNameSaved] = useState(false);
  const [passwordError, setPasswordError] = useState<string | null>(null);
  const [passwordSaved, setPasswordSaved] = useState(false);

  const [mfaEnabled, setMfaEnabled] = useState<boolean | null>(null);
  const [mfaSetupData, setMfaSetupData] = useState<{ secret: string; otpAuthUri: string } | null>(null);
  const [mfaCode, setMfaCode] = useState('');
  const [mfaError, setMfaError] = useState<string | null>(null);
  const [recoveryCodes, setRecoveryCodes] = useState<string[] | null>(null);
  const [disablePassword, setDisablePassword] = useState('');
  const [disabling, setDisabling] = useState(false);

  useEffect(() => {
    fetchMfaStatus().then(setMfaEnabled);
  }, []);

  async function handleStartMfaSetup() {
    setMfaError(null);
    try {
      setMfaSetupData(await mfaSetup());
    } catch {
      setMfaError('Could not start MFA setup');
    }
  }

  async function handleConfirmMfa(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setMfaError(null);
    try {
      const { recoveryCodes } = await mfaConfirm(mfaCode);
      setRecoveryCodes(recoveryCodes);
      setMfaSetupData(null);
      setMfaCode('');
      setMfaEnabled(true);
      await refreshUser(); // lifts the "set up two-step sign-in first" lock
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setMfaError(typeof message === 'string' ? message : 'Invalid code');
    }
  }

  async function handleDisableMfa(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setMfaError(null);
    setDisabling(true);
    try {
      await mfaDisable(disablePassword);
      setMfaEnabled(false);
      setDisablePassword('');
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setMfaError(typeof message === 'string' ? message : 'Current password is incorrect');
    } finally {
      setDisabling(false);
    }
  }

  async function handleNameSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setNameError(null);
    setNameSaved(false);
    const form = new FormData(event.currentTarget);
    try {
      await updateProfile(String(form.get('fullName')));
      setNameSaved(true);
    } catch {
      setNameError('Could not update name');
    }
  }

  async function handlePasswordSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setPasswordError(null);
    setPasswordSaved(false);
    const form = new FormData(event.currentTarget);
    try {
      await changePassword(String(form.get('currentPassword')), String(form.get('newPassword')));
      setPasswordSaved(true);
      event.currentTarget.reset();
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setPasswordError(typeof message === 'string' ? message : 'Could not change password');
    }
  }

  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden">
      <div className="px-24 pt-22 pb-18 border-b border-ink">
        <h1 className="m-0 text-28 font-semibold tracking-[-0.025em]">Settings</h1>
        <div className="mt-8 font-mono text-14 tracking-[0.1em] text-muted">{user?.email.toUpperCase()}</div>
      </div>

      {user?.mfaSetupRequired && (
        <div role="alert" className="px-24 py-14 bg-amber-bg border-b border-rule text-16 text-ink">
          AAK requires two-step sign-in for staff accounts. Set it up under <strong>Two-factor authentication</strong>{' '}
          below to continue - you'll need an authenticator app on your phone.
        </div>
      )}

      <div className="px-24 py-20 border-b border-rule max-w-[420px]">
        <div className="font-mono text-13 tracking-[0.12em] text-muted">DISPLAY NAME</div>
        {isStaff ? (
          <>
            <form onSubmit={handleNameSubmit} className="mt-10 flex gap-10 items-end">
              <input
                name="fullName"
                defaultValue={user?.fullName}
                className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
              />
              <button type="submit" className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band">
                Save
              </button>
            </form>
            {nameSaved && <p role="status" className="mt-8 text-15 text-green">Saved.</p>}
            {nameError && <p role="alert" className="mt-8 text-15 text-red">{nameError}</p>}
          </>
        ) : (
          <p className="mt-10 text-15 text-ink-2">
            {user?.fullName} - {user?.role === 'arbitrator' ? 'managed via your arbitrator profile' : 'managed via your party record'},
            not editable here.
          </p>
        )}
      </div>

      <div className="px-24 py-20 border-b border-rule max-w-[420px]">
        <div className="font-mono text-13 tracking-[0.12em] text-muted">CHANGE PASSWORD</div>
        <form onSubmit={handlePasswordSubmit} className="mt-10 flex flex-col gap-10">
          <label className="flex flex-col gap-4">
            <span className="text-15 text-ink-2">Current password</span>
            <input
              name="currentPassword"
              type="password"
              required
              className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
            />
          </label>
          <label className="flex flex-col gap-4">
            <span className="text-15 text-ink-2">New password (min. 8 characters)</span>
            <input
              name="newPassword"
              type="password"
              required
              minLength={8}
              className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
            />
          </label>
          <button
            type="submit"
            className="self-start min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band"
          >
            Update password
          </button>
        </form>
        {passwordSaved && <p role="status" className="mt-8 text-15 text-green">Password updated.</p>}
        {passwordError && <p role="alert" className="mt-8 text-15 text-red">{passwordError}</p>}
      </div>

      <div className="px-24 py-20 border-b border-rule max-w-[460px]">
        <div className="font-mono text-13 tracking-[0.12em] text-muted">TWO-FACTOR AUTHENTICATION</div>

        {recoveryCodes ? (
          <div className="mt-10">
            <p className="m-0 text-15 font-semibold text-ink">MFA is enabled. Save these recovery codes now.</p>
            <p className="mt-6 mb-0 text-15 text-ink-2">
              Each one works once, if you ever lose access to your authenticator app. They will not be shown again.
            </p>
            <ul className="mt-10 mb-0 p-10 bg-band grid grid-cols-2 gap-8 list-none font-mono text-15">
              {recoveryCodes.map((code) => (
                <li key={code}>{code}</li>
              ))}
            </ul>
            <button
              type="button"
              onClick={() => setRecoveryCodes(null)}
              className="mt-12 min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band"
            >
              I've saved these
            </button>
          </div>
        ) : mfaSetupData ? (
          <form onSubmit={handleConfirmMfa} className="mt-10 flex flex-col gap-10">
            <p className="m-0 text-15 text-ink-2">
              Scan this into your authenticator app (Google Authenticator, Authy, 1Password, ...), or enter the key
              manually, then confirm with the 6-digit code it shows.
            </p>
            <div className="p-10 bg-band font-mono text-14 break-all">{mfaSetupData.secret}</div>
            <label className="flex flex-col gap-4">
              <span className="text-15 text-ink-2">6-digit code</span>
              <input
                value={mfaCode}
                onChange={(e) => setMfaCode(e.target.value)}
                inputMode="numeric"
                required
                className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none tracking-[0.1em]"
              />
            </label>
            <div className="flex gap-10">
              <button type="submit" className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band">
                Confirm
              </button>
              <button
                type="button"
                onClick={() => {
                  setMfaSetupData(null);
                  setMfaCode('');
                }}
                className="bg-transparent border-0 text-15 text-ink-2 cursor-pointer hover:text-red"
              >
                Cancel
              </button>
            </div>
          </form>
        ) : mfaEnabled ? (
          <>
            <p className="mt-10 mb-0 text-15 text-ink-2">Enabled - a code from your authenticator app is required at sign-in.</p>
            <form onSubmit={handleDisableMfa} className="mt-10 flex gap-10 items-end">
              <label className="flex flex-col gap-4">
                <span className="text-15 text-ink-2">Current password, to disable</span>
                <input
                  type="password"
                  value={disablePassword}
                  onChange={(e) => setDisablePassword(e.target.value)}
                  required
                  className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
                />
              </label>
              <button
                type="submit"
                disabled={disabling}
                className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60"
              >
                Disable
              </button>
            </form>
          </>
        ) : (
          <>
            <p className="mt-10 mb-0 text-15 text-ink-2">Not enabled.</p>
            <button
              type="button"
              onClick={handleStartMfaSetup}
              className="mt-10 min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band"
            >
              Set up two-factor authentication
            </button>
          </>
        )}
        {mfaError && <p role="alert" className="mt-8 text-15 text-red">{mfaError}</p>}
      </div>

      <div className="px-24 py-20 text-16 text-ink-2">
        Notifications, permissions and system configuration are not in this pass.
      </div>
    </div>
  );
}
