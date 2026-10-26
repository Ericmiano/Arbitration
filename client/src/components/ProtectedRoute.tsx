import { Navigate, Outlet } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { usePageTitle } from '../lib/usePageTitle';
import { Role } from '../types';

function AccessDenied() {
  usePageTitle('No access');
  return (
    <div className="bg-sheet border border-ink px-24 pt-22 pb-18">
      <h1 className="m-0 text-26 font-semibold tracking-[-0.025em]">You don't have access to this page</h1>
      <p className="mt-8 mb-0 text-13 text-ink-2">
        Your account's role can't open this screen. Use the menu to get back to your cases.
      </p>
    </div>
  );
}

export function ProtectedRoute({ allowedRoles }: { allowedRoles?: Role[] }) {
  const { user, loading } = useAuth();

  if (loading) return <p>Loading...</p>;
  if (!user) return <Navigate to="/login" replace />;
  if (allowedRoles && !allowedRoles.includes(user.role)) {
    return <AccessDenied />;
  }

  return <Outlet />;
}
