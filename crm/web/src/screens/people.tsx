// People (DESIGN.md §4.7, CONTRACT §9.1–§9.2): search on any 4+ digits / names / family / postcode,
// the fixed Lists, filters, server-side paging. Stopped rows: greyed, red border, STOP pill, number hidden.
import { useEffect, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import type { ListCount } from '../api/types';
import { Btn, Empty, Icon, LoadError, Skeleton } from '../ui/kit';
import { usePoll, useDesktop } from '../lib/hooks';
import { go, href } from '../lib/router';
import { addStore, can, isOwner, peopleQ, searchStore } from '../lib/state';
import { useStore } from '../lib/store';
import { LIST_LABELS, SOURCE, STAGE } from '../lib/labels';
import { LeadCells, PersonCardRow } from './common';

const FILTERS: Array<{ key: string; label: string; options: Array<[string, string]> }> = [
  { key: 'stage', label: 'Stage', options: Object.entries(STAGE).filter(([k]) => k !== 'booked') },
  { key: 'missing', label: 'Missing', options: [['dob', 'Date of birth'], ['address', 'Address'], ['family', 'Family names']] },
  { key: 'source', label: 'Source', options: Object.entries(SOURCE) },
  { key: 'who', label: 'Who', options: [['me', 'Mine'], ['unassigned', 'Unassigned']] },
  { key: 'signed_up', label: 'Signed up', options: [['today', 'Today'], ['7d', 'Last 7 days'], ['30d', 'Last 30 days']] },
  { key: 'allowed', label: 'Contact allowed', options: [['call', 'Call'], ['whatsapp', 'WhatsApp'], ['email', 'Email']] },
];

export function People({ query }: { query: URLSearchParams }) {
  const desktop = useDesktop();
  const params: Record<string, string> = {};
  for (const k of ['list', 'stage', 'missing', 'source', 'who', 'signed_up', 'allowed', 'sort', 'page']) {
    const v = query.get(k);
    if (v) params[k] = v;
  }
  const sq = useStore(peopleQ);
  const key = JSON.stringify(params) + sq;
  const [q, setQ] = useState(sq);
  useEffect(() => setQ(sq), [sq]);
  const lists = usePoll(() => api.lists(), [], 60000);
  const page = usePoll(() => api.people({ ...params, q: sq || undefined, per_page: 100 }), [key], 30000);
  const setParam = (k: string, v: string | null) => {
    const n = new URLSearchParams(query);
    if (v) n.set(k, v); else n.delete(k);
    if (k !== 'page') n.delete('page');
    go(`/people${n.toString() ? `?${n}` : ''}`, true);
  };
  // An old address with ?q= (before B4): the text moves to memory and leaves the address.
  const old = query.get('q');
  useEffect(() => { if (old) { peopleQ.set(old); setParam('q', null); } }, [old]);
  useEffect(() => {
    const h = setTimeout(() => { if (sq !== q.trim()) { peopleQ.set(q.trim()); if (params.page) setParam('page', null); } }, 350);
    return () => clearTimeout(h);
  }, [q]);
  const owner = isOwner();
  const visibleLists: ListCount[] = (lists.data?.lists || []).filter((l) => owner || !l.owner_only);
  const current = params.list || '';
  const listLink = (k: string) => href(k ? `/people?list=${k}` : '/people');
  const d = page.data;
  const header = query.get('header') || d?.header;
  return (
    <div class="stack">
      <div class="between row-wrap">
        <h1 class="page-title">{current ? LIST_LABELS[current] || 'People' : 'People'}</h1>
        <div class="row-wrap">
          {!desktop && can('outcomes.log') ? <Btn kind="secondary" size="sm" icon="phone-incoming" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}>They rang us</Btn> : null}
          {can('leads.write') ? <Btn kind="secondary" size="sm" icon="plus" onClick={() => addStore.set({ open: true })}>Add someone</Btn> : null}
        </div>
      </div>
      <div class="search" role="search">
        <Icon name="search" class="s-icon" />
        <label for="people-q" class="vh">Search people</label>
        <input id="people-q" class="input" type="search" autocomplete="off" placeholder={desktop ? 'Search name, any part of the number, postcode, email, family name' : 'Name, number, postcode, email'}
          value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)} />
      </div>
      <label class="list-pick">
        <span class="vh">List</span>
        <select class="select" value={current} onChange={(e) => { const k = (e.target as HTMLSelectElement).value; go(k ? `/people?list=${k}` : '/people'); }}>
          <option value="">Everyone</option>
          {visibleLists.map((l) => <option key={l.key} value={l.key}>{l.label} ({l.count})</option>)}
        </select>
      </label>
      <nav class="list-chips" aria-label="Lists">
        <a href={listLink('')} aria-current={!current ? 'true' : undefined}>Everyone</a>
        {visibleLists.map((l) => <a key={l.key} href={listLink(l.key)} aria-current={current === l.key ? 'true' : undefined}>{l.label} <span class="tnum">{l.count}</span></a>)}
      </nav>
      <div class="people-layout">
        <nav class="lists-rail card pad" aria-label="Lists">
          <h2 class="eyebrow">Lists</h2>
          <a href={listLink('')} aria-current={!current ? 'true' : undefined}><span>Everyone</span><span class="tnum">{d && !current ? d.total : ''}</span></a>
          {visibleLists.map((l) => <a key={l.key} href={listLink(l.key)} aria-current={current === l.key ? 'true' : undefined}><span>{l.label}</span><span class="tnum">{l.count}</span></a>)}
        </nav>
        <div class="stack">
          <div class="row-wrap filter-row" role="group" aria-label="Filters">
            {FILTERS.filter((f) => desktop || ['stage', 'missing'].includes(f.key)).map((f) => (
              <label key={f.key} class="row">
                <span class="vh">{f.label}</span>
                <select class="select" value={params[f.key] || ''} aria-label={f.label} onChange={(e) => setParam(f.key, (e.target as HTMLSelectElement).value || null)}>
                  <option value="">{f.label}: any</option>
                  {f.options.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
                </select>
              </label>
            ))}
          </div>
          {header ? <p class="small">{header}</p> : null}
          {page.error && !d ? <LoadError error={page.error} retry={page.reload} /> : !d ? <Skeleton kind={desktop ? 'table' : 'list'} /> : !d.rows.length ? (
            sq ? (
              <Empty title="No one matches" text={`No one matches '${sq}'. Try the last 6 digits of their number, or their postcode.`}
                action={can('leads.write') ? <Btn kind="secondary" icon="plus" onClick={() => addStore.set({ open: true, phone: /\d{4,}/.test(sq) ? sq : undefined, name: /\d/.test(sq) ? undefined : sq })}>
                  {/\d{4,}/.test(sq) ? `Add someone with ${sq}` : 'Add someone'}</Btn> : undefined} />
            ) : <Empty title="Nobody here" text="This list is empty right now." />
          ) : desktop ? (
            <div class="table-wrap">
              <table class="dt">
                <thead><tr><th>Name</th><th>Age</th><th>Mobile</th><th>Stage</th><th>Still needs</th><th>Dentally</th><th>Next</th><th>Who</th></tr></thead>
                <tbody>
                  {d.rows.map((r) => (
                    <tr key={r.id} class={`clickable${r.stop.all || r.stop.call ? ' stopped' : ''}`} onClick={(e) => { if ((e.target as HTMLElement).tagName !== 'A') go(`/p/${r.id}`); }}>
                      <LeadCells r={r} />
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ) : (
            <div class="rows">{d.rows.map((r) => <PersonCardRow key={r.id} r={r} />)}</div>
          )}
          {d && d.total > d.per_page ? (
            <div class="between">
              <Btn kind="secondary" size="sm" disabled={d.page <= 1} onClick={() => setParam('page', String(d.page - 1))}>Previous</Btn>
              <span class="meta tnum">Page {d.page} of {Math.ceil(d.total / d.per_page)} · {d.total} sign-ups</span>
              <Btn kind="secondary" size="sm" disabled={d.page * d.per_page >= d.total} onClick={() => setParam('page', String(d.page + 1))}>Next</Btn>
            </div>
          ) : d ? <p class="meta tnum">{d.total} sign-ups{d.people_total ? ` · ${d.people_total} people including family` : ''}{d.stopped_hidden ? ` · ${d.stopped_hidden} stopped (see Stopped)` : ''}</p> : null}
          {owner ? <p class="meta">There's no bulk messaging: texts cost money and every message is one person at a time.</p> : null}
        </div>
      </div>
    </div>
  );
}
