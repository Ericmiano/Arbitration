// One consistent date format across the app - d/m/y, zero-padded - rather
// than letting .toLocaleDateString()/.toLocaleString() fall back to the
// viewer's own browser locale, which renders ambiguously (a US-locale
// browser shows m/d/y, not d/m/y) and inconsistently from one page to the
// next. 'en-GB' is used specifically for its day-before-month ordering, not
// because the app is UK-specific.

/** d/m/y, e.g. "04/11/2026". */
export function formatDate(iso: string): string {
  return new Date(iso).toLocaleDateString('en-GB');
}

/** d/m/y, 24-hour time, e.g. "04/11/2026, 09:15". */
export function formatDateTime(iso: string): string {
  return new Date(iso).toLocaleString('en-GB', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}
