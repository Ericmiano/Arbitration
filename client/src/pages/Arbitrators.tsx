import { FormEvent, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { createArbitrator, listArbitrators } from '../api/arbitrators';
import { ErrorState } from '../components/ErrorState';
import { SkeletonRows } from '../components/Skeleton';
import { downloadCsv } from '../lib/csv';
import { useAsyncList } from '../lib/useAsyncList';
import { Arbitrator } from '../types';
import { usePageTitle } from '../lib/usePageTitle';

export function Arbitrators() {
  usePageTitle('Arbitrators');
  const { status, data: arbitrators, reload } = useAsyncList<Arbitrator>(() => listArbitrators());
  const [showForm, setShowForm] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [created, setCreated] = useState<{ email: string; password: string } | null>(null);
  const [query, setQuery] = useState('');

  const filtered = useMemo(() => {
    const q = query.trim().toLowerCase();
    if (!q) return arbitrators;
    return arbitrators.filter((a) =>
      [a.full_name, a.aak_membership_no, a.current_organization, ...a.specializations.map((s) => s.specialization)]
        .filter(Boolean)
        .some((field) => String(field).toLowerCase().includes(q)),
    );
  }, [arbitrators, query]);

  function handleExport() {
    downloadCsv(
      `aak-arbitrators-${new Date().toISOString().slice(0, 10)}.csv`,
      [
        { header: 'Full name', value: (a: Arbitrator) => a.full_name },
        { header: 'AAK membership no.', value: (a: Arbitrator) => a.aak_membership_no ?? '' },
        { header: 'Status', value: (a: Arbitrator) => a.status },
        { header: 'Score', value: (a: Arbitrator) => a.score },
        { header: 'Cases closed', value: (a: Arbitrator) => a.cases_closed_count },
        { header: 'Years of practice', value: (a: Arbitrator) => a.years_of_practice ?? '' },
        { header: 'Current position', value: (a: Arbitrator) => a.current_position ?? '' },
        { header: 'Current organization', value: (a: Arbitrator) => a.current_organization ?? '' },
        { header: 'Specializations', value: (a: Arbitrator) => a.specializations.map((s) => s.specialization).join('; ') },
      ],
      filtered,
    );
  }

  async function handleCreate(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setError(null);
    const form = new FormData(event.currentTarget);
    const listField = (name: string) =>
      String(form.get(name) || '')
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);

    try {
      const email = String(form.get('email'));
      const { temporaryPassword } = await createArbitrator({
        email,
        fullName: String(form.get('fullName')),
        aakMembershipNo: String(form.get('aakMembershipNo') || '') || undefined,
        currentPosition: String(form.get('currentPosition') || '') || undefined,
        currentOrganization: String(form.get('currentOrganization') || '') || undefined,
        aakChapter: String(form.get('aakChapter') || '') || undefined,
        yearsOfPractice: form.get('yearsOfPractice') ? Number(form.get('yearsOfPractice')) : undefined,
        phone: String(form.get('phone') || '') || undefined,
        bio: String(form.get('bio') || '') || undefined,
        specializations: listField('specializations'),
        qualifications: listField('qualifications'),
      });
      setCreated({ email, password: temporaryPassword });
      setShowForm(false);
      reload();
    } catch (err) {
      const message = (err as { response?: { data?: { error?: unknown } } }).response?.data?.error;
      setError(typeof message === 'string' ? message : 'Failed to create arbitrator');
    }
  }

  return (
    <div className="bg-sheet border border-hairline rounded-lg shadow-[0_1px_3px_rgba(23,21,14,0.06),0_1px_2px_rgba(23,21,14,0.04)] overflow-hidden">
      <div className="px-24 pt-22 pb-18 border-b border-ink flex flex-wrap gap-x-26 gap-y-18 items-end">
        <div className="flex-1 min-w-[240px]">
          <h1 className="m-0 text-27 font-semibold tracking-[-0.025em] leading-[1.1]">Arbitrators</h1>
          <div className="mt-8 font-mono text-10.5 tracking-[0.1em] text-muted">
            {status === 'loading' ? 'LOADING...' : status === 'error' ? 'FAILED TO LOAD' : `${arbitrators.length} ON THE REGISTER`}
          </div>
        </div>
        <input
          value={query}
          onChange={(e) => setQuery(e.target.value)}
          placeholder="Search name, membership no., specialization"
          className="w-[240px] border-0 border-b border-rule bg-transparent py-4 text-13 outline-none"
        />
        <button type="button" onClick={handleExport} className="min-h-[31px] px-12 border border-ink bg-transparent text-12.5 cursor-pointer hover:bg-band">
          Export CSV
        </button>
        <button
          type="button"
          onClick={() => setShowForm((v) => !v)}
          className="min-h-[31px] px-14 py-6 bg-red border-0 text-white text-12.5 font-medium cursor-pointer whitespace-nowrap hover:bg-red-hover"
        >
          {showForm ? 'Cancel' : 'Onboard arbitrator'}
        </button>
      </div>

      {created && (
        <div className="px-24 py-12 bg-band border-b border-rule text-13">
          Created <strong>{created.email}</strong> - temporary password:{' '}
          <code className="font-mono">{created.password}</code>. Share this out of band; there is no forced
          change-on-first-login flow yet.
        </div>
      )}

      {showForm && (
        <form onSubmit={handleCreate} className="px-24 py-20 border-b border-rule bg-band-alt max-w-[560px]">
          <div className="grid grid-cols-2 gap-14">
            <Field label="Email"><input name="email" type="email" required className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="Full name"><input name="fullName" required className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="AAK membership no."><input name="aakMembershipNo" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="Years of practice"><input name="yearsOfPractice" type="number" min="0" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="Current position"><input name="currentPosition" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="Current organization"><input name="currentOrganization" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="AAK chapter"><input name="aakChapter" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
            <Field label="Phone"><input name="phone" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" /></Field>
          </div>
          <div className="mt-14">
            <Field label="Areas of expertise (comma separated)">
              <input name="specializations" placeholder="Arbitration, Adjudication, Construction" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
            </Field>
          </div>
          <div className="mt-14">
            <Field label="Academic qualifications (comma separated)">
              <input name="qualifications" placeholder="Bachelor of Laws (LLB), University of Nairobi" className="w-full border-0 border-b border-rule bg-transparent py-4 text-13 outline-none" />
            </Field>
          </div>
          <div className="mt-14">
            <Field label="Professional profile">
              <textarea name="bio" rows={3} className="w-full border border-rule bg-sheet p-8 text-13 outline-none" />
            </Field>
          </div>
          {error && <p role="alert" className="mt-10 text-13 text-red">{error}</p>}
          <button
            type="submit"
            className="mt-14 min-h-[31px] px-14 py-6 bg-red border-0 text-white text-12.5 font-medium cursor-pointer"
          >
            Create
          </button>
        </form>
      )}

      {status === 'loading' ? (
        <SkeletonRows />
      ) : status === 'error' ? (
        <ErrorState onRetry={reload} />
      ) : filtered.length === 0 ? (
        <p className="px-24 py-20 text-13">
          {query ? 'No arbitrators match this search.' : 'No arbitrators on the register yet.'}
        </p>
      ) : (
        filtered.map((a) => {
          const secondary = [
            [a.current_position, a.current_organization].filter(Boolean).join(', '),
            `Score ${a.score} · ${a.cases_closed_count} closed`,
            a.specializations.map((s) => s.specialization).join(' · '),
          ].filter(Boolean);
          return (
            <Link
              key={a.id}
              to={`/arbitrators/${a.id}`}
              className="no-underline text-ink cursor-pointer border-b border-hairline px-24 py-13 hover:bg-row-hover hover:text-ink flex flex-col gap-4"
            >
              <div className="flex items-baseline gap-10 flex-wrap">
                <span className={`inline-block w-7 h-7 shrink-0 ${a.status === 'active' ? 'bg-green' : 'bg-muted-2'}`} />
                <span className="text-15 font-semibold tracking-[-0.01em]">{a.full_name}</span>
                {a.aak_membership_no && (
                  <span className="font-mono text-10.5 text-muted">AAK {a.aak_membership_no}</span>
                )}
                {a.years_of_practice ? (
                  <span className="font-mono text-10.5 text-muted">{a.years_of_practice} yrs</span>
                ) : null}
              </div>
              <div className="text-12.5 text-muted-2">{secondary.join(' · ')}</div>
            </Link>
          );
        })
      )}
    </div>
  );
}

function Field({ label, children }: { label: string; children: React.ReactNode }) {
  return (
    <label className="flex flex-col gap-4">
      <span className="font-mono text-9.5 tracking-[0.11em] text-muted uppercase">{label}</span>
      {children}
    </label>
  );
}
