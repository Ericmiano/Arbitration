import { FormEvent, useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { listCases } from '../api/cases';
import { ErrorState } from '../components/ErrorState';
import { SkeletonListPage } from '../components/Skeleton';
import { downloadCsv } from '../lib/csv';
import {
  arbitratorLabel,
  disputeLine,
  formatMoney,
  GROUP_DEFS,
  groupKeyForCase,
  marginNote,
  partyLine,
  pillClasses,
  pillLabel,
} from '../lib/caseDisplay';
import { Case } from '../types';
import { usePageTitle } from '../lib/usePageTitle';

const PER_PAGE = 25;
// A generous single-page fetch for CSV export, so exporting the register
// isn't truncated to whatever page happens to be on screen.
const EXPORT_PER_PAGE = 1000;

const FILTERS = [
  { label: 'All', key: null },
  { label: 'Overdue', key: 'overdue' },
  { label: 'Awaiting appointment', key: 'appoint' },
  { label: 'In progress', key: 'progress' },
  { label: 'Concluded', key: 'closed' },
  { label: 'Withdrawn', key: 'withdrawn' },
] as const;

export function Cases() {
  usePageTitle('All cases');
  const [searchParams] = useSearchParams();
  const initialQuery = searchParams.get('q') ?? '';

  const [cases, setCases] = useState<Case[] | null>(null);
  const [loadError, setLoadError] = useState<unknown>(null);
  const [filter, setFilter] = useState<(typeof FILTERS)[number]['key']>(null);
  const [query, setQuery] = useState(initialQuery);
  const [activeQuery, setActiveQuery] = useState<string | undefined>(initialQuery || undefined);
  const [currentPage, setCurrentPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [exporting, setExporting] = useState(false);

  function reload(page: number, q?: string) {
    setLoadError(null);
    listCases({ q, page, perPage: PER_PAGE })
      .then((result) => {
        setCases(result.data);
        setCurrentPage(result.currentPage);
        setLastPage(result.lastPage);
        setTotal(result.total);
      })
      .catch(setLoadError);
  }

  useEffect(() => reload(1, initialQuery || undefined), []); // eslint-disable-line react-hooks/exhaustive-deps

  function handleSearch(event: FormEvent) {
    event.preventDefault();
    const q = query || undefined;
    setActiveQuery(q);
    reload(1, q);
  }

  function handlePrevious() {
    if (currentPage <= 1) return;
    reload(currentPage - 1, activeQuery);
  }

  function handleNext() {
    if (currentPage >= lastPage) return;
    reload(currentPage + 1, activeQuery);
  }

  function handleExport() {
    setExporting(true);
    listCases({ q: activeQuery, perPage: EXPORT_PER_PAGE })
      .then((result) => {
        downloadCsv(
          `aak-cases-${new Date().toISOString().slice(0, 10)}.csv`,
          [
            { header: 'Case number', value: (c: Case) => c.case_number },
            { header: 'Status', value: (c: Case) => c.status },
            { header: 'Category', value: (c: Case) => c.category },
            { header: 'Dispute value', value: (c: Case) => disputeLine(c) },
            { header: 'Claimant', value: (c: Case) => partyLine(c).claimant },
            { header: 'Respondent', value: (c: Case) => partyLine(c).respondent },
            { header: 'Filed at', value: (c: Case) => c.filed_at },
            { header: 'Due date', value: (c: Case) => c.due_date ?? '' },
            { header: 'Arbitrator', value: (c: Case) => arbitratorLabel(c) },
          ],
          result.data,
        );
      })
      .finally(() => setExporting(false));
  }

  if (loadError) return <ErrorState onRetry={() => reload(currentPage, activeQuery)} />;
  if (!cases) return <SkeletonListPage />;

  const numbered = cases.map((c, i) => ({ c, no: String(i + 1).padStart(2, '0') }));
  const filtered = filter ? numbered.filter(({ c }) => groupKeyForCase(c) === filter) : numbered;

  // Counts are scoped to the current page, not the whole register - the
  // listing is now server-paginated, so a full-register count per status
  // would mean an extra fetch per chip. Good enough for "what's on this page".
  const counts = Object.fromEntries(
    FILTERS.map((f) => [
      f.label,
      f.key === null ? cases.length : cases.filter((c) => groupKeyForCase(c) === f.key).length,
    ]),
  );

  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden">
      <div className="px-28 pt-26 pb-18 flex flex-wrap gap-x-16 gap-y-16 items-start justify-between">
        <div>
          <h1 className="m-0 text-23 font-semibold tracking-[-0.015em] leading-[1.1]">All cases</h1>
          <div className="mt-4 text-13 text-muted">
            {total} arbitration{total === 1 ? '' : 's'} on the register
          </div>
        </div>
        <form onSubmit={handleSearch} className="flex gap-10">
          <input
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder="Search cases"
            className="w-[220px] h-[36px] border border-hairline rounded-md bg-band-alt px-14 text-13 outline-none"
          />
          <button
            type="button"
            onClick={handleExport}
            disabled={exporting}
            className="h-[36px] px-16 rounded-md bg-red border-0 text-white text-13 font-semibold cursor-pointer shadow-[0_1px_2px_rgba(165,18,28,0.3)] disabled:cursor-not-allowed disabled:opacity-60"
          >
            {exporting ? 'Exporting...' : 'Export'}
          </button>
        </form>
      </div>

      <div className="flex flex-wrap gap-4 px-24 pb-16">
        {FILTERS.map((f) => {
          const active = filter === f.key;
          return (
            <button
              key={f.label}
              type="button"
              onClick={() => setFilter(f.key)}
              className={`px-16 py-9 rounded-md whitespace-nowrap text-13 border-0 cursor-pointer ${
                active ? 'bg-red-bg text-red font-medium' : 'bg-transparent text-ink-2'
              }`}
            >
              {f.label} · {counts[f.label]}
            </button>
          );
        })}
      </div>

      {GROUP_DEFS.map((group) => {
        const rows = filtered.filter(({ c }) => groupKeyForCase(c) === group.key);
        if (rows.length === 0) return null;

        return (
          <div key={group.key} className="border-t border-hairline">
            <div className="flex flex-wrap gap-x-10 gap-y-2 items-baseline px-28 pt-16 pb-6">
              <span className={`text-12.5 font-semibold uppercase tracking-[0.03em] ${group.tone}`}>
                {group.label}
              </span>
              <span className="font-mono text-10.5 text-muted">{rows.length}</span>
              <span className="text-11.5 text-muted ml-6">{group.note}</span>
            </div>

            {group.dense
              ? rows.map(({ c }) => (
                  <Link
                    key={c.id}
                    to={`/cases/${c.id}`}
                    className="no-underline text-ink flex flex-wrap gap-x-16 gap-y-4 items-center cursor-pointer px-28 py-14 border-t border-hairline first:border-t-0 hover:bg-row-hover"
                  >
                    <div className="flex-1 min-w-0">
                      <span className="font-mono text-11 text-muted mr-10">{c.case_number}</span>
                      <span className="text-14 font-semibold">{c.project?.name ?? c.category}</span>
                    </div>
                    <span className={`ml-auto px-12 py-5 rounded-full text-11.5 font-semibold whitespace-nowrap ${pillClasses(group.key)}`}>
                      {pillLabel(c, group.key)}
                    </span>
                  </Link>
                ))
              : rows.map(({ c }) => {
                  const { claimant, respondent } = partyLine(c);
                  const note = marginNote(c, group.key);
                  return (
                    <Link
                      key={c.id}
                      to={`/cases/${c.id}`}
                      className="no-underline text-ink flex flex-wrap items-center gap-x-20 gap-y-8 cursor-pointer px-28 py-19 border-t border-hairline first:border-t-0 hover:bg-row-hover"
                    >
                      <div className="flex-[3_1_380px] min-w-0">
                        <span className="font-mono text-11 text-muted">{c.case_number}</span>
                        <div className="mt-2 text-15.5 font-semibold tracking-[-0.01em]">
                          {c.project?.name ?? c.category}
                        </div>
                        <div className="mt-4 text-13 text-ink-2">
                          {claimant} <span className="text-muted-2">v.</span> {respondent}
                        </div>
                        <div className="mt-6 text-12 text-muted">
                          {formatMoney(c.dispute_value, c.currency)} · {arbitratorLabel(c)}
                        </div>
                      </div>
                      <div className="ml-auto flex flex-col items-end gap-4">
                        <span className={`px-12 py-5 rounded-full text-11.5 font-semibold whitespace-nowrap ${pillClasses(group.key)}`}>
                          {pillLabel(c, group.key)}
                        </span>
                        {note && <span className="text-11.5 text-muted text-right max-w-[220px]">{note}</span>}
                      </div>
                    </Link>
                  );
                })}
          </div>
        );
      })}

      {filtered.length === 0 && <p className="px-28 py-20 text-13">No cases match this filter.</p>}

      <div className="px-28 py-16 flex flex-wrap gap-x-16 gap-y-10 items-center text-13 text-ink-2 border-t border-hairline">
        <span className="text-12.5 text-muted">
          Page {currentPage} of {lastPage} · {total} total
        </span>
        <span className="ml-auto flex gap-16">
          <button
            type="button"
            onClick={handlePrevious}
            disabled={currentPage <= 1}
            aria-disabled={currentPage <= 1}
            className="bg-transparent border-0 py-2 text-13 border-b border-ink cursor-pointer hover:text-red hover:border-red disabled:border-0 disabled:text-muted-3 disabled:cursor-not-allowed"
          >
            Previous
          </button>
          <button
            type="button"
            onClick={handleNext}
            disabled={currentPage >= lastPage}
            aria-disabled={currentPage >= lastPage}
            className="bg-transparent border-0 py-2 text-13 border-b border-ink cursor-pointer hover:text-red hover:border-red disabled:border-0 disabled:text-muted-3 disabled:cursor-not-allowed"
          >
            Next
          </button>
        </span>
      </div>
    </div>
  );
}
