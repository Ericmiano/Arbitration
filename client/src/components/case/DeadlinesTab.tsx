import { FormEvent, useState } from 'react';
import { createDeadline, decideDeadlineExtension, requestDeadlineExtension, updateDeadlineStatus } from '../../api/deadlines';
import { Case, Deadline } from '../../types';
import { formatDate, formatDateTime } from '../../lib/formatDate';

const DEADLINE_TYPES = ['filing_due', 'evidence_due', 'response_due', 'award_due', 'hearing_prep', 'other'];

export function DeadlinesTab({
  caseId,
  deadlines,
  parties,
  tribunalMembers,
  isStaff,
  pending,
  onAction,
}: {
  caseId: string;
  deadlines: Deadline[];
  parties: Case['parties'];
  tribunalMembers: Array<{ id: string; arbitrator: { full_name: string } }>;
  isStaff: boolean;
  pending: boolean;
  onAction: (action: () => Promise<unknown>) => Promise<void>;
}) {
  const [showForm, setShowForm] = useState(false);
  const [extendingId, setExtendingId] = useState<string | null>(null);

  async function handleCreate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    const partyId = form.get('partyId');
    const tribunalMemberId = form.get('tribunalMemberId');
    await onAction(async () => {
      await createDeadline(caseId, {
        deadlineType: String(form.get('deadlineType')),
        title: String(form.get('title')),
        description: String(form.get('description') || '') || undefined,
        dueAt: String(form.get('dueAt')),
        partyId: partyId ? Number(partyId) : undefined,
        tribunalMemberId: tribunalMemberId ? Number(tribunalMemberId) : undefined,
      });
      setShowForm(false);
    });
  }

  async function handleRequestExtension(event: FormEvent<HTMLFormElement>, deadlineId: string) {
    event.preventDefault();
    const form = new FormData(event.currentTarget);
    await onAction(async () => {
      await requestDeadlineExtension(deadlineId, String(form.get('reason')), String(form.get('requestedDueAt')));
      setExtendingId(null);
    });
  }

  return (
    <div>
      <div className="flex items-baseline gap-14">
        <span className="font-mono text-9.5 tracking-[0.12em] text-muted">DEADLINES</span>
        {isStaff && (
          <button
            type="button"
            onClick={() => setShowForm((v) => !v)}
            className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12 cursor-pointer hover:text-red hover:border-red"
          >
            {showForm ? 'Cancel' : 'New deadline'}
          </button>
        )}
      </div>

      {showForm && (
        <form onSubmit={handleCreate} className="mt-14 pb-16 border-b border-rule flex flex-col gap-8 max-w-[520px]">
          <div className="flex flex-wrap gap-8">
            <select name="deadlineType" required defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
              <option value="" disabled>
                Deadline type
              </option>
              {DEADLINE_TYPES.map((t) => (
                <option key={t} value={t}>
                  {t.replace(/_/g, ' ')}
                </option>
              ))}
            </select>
            <input name="dueAt" type="datetime-local" required className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
          </div>
          <input name="title" required placeholder="Title" className="border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
          <div className="flex flex-wrap gap-8">
            <select name="partyId" defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
              <option value="">Party (optional)</option>
              {parties.map((p) => (
                <option key={p.id} value={p.id}>
                  {p.full_name} ({p.pivot.role})
                </option>
              ))}
            </select>
            {tribunalMembers.length > 0 && (
              <select name="tribunalMemberId" defaultValue="" className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
                <option value="">Tribunal member (optional)</option>
                {tribunalMembers.map((m) => (
                  <option key={m.id} value={m.id}>
                    {m.arbitrator.full_name}
                  </option>
                ))}
              </select>
            )}
          </div>
          <textarea name="description" rows={2} placeholder="Description (optional)" className="border border-rule bg-sheet p-8 text-13 outline-none" />
          <button
            type="submit"
            disabled={pending}
            className="self-start min-h-[31px] px-14 border border-ink bg-transparent text-12.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
          >
            Set deadline
          </button>
        </form>
      )}

      <div className="mt-14">
        {deadlines.map((d) => (
          <div key={d.id} className="py-12 border-t border-hairline">
            <div className="flex flex-wrap gap-x-14 gap-y-4 items-baseline">
              <span className="text-13.5 font-medium">{d.title}</span>
              <span className="font-mono text-10 tracking-[0.09em] text-muted uppercase">{d.deadline_type.replace(/_/g, ' ')}</span>
              <span className="font-mono text-10.5 text-muted-2">due {formatDateTime(d.due_at)}</span>
              <span
                className={`font-mono text-10 tracking-[0.08em] uppercase ${
                  d.status === 'completed'
                    ? 'text-green'
                    : d.status === 'cancelled' || d.status === 'waived'
                      ? 'text-muted-2'
                      : 'text-amber'
                }`}
              >
                {d.status}
              </span>
              {d.status === 'pending' && (
                <span className="ml-auto flex gap-8">
                  <button
                    type="button"
                    disabled={pending}
                    onClick={() => onAction(() => updateDeadlineStatus(d.id, 'completed'))}
                    className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                  >
                    Mark completed
                  </button>
                  {isStaff && (
                    <button
                      type="button"
                      disabled={pending}
                      onClick={() => onAction(() => updateDeadlineStatus(d.id, 'waived'))}
                      className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Waive
                    </button>
                  )}
                  <button
                    type="button"
                    onClick={() => setExtendingId(extendingId === d.id ? null : d.id)}
                    className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band"
                  >
                    Request extension
                  </button>
                </span>
              )}
            </div>
            {d.description && <div className="mt-4 text-12 text-muted">{d.description}</div>}

            {d.extensions
              .filter((ext) => ext.decision === 'pending')
              .map((ext) => (
                <div key={ext.id} className="mt-8 p-10 bg-band-alt flex flex-wrap gap-x-14 gap-y-6 items-baseline max-w-[520px]">
                  <span className="text-12.5">
                    Extension requested: {formatDate(ext.original_due_at)} →{' '}
                    {formatDate(ext.requested_due_at)}
                  </span>
                  <span className="text-12 text-muted">{ext.reason}</span>
                  {isStaff && (
                    <span className="ml-auto flex gap-8">
                      <button
                        type="button"
                        disabled={pending}
                        onClick={() => onAction(() => decideDeadlineExtension(d.id, ext.id, 'approved'))}
                        className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                      >
                        Approve
                      </button>
                      <button
                        type="button"
                        disabled={pending}
                        onClick={() => onAction(() => decideDeadlineExtension(d.id, ext.id, 'rejected'))}
                        className="min-h-[26px] px-10 border border-ink bg-transparent text-11.5 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                      >
                        Reject
                      </button>
                    </span>
                  )}
                </div>
              ))}

            {extendingId === d.id && (
              <form
                onSubmit={(e) => handleRequestExtension(e, d.id)}
                className="mt-8 p-10 bg-band-alt flex flex-wrap gap-8 items-end max-w-[460px]"
              >
                <label className="flex-1 flex flex-col gap-4">
                  <span className="font-mono text-9.5 text-muted">NEW DUE DATE</span>
                  <input name="requestedDueAt" type="datetime-local" required className="border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
                </label>
                <label className="flex-1 flex flex-col gap-4">
                  <span className="font-mono text-9.5 text-muted">REASON</span>
                  <input name="reason" required className="border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
                </label>
                <button
                  type="submit"
                  disabled={pending}
                  className="min-h-[29px] px-12 border border-ink bg-transparent text-12 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  Request
                </button>
              </form>
            )}
          </div>
        ))}
        {deadlines.length === 0 && <p className="py-14 text-13 text-muted">No deadlines recorded yet.</p>}
      </div>
    </div>
  );
}
