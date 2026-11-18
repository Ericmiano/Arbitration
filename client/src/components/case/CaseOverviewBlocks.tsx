import { activeAssignment as getActiveAssignment, formatMoney, formatMonoDate, groupKeyForCase } from '../../lib/caseDisplay';
import { Case, DocumentSummary, Filing } from '../../types';
import { formatDate } from '../../lib/formatDate';

export function Titleblock({ caseRecord }: { caseRecord: Case }) {
  const contractClause = caseRecord.basis === 'contractual_clause' ? 'Contractual clause' : 'Mutual agreement';
  const fields: Array<{ label: string; value: string; note?: string; mono?: boolean; tone?: string }> = [
    { label: 'Project', value: caseRecord.project?.name ?? 'Not linked', note: caseRecord.project?.location ?? undefined },
    { label: 'Dispute value', value: formatMoney(caseRecord.dispute_value, caseRecord.currency), mono: true },
    { label: 'Category', value: caseRecord.category },
    {
      label: 'Claimant',
      value: caseRecord.parties.find((p) => p.pivot.role === 'claimant')?.full_name ?? '—',
    },
    {
      label: 'Respondent',
      value: caseRecord.parties.find((p) => p.pivot.role === 'respondent')?.full_name ?? '—',
    },
    { label: 'Basis for arbitration', value: contractClause },
    { label: 'SLA tier', value: caseRecord.sla_tier, mono: true },
    {
      label: 'Next date',
      value: caseRecord.due_date ? formatMonoDate(caseRecord.due_date) : '—',
      tone: groupKeyForCase(caseRecord) === 'overdue' ? 'text-red' : undefined,
    },
  ];

  return (
    <div className="flex flex-wrap border-b border-rule">
      {fields.map((f) => (
        <div key={f.label} className="flex-[1_1_172px] min-w-0 p-13 border-r border-b border-hairline -mb-px flex flex-col gap-5">
          <span className="font-mono text-9.5 tracking-[0.11em] text-muted">{f.label.toUpperCase()}</span>
          <span className={`text-14 font-medium ${f.mono ? 'font-mono' : ''} ${f.tone ?? 'text-ink'}`}>{f.value}</span>
          {f.note && <span className="text-11.5 text-muted">{f.note}</span>}
        </div>
      ))}
    </div>
  );
}

export function ArbitratorBlock({ caseRecord, onOpenArbitratorTab }: { caseRecord: Case; onOpenArbitratorTab: () => void }) {
  const assignment = getActiveAssignment(caseRecord);

  return (
    <div className="px-20 pt-15 pb-14 border-b border-rule">
      <div className="font-mono text-9.5 tracking-[0.12em] text-muted">ARBITRATOR</div>
      {assignment ? (
        <>
          <div className="mt-10 flex flex-wrap gap-x-18 gap-y-8 items-baseline">
            <span className="text-16 font-semibold">{assignment.arbitrator.full_name}</span>
            <button
              type="button"
              onClick={onOpenArbitratorTab}
              className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12.5 cursor-pointer hover:text-red hover:border-red"
            >
              Open profile
            </button>
          </div>
        </>
      ) : (
        <div className="mt-10 flex items-baseline gap-18">
          <span className="text-13.5 text-muted">Not yet appointed</span>
          <button
            type="button"
            onClick={onOpenArbitratorTab}
            className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12.5 cursor-pointer hover:text-red hover:border-red"
          >
            Assign
          </button>
        </div>
      )}
    </div>
  );
}

export function CaseFilePreview({ documents, onViewAll }: { documents: DocumentSummary[]; onViewAll: () => void }) {
  const preview = documents.slice(0, 4);
  return (
    <div className="px-20 pt-15 pb-6">
      <div className="flex flex-wrap gap-x-14 gap-y-8 items-baseline">
        <span className="font-mono text-9.5 tracking-[0.12em] text-muted">CASE FILE</span>
        <span className="font-mono text-10 text-muted-2">{documents.length} DOCUMENTS</span>
        <button
          type="button"
          onClick={onViewAll}
          className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12 cursor-pointer hover:text-red hover:border-red"
        >
          View all
        </button>
      </div>
      <div className="mt-10">
        {preview.map((d) => (
          <div key={d.publicId} className="py-10 border-t border-hairline flex flex-wrap gap-x-16 gap-y-6 items-baseline">
            <span className="flex-[1_1_250px] min-w-0 text-13.5 font-medium">{d.fileName}</span>
            <span className="flex-[0_0_104px] font-mono text-10 tracking-[0.09em] text-muted">
              {d.documentType.replace(/_/g, ' ').toUpperCase()}
            </span>
            <span className="flex-[0_0_132px] font-mono text-10 tracking-[0.09em] text-muted-2">
              {d.visibility.replace(/_/g, ' ').toUpperCase()}
            </span>
          </div>
        ))}
        {preview.length === 0 && <p className="py-10 text-13 text-muted">No documents uploaded yet.</p>}
      </div>
    </div>
  );
}

/**
 * A single compiled read of every accepted/pending filing and its exhibits
 * in procedural order - the "hearing bundle" a tribunal would otherwise
 * have to piece together themselves from the Filings tab's
 * newest-submitted-first list. On-screen only, not an export: it's a view
 * over data the case already has, not a new document format or a
 * backend-generated artifact.
 */
export function BundleView({ filings }: { filings: Filing[] }) {
  // Chronological, earliest first - a bundle index is read in filing
  // order, unlike the Filings tab (newest activity on top). Rejected
  // filings were never accepted into the procedural record, so they don't
  // belong in it.
  const ordered = filings
    .filter((f) => f.status !== 'rejected')
    .slice()
    .sort((a, b) => new Date(a.submitted_at).getTime() - new Date(b.submitted_at).getTime());

  const exhibitCount = ordered.reduce(
    (sum, f) => sum + f.documents.filter((d) => d.pivot.exhibit_number).length,
    0,
  );

  if (ordered.length === 0) {
    return <p className="text-13 text-muted">No accepted or pending filings yet - the bundle is empty until one is submitted.</p>;
  }

  return (
    <div>
      <div className="font-mono text-9.5 tracking-[0.12em] text-muted pb-16 border-b border-rule">
        BUNDLE INDEX · {ordered.length} FILING{ordered.length === 1 ? '' : 'S'} · {exhibitCount} EXHIBIT{exhibitCount === 1 ? '' : 'S'}
      </div>

      <div className="mt-16 flex flex-col gap-18">
        {ordered.map((f, i) => (
          <div key={f.id} className="flex gap-14">
            <span className="flex-[0_0_28px] font-mono text-13 text-muted pt-2">{i + 1}.</span>
            <div className="flex-1 min-w-0">
              <div className="flex flex-wrap items-baseline gap-x-12 gap-y-4">
                <span className="text-14.5 font-semibold">{f.title}</span>
                <span className="font-mono text-10 tracking-[0.09em] text-muted uppercase">
                  {f.filing_type.replace(/_/g, ' ')}
                </span>
                <span
                  className={`font-mono text-10 tracking-[0.08em] uppercase ${f.status === 'accepted' ? 'text-green' : 'text-amber'}`}
                >
                  {f.status}
                </span>
              </div>
              <div className="mt-3 text-12 text-muted">
                {f.party ? `${f.party.full_name} · ` : ''}
                {formatDate(f.submitted_at)}
              </div>
              {f.documents.length > 0 && (
                <div className="mt-8 flex flex-col gap-4 pl-10 border-l-2 border-hairline">
                  {f.documents.map((d) => (
                    <div key={d.public_id} className="flex items-baseline gap-8 text-12.5">
                      {d.pivot.exhibit_number ? (
                        <span className="flex-[0_0_48px] font-mono text-10.5 text-ink-2 tracking-[0.04em]">
                          {d.pivot.exhibit_number}
                        </span>
                      ) : (
                        <span className="flex-[0_0_48px] font-mono text-10.5 text-muted-2 uppercase">Main</span>
                      )}
                      <span className="text-ink-2">{d.file_name}</span>
                    </div>
                  ))}
                </div>
              )}
            </div>
          </div>
        ))}
      </div>
    </div>
  );
}
