import { lazy } from 'react';
import { BrowserRouter, Navigate, Route, Routes } from 'react-router-dom';
import { ErrorBoundary } from './components/ErrorBoundary';
import { Layout } from './components/Layout';
import { ProtectedRoute } from './components/ProtectedRoute';
import { AuthProvider } from './context/AuthContext';
import { RECOMMEND_ONLY } from './lib/scope';
import { ForgotPassword } from './pages/ForgotPassword';
import { Login } from './pages/Login';
import { NotFound } from './pages/NotFound';
import { ResetPassword } from './pages/ResetPassword';

// The signed-out screens stay in the main bundle so the first paint for a
// visitor needs one script. Every signed-in screen is split into its own
// chunk and fetched on first visit (Layout wraps them in <Suspense>), so
// nobody downloads the whole app - CaseDetail alone is ~65 KB of source -
// just to see the sign-in form.
const ArbitratorDetail = lazy(() => import('./pages/ArbitratorDetail').then((m) => ({ default: m.ArbitratorDetail })));
const Arbitrators = lazy(() => import('./pages/Arbitrators').then((m) => ({ default: m.Arbitrators })));
const AuditLogs = lazy(() => import('./pages/AuditLogs').then((m) => ({ default: m.AuditLogs })));
const CaseDetail = lazy(() => import('./pages/CaseDetail').then((m) => ({ default: m.CaseDetail })));
const Cases = lazy(() => import('./pages/Cases').then((m) => ({ default: m.Cases })));
const Dashboard = lazy(() => import('./pages/Dashboard').then((m) => ({ default: m.Dashboard })));
const DocumentRegister = lazy(() => import('./pages/DocumentRegister').then((m) => ({ default: m.DocumentRegister })));
const Hearings = lazy(() => import('./pages/Hearings').then((m) => ({ default: m.Hearings })));
const NewCase = lazy(() => import('./pages/NewCase').then((m) => ({ default: m.NewCase })));
const Notifications = lazy(() => import('./pages/Notifications').then((m) => ({ default: m.Notifications })));
const Organizations = lazy(() => import('./pages/Organizations').then((m) => ({ default: m.Organizations })));
const Parties = lazy(() => import('./pages/Parties').then((m) => ({ default: m.Parties })));
const Projects = lazy(() => import('./pages/Projects').then((m) => ({ default: m.Projects })));
const Reports = lazy(() => import('./pages/Reports').then((m) => ({ default: m.Reports })));
const Settings = lazy(() => import('./pages/Settings').then((m) => ({ default: m.Settings })));
const Users = lazy(() => import('./pages/Users').then((m) => ({ default: m.Users })));

export default function App() {
  return (
    <ErrorBoundary>
      <AuthProvider>
        <BrowserRouter>
          <Routes>
            <Route path="/login" element={<Login />} />
            <Route path="/forgot-password" element={<ForgotPassword />} />
            <Route path="/reset-password" element={<ResetPassword />} />
            <Route element={<ProtectedRoute />}>
              <Route element={<Layout />}>
                <Route path="/" element={<Navigate to="/dashboard" replace />} />
                <Route path="/dashboard" element={<Dashboard />} />
                <Route path="/cases" element={<Cases />} />
                <Route path="/cases/:caseId" element={<CaseDetail />} />
                {!RECOMMEND_ONLY && <Route path="/documents" element={<DocumentRegister />} />}
                {!RECOMMEND_ONLY && <Route path="/hearings" element={<Hearings />} />}
                <Route path="/notifications" element={<Notifications />} />
                <Route path="/settings" element={<Settings />} />
                <Route element={<ProtectedRoute allowedRoles={['admin', 'registrar', 'staff']} />}>
                  <Route path="/arbitrators" element={<Arbitrators />} />
                  <Route path="/arbitrators/:arbitratorId" element={<ArbitratorDetail />} />
                  <Route path="/parties" element={<Parties />} />
                  <Route path="/organizations" element={<Organizations />} />
                  <Route path="/projects" element={<Projects />} />
                  <Route path="/reports" element={<Reports />} />
                  <Route path="/users" element={<Users />} />
                  <Route path="/cases/new" element={<NewCase />} />
                </Route>
                <Route element={<ProtectedRoute allowedRoles={['admin']} />}>
                  <Route path="/audit-log" element={<AuditLogs />} />
                </Route>
              </Route>
            </Route>
            {/* Anything unmatched - kept in step with $knownSpaRoutes in server-laravel/routes/web.php. */}
            <Route path="*" element={<NotFound />} />
          </Routes>
        </BrowserRouter>
      </AuthProvider>
    </ErrorBoundary>
  );
}
