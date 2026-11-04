import { Link, useLocation } from 'react-router-dom';
import aakMark from '../assets/aak-logo-mark.webp';
import { useAuth } from '../context/AuthContext';
import { usePageTitle } from '../lib/usePageTitle';

/**
 * Catch-all for any URL the router doesn't recognise. The Laravel fallback
 * route (server-laravel/routes/web.php) serves this same SPA with a real 404
 * status for those paths, so this screen and the HTTP status agree.
 */
export function NotFound() {
  usePageTitle('Page not found');
  const { user } = useAuth();
  const { pathname } = useLocation();

  return (
    <main className="min-h-screen bg-app-bg flex items-center justify-center px-16">
      <div className="w-full max-w-[420px] bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] px-30 py-34">
        <img src={aakMark} alt="The Architectural Association of Kenya" className="w-54 h-54" />
        <div className="mt-14 font-mono text-9.5 tracking-[0.14em] text-muted">ERROR 404</div>
        <h1 className="mt-5 mb-0 text-27 font-semibold tracking-[-0.025em] leading-[1.2]">Page not found</h1>
        <p className="mt-12 mb-0 text-13 text-ink-2 leading-[1.6]">
          Nothing in the arbitration register lives at <span className="font-mono text-12 break-all">{pathname}</span>.
          The link may be mistyped, or the record may have moved.
        </p>
        <Link
          to={user ? '/dashboard' : '/login'}
          className="mt-24 inline-flex items-center min-h-[31px] px-14 py-6 bg-red text-white text-12.5 font-medium no-underline hover:bg-red-hover"
        >
          {user ? 'Back to the docket' : 'Go to sign in'}
        </Link>
      </div>
    </main>
  );
}
