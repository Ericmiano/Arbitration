// Recommend-only mode (Nov 2026): for now AAK uses the system only to recommend
// and assign arbitrators, with Reports and each case's activity history.
// Documents, hearings, filings & deadlines, bundles, outcomes, progress updates
// and extension requests are hidden here and switched off on the server; only
// AAK staff can sign in. Set false (with RECOMMEND_ONLY=false on the server) to
// bring everything back.
// shortcut: build-time constant mirroring RECOMMEND_ONLY in server-laravel/.env - flip both together.
export const RECOMMEND_ONLY = true;
