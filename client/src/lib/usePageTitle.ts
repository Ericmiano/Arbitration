import { useEffect } from 'react';
import { useLocation } from 'react-router-dom';

export const SITE_NAME = 'AAK Arbitration Register';

function upsertHeadTag<T extends HTMLElement>(selector: string, create: () => T): T {
  const existing = document.head.querySelector<T>(selector);
  if (existing) return existing;
  const element = create();
  document.head.appendChild(element);
  return element;
}

/**
 * Gives every screen its own browser-tab title (instead of all of them
 * sharing index.html's one), keeps the canonical URL pointed at the route
 * actually being viewed, and marks everything except the sign-in screen
 * noindex - the rest of the app is behind a login, so a crawler that renders
 * it only ever sees an empty shell that shouldn't be indexed.
 *
 * Call it once at the top of a page component, before any early return.
 */
export function usePageTitle(title?: string | null, options: { indexable?: boolean } = {}) {
  const { pathname } = useLocation();
  const indexable = options.indexable ?? false;

  useEffect(() => {
    document.title = title ? `${title} · ${SITE_NAME}` : SITE_NAME;

    const canonical = upsertHeadTag<HTMLLinkElement>('link[rel="canonical"]', () => {
      const link = document.createElement('link');
      link.rel = 'canonical';
      return link;
    });
    canonical.href = `${window.location.origin}${pathname}`;

    const robots = upsertHeadTag<HTMLMetaElement>('meta[name="robots"]', () => {
      const meta = document.createElement('meta');
      meta.name = 'robots';
      return meta;
    });
    robots.content = indexable ? 'index, follow' : 'noindex, nofollow';
  }, [title, pathname, indexable]);
}
