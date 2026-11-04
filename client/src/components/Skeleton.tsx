/**
 * Shaped loading placeholders, replacing bare "Loading..." text across list
 * and detail pages - same bordered-sheet chrome and paper palette as the
 * real pages, so the page doesn't flash blank-then-content. Decorative bars
 * are aria-hidden; the one "Loading" announcement lives on the wrapper.
 */
function Bar({ className = '' }: { className?: string }) {
  return <span aria-hidden="true" className={`inline-block bg-band animate-pulse ${className}`} />;
}

export function SkeletonListPage({ rows = 6 }: { rows?: number }) {
  return (
    <div
      className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden"
      role="status"
      aria-label="Loading"
    >
      <div className="px-24 pt-22 pb-18 border-b border-ink">
        <Bar className="w-[180px] h-[22px]" />
        <Bar className="mt-10 w-[140px] h-[11px]" />
      </div>
      <div>
        {Array.from({ length: rows }).map((_, i) => (
          <div key={i} className="flex flex-wrap gap-16 items-center px-24 py-15 border-b border-hairline">
            <Bar className="w-[70px] h-[11px]" />
            <Bar className="w-[220px] h-[14px]" />
            <Bar className="w-[130px] h-[11px] ml-auto" />
          </div>
        ))}
      </div>
    </div>
  );
}

/** Rows only, no sheet/header chrome - for a page that already renders its own header before the data arrives. */
export function SkeletonRows({ rows = 6 }: { rows?: number }) {
  return (
    <div role="status" aria-label="Loading">
      {Array.from({ length: rows }).map((_, i) => (
        <div key={i} className="flex flex-wrap gap-16 items-center px-24 py-15 border-b border-hairline">
          <Bar className="w-[70px] h-[11px]" />
          <Bar className="w-[220px] h-[14px]" />
          <Bar className="w-[130px] h-[11px] ml-auto" />
        </div>
      ))}
    </div>
  );
}

export function SkeletonDetailPage() {
  return (
    <div
      className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden"
      role="status"
      aria-label="Loading"
    >
      <div className="px-24 pt-22 pb-18 border-b border-ink">
        <Bar className="w-[260px] h-[24px]" />
        <Bar className="mt-10 w-[160px] h-[11px]" />
      </div>
      <div className="px-24 py-20 flex flex-col gap-12">
        <Bar className="w-full h-[14px]" />
        <Bar className="w-[90%] h-[14px]" />
        <Bar className="w-[65%] h-[14px]" />
      </div>
      <div className="px-24 py-20 border-t border-rule flex flex-col gap-10">
        {Array.from({ length: 4 }).map((_, i) => (
          <Bar key={i} className="w-full h-[38px]" />
        ))}
      </div>
    </div>
  );
}
