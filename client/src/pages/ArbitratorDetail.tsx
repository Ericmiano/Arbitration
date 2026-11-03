import { FormEvent, useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import { declareConflict, getArbitrator } from '../api/arbitrators';
import { listOrganizations } from '../api/organizations';
import { listParties } from '../api/parties';
import { SkeletonDetailPage } from '../components/Skeleton';
import { useAuth } from '../context/AuthContext';
import { useBreadcrumb } from '../context/BreadcrumbContext';
import { ArbitratorProfile, Organization, Party } from '../types';
import { usePageTitle } from '../lib/usePageTitle';

export function ArbitratorDetail() {
  const { arbitratorId } = useParams();
  const { user } = useAuth();
  const canDeclareConflict = user?.role === 'admin' || user?.role === 'registrar';
  const [arbitrator, setArbitrator] = useState<ArbitratorProfile | null>(null);
  const [parties, setParties] = useState<Party[]>([]);
  const [organizations, setOrganizations] = useState<Organization[]>([]);
  const [showConflictForm, setShowConflictForm] = useState(false);
  const [conflictTarget, setConflictTarget] = useState<'party' | 'organization'>('party');
  const [error, setError] = useState<string | null>(null);

  function reload() {
    if (arbitratorId) getArbitrator(arbitratorId).then(setArbitrator);
  }

  useEffect(reload, [arbitratorId]);

  useEffect(() => {
    if (canDeclareConflict) {
      listParties().then(setParties);
      listOrganizations().then(setOrganizations);
    }
  }, [canDeclareConflict]);

  useBreadcrumb(arbitrator ? `ARBITRATORS / ${arbitrator.full_name.toUpperCase()}` : undefined);
  usePageTitle(arbitrator ? arbitrator.full_name : 'Arbitrator');

  async function handleDeclareConflict(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!arbitratorId) return;
    setError(null);
    const form = new FormData(event.currentTarget);
    try {
      await declareConflict(arbitratorId, {
        partyId: conflictTarget === 'party' ? Number(form.get('targetId')) : undefined,
        organizationId: conflictTarget === 'organization' ? Number(form.get('targetId')) : undefined,
        reason: String(form.get('reason')),
      });
      setShowConflictForm(false);
      reload();
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setError(typeof message === 'string' ? message : 'Failed to declare conflict');
    }
  }

  if (!arbitrator) return <SkeletonDetailPage />;

  const activeConflicts = (arbitrator.conflicts ?? []).filter(
    (c) => !c.expires_at || new Date(c.expires_at) > new Date(),
  );

  return (
    <div className="bg-sheet border border-ink">
      <div className="px-24 pt-22 pb-18 border-b border-ink">
        <div className="font-mono text-11.5 tracking-[0.12em] text-muted">
          {arbitrator.aak_membership_no ? `AAK ${arbitrator.aak_membership_no}` : 'AAK ARBITRATOR'}
        </div>
        <h1 className="mt-9 mb-0 text-26 font-semibold tracking-[-0.025em]">{arbitrator.full_name}</h1>
        <div className="mt-6 text-13.5 text-ink-2">
          {[arbitrator.current_position, arbitrator.current_organization].filter(Boolean).join(', ')}
        </div>
        {arbitrator.years_of_practice !== null && (
          <div className="mt-4 text-12 text-muted">{arbitrator.years_of_practice} years in general practice</div>
        )}
        <div className="mt-10 flex items-center gap-8 font-mono text-11 tracking-[0.08em]">
          <span className={`w-7 h-7 inline-block ${arbitrator.status === 'active' ? 'bg-green' : 'bg-muted-2'}`} />
          <span className={arbitrator.status === 'active' ? 'text-green' : 'text-muted-2'}>
            {arbitrator.status.toUpperCase()}
          </span>
        </div>
      </div>

      <div className="flex flex-wrap border-b border-rule">
        <Stat value={arbitrator.score} label="SCORE" />
        <Stat
          value={`${arbitrator.years_as_arbitrator}y`}
          label="YEARS AS ARBITRATOR"
        />
        <Stat value={String(arbitrator.assignments.length)} label="CASES WORKED" />
        <Stat value={String(arbitrator.cases_closed_count)} label="CASES CLOSED" />
        <Stat
          value={String(arbitrator.assignments.filter((a) => ['ongoing', 'overdue', 'escalated'].includes(a.status)).length)}
          label="ACTIVE CASES"
        />
        <Stat
          value={arbitrator.assignments[0] ? new Date(arbitrator.assignments[0].assigned_at).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' }) : '—'}
          label="LAST ASSIGNED"
        />
      </div>

      <ScoreBreakdown arbitrator={arbitrator} />

      {(activeConflicts.length > 0 || canDeclareConflict) && (
        <div className="px-20 py-14 border-b border-rule">
          <div className="flex items-baseline gap-14">
            <span className="font-mono text-9.5 tracking-[0.12em] text-muted">DECLARED CONFLICTS</span>
            {canDeclareConflict && (
              <button
                type="button"
                onClick={() => setShowConflictForm((v) => !v)}
                className="ml-auto bg-transparent border-0 border-b border-ink py-2 text-12 cursor-pointer hover:text-red hover:border-red"
              >
                {showConflictForm ? 'Cancel' : 'Declare conflict'}
              </button>
            )}
          </div>

          {activeConflicts.length > 0 ? (
            <ul className="mt-8 space-y-4">
              {activeConflicts.map((c) => (
                <li key={c.id} className="text-13 text-red flex items-baseline gap-8">
                  <span className="w-7 h-7 bg-red inline-block shrink-0" />
                  {c.reason}
                </li>
              ))}
            </ul>
          ) : (
            !showConflictForm && <p className="mt-8 text-13 text-green">No declared conflicts on file.</p>
          )}

          {showConflictForm && (
            <form onSubmit={handleDeclareConflict} className="mt-12 pt-12 border-t border-hairline max-w-[420px]">
              <div className="flex gap-14">
                <label className="flex items-center gap-6 text-12.5">
                  <input
                    type="radio"
                    checked={conflictTarget === 'party'}
                    onChange={() => setConflictTarget('party')}
                  />
                  Party
                </label>
                <label className="flex items-center gap-6 text-12.5">
                  <input
                    type="radio"
                    checked={conflictTarget === 'organization'}
                    onChange={() => setConflictTarget('organization')}
                  />
                  Organization
                </label>
              </div>
              <select name="targetId" required defaultValue="" className="mt-8 w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none">
                <option value="" disabled>
                  Select {conflictTarget}
                </option>
                {(conflictTarget === 'party' ? parties : organizations).map((item) => (
                  <option key={item.id} value={item.id}>
                    {'full_name' in item ? item.full_name : item.name}
                  </option>
                ))}
              </select>
              <input
                name="reason"
                placeholder="Reason"
                required
                className="mt-8 w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none"
              />
              {error && <p role="alert" className="mt-8 text-12.5 text-red">{error}</p>}
              <button
                type="submit"
                className="mt-10 min-h-[28px] px-12 border border-ink bg-transparent text-12 cursor-pointer hover:bg-band"
              >
                Declare
              </button>
            </form>
          )}
        </div>
      )}

      {arbitrator.bio && (
        <div className="px-20 py-14 border-b border-rule">
          <div className="font-mono text-9.5 tracking-[0.12em] text-muted">PROFESSIONAL PROFILE</div>
          <p className="mt-8 text-13.5 leading-relaxed text-ink-2">{arbitrator.bio}</p>
        </div>
      )}

      <div className="flex flex-wrap">
        <div className="flex-[1_1_260px] px-20 py-14 border-b border-rule border-r border-rule">
          <div className="font-mono text-9.5 tracking-[0.12em] text-muted">AREAS OF EXPERTISE</div>
          <div className="mt-8 flex flex-wrap gap-x-8 gap-y-4 font-mono text-10.5 text-ink-2">
            {arbitrator.specializations.map((s) => (
              <span key={s.specialization}>{s.specialization.toUpperCase()}</span>
            ))}
          </div>
        </div>
        <div className="flex-[1_1_260px] px-20 py-14 border-b border-rule">
          <div className="font-mono text-9.5 tracking-[0.12em] text-muted">REGISTRATIONS</div>
          <ul className="mt-8 space-y-4 text-13">
            {(arbitrator.registrations ?? []).map((r) => (
              <li key={r.id}>
                {r.body}
                {r.registration_number ? ` — ${r.registration_number}` : ''}
              </li>
            ))}
            {(arbitrator.registrations ?? []).length === 0 && <li className="text-muted">None on file</li>}
          </ul>
        </div>
      </div>

      {(arbitrator.qualifications ?? []).length > 0 && (
        <div className="px-20 py-14 border-b border-rule">
          <div className="font-mono text-9.5 tracking-[0.12em] text-muted">ACADEMIC QUALIFICATIONS</div>
          <ul className="mt-8 space-y-4 text-13">
            {arbitrator.qualifications!.map((q) => (
              <li key={q.id}>{q.qualification}</li>
            ))}
          </ul>
        </div>
      )}

      {arbitrator.adr_experience_notes && (
        <div className="px-20 py-14 border-b border-rule">
          <div className="font-mono text-9.5 tracking-[0.12em] text-muted">ADR EXPERIENCE & TRAINING</div>
          <ul className="mt-8 space-y-4 text-13">
            {arbitrator.adr_experience_notes.split('\n').filter(Boolean).map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ul>
        </div>
      )}

      <div className="px-20 py-14">
        <div className="font-mono text-9.5 tracking-[0.12em] text-muted">ASSIGNMENT HISTORY</div>
        {arbitrator.assignments.length === 0 ? (
          <p className="mt-8 text-13 text-muted">No assignments yet.</p>
        ) : (
          <div className="mt-8">
            {arbitrator.assignments.map((a) => (
              <div key={a.id} className="py-8 border-t border-hairline flex flex-wrap gap-x-16 gap-y-4 items-baseline">
                <span className="font-mono text-12 flex-[0_0_140px]">{a.case.case_number}</span>
                <span className="font-mono text-10.5 text-muted flex-[0_0_100px] uppercase">{a.status}</span>
                <span className="font-mono text-10.5 text-muted-2">
                  due {new Date(a.due_date).toLocaleDateString()}
                </span>
              </div>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}

function Stat({ value, label }: { value: string; label: string }) {
  return (
    <div className="flex-1 min-w-[120px] px-20 py-14 border-r border-rule last:border-r-0">
      <div className="font-mono text-14 font-medium">{value}</div>
      <div className="mt-3 font-mono text-9.5 tracking-[0.09em] text-muted">{label}</div>
    </div>
  );
}

const SCORE_COMPONENTS = [
  { key: 'responsiveness_component', label: 'Responsiveness', weight: 45 },
  { key: 'outcome_component', label: 'Outcome', weight: 40 },
  { key: 'workload_component', label: 'Workload', weight: 15 },
] as const;

function scoreTone(score: number): string {
  if (score >= 75) return 'text-green';
  if (score >= 50) return 'text-amber';
  return 'text-red';
}

/**
 * The displayed score is a single number, but it's an average of three
 * weighted components over the arbitrator's last 10 cases (ScoringService) -
 * showing just the number makes it unreviewable. This breaks it back down
 * into those components plus the actual per-case trend behind it, the same
 * way Arbitrator Intelligence publishes a track record rather than a bare
 * rating.
 */
function ScoreBreakdown({ arbitrator }: { arbitrator: ArbitratorProfile }) {
  const history = arbitrator.score_history;

  if (history.length === 0) {
    return (
      <div className="px-20 py-16 border-b border-rule">
        <div className="font-mono text-9.5 tracking-[0.12em] text-muted">SCORE BREAKDOWN</div>
        <p className="mt-8 text-13 text-ink-2">Not enough case history yet for a score breakdown.</p>
      </div>
    );
  }

  const average = (key: (typeof SCORE_COMPONENTS)[number]['key']) =>
    history.reduce((sum, h) => sum + Number(h[key]), 0) / history.length;

  return (
    <div className="px-20 py-16 border-b border-rule">
      <div className="font-mono text-9.5 tracking-[0.12em] text-muted">
        SCORE BREAKDOWN · LAST {history.length} CASE{history.length === 1 ? '' : 'S'}
      </div>

      <div className="mt-10 flex flex-col gap-8 max-w-[520px]">
        {SCORE_COMPONENTS.map(({ key, label, weight }) => {
          const value = average(key);
          return (
            <div key={key} className="flex items-center gap-12">
              <span className="flex-[0_0_130px] text-13">
                {label} <span className="font-mono text-10 text-muted">{weight}%</span>
              </span>
              <div className="flex-1 h-8 bg-band">
                <div className="h-full bg-ink" style={{ width: `${Math.min(100, Math.max(0, value))}%` }} />
              </div>
              <span className="flex-[0_0_36px] text-right font-mono text-11.5">{value.toFixed(0)}</span>
            </div>
          );
        })}
      </div>

      <div className="mt-18 font-mono text-9.5 tracking-[0.12em] text-muted">RECENT CASE OUTCOMES</div>
      <div className="mt-6 max-w-[520px]">
        {history.map((h) => (
          <div key={h.id} className="flex items-center gap-12 py-6 border-t border-hairline first:border-t-0">
            <span className="flex-[0_0_130px] font-mono text-11.5 truncate">{h.case?.case_number ?? 'Case removed'}</span>
            <span className="flex-1 font-mono text-10.5 text-muted">
              {new Date(h.calculated_at).toLocaleDateString(undefined, { day: '2-digit', month: 'short', year: 'numeric' })}
            </span>
            <span className={`flex-[0_0_36px] text-right font-mono text-12.5 ${scoreTone(Number(h.score))}`}>
              {Number(h.score).toFixed(0)}
            </span>
          </div>
        ))}
      </div>
    </div>
  );
}
