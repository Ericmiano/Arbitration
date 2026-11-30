import { FormEvent, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { listEligibleArbitrators } from '../api/arbitrators';
import { AssignmentExtension, decideExtension, listExtensions, requestExtension } from '../api/assignments';
import { confirmAgreement, getCase, getCaseTimeline } from '../api/cases';
import { listFilings } from '../api/filings';
import { listDeadlines } from '../api/deadlines';
import { documentDownloadUrl, documentVersionDownloadUrl, DocumentVersionSummary, listDocuments, listDocumentVersions, updateDocumentVisibility, uploadDocument, uploadDocumentVersion } from '../api/documents';
import { listHearings, scheduleHearing, updateHearing } from '../api/hearings';
import { acceptMember, appointMember, concludeCase, createTribunal, declineMember, recordAwardChallengeResolution, withdrawMember } from '../api/tribunals';
import { PartyCaseView } from '../components/PartyCaseView';
import { SkeletonDetailPage } from '../components/Skeleton';
import { useBreadcrumb } from '../context/BreadcrumbContext';
import { useAuth } from '../context/AuthContext';
import { activeAssignment as getActiveAssignment, activeTribunal, activeTribunalMembers, buildTimeline, daysBetween, deadlineLine, formatMonoDate, groupKeyForCase, isTerminalGroup, statusTone } from '../lib/caseDisplay';
import { Arbitrator, Case, CaseEvent, Deadline, DocumentSummary, Filing, Hearing, TribunalMemberRole } from '../types';
import { usePageTitle } from '../lib/usePageTitle';
import { formatDate, formatDateTime } from '../lib/formatDate';
import { RECOMMEND_ONLY } from '../lib/scope';
import { Titleblock, ArbitratorBlock, CaseFilePreview, BundleView } from '../components/case/CaseOverviewBlocks';
import { FilingsTab } from '../components/case/FilingsTab';
import { DeadlinesTab } from '../components/case/DeadlinesTab';

const PANEL_OPEN_SEATS: Record<'sole' | 'panel', TribunalMemberRole[]> = {
  sole: ['sole_arbitrator'],
  panel: ['co_arbitrator', 'co_arbitrator', 'chairperson'],
};

function remainingSeats(tribunalType: 'sole' | 'panel', members: { role: TribunalMemberRole }[]): TribunalMemberRole[] {
  const remaining = [...PANEL_OPEN_SEATS[tribunalType]];
  for (const m of members) {
    const idx = remaining.indexOf(m.role);
    if (idx !== -1) remaining.splice(idx, 1);
  }
  return remaining;
}

const ALL_TABS = ['Overview', 'Parties', 'Arbitrator', 'Documents', 'Filings & Deadlines', 'Bundle', 'Hearings', 'Activity'] as const;
type Tab = (typeof ALL_TABS)[number];
const RECOMMEND_TABS: readonly Tab[] = ['Overview', 'Parties', 'Arbitrator', 'Activity'];
const TABS = RECOMMEND_ONLY ? RECOMMEND_TABS : ALL_TABS;
const tabSlug = (t: Tab) => t.toLowerCase().replace(/[^a-z0-9]+/g, '-');

export function CaseDetail() {
  const { caseId } = useParams();
  const { user } = useAuth();
  const isStaff = user?.role === 'admin' || user?.role === 'registrar' || user?.role === 'staff';
  // Narrower than isStaff - award-challenge resolution and document
  // visibility changes are admin/registrar only, not general staff
  // (RBAC audit follow-up: both affect an arbitrator's permanent score or
  // who can see a confidential document, the same tier as conflict
  // declarations elsewhere in the app).
  const isAdminOrRegistrar = user?.role === 'admin' || user?.role === 'registrar';

  const [caseRecord, setCaseRecord] = useState<Case | null>(null);
  const [documents, setDocuments] = useState<DocumentSummary[]>([]);
  const [hearings, setHearings] = useState<Hearing[]>([]);
  const [eligible, setEligible] = useState<Arbitrator[]>([]);
  const [extensions, setExtensions] = useState<AssignmentExtension[]>([]);
  const [timeline, setTimeline] = useState<CaseEvent[]>([]);
  const [filings, setFilings] = useState<Filing[]>([]);
  const [deadlines, setDeadlines] = useState<Deadline[]>([]);
  const [replacingDoc, setReplacingDoc] = useState<string | null>(null);
  const [historyDoc, setHistoryDoc] = useState<string | null>(null);
  const [versionHistory, setVersionHistory] = useState<Record<string, DocumentVersionSummary[]>>({});
  const [error, setError] = useState<string | null>(null);
  const [tab, setTab] = useState<Tab>('Overview');
  // True for the whole duration of any mutation on this page - every action
  // button disables while it's set, so a click can't register twice while
  // its own request (or someone else's, in another tab) is still in flight,
  // and the click gets immediate visual feedback instead of nothing
  // appearing to happen until the full reload() lands.
  const [pending, setPending] = useState(false);

  function reload() {
    if (!caseId) return;
    getCase(caseId).then((c) => {
      setCaseRecord(c);
      const activeAssignment = getActiveAssignment(c);
      if (activeAssignment && !RECOMMEND_ONLY) {
        listExtensions(activeAssignment.id).then(setExtensions);
      } else {
        setExtensions([]);
      }
    });
    getCaseTimeline(caseId).then(setTimeline);
    if (RECOMMEND_ONLY) return; // the endpoints below are switched off on the server
    listDocuments(caseId).then(setDocuments);
    listHearings(caseId).then(setHearings);
    listFilings(caseId).then(setFilings);
    listDeadlines(caseId).then(setDeadlines);
  }

  useEffect(reload, [caseId]);

  const tribunal = caseRecord ? activeTribunal(caseRecord) : undefined;
  const tribunalIsForming = tribunal?.status === 'forming';

  useEffect(() => {
    // Also refetches while a panel seat is vacant mid-case (tribunal
    // "forming" again after a withdrawal) - not just while the case itself
    // is still awaiting its first appointment.
    if (isStaff && caseId && (caseRecord?.status === 'pending_assignment' || tribunalIsForming)) {
      listEligibleArbitrators(caseId).then(setEligible);
    }
  }, [isStaff, caseRecord?.status, tribunalIsForming, caseId]);

  useBreadcrumb(caseRecord ? `DOCKET / ${caseRecord.case_number}` : undefined);
  usePageTitle(caseRecord ? `Case ${caseRecord.case_number}` : 'Case');

  if (!caseRecord) return <SkeletonDetailPage />;

  // Parties get a single, plain-language page instead of the staff/arbitrator
  // case-management console - they've never been able to act on filings,
  // deadlines, or tribunal composition from here, so the tabbed interface
  // only ever cost them clarity.
  if (user?.role === 'party') {
    return <PartyCaseView caseRecord={caseRecord} documents={documents} hearings={hearings} onDocumentUploaded={reload} />;
  }

  const assignment = getActiveAssignment(caseRecord);
  const group = groupKeyForCase(caseRecord);
  // The real procedural timeline, when this case has one (anything created
  // or acted on after the tribunal/timeline model shipped) - falls back to
  // the old client-side heuristic for cases with no case_events recorded
  // yet (every case imported from AAK's historical register, and any
  // legacy case nobody has touched since), rather than showing nothing.
  const displayTimeline =
    timeline.length > 0
      ? timeline.map((e) => ({
          date: e.event_at,
          title: e.title,
          meta: e.description ?? (e.actor ? `By ${e.actor.full_name}` : ''),
          tone: 'past' as const,
        }))
      : buildTimeline(caseRecord);
  const isOwningArbitrator = user?.role === 'arbitrator';
  const canActOnAssignment = assignment && (isStaff || isOwningArbitrator) && assignment.status === 'ongoing';

  async function withAsyncAction(action: () => Promise<unknown>) {
    setError(null);
    setPending(true);
    try {
      await action();
      reload();
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setError(typeof message === 'string' ? message : JSON.stringify(message ?? 'Action failed'));
    } finally {
      setPending(false);
    }
  }

  async function handleUpload(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!caseId) return;
    const form = event.currentTarget;
    const fileInput = form.elements.namedItem('file') as HTMLInputElement;
    const typeInput = form.elements.namedItem('documentType') as HTMLSelectElement;
    const file = fileInput.files?.[0];
    if (!file) return;
    await withAsyncAction(async () => {
      await uploadDocument(caseId, typeInput.value, file);
      form.reset();
    });
  }

  async function handleReplaceDocument(event: FormEvent<HTMLFormElement>, publicId: string) {
    event.preventDefault();
    const form = event.currentTarget;
    const fileInput = form.elements.namedItem('file') as HTMLInputElement;
    const reasonInput = form.elements.namedItem('changeReason') as HTMLInputElement;
    const file = fileInput.files?.[0];
    if (!file) return;
    await withAsyncAction(async () => {
      await uploadDocumentVersion(publicId, file, reasonInput.value || undefined);
      setReplacingDoc(null);
      setVersionHistory((h) => {
        const { [publicId]: _stale, ...rest } = h;
        return rest;
      });
    });
  }

  async function handleToggleHistory(publicId: string) {
    if (historyDoc === publicId) {
      setHistoryDoc(null);
      return;
    }
    setHistoryDoc(publicId);
    if (!versionHistory[publicId]) {
      const versions = await listDocumentVersions(publicId);
      setVersionHistory((h) => ({ ...h, [publicId]: versions }));
    }
  }

  async function handleVisibilityChange(publicId: string, visibility: string) {
    await withAsyncAction(() =>
      updateDocumentVisibility(publicId, visibility as 'staff_arbitrator' | 'shared_all_parties' | 'uploader_only'),
    );
  }

  async function handleConfirmAgreement(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!caseId) return;
    const form = new FormData(event.currentTarget);
    await withAsyncAction(() => confirmAgreement(caseId, String(form.get('documentPublicId'))));
  }

  async function handleCreateTribunal(tribunalType: 'sole' | 'panel') {
    if (!caseId) return;
    await withAsyncAction(() => createTribunal(caseId, tribunalType));
  }

  async function handleAppointMember(arbitratorId: string, role: TribunalMemberRole) {
    if (!tribunal) return;
    await withAsyncAction(() => appointMember(tribunal.id, arbitratorId, role));
  }

  async function handleWithdrawMember(memberId: string) {
    const reason = window.prompt('Reason for this arbitrator leaving the tribunal?');
    if (!reason) return;
    await withAsyncAction(() => withdrawMember(tribunal!.id, memberId, reason, 'withdrawn'));
  }

  async function handleAcceptNomination(memberId: string) {
    if (!tribunal) return;
    await withAsyncAction(() => acceptMember(tribunal.id, memberId));
  }

  async function handleDeclineNomination(memberId: string) {
    const reason = window.prompt('Reason for declining this nomination?');
    if (!reason) return;
    await withAsyncAction(() => declineMember(tribunal!.id, memberId, reason));
  }

  async function handleRequestExtension(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!assignment) return;
    const form = new FormData(event.currentTarget);
    await withAsyncAction(() =>
      requestExtension(assignment.id, String(form.get('reason')), String(form.get('requestedDueDate'))),
    );
  }

  async function handleConclude(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!caseId) return;
    const form = new FormData(event.currentTarget);
    await withAsyncAction(() =>
      concludeCase(caseId, {
        outcome: form.get('outcome') as 'award_issued' | 'settled' | 'withdrawn',
        outcomeDetail: String(form.get('outcomeDetail') || ''),
        awardChallenged: form.get('awardChallenged') === 'on',
      }),
    );
  }

  async function handleRecordChallengeResolution(resolution: 'upheld' | 'dismissed') {
    if (!caseId) return;
    await withAsyncAction(() => recordAwardChallengeResolution(caseId, resolution));
  }

  async function handleDecideExtension(extensionId: string, decision: 'approved' | 'rejected') {
    if (!assignment) return;
    await withAsyncAction(() => decideExtension(assignment.id, extensionId, decision));
  }

  async function handleScheduleHearing(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!caseId) return;
    const formEl = event.currentTarget;
    const form = new FormData(formEl);
    await withAsyncAction(async () => {
      await scheduleHearing({
        caseId,
        scheduledAt: String(form.get('scheduledAt')),
        mode: form.get('mode') as 'in_person' | 'virtual',
        venueOrLink: String(form.get('venueOrLink')),
        agenda: String(form.get('agenda') || '') || undefined,
        requiredDocuments: String(form.get('requiredDocuments') || '') || undefined,
      });
      formEl.reset();
    });
  }

  async function handleHearingStatus(hearingId: string, status: 'completed' | 'cancelled') {
    await withAsyncAction(() => updateHearing(hearingId, { status }));
  }

  const dayCount =
    caseRecord.due_date && caseRecord.filed_at
      ? { elapsed: daysBetween(new Date(caseRecord.filed_at), new Date()), total: daysBetween(new Date(caseRecord.filed_at), new Date(caseRecord.due_date)) }
      : null;

  const statusLine = (() => {
    if (group === 'closed' || group === 'withdrawn') return deadlineLine(caseRecord, group);
    if (group === 'appoint') return 'AWAITING APPOINTMENT';
    const base = deadlineLine(caseRecord, group);
    return dayCount ? `${base} · DAY ${Math.max(dayCount.elapsed, 0)} OF ${dayCount.total}` : base;
  })();

  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden">
      <div className="px-24 pt-22 pb-18 border-b border-ink flex flex-wrap gap-x-24 gap-y-18 items-start justify-between">
        <div className="flex-[1_1_340px] min-w-0">
          <div className="font-mono text-14 tracking-[0.12em] text-muted">
            {caseRecord.case_number} · FILED {formatMonoDate(caseRecord.filed_at)}
          </div>
          <h1 className="mt-9 mb-0 text-28 font-semibold tracking-[-0.025em] leading-[1.2]">
            {caseRecord.parties.find((p) => p.pivot.role === 'claimant')?.full_name ?? 'Claimant'}
            <br />
            <span className="font-normal text-19 text-muted">v.</span>{' '}
            {caseRecord.parties.find((p) => p.pivot.role === 'respondent')?.full_name ?? 'Respondent'}
          </h1>
          <div className={`mt-10 flex items-center gap-8 font-mono text-14 tracking-[0.08em] ${statusTone(group)}`}>
            <span className={`w-7 h-7 inline-block ${statusTone(group).replace('text-', 'bg-')}`} />
            {statusLine}
          </div>
        </div>
        <div className="flex flex-wrap gap-8">
          {!RECOMMEND_ONLY && (
            <>
              <button
                type="button"
                onClick={() => setTab('Documents')}
                className="min-h-[31px] px-12 py-6 bg-transparent border border-ink text-15 cursor-pointer whitespace-nowrap hover:bg-band"
              >
                Upload document
              </button>
              <button
                type="button"
                onClick={() => setTab('Hearings')}
                className="min-h-[31px] px-12 py-6 bg-transparent border border-ink text-15 cursor-pointer whitespace-nowrap hover:bg-band"
              >
                Schedule hearing
              </button>
            </>
          )}
          {!isTerminalGroup(group) && !(RECOMMEND_ONLY && assignment) && (
            <button
              type="button"
              onClick={() => setTab('Arbitrator')}
              className="min-h-[31px] px-14 py-6 bg-red border border-red text-white text-15 font-medium cursor-pointer whitespace-nowrap hover:bg-red-hover"
            >
              {assignment ? 'Record outcome' : 'Assign arbitrator'}
            </button>
          )}
        </div>
      </div>

      <div role="tablist" aria-label="Case sections" className="flex flex-wrap border-b border-rule bg-band-alt">
        {TABS.map((t) => {
          const active = tab === t;
          return (
            <button
              key={t}
              id={`case-tab-${tabSlug(t)}`}
              role="tab"
              aria-selected={active}
              aria-controls={`case-tabpanel-${tabSlug(t)}`}
              type="button"
              onClick={() => setTab(t)}
              className={`px-16 py-10 text-15 border-0 cursor-pointer ${
                active ? 'bg-sheet font-semibold text-ink shadow-[inset_0_-2px_0_#A5121C]' : 'bg-transparent text-ink-2'
              }`}
            >
              {t}
            </button>
          );
        })}
      </div>

      {error && <p role="alert" className="px-24 pt-14 text-15 text-red">{error}</p>}

      {tab === 'Overview' && (
        <div id="case-tabpanel-overview" role="tabpanel" aria-labelledby="case-tab-overview" tabIndex={0} className="flex flex-wrap">
          <div className="flex-[3_1_420px] min-w-0">
            <Titleblock caseRecord={caseRecord} />
            <ArbitratorBlock caseRecord={caseRecord} onOpenArbitratorTab={() => setTab('Arbitrator')} />
            {!RECOMMEND_ONLY && <CaseFilePreview documents={documents} onViewAll={() => setTab('Documents')} />}
          </div>
          <aside className="flex-[1_1_258px] min-w-0 border-l border-rule bg-sheet-alt">
            <div className="px-18 py-13 border-b border-rule font-mono text-13 tracking-[0.12em] text-muted">
              PROCEDURAL HISTORY
            </div>
            <div className="px-18 pt-15 pb-18">
              {displayTimeline.map((e, i) => (
                <div key={i} className="flex gap-10">
                  <span className="flex-[0_0_62px] font-mono text-13 tracking-[0.04em] text-muted pt-2">
                    {formatMonoDate(e.date)}
                  </span>
                  <span className="flex-[0_0_7px] flex flex-col items-center">
                    <span
                      className={`w-7 h-7 mt-5 ${
                        e.tone === 'overdue' ? 'bg-red' : e.tone === 'future' ? 'bg-green' : 'bg-timeline-dot'
                      }`}
                    />
                    <span className="w-px flex-1 min-h-[22px] bg-rule" />
                  </span>
                  <span className="flex-1 min-w-0 pb-15">
                    <span
                      className={`block text-15 font-medium ${
                        e.tone === 'overdue' ? 'text-red' : e.tone === 'future' ? 'text-green' : 'text-ink'
                      }`}
                    >
                      {e.title}
                    </span>
                    <span className="block mt-3 text-14 text-muted">{e.meta}</span>
                  </span>
                </div>
              ))}
            </div>
          </aside>
        </div>
      )}

      {tab === 'Parties' && (
        <div id="case-tabpanel-parties" role="tabpanel" aria-labelledby="case-tab-parties" tabIndex={0} className="px-20 py-16">
          {caseRecord.parties.map((p) => (
            <div key={p.id} className="py-10 border-t border-hairline first:border-t-0">
              <span className="font-mono text-13 tracking-[0.1em] text-muted uppercase">{p.pivot.role}</span>
              <div className="text-17 font-semibold">{p.full_name}</div>
            </div>
          ))}
        </div>
      )}

      {tab === 'Arbitrator' && (
        <div id="case-tabpanel-arbitrator" role="tabpanel" aria-labelledby="case-tab-arbitrator" tabIndex={0} className="px-20 py-16">
          {caseRecord.basis === 'mutual_agreement' && caseRecord.status === 'pending_agreement' && isStaff && (
            <div className="mb-20 pb-20 border-b border-rule">
              <div className="font-mono text-13 tracking-[0.12em] text-muted">CONFIRM SUBMISSION AGREEMENT</div>
              <p className="mt-8 text-15 text-ink-2">
                Upload the signed submission agreement in Documents first, then confirm it here using its document
                ID.
              </p>
              <form onSubmit={handleConfirmAgreement} className="mt-8 flex gap-8">
                <input
                  name="documentPublicId"
                  placeholder="Document public ID"
                  required
                  className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
                />
                <button
                  type="submit"
                  disabled={pending}
                  className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  Confirm
                </button>
              </form>
            </div>
          )}

          {!tribunal && isStaff && caseRecord.status === 'pending_assignment' && (
            <div className="pb-20 border-b border-rule">
              <div className="font-mono text-13 tracking-[0.12em] text-muted">CONSTITUTE TRIBUNAL</div>
              <p className="mt-8 text-15 text-ink-2">
                A sole arbitrator decides alone; a 3-member panel has two co-arbitrators and a chairperson.
              </p>
              <div className="mt-8 flex gap-8">
                <button
                  type="button"
                  disabled={pending}
                  onClick={() => handleCreateTribunal('sole')}
                  className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  Sole arbitrator
                </button>
                <button
                  type="button"
                  disabled={pending}
                  onClick={() => handleCreateTribunal('panel')}
                  className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  3-member panel
                </button>
              </div>
            </div>
          )}

          {tribunal ? (
            <div className="mt-20">
              <div className="font-mono text-13 tracking-[0.12em] text-muted">
                {tribunal.tribunal_type === 'sole' ? 'SOLE ARBITRATOR' : 'ARBITRAL PANEL'} · {tribunal.status.toUpperCase()}
              </div>
              <div className="mt-8">
                {tribunal.members.map((m) => {
                  const isMemberActive = ['nominated', 'appointed', 'accepted'].includes(m.status);
                  const isPending = m.status === 'nominated';
                  const isNominee = user?.role === 'arbitrator' && String(m.arbitrator.user_id) === String(user.id);
                  const canRespond = isPending && (isStaff || isNominee);
                  return (
                    <div key={m.id} className="py-10 border-t border-hairline first:border-t-0 flex flex-wrap items-baseline gap-x-16 gap-y-4">
                      <Link to={`/arbitrators/${m.arbitrator_id}`} className="flex-[1_1_200px] text-16 font-semibold text-ink hover:text-red">
                        {m.arbitrator.full_name}
                      </Link>
                      <span className="font-mono text-14 text-muted uppercase">{m.role.replace(/_/g, ' ')}</span>
                      <span
                        className={`font-mono text-14 uppercase ${
                          isPending
                            ? 'text-amber'
                            : isMemberActive
                              ? 'text-green'
                              : ['withdrawn', 'removed', 'recused'].includes(m.status)
                                ? 'text-muted-2'
                                : 'text-amber'
                        }`}
                      >
                        {isPending ? 'awaiting response' : m.status}
                      </span>
                      {canRespond && (
                        <span className="ml-auto flex gap-8">
                          <button
                            type="button"
                            disabled={pending}
                            onClick={() => handleAcceptNomination(m.id)}
                            className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                          >
                            Accept
                          </button>
                          <button
                            type="button"
                            disabled={pending}
                            onClick={() => handleDeclineNomination(m.id)}
                            className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                          >
                            Decline
                          </button>
                        </span>
                      )}
                      {isStaff && isMemberActive && !isPending && tribunal.status !== 'dissolved' && (
                        <button
                          type="button"
                          disabled={pending}
                          onClick={() => handleWithdrawMember(m.id)}
                          className="ml-auto min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                        >
                          Withdraw
                        </button>
                      )}
                    </div>
                  );
                })}
              </div>

              {tribunal.status === 'forming' && isStaff && (
                <div className="mt-20 pt-16 border-t border-rule">
                  <div className="font-mono text-13 tracking-[0.12em] text-muted">
                    OPEN SEAT{remainingSeats(tribunal.tribunal_type, activeTribunalMembers(caseRecord)).length === 1 ? '' : 'S'}:{' '}
                    {[...new Set(remainingSeats(tribunal.tribunal_type, activeTribunalMembers(caseRecord)))]
                      .map((r) => r.replace(/_/g, ' '))
                      .join(', ')
                      .toUpperCase()}
                  </div>
                  {eligible.length === 0 ? (
                    <p className="mt-8 text-15 text-muted">No conflict-free active arbitrators available.</p>
                  ) : (
                    <div className="mt-8">
                      {eligible.map((a) => (
                        <div key={a.id} className="py-10 border-t border-hairline flex flex-wrap items-baseline gap-x-16 gap-y-4">
                          <span className="flex-[1_1_200px] text-16 font-medium">{a.full_name}</span>
                          <span className="text-15 font-semibold text-ink">Match {a.matchScore}</span>
                          <span className="text-15 text-muted">
                            {a.years_of_practice ?? '?'} yrs experience · last appointed{' '}
                            {a.lastAssignedAt ? formatDate(a.lastAssignedAt) : 'never'}
                          </span>
                          {a.priorEngagementFlags && a.priorEngagementFlags.length > 0 && (
                            <span className="font-mono text-14 text-amber">PRIOR ENGAGEMENT</span>
                          )}
                          <div className="ml-auto flex gap-6">
                            {[...new Set(remainingSeats(tribunal.tribunal_type, activeTribunalMembers(caseRecord)))].map((role) => (
                              <button
                                key={role}
                                type="button"
                                disabled={pending}
                                onClick={() => handleAppointMember(a.id, role)}
                                className="min-h-[28px] px-12 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                              >
                                {tribunal.tribunal_type === 'sole' ? 'Appoint' : `Appoint as ${role.replace(/_/g, ' ')}`}
                              </button>
                            ))}
                          </div>
                        </div>
                      ))}
                    </div>
                  )}
                </div>
              )}

              {!RECOMMEND_ONLY && tribunal.status === 'constituted' && (isStaff || isOwningArbitrator) && (
                <form onSubmit={handleConclude} className="mt-20 pt-16 border-t border-rule max-w-[420px]">
                  <div className="font-mono text-13 tracking-[0.12em] text-muted">RECORD OUTCOME</div>
                  <select name="outcome" required defaultValue="award_issued" className="mt-8 w-full border-0 border-b border-rule bg-transparent py-4 text-15 outline-none">
                    <option value="award_issued">Award issued</option>
                    <option value="settled">Settled</option>
                    <option value="withdrawn">Withdrawn</option>
                  </select>
                  <textarea
                    name="outcomeDetail"
                    placeholder="Outcome details"
                    rows={3}
                    className="mt-8 w-full border border-rule bg-transparent p-8 text-15 outline-none"
                  />
                  <label className="mt-8 flex items-center gap-8 text-15">
                    <input type="checkbox" name="awardChallenged" />
                    Award has been formally challenged
                  </label>
                  <button
                    type="submit"
                    disabled={pending}
                    className="mt-8 min-h-[31px] px-14 bg-red border-0 text-white text-15 font-medium cursor-pointer hover:bg-red-hover disabled:opacity-60 disabled:cursor-not-allowed"
                  >
                    Mark concluded
                  </button>
                </form>
              )}

              {caseRecord.status === 'concluded' && caseRecord.award_challenged &&
                (caseRecord.award_challenge_resolution === 'pending' || caseRecord.award_challenge_resolution === null) &&
                isAdminOrRegistrar && (
                <div className="mt-20 pt-16 border-t border-rule max-w-[420px]">
                  <div className="font-mono text-13 tracking-[0.12em] text-muted">AWARD CHALLENGE - AWAITING RESOLUTION</div>
                  <p className="mt-6 text-15 text-ink-2">
                    This award was recorded as challenged. The arbitrator's score reflects an unchallenged outcome until this
                    is resolved - filing a challenge isn't itself a finding against them.
                  </p>
                  <div className="mt-10 flex gap-10">
                    <button
                      type="button"
                      disabled={pending}
                      onClick={() => handleRecordChallengeResolution('dismissed')}
                      className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Challenge dismissed
                    </button>
                    <button
                      type="button"
                      disabled={pending}
                      onClick={() => handleRecordChallengeResolution('upheld')}
                      className="min-h-[31px] px-14 bg-red border-0 text-white text-15 font-medium cursor-pointer hover:bg-red-hover disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Challenge upheld
                    </button>
                  </div>
                </div>
              )}

              {caseRecord.status === 'concluded' &&
                (caseRecord.award_challenge_resolution === 'upheld' || caseRecord.award_challenge_resolution === 'dismissed') && (
                  <div className="mt-20 pt-16 border-t border-rule max-w-[420px] font-mono text-14 tracking-[0.08em] text-muted uppercase">
                    Award challenge {caseRecord.award_challenge_resolution}
                  </div>
                )}
            </div>
          ) : assignment ? (
            // A case whose arbitrator predates the tribunal model on it (or
            // whose tribunal has since fully dissolved) - the plain
            // assignment record it still has.
            <div className="mt-20">
              <div className="flex flex-wrap gap-x-18 gap-y-8 items-baseline">
                <Link to={`/arbitrators/${assignment.arbitrator_id}`} className="text-18 font-semibold text-ink hover:text-red">
                  {assignment.arbitrator.full_name}
                </Link>
                <span className="font-mono text-14 text-muted uppercase">{assignment.status}</span>
                <span className="font-mono text-14 text-muted-2">due {formatMonoDate(assignment.due_date)}</span>
              </div>
            </div>
          ) : (
            <p className="mt-20 text-15 text-muted">No arbitrator assigned yet.</p>
          )}

          {!RECOMMEND_ONLY && canActOnAssignment && (
            <>
              <form onSubmit={handleRequestExtension} className="mt-20 pt-16 border-t border-rule max-w-[420px]">
                <div className="font-mono text-13 tracking-[0.12em] text-muted">REQUEST EXTENSION</div>
                <div className="mt-8 flex flex-wrap gap-8">
                  <input name="reason" placeholder="Reason" required className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-15 outline-none" />
                  <input name="requestedDueDate" type="date" required className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none" />
                  <button
                    type="submit"
                    disabled={pending}
                    className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                  >
                    Request
                  </button>
                </div>
              </form>

              {extensions.length > 0 && (
                <div className="mt-20 pt-16 border-t border-rule max-w-[420px]">
                  <div className="font-mono text-13 tracking-[0.12em] text-muted">EXTENSION REQUESTS</div>
                  <div className="mt-8">
                    {extensions.map((ext) => (
                      <div key={ext.id} className="py-8 border-t border-hairline first:border-t-0">
                        <div className="flex flex-wrap items-baseline gap-x-10 gap-y-4">
                          <span className="text-15">{ext.reason}</span>
                          <span className="font-mono text-14 text-muted-2">
                            new due {formatMonoDate(ext.new_due_date)}
                          </span>
                          <span
                            className={`font-mono text-14 uppercase ml-auto ${
                              ext.status === 'pending'
                                ? 'text-amber'
                                : ext.status === 'approved'
                                  ? 'text-green'
                                  : 'text-muted-2'
                            }`}
                          >
                            {ext.status}
                          </span>
                        </div>
                        {isStaff && ext.status === 'pending' && (
                          <div className="mt-6 flex gap-8">
                            <button
                              type="button"
                              disabled={pending}
                              onClick={() => handleDecideExtension(ext.id, 'approved')}
                              className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                            >
                              Approve
                            </button>
                            <button
                              type="button"
                              disabled={pending}
                              onClick={() => handleDecideExtension(ext.id, 'rejected')}
                              className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                            >
                              Reject
                            </button>
                          </div>
                        )}
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </>
          )}
        </div>
      )}

      {tab === 'Documents' && (
        <div id="case-tabpanel-documents" role="tabpanel" aria-labelledby="case-tab-documents" tabIndex={0} className="px-20 py-16">
          <form onSubmit={handleUpload} className="flex flex-wrap gap-8 items-center">
            <select name="documentType" defaultValue="evidence" className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none">
              <option value="contract_copy">Contract copy</option>
              <option value="evidence">Evidence</option>
              <option value="submission_agreement">Submission agreement</option>
              <option value="correspondence">Correspondence</option>
              <option value="award">Award</option>
              <option value="id_kyc">ID / KYC</option>
              <option value="other">Other</option>
            </select>
            <input name="file" type="file" required className="text-15" />
            <button
              type="submit"
              disabled={pending}
              className="min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
            >
              Upload
            </button>
          </form>

          <div className="mt-14">
            {documents.map((doc) => (
              <div key={doc.publicId} className="py-10 border-t border-hairline">
                <div className="flex flex-wrap gap-x-16 gap-y-6 items-baseline">
                  <span className="flex-[1_1_250px] min-w-0 text-16 font-medium">{doc.fileName}</span>
                  <span className="flex-[0_0_104px] font-mono text-13 tracking-[0.09em] text-muted">
                    {doc.documentType.replace(/_/g, ' ').toUpperCase()}
                  </span>
                  {isAdminOrRegistrar ? (
                    <select
                      value={doc.visibility}
                      onChange={(e) => handleVisibilityChange(doc.publicId, e.target.value)}
                      disabled={pending}
                      aria-label={`Visibility for ${doc.fileName}`}
                      className="flex-[0_0_172px] font-mono text-13 tracking-[0.06em] text-muted-2 border border-rule bg-transparent py-2 px-4 uppercase disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      <option value="uploader_only">UPLOADER ONLY</option>
                      <option value="staff_arbitrator">STAFF &amp; ARBITRATOR</option>
                      <option value="shared_all_parties">SHARED WITH ALL PARTIES</option>
                    </select>
                  ) : (
                    <span className="flex-[0_0_132px] font-mono text-13 tracking-[0.09em] text-muted-2">
                      {doc.visibility.replace(/_/g, ' ').toUpperCase()}
                    </span>
                  )}
                  {doc.version > 1 && <span className="font-mono text-13 tracking-[0.09em] text-amber">V{doc.version}</span>}
                  <div className="ml-auto flex gap-10">
                    {doc.version > 1 && (
                      <button
                        type="button"
                        onClick={() => handleToggleHistory(doc.publicId)}
                        className="bg-transparent border-0 border-b border-ink py-2 text-14 cursor-pointer hover:text-red hover:border-red"
                      >
                        {historyDoc === doc.publicId ? 'Hide history' : 'History'}
                      </button>
                    )}
                    <button
                      type="button"
                      onClick={() => setReplacingDoc(replacingDoc === doc.publicId ? null : doc.publicId)}
                      className="bg-transparent border-0 border-b border-ink py-2 text-14 cursor-pointer hover:text-red hover:border-red"
                    >
                      Replace
                    </button>
                  </div>
                  <span className="basis-full text-15 text-muted">
                    {formatDateTime(doc.createdAt)} ·{' '}
                    <a href={documentDownloadUrl(doc.publicId)}>Download</a>
                    {doc.documentType === 'submission_agreement' && <> · ID: {doc.publicId}</>}
                  </span>
                </div>

                {replacingDoc === doc.publicId && (
                  <form
                    onSubmit={(e) => handleReplaceDocument(e, doc.publicId)}
                    className="mt-8 p-10 bg-band-alt flex flex-wrap gap-8 items-center max-w-[520px]"
                  >
                    <input name="file" type="file" required className="text-15" />
                    <input
                      name="changeReason"
                      placeholder="Reason for the new version (optional)"
                      className="flex-1 min-w-[180px] border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
                    />
                    <button
                      type="submit"
                      disabled={pending}
                      className="min-h-[29px] px-12 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                      Upload new version
                    </button>
                  </form>
                )}

                {historyDoc === doc.publicId && (
                  <div className="mt-8 p-10 bg-band-alt max-w-[520px]">
                    {!versionHistory[doc.publicId] ? (
                      <p className="m-0 text-15 text-muted">Loading version history...</p>
                    ) : (
                      <ul className="m-0 pl-0 list-none flex flex-col gap-6">
                        {versionHistory[doc.publicId].map((v) => (
                          <li key={v.version} className="text-15 flex flex-wrap items-baseline gap-x-8 gap-y-2">
                            <span className="font-mono text-14 tracking-[0.06em] text-muted-2">
                              {v.current ? 'CURRENT' : `V${v.version}`}
                            </span>
                            <span className="text-muted">{formatDateTime(v.uploadedAt)}</span>
                            {v.changeReason && <span className="text-ink-2">· {v.changeReason}</span>}
                            {v.scanStatus === 'clean' ? (
                              <a
                                href={v.current ? documentDownloadUrl(doc.publicId) : documentVersionDownloadUrl(doc.publicId, v.version)}
                                className="text-red font-medium"
                              >
                                Download
                              </a>
                            ) : (
                              <span className="text-muted-2 uppercase font-mono text-13">{v.scanStatus}</span>
                            )}
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                )}
              </div>
            ))}
            {documents.length === 0 && <p className="py-14 text-15 text-muted">No documents uploaded yet.</p>}
          </div>
        </div>
      )}

      {tab === 'Filings & Deadlines' && (
        <div id="case-tabpanel-filings-deadlines" role="tabpanel" aria-labelledby="case-tab-filings-deadlines" tabIndex={0} className="px-20 py-16 flex flex-col gap-26">
          <div>
            <div className="mb-14 font-mono text-13 tracking-[0.12em] text-muted">FILINGS</div>
            <FilingsTab
              caseId={caseId!}
              filings={filings}
              documents={documents}
              parties={caseRecord.parties}
              isStaff={isStaff}
              pending={pending}
              onAction={withAsyncAction}
            />
          </div>
          <div className="pt-24 border-t border-rule">
            <div className="mb-14 font-mono text-13 tracking-[0.12em] text-muted">DEADLINES</div>
            <DeadlinesTab
              caseId={caseId!}
              deadlines={deadlines}
              parties={caseRecord.parties}
              tribunalMembers={tribunal?.members ?? []}
              isStaff={isStaff}
              pending={pending}
              onAction={withAsyncAction}
            />
          </div>
        </div>
      )}

      {tab === 'Bundle' && (
        <div id="case-tabpanel-bundle" role="tabpanel" aria-labelledby="case-tab-bundle" tabIndex={0} className="px-20 py-16">
          <BundleView filings={filings} />
        </div>
      )}

      {tab === 'Hearings' && (
        <div id="case-tabpanel-hearings" role="tabpanel" aria-labelledby="case-tab-hearings" tabIndex={0} className="px-20 py-16">
          {isStaff && (
            <form onSubmit={handleScheduleHearing} className="pb-20 border-b border-rule flex flex-col gap-8 max-w-[460px]">
              <div className="font-mono text-13 tracking-[0.12em] text-muted">SCHEDULE HEARING</div>
              <div className="flex flex-wrap gap-8">
                <input
                  name="scheduledAt"
                  type="datetime-local"
                  required
                  className="flex-1 border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
                />
                <select name="mode" defaultValue="in_person" className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none">
                  <option value="in_person">In person</option>
                  <option value="virtual">Virtual</option>
                </select>
              </div>
              <input
                name="venueOrLink"
                placeholder="Venue or meeting link"
                required
                className="border-0 border-b border-rule bg-transparent py-4 text-15 outline-none"
              />
              <textarea
                name="agenda"
                placeholder="Agenda (optional)"
                rows={2}
                className="border border-rule bg-transparent p-8 text-15 outline-none"
              />
              <textarea
                name="requiredDocuments"
                placeholder="Papers required beforehand (optional)"
                rows={2}
                className="border border-rule bg-transparent p-8 text-15 outline-none"
              />
              <button
                type="submit"
                disabled={pending}
                className="self-start min-h-[31px] px-14 border border-ink bg-transparent text-15 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
              >
                Schedule
              </button>
            </form>
          )}

          <div className="mt-16">
            {hearings.length === 0 ? (
              <p className="text-15 text-muted">No hearings scheduled for this case.</p>
            ) : (
              hearings
                .slice()
                .sort((a, b) => new Date(a.scheduled_at).getTime() - new Date(b.scheduled_at).getTime())
                .map((h) => (
                  <div key={h.id} className="py-10 border-t border-hairline first:border-t-0 flex flex-wrap gap-x-16 gap-y-6 items-baseline">
                    <span className="flex-[0_0_170px] font-mono text-14">
                      {new Date(h.scheduled_at).toLocaleString(undefined, {
                        weekday: 'short',
                        day: 'numeric',
                        month: 'short',
                        hour: 'numeric',
                        minute: '2-digit',
                      })}
                    </span>
                    <span className="flex-[0_0_100px] font-mono text-13 tracking-[0.09em] text-muted uppercase">
                      {h.mode.replace('_', ' ')}
                    </span>
                    <span
                      className={`flex-[0_0_100px] font-mono text-14 tracking-[0.06em] uppercase ${
                        h.status === 'completed' ? 'text-green' : h.status === 'cancelled' ? 'text-muted-2' : h.status === 'postponed' ? 'text-amber' : 'text-ink'
                      }`}
                    >
                      {h.status}
                    </span>
                    <span className="basis-full text-15 text-muted">{h.venue_or_link}</span>
                    {h.agenda && <span className="basis-full text-15 text-ink-2">{h.agenda}</span>}
                    {isStaff && h.status === 'scheduled' && (
                      <span className="flex gap-8">
                        <button
                          type="button"
                          disabled={pending}
                          onClick={() => handleHearingStatus(h.id, 'completed')}
                          className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                        >
                          Mark completed
                        </button>
                        <button
                          type="button"
                          disabled={pending}
                          onClick={() => handleHearingStatus(h.id, 'cancelled')}
                          className="min-h-[26px] px-10 border border-ink bg-transparent text-14 cursor-pointer hover:bg-band disabled:opacity-60 disabled:cursor-not-allowed"
                        >
                          Cancel
                        </button>
                      </span>
                    )}
                  </div>
                ))
            )}
          </div>
        </div>
      )}

      {tab === 'Activity' && (
        <div id="case-tabpanel-activity" role="tabpanel" aria-labelledby="case-tab-activity" tabIndex={0} className="px-20 py-16">
          {displayTimeline.map((e, i) => (
            <div key={i} className="py-10 border-t border-hairline first:border-t-0 flex flex-wrap gap-x-16 gap-y-4 items-baseline">
              <span className="font-mono text-14 text-muted flex-[0_0_90px]">{formatMonoDate(e.date)}</span>
              <span className="flex-1 text-16 font-medium">{e.title}</span>
              <span className="text-15 text-muted">{e.meta}</span>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}
