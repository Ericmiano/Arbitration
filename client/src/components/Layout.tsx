import { Suspense, useEffect, useRef, useState } from 'react';
import { Outlet, useLocation } from 'react-router-dom';
import { BreadcrumbProvider, useBreadcrumbValue } from '../context/BreadcrumbContext';
import { ErrorBoundary } from './ErrorBoundary';
import { Sidebar } from './Sidebar';
import { Topbar } from './Topbar';

function LayoutInner() {
  const crumb = useBreadcrumbValue();
  const [navOpen, setNavOpen] = useState(false);
  const { pathname } = useLocation();
  const mainRef = useRef<HTMLElement>(null);
  // Whatever had focus when the drawer opened (the hamburger button, in
  // practice) - restored on close instead of leaving focus on a now-hidden
  // element or dropping it back to the document body.
  const openedFromRef = useRef<HTMLElement | null>(null);

  function openNav() {
    openedFromRef.current = document.activeElement as HTMLElement;
    setNavOpen(true);
  }

  function closeNav() {
    setNavOpen(false);
  }

  // The mobile nav drawer otherwise has no keyboard way to dismiss it -
  // only a backdrop click, which a keyboard-only user can't reach.
  useEffect(() => {
    if (!navOpen) return;
    function handleKeyDown(event: KeyboardEvent) {
      if (event.key === 'Escape') closeNav();
    }
    document.addEventListener('keydown', handleKeyDown);
    return () => document.removeEventListener('keydown', handleKeyDown);
  }, [navOpen]);

  // Keeps a keyboard/screen-reader user from tabbing into the page behind
  // an open drawer - inert removes it from both the tab order and the
  // accessibility tree in one step (AAK Arbitration System Audit, A-21).
  // Focus restoration happens in the same effect, after inert is cleared -
  // calling .focus() on an element that's still inert would silently fail.
  useEffect(() => {
    if (mainRef.current) mainRef.current.inert = navOpen;
    if (!navOpen) {
      openedFromRef.current?.focus();
      openedFromRef.current = null;
    }
  }, [navOpen]);

  return (
    <div className="min-h-screen grid grid-cols-1 md:grid-cols-[minmax(0,248px)_minmax(0,1fr)]">
      <a
        href="#main-content"
        className="sr-only focus:not-sr-only focus:fixed focus:top-8 focus:left-8 focus:z-50 focus:bg-sheet focus:border focus:border-ink focus:px-14 focus:py-8 focus:text-15"
      >
        Skip to main content
      </a>
      <Sidebar open={navOpen} onClose={closeNav} />
      <main ref={mainRef} className="min-w-0">
        <Topbar crumb={crumb} navOpen={navOpen} onOpenNav={openNav} />
        <div id="main-content" className="px-16 pt-16 pb-34 md:px-26 md:pt-22 md:pb-60">
          {/* Keyed by path so moving to another screen clears a previous screen's error. */}
          <ErrorBoundary key={pathname} inline>
            <Suspense fallback={<p role="status" className="m-0 px-24 py-20 text-16 text-muted">Loading…</p>}>
              <Outlet />
            </Suspense>
          </ErrorBoundary>
        </div>
      </main>
    </div>
  );
}

export function Layout() {
  return (
    <BreadcrumbProvider>
      <LayoutInner />
    </BreadcrumbProvider>
  );
}
