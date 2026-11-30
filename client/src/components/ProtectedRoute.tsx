import { Navigate, Outlet, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { usePageTitle } from '../lib/usePageTitle';
import { Role } from '../types';

function AccessDenied() {
  usePageTitle('No access');
  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] px-24 pt-22 pb-18">
      <h1 className="m-0 text-28 font-semibold tracking-[-0.025em]">You don't have access to this page</h1>
      <p className="mt-8 mb-0 text-15 text-ink-2">
        Your account's role can't open this screen. Use the menu to get back to your cases.
      </p>
    </div>
  );
}

export function ProtectedRoute({ allowedRoles }: { allowedRoles?: Role[] }) {
  const { user, loading } = useAuth();
  const location = useLocation();

  // Shown while the app asks the server whether someone is signed in.
  if (loading) {
    return (
      <div role="status" className="min-h-screen grid place-items-center text-16 text-muted">
        Loading…
      </div>
    );
  }
  if (!user) return <Navigate to="/login" replace />;
  // The server refuses everything else until two-step sign-in is set up.
  if (user.mfaSetupRequired && location.pathname !== '/settings') return <Navigate to="/settings" replace />;
  if (allowedRoles && !allowedRoles.includes(user.role)) {
    return <AccessDenied />;
  }

  return <Outlet />;
}
