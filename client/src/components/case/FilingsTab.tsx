import { FormEvent, useState } from 'react';
import { attachFilingDocument, createFiling, decideFiling } from '../../api/filings';
import { Case, DocumentSummary, Filing } from '../../types';
import { formatDate } from '../../lib/formatDate';

const FILING_TYPES = [
  'statement_of_claim',
  'statement_of_defence',
  'reply',
  'witness_statement',
  'expert_report',
  'submission',
  'application',
  'other',
];

export function FilingsTab({
  caseId,
  filings,
  documents,
  parties,
  isStaff,
  pending,
  onAction,
}: {
  caseId: string;
  filings: Filing[];
  documents: DocumentSummary[];
  parties: Case['parties'];
  isStaff: boolean;
  pending: boolean;
  onAction: (action: () => Promise<unknown>) => Promise<void>;
}) {
  const [showForm, setShowForm] = useState(false);
  const [selectedDocs, setSelectedDocs] = useState<string[]>([]);
  const [attachingTo, setAttachingTo] = useState<string | null>(null);

  async function handleCreate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const partyId = form.get('partyId');
    await onAction(async () => {
      await createFiling(caseId, {
        filingType: String(form.get('filingType')),
        title: String(form.get('title')),
        description: String(form.get('description') || '') || undefined,
        partyId: partyId ? Number(partyId) : undefined,
        documentPublicIds: selectedDocs.length > 0 ? selectedDocs : undefined,
      });
      setShowForm(false);
      setSelectedDocs([]);
    });
  }

  function toggleDoc(publicId: string) {
    setSelectedDocs((prev) => (prev.includes(publicId) ? prev.filter((id) => id !== publicId) : [...prev, publicId]));
  }

  return (
    <div>
      <div className="flex items-baseline gap-14">
        <span className="font-mono text-9.5 tracking-[0.12em] text-muted">FILINGS</span>
        <button
          type="button"
          onClick={() => setShowForm((v) => !v)}
          className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12 cursor-pointer hover:text-red hover:border-red"
        >
          {showForm ? 'Cancel' : 'New filing'}
        </button>
      </div>

      {showForm && (
        <form onSubmit={handleCreate} className="mt-14 pb-16 border-b border-rule flex flex-col gap-8 max-w-[520px]">
          <div className="flex flex-wrap gap-8">
            <select name="filingType" required defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
              <option value="" disabled>
                Filing type
              </option>
              {FILING_TYPES.map((t) => (
                <option key={t} value={t}>
                  {t.replace(/_/g, ' ')}
                </option>
              ))}
            </select>
            <select name="partyId" defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
              <option value="">Submitted on behalf of (optional)</option>
              {parties.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.full_name} ({p.pivot.role})
                </option>
              ))}
            </select>
          </div>
          <input
            name="title"
            required
            placeholder="Title (e.g. Respondent's Statement of Defence)"
            className="border-0 border-b border-rule bg-transparent py-4 text-13 outline-none"
          />
          <textarea
            name="description"
            rows={2}
            placeholder="Description (optional)"
            className="border border-rule bg-sheet p-8 text-13 outline-none"
          />
          {documents.length > 0 && (
            <div>
              <div className="font-mono text-9.5 tracking-[0.1em] text-muted mb-4">ATTACH EXISTING DOCUMENTS</div>
              <div className="flex flex-col gap-4">
                {documents.map((d) => (
                  <label key={d.publicId} className="flex items-center gap-7 text-12.5">
                    <input type="checkbox" checked={selectedDocs.includes(d.publicId)} onChange={() => toggleDoc(d.publicId)} />
                    {d.fileName}
                  </label>
                ))}
              </div>
            </div>
          )}
          <button
            type="submit"
            disabled={pending}
            className="self-start min-h-[31px] px-14 border border-ink bg-transparent text-12.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
          >
            Submit filing
          </button>
        </form>
      )}

      <div className="mt-14">
        {filings.map((f) => (
          <div key={f.id} className="py-12 border-t border-hairline">
            <div className="flex flex-wrap gap-x-14 gap-y-4 items-baseline">
              <span className="text-13.5 font-medium">{f.title}</span>
              <span className="font-mono text-10 tracking-[0.09em] text-muted uppercase">{f.filing_type.replace(/_/g, ' ')}</span>
              <span
                className={`font-mono text-10 tracking-[0.08em] uppercase ${
                  f.status === 'accepted' ? 'text-green' : f.status === 'rejected' ? 'text-red' : 'text-amber'
                }`}
              >
                {f.status}
              </span>
              <span className="ml-auto flex gap-8">
                {isStaff && f.status === 'submitted' && (
                  <>
                    <button
                      type="button"
                      disabled={pending}
                      onClick={() => onAction(() => decideFiling(f.id, 'accepted'))}
                      className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Accept
                    </button>
                    <button
                      type="button"
                      disabled={pending}
                      onClick={() => {
                        const reason = window.prompt('Reason for rejecting this filing?');
                        if (reason) onAction(() => decideFiling(f.id, 'rejected', reason));
                      }}
                      className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Reject
                    </button>
                  </>
                )}
                <button
                  type="button"
                  onClick={() => setAttachingTo(attachingTo === f.id ? null : f.id)}
                  className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band"
                >
                  + Exhibit
                </button>
              </span>
            </div>
            <div className="mt-4 text-12 text-muted">
              {f.party ? `${f.party.full_name} · ` : ''}
              {formatDate(f.submitted_at)}
              {f.description && ` · ${f.description}`}
            </div>
            {f.documents.length > 0 && (
              <div className="mt-6 flex flex-wrap gap-x-14 gap-y-4 font-mono text-10.5 text-muted-2">
                {f.documents.map((d) => (
                  <span key={d.public_id} className="flex items-center gap-5">
                    {d.pivot.exhibit_number && (
                      <span className="px-5 py-1 border border-rule text-ink-2 tracking-[0.04em]">
                        {d.pivot.exhibit_number}
                      </span>
                    )}
                    {d.file_name}
                  </span>
                ))}
              </div>
            )}
            {f.status === 'rejected' && f.rejection_reason && (
              <div className="mt-4 text-12 text-red">Rejected: {f.rejection_reason}</div>
            )}

            {attachingTo === f.id && (
              <form
                onSubmit={(e) => {
                  e.preventDefault();
                  const form = new FormData(e.currentTarget);
                  const publicId = String(form.get('documentPublicId'));
                  onAction(() => attachFilingDocument(f.id, publicId, 'exhibit')).then(() => setAttachingTo(null));
                }}
                className="mt-8 p-10 bg-band-alt flex flex-wrap gap-8 items-center max-w-[460px]"
              >
                <select name="documentPublicId" required defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
                  <option value="" disabled>
                    Select a document already on file
                  </option>
                  {documents.map((d) => (
                    <option key={d.publicId} value={d.publicId}>
                      {d.fileName}
                    </option>
                  ))}
                </select>
                <button
                  type="submit"
                  disabled={pending}
                  className="min-h-[29px] px-12 border border-ink bg-transparent text-12 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  Attach
                </button>
              </form>
            )}
          </div>
        ))}
        {filings.length === 0 && <p className="py-14 text-13 text-muted">No filings submitted yet.</p>}
      </div>
    </div>
  );
}
