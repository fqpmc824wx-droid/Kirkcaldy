// People (approved redesign, design-mocks/07-people; CONTRACT §9.1–§9.2). One big search (any 4+ digits, names,
// family, postcode), filter chips (Category = the fixed Lists, Source, Signed up, Contact, Missing), Sort, a table with
// select boxes, and paging from the server. Stopped rows: greyed, "Stop", number hidden, no Call button.
// Bulk actions are honest about the rules: Add to calls sets "ring" one person at a time through the same endpoint
// as the person page (the server refuses anyone with Stop on); more than one at once is a bulk action, so it needs the
// owner-only `bulk` permission (never on a one-tap link). Text is one person at a time (texts cost money; the server
// still keeps 08:00–21:00 and 3 a person). There is no People export: none exists on the server.
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import type { LeadDetailLead, LeadRow, ListCount } from '../api/types';
import { Empty, Icon, Kbd, LoadError, toast } from '../ui/kit';
import { typing, useKeys, useMedia, usePoll } from '../lib/hooks';
import { go } from '../lib/router';
import { addStore, can, isOwner, peopleQ, searchStore } from '../lib/state';
import { useStore } from '../lib/store';
import { LIST_LABELS, SOURCE, noMatch } from '../lib/labels';
import { HoldPill, errMsg } from './common';
import { SendText } from './calls-forms';
import { FIND_KEYS, FilterChip, FindChips, SortSelect, findQuery, loadFind, saveFind, type Opt } from './find';

const PER_PAGE = 50;
const CHIPS: Array<{ key: string; label: string; options: Opt[] }> = [
  { key: 'allowed', label: 'Contact', options: [['call', 'OK to call'], ['whatsapp', 'OK to WhatsApp'], ['email', 'OK to email']] },
  { key: 'missing', label: 'Missing', options: [['dob', 'Date of birth'], ['address', 'Address'], ['family', 'Family names']] },
];
const OLD_SORT: Record<string, string> = { due: 'best', signed_up: 'newest', name: 'az' };
const fShort = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', timeZone: 'Europe/London' });
const stopped = (r: LeadRow) => r.stop.all || r.stop.call;

/** The record in short words (owner): "Missing: DOB, Family", "✓ Saved" (sent, not yet back) or "✓ Complete". */
function DentallyCell({ r }: { r: LeadRow }) {
  if (r.needs.length) {
    const t = new Set<string>(r.needs.map((n) => (n.need === 'address' ? 'Address' : n.need === 'family' || n.need === 'name_and_dob' ? 'Family' : 'DOB')));
    return <span class="ds-status missing">Missing: {['DOB', 'Address', 'Family'].filter((x) => t.has(x)).join(', ')}</span>;
  }
  // One rule on every screen (Calls, People, the person page): "Missing: …" only when something is missing.
  if (r.dentally.includes('error')) return <span class="ds-status missing">Missing: check details</span>;
  if (r.dentally.length && r.dentally.every((d) => d === 'in_dentally')) return <span class="ds-status complete">✓ Complete</span>;
  return <span class="ds-status saved">✓ Saved</span>;
}
function ContactCell({ r }: { r: LeadRow }) {
  if (stopped(r)) return <span class="ds-contact stop"><Icon name="ban" class="i" />Stop</span>;
  if (r.phone_status === 'wrong') return <span class="ds-contact later"><Icon name="phone-off" class="i" />Wrong number</span>;
  if (r.best_time) return <span class="ds-contact later"><Icon name="clock" class="i" />{r.best_time}</span>;
  return <span class="ds-contact"><Icon name="check" class="i" />OK to contact</span>;
}
/** The list filters plus the checked sort and filters (Find). */
const findParams = (p: Record<string, string>, owner: boolean) => {
  const out: Record<string, string> = {};
  for (const [k, v] of Object.entries(p)) if (!FIND_KEYS.includes(k)) out[k] = v;
  return { ...out, ...findQuery(p, owner) };
};
const src = (r: LeadRow) => [SOURCE[r.source] || r.source, r.ad_name].filter(Boolean).join(' · ');

export function People({ query }: { query: URLSearchParams }) {
  const phone = useMedia('(max-width: 899px)');
  const params: Record<string, string> = {};
  for (const k of ['list', 'stage', 'missing', 'who', 'allowed', 'page', ...FIND_KEYS]) {
    const v = query.get(k);
    if (v) params[k] = v;
  }
  const sort = OLD_SORT[params.sort] || params.sort || 'best';
  const owner = isOwner();
  const sq = useStore(peopleQ);
  const key = JSON.stringify(params) + sq;
  const [q, setQ] = useState(sq);
  const [sel, setSel] = useState<Map<string, LeadRow>>(new Map());
  const [cur, setCur] = useState(-1);
  const [busy, setBusy] = useState(false);
  const [texting, setTexting] = useState<LeadDetailLead | null>(null);
  const qRef = useRef<HTMLInputElement>(null);
  useEffect(() => setQ(sq), [sq]);
  const lists = usePoll(() => api.lists(), [], 60000);
  const page = usePoll(() => api.people({ ...findParams(params, owner), sort, q: sq || undefined, per_page: PER_PAGE }), [key], 30000);
  const setParam = (k: string, v: string | null) => {
    const n = new URLSearchParams(query);
    if (v) n.set(k, v); else n.delete(k);
    if (k !== 'page') n.delete('page');
    if (FIND_KEYS.includes(k)) saveFind('people', Object.fromEntries(FIND_KEYS.map((x) => [x, n.get(x) || ''])));
    go(`/people${n.toString() ? `?${n}` : ''}`, true);
  };
  const clearAll = () => { peopleQ.set(''); setQ(''); saveFind('people', {}); go('/people', true); };
  // The last sort and filters used here come back when People opens with none in the address.
  useEffect(() => {
    if (FIND_KEYS.some((k) => query.get(k))) return;
    const saved = loadFind('people');
    if (!Object.keys(saved).length) return;
    const n = new URLSearchParams(query);
    for (const [k, v] of Object.entries(saved)) if (k !== 'has_stop' || owner) n.set(k, v);
    go(`/people?${n}`, true);
  }, []);
  // An old address with ?q= (before B4): the text moves to memory and leaves the address.
  const old = query.get('q');
  useEffect(() => { if (old) { peopleQ.set(old); setParam('q', null); } }, [old]);
  useEffect(() => {
    const h = setTimeout(() => { if (sq !== q.trim()) { peopleQ.set(q.trim()); if (params.page) setParam('page', null); } }, 350);
    return () => clearTimeout(h);
  }, [q]);
  useEffect(() => { setSel(new Map()); setCur(-1); }, [key]);
  // V1.2 B8: leaving People clears the search box (the next visit starts with everyone).
  useEffect(() => () => peopleQ.set(''), []);

  const visibleLists: ListCount[] = (lists.data?.lists || []).filter((l) => owner || !l.owner_only);
  const current = params.list || '';
  const d = page.data;
  const rows = d?.rows || [];
  const filtered = !!(current || sq || CHIPS.some((c) => params[c.key]) || FIND_KEYS.some((k) => k !== 'sort' && params[k]));
  const pages = d ? Math.max(1, Math.ceil(d.total / d.per_page)) : 1;

  const toggle = (r: LeadRow) => setSel((m) => { const n = new Map(m); if (n.has(r.id)) n.delete(r.id); else n.set(r.id, r); return n; });
  const allOn = rows.length > 0 && rows.every((r) => sel.has(r.id));
  const toggleAll = () => setSel(allOn ? new Map() : new Map(rows.map((r) => [r.id, r])));
  const open = (r: LeadRow) => go(`/p/${r.id}`);

  // Keyboard (mock footer): / search, J/K move, X select, Enter open.
  useKeys((e) => {
    if (document.querySelector('.layer') || e.ctrlKey || e.metaKey || e.altKey) return;
    if (e.key === '/' && !typing(e)) { e.preventDefault(); qRef.current?.focus(); return; }
    if (typing(e) || !rows.length) return;
    const k = e.key.toLowerCase();
    if (k === 'j' || k === 'k') { e.preventDefault(); setCur((c) => Math.max(0, Math.min(rows.length - 1, c + (k === 'j' ? 1 : -1)))); }
    else if (k === 'x' && cur >= 0) { e.preventDefault(); toggle(rows[cur]); }
    else if (e.key === 'Enter' && cur >= 0 && (e.target as HTMLElement).tagName !== 'BUTTON') { e.preventDefault(); open(rows[cur]); }
  }, !phone);
  useEffect(() => { if (cur >= 0) document.getElementById(`pr-${cur}`)?.scrollIntoView({ block: 'nearest' }); }, [cur]);

  const picked = [...sel.values()];
  const addToCalls = async () => {
    if (picked.length > 1 && !can('bulk')) return;
    setBusy(true);
    let ok = 0; const no: string[] = [];
    for (const r of picked) {
      if (stopped(r)) { no.push(r.first_name); continue; }
      if (r.hold) { no.push(`${r.first_name} (on hold)`); continue; } // V1.2 B9: take the hold off on their page first
      try { await api.setNextStep(r.id, { version: r.version, type: 'ring' }); ok++; } catch (e) { no.push(`${r.first_name} (${errMsg(e)})`); }
    }
    setBusy(false);
    toast(`${ok} added to Calls${no.length ? ` · not added: ${no.join(', ')}` : ''}`);
    setSel(new Map());
    void page.reload();
  };
  const textOne = async () => {
    if (picked.length !== 1) return;
    try { const l = (await api.lead(picked[0].id)).lead; if (l.texts) setTexting(l); else toast('No text panel for this person.'); } catch (e) { toast(errMsg(e)); }
  };
  // Adding many people to Calls at once is a bulk action: owner only (CONTRACT §9, `bulk`); one at a time is the
  // same as Set next step on the person page.
  const addBlocked = picked.length > 1 && !can('bulk') ? 'One at a time: adding several at once is for Hamza.' : null;
  const textBlocked = picked.length !== 1 ? 'One person at a time: texts cost money.' : stopped(picked[0]) ? 'They said stop.' : null;

  const from = d ? (d.page - 1) * d.per_page + 1 : 0;
  const to = d ? Math.min(d.total, d.page * d.per_page) : 0;
  const pageNums = useMemo(() => {
    const p = d?.page || 1;
    const set = new Set([1, 2, 3, p - 1, p, p + 1, pages].filter((n) => n >= 1 && n <= pages));
    return [...set].sort((a, b) => a - b);
  }, [d?.page, pages]);

  return (
    <div class="ds-people">
      <header class="ds-page-head">
        <h1>{current ? LIST_LABELS[current] || 'People' : 'People'}</h1>
        {d ? <span class="sub">{d.people_total || d.total} {(d.people_total || d.total) === 1 ? 'person' : 'people'} on the list</span> : null}
        <div class="end">
          <a class="ds-btn ghost sm ds-desk-only" href="#/board"><Icon name="columns-3" class="i sm" />Board</a>
          {/* V1.2 C1: on a computer these two are in the top bar (every page); a phone keeps them here. */}
          {can('outcomes.log') ? <button type="button" class="ds-btn ghost sm ds-ph-only" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}><Icon name="phone-incoming" class="i sm" />They rang us</button> : null}
          {can('leads.write') ? <button type="button" class="ds-btn primary ds-ph-only" onClick={() => addStore.set({ open: true })}><Icon name="plus" class="i" />Add someone</button> : null}
        </div>
      </header>
      <div class="ds-people-wrap">
        <div class="ds-field ds-find" role="search">
          <label class="ds-label" for="people-q">Search</label>
          <div class="ds-control">
            <span class="lead"><Icon name="search" class="i" /></span>
            <input ref={qRef} id="people-q" class="ds-input xl" type="search" autocomplete="off" spellcheck={false} placeholder="Name, number or postcode"
              value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)} />
            <span class="trail"><Kbd k="/" /></span>
          </div>
          <span class="ds-help">Part of a number or postcode works, e.g. 900123 or KY1</span>
        </div>

        <div class="ds-filters" role="group" aria-label="Filters">
          <FilterChip label="Category" any="Everyone" value={current} options={visibleLists.map((l) => [l.key, `${l.label} (${l.count})`] as Opt)} onChange={(v) => setParam('list', v)} />
          <FindChips f={params} set={setParam} owner={owner} />
          {CHIPS.map((c) => <FilterChip key={c.key} label={c.label} value={params[c.key] || ''} options={c.options} onChange={(v) => setParam(c.key, v)} />)}
          {filtered ? <><span class="sep" aria-hidden="true" /><button type="button" class="ds-btn ghost sm" onClick={clearAll}>Clear all</button></> : null}
          <div class="end"><SortSelect id="people-sort" value={sort} onChange={(v) => setParam('sort', v)} /></div>
        </div>

        {filtered && d ? (
          <div class="ds-note ds-filtered" role="status">
            <Icon name="list" class="i" /><span>Filtered: <b class="tnum">{d.total}</b>{d.everyone !== undefined ? <> of <span class="tnum">{d.everyone}</span></> : null}{sq ? <> · "{sq}"</> : null}</span>
            <button type="button" class="ds-btn ghost sm ds-ml-auto" onClick={clearAll}>Clear</button>
          </div>
        ) : null}
        <div class="ds-card ds-plist">
          {picked.length ? (
            <div class="ds-bulk" role="region" aria-label="Selected">
              <b>{picked.length} selected</b><span class="who">· {picked.slice(0, 3).map((r) => r.name).join(', ')}{picked.length > 3 ? ` and ${picked.length - 3} more` : ''}</span>
              <div class="end">
                {can('leads.write') ? <button type="button" class="ds-btn sm secondary" disabled={busy || !!addBlocked} title={addBlocked || undefined} onClick={addToCalls}><Icon name="phone" class="i sm" />Add to calls</button> : null}
                {can('texts.send') && isOwner() ? <button type="button" class="ds-btn sm secondary" disabled={!!textBlocked} title={textBlocked || undefined} onClick={textOne}><Icon name="message-square-text" class="i sm" />Text</button> : null}
                <button type="button" class="ds-btn sm ghost" onClick={() => setSel(new Map())}>Clear</button>
              </div>
            </div>
          ) : null}
          {page.error && !d ? <div class="ds-pad"><LoadError error={page.error} retry={page.reload} /></div> : !d ? <p class="ds-meta ds-pad">Loading…</p> : !rows.length ? (
            sq ? (
              <Empty title="No one matches" text={noMatch(sq)}
                action={can('leads.write') ? <button type="button" class="ds-btn secondary" onClick={() => addStore.set({ open: true, phone: /\d{4,}/.test(sq) ? sq : undefined, name: /\d/.test(sq) ? undefined : sq })}>
                  <Icon name="plus" class="i" />{/\d{4,}/.test(sq) ? `Add someone with ${sq}` : 'Add someone'}</button> : undefined} />
            ) : <Empty title="Nobody here" text="This list is empty right now." />
          ) : phone ? (
            <ul class="ds-pcards">
              {rows.map((r) => (
                <li key={r.id} class={stopped(r) ? 'stopped' : undefined}>
                  <a href={`#/p/${r.id}`}>
                    <span class="ds-avatar" aria-hidden="true">{r.initials.replace(/\./g, "")}</span>
                    <span class="t"><b>{r.name}</b><span>{[r.age, r.postcode].filter((x) => x !== null && x !== '').join(' · ') || src(r)}</span>
                      <span class="tags"><HoldPill on={r.hold} /><DentallyCell r={r} /><ContactCell r={r} /></span></span>
                    <Icon name="chevron-right" class="i go" />
                  </a>
                </li>
              ))}
            </ul>
          ) : (
            <table class="ds-table ds-people-table">
              <thead><tr>
                <th class="cb"><label class={`ds-check${allOn ? ' on' : ''}`}><input type="checkbox" class="vh" checked={allOn} onChange={toggleAll} /><span class="box" /><span class="vh">Select everyone on this page</span></label></th>
                <th>Name</th><th>Phone</th><th>Source</th>
                <th><button type="button" class="s" onClick={() => setParam('sort', sort === 'oldest' ? 'newest' : 'oldest')}>Signed up{sort === 'newest' || sort === 'oldest' ? `, ${sort} first` : ''}{sort === 'newest' || sort === 'oldest' ? <Icon name="chevron-down" class={`i${sort === 'newest' ? '' : ' up'}`} /> : null}</button></th>
                <th>Still needed</th><th>Contact</th><th>Family</th><th><span class="vh">Actions</span></th>
              </tr></thead>
              <tbody>
                {rows.map((r, i) => {
                  const on = sel.has(r.id);
                  const stop = stopped(r);
                  return (
                    <tr key={r.id} id={`pr-${i}`} class={`${on ? 'sel' : ''}${i === cur ? ' cur' : ''}${stop ? ' stopped' : ''}`}
                      onClick={(e) => { const t = e.target as HTMLElement; if (!t.closest('button, a, label, input')) open(r); }}>
                      <td class="cb"><label class={`ds-check${on ? ' on' : ''}`}><input type="checkbox" class="vh" checked={on} onChange={() => toggle(r)} /><span class="box" /><span class="vh">Select {r.name}</span></label></td>
                      <td><div class="who"><span class="ds-avatar" aria-hidden="true">{r.initials.replace(/\./g, "")}</span><div><a href={`#/p/${r.id}`}><b>{r.name}</b></a>{r.hold ? <> <HoldPill on /></> : null}<span>{[r.age, r.postcode].filter((x) => x !== null && x !== '').join(' · ')}</span></div></div></td>
                      <td class="phone">{stop ? '–' : r.phone || '–'}</td>
                      <td><span class="src"><span class={`d ${r.source}`} aria-hidden="true" />{src(r)}</span></td>
                      <td class="ds-num">{fShort.format(new Date(r.signed_up_at))}</td>
                      <td><DentallyCell r={r} /></td>
                      <td><ContactCell r={r} /></td>
                      <td>{r.household_size > 0 ? <span class="fam"><Icon name="users" class="i" />{r.household_size}</span> : <span class="fam none">–</span>}</td>
                      <td><div class="row-act">
                        {stop || !r.phone || r.hold ? <button type="button" class="ds-btn sm icon secondary" disabled aria-label={stop ? `${r.name} said stop, no calls` : r.hold ? `${r.name} is on hold, don't call` : `No number for ${r.name}`}><Icon name="phone" class="i" /></button>
                          : <button type="button" class="ds-btn sm icon secondary" aria-label={`Call ${r.name}`} onClick={() => go(`/calls?p=${r.id}`)}><Icon name="phone" class="i" /></button>}
                        <Icon name="chevron-right" class="i go" />
                      </div></td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          )}
          {d && rows.length ? (
            <div class="ds-table-foot">
              <span class="tnum">Showing <b>{from}–{to}</b> of <b>{d.total}</b>{d.header && !d.header.startsWith(String(d.total)) ? ` · ${d.header}` : d.people_total ? ` · ${d.people_total} people including family` : ''}{d.stopped_hidden ? ` · ${d.stopped_hidden} stopped (see Stopped)` : ''}</span>
              {phone ? null : <span class="hints"><span><Kbd k="J" /><Kbd k="K" /> move</span><span><Kbd k="X" /> select</span><span><Kbd k="↵" /> or click a row to open</span></span>}
              {pages > 1 ? (
                <nav class="pager" aria-label="Pages">
                  <button type="button" class="ds-btn sm icon secondary" disabled={d.page <= 1} aria-label="Previous page" onClick={() => setParam('page', String(d.page - 1))}><Icon name="chevron-left" class="i" /></button>
                  {pageNums.map((n, i) => (
                    <span key={n} class="ds-row">
                      {i && n - pageNums[i - 1] > 1 ? <span class="gap">…</span> : null}
                      <button type="button" class={`pg${n === d.page ? ' on' : ''}`} aria-current={n === d.page ? 'page' : undefined} onClick={() => setParam('page', String(n))}>{n}</button>
                    </span>
                  ))}
                  <button type="button" class="ds-btn sm icon secondary" disabled={d.page >= pages} aria-label="Next page" onClick={() => setParam('page', String(d.page + 1))}><Icon name="chevron-right" class="i" /></button>
                </nav>
              ) : null}
            </div>
          ) : null}
        </div>
      </div>
      {texting ? <SendText lead={texting} onClose={() => setTexting(null)} onSent={() => { setTexting(null); setSel(new Map()); void page.reload(); }} /> : null}
    </div>
  );
}
