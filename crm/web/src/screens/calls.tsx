// Calls (approved redesign, design-mocks/01-calls). Tabs by what the person still needs (All · Missing date of
// birth · Address to fix · Family, never by day), the queue on the left, the person in the middle (contact, Call /
// WhatsApp / Text, OK-to-call, the staff-only line, Needs chips, Sign-up facts, Family), the step-by-step script and
// History on the right, and the outcome bar along the bottom with keys (C D N B X M, U undo) and "1 of 36". After an
// outcome a ~2 s "Next: <first name>" step, then the next person opens by themselves (V1.2 A2). Call dials (tel:) with
// "Copy for CallSwitch" beside it, and an on-call timer runs until an outcome logs the real call length (V1.2 A10).
// Claim, lock heartbeat and outcomes are the ring-next/desk logic unchanged; Stop and the server's rules lock the buttons.
import type { ComponentChildren } from 'preact';
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { Activity, CallCategory, DetailsSave, LeadDetail, LeadDetailLead, LeadRow, Outcome, Person, QuestionKey, QueueCard, Script, Source, TeamDay } from '../api/types';
import type { ContactChange } from './calls-forms';
import { Banner, Btn, Empty, Icon, Pick, Sheet, copyText, runUndo, toast } from '../ui/kit';
import { typing, useKeys, useMedia, usePoll } from '../lib/hooks';
import { can, isOwner, searchStore } from '../lib/state';
import { go, useRoute } from '../lib/router';
import { SOURCE, plainWords, relWord } from '../lib/labels';
import { fullDate } from '../lib/time';
import { PromptSheet, WhatsAppFlow, errMsg, isConflict, textRule } from './common';
import { AddFamily, AskHamza, CallBack, EraseConfirm, MoreMenu, NotInterested, PrefersMessages, SendText, StopConfirm, TakeDetails, WrongConfirm } from './calls-forms';
import { SearchBox } from '../shell/shell';
import { ToldUs, card } from './toldus';
import { DentallyId, FormAnswers, OpenQuestions } from './patientfile';
import { FindChips, SortSelect, findOn, findQuery, loadFind, saveFind, type Find } from './find';

const PRACTICE = '__practice';
const TABS: Array<[CallCategory, string]> = [['all', 'All'], ['dob', 'Missing date of birth'], ['address', 'Address to fix'], ['family', 'Family names'],
  ['anyone_else', 'Anyone else in the family?'], ['never_asked', 'Never asked about family']];
const catOf = (s?: string): CallCategory => (TABS.find(([k]) => k === s)?.[0] || 'all');
const fShort = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', timeZone: 'Europe/London' });
const short = (iso: string | null | undefined) => (iso ? fShort.format(new Date(iso)) : '');
const fill = (t: string) => t.replace(/\{[a-z0-9_]+\}/g, '…'); // every {key}, {line1} too
const ini = (s: string) => s.replace(/\./g, '');
/** "Facebook · Spring ad"; never "Website · Website" (V1.2 A7): an ad name that only repeats the source is dropped. */
const source = (r: { source: Source; ad_name: string | null }) => {
  const s = SOURCE[r.source] || r.source;
  return [s, r.ad_name && r.ad_name.trim().toLowerCase() !== s.toLowerCase() ? r.ad_name.trim() : null].filter(Boolean).join(' · ');
};
const fHm = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Europe/London' });
const NTH = ['', '2nd', '3rd', '4th', '5th'];
/** One line on each queue card: why this person is up now (V1.2 A8). */
export function whyNow(r: LeadRow): string {
  const n = r.next_step;
  if (n?.type === 'callback' && n.at) return `Call-back ${short(n.at) === short(new Date().toISOString()) ? '' : short(n.at) + ' '}${fHm.format(new Date(n.at))}`;
  if (r.tries.today > 0) return `${NTH[Math.min(r.tries.today, 4)] || `${r.tries.today + 1}th`} try today`;
  const miss = needTags(r);
  const what = miss.length ? `Missing ${miss.join(' + ')}` : r.tries.since_reached ? `Not reached · ${r.tries.since_reached} ${r.tries.since_reached === 1 ? 'try' : 'tries'}` : 'Not rung yet';
  return `${what} · signed up ${short(r.signed_up_at)}`;
}

/** Queue chips: what is missing, in short words. */
function needTags(r: LeadRow): string[] {
  const t = new Set<string>();
  for (const n of r.needs) t.add(n.need === 'address' ? 'Address' : n.need === 'family' || n.need === 'name_and_dob' ? 'Family' : 'DOB');
  return ['DOB', 'Address', 'Family'].filter((x) => t.has(x));
}

/** The record in short words (owner): "Missing: DOB, Address", "✓ Saved" (sent, not yet back) or "✓ Complete". */
const PNEED: Record<string, string> = { dob: 'DOB', address: 'Address', name: 'Name', name_and_dob: 'Name and DOB' };
export function DentallyWord({ p }: { p: Person | null }) {
  if (!p) return <span class="ds-status missing">Missing: details</span>;
  if (p.needs.length) return <span class="ds-status missing">Missing: {p.needs.map((n) => PNEED[n] || n).join(', ')}</span>;
  if (p.dentally.status === 'error') return <span class="ds-status missing">Missing: check details</span>;
  if (p.dentally.status === 'in_dentally') return <span class="ds-status complete">✓ Complete<DentallyId p={p} /></span>;
  return <span class="ds-status saved">✓ Saved</span>;
}

// ------------------------------------------------------------ the page
export function Calls({ tab }: { tab?: string }) {
  const owner = isOwner();
  const phone = useMedia('(max-width: 899px)');
  const route = useRoute();
  const cat = catOf(tab);
  const [sel, setSel] = useState<{ id: string; card?: QueueCard } | null>(null);
  // Sort and filters (Dec 2026): sent to the server, so the list, the counts and "claim next" all follow them.
  const [find, setFindState] = useState<Find>(() => loadFind('calls'));
  const [filters, setFilters] = useState(false);
  const fq = findQuery(find, owner);
  const setFind = (k: string, v: string | null) => setFindState((f) => { const n = { ...f, [k]: v || '' }; saveFind('calls', n); return n; });
  const [empty, setEmpty] = useState<string | null>(null);
  const [team, setTeam] = useState(false);
  const auto = useRef<string | null>(null);
  // V1.2 A2: after an outcome, a short "Next: <first name>" step (about 2 s, Undo still on the toast) before the
  // next card loads, so a double tap can never log an outcome on the next real person.
  const [between, setBetween] = useState<{ name: string; id: string | null } | null>(null);
  const betweenT = useRef<ReturnType<typeof setTimeout> | null>(null);
  const stopBetween = () => { if (betweenT.current) clearTimeout(betweenT.current); betweenT.current = null; setBetween(null); };
  useEffect(() => () => { if (betweenT.current) clearTimeout(betweenT.current); }, []);

  // ?p= (Add person, Call on the person page, old links) opens that person; ?team=1 opens Calls by caller (owner).
  const openId = route.query.get('p') || route.query.get('lead');
  const teamAsk = route.query.get('team') === '1';
  useEffect(() => {
    if (!openId && !teamAsk) return;
    if (openId) { auto.current = cat + fkey; setSel({ id: openId }); }
    if (teamAsk && owner) setTeam(true);
    go(cat === 'all' ? '/calls' : `/calls/${cat}`, true);
  }, [openId, teamAsk]);
  useKeys((e) => {
    if ((e.key === 'u' || e.key === 'U') && !typing(e) && !e.ctrlKey && !e.metaKey && !e.altKey && !document.querySelector('.layer') && runUndo()) e.preventDefault();
  });

  const fkey = JSON.stringify(fq);
  const list = usePoll(() => api.queue(cat, fq), [cat, fkey], 30000);
  const rows = useMemo(() => (list.data?.rows || []).map((x) => x.lead), [list.data]);
  const counts = list.data?.categories;
  const total = list.data?.total ?? 0;

  /** The next person: the next free row in this tab, else the server's atomic "claim next" in this tab. */
  const claimNext = async () => {
    try {
      const r = await api.claim({ category: cat, ...fq });
      if (r.card) { setEmpty(null); setSel({ id: r.card.lead.id, card: r.card }); } else { setSel(null); setEmpty(r.empty_text || 'Nobody to ring in this list right now.'); }
    } catch (e) { setSel(null); setEmpty(errMsg(e)); }
  };
  // Open the first person by themselves on a computer (not on a phone, where the list comes first).
  useEffect(() => {
    if (phone || !list.data || auto.current === cat + fkey) return;
    auto.current = cat + fkey;
    setSel(null);
    void claimNext();
  }, [list.data, cat, phone]);

  const nextRow = (afterId?: string) => {
    const i = afterId ? rows.findIndex((r) => r.id === afterId) : -1;
    return rows.slice(i + 1).find((r) => r.id !== afterId && !(r.lock && !r.lock.mine)) || null;
  };
  const onLogged = (id: string) => {
    void list.reload();
    if (id === PRACTICE) { setSel(null); return; }
    const n = nextRow(id);
    const open = () => { betweenT.current = null; setBetween(null); if (n) setSel({ id: n.id }); else void claimNext(); };
    setSel(null);
    setBetween({ name: n ? (n.first_name || n.name) : '', id: n?.id ?? null });
    if (betweenT.current) clearTimeout(betweenT.current);
    betweenT.current = setTimeout(open, 2000);
  };
  const openBetween = () => {
    const b = between;
    stopBetween();
    if (b?.id) setSel({ id: b.id }); else void claimNext();
  };
  const pos = sel ? rows.findIndex((r) => r.id === sel.id) + 1 : 0;
  /** V1.2 A12: a card opened from outside this list (search, Call-backs, a link) is not "1 of N". */
  const outside = !!sel && pos === 0 && !!list.data;
  const next = sel ? nextRow(sel.id) : null;
  // Phone with someone open (design-mocks/09-phone): the card owns the screen, so the app header and the bottom
  // tabs step aside for the category picker on top and the outcome bar at the bottom.
  const card = phone && (!!sel || !!between);
  useEffect(() => {
    document.documentElement.classList.toggle('calls-card', card);
    return () => document.documentElement.classList.remove('calls-card');
  }, [card]);

  const queue = (
    <section class="ds-queue" aria-label="People to call">
      <div class="ds-queue-head">
        <span class="ds-eyebrow">{total} to call</span>
        <SortSelect id="calls-sort" value={find.sort || 'best'} onChange={(v) => setFind('sort', v)} />
        <button type="button" class={`ds-btn ${findOn(find) ? 'secondary' : 'ghost'} sm`} aria-expanded={filters} onClick={() => setFilters(!filters)}>
          <Icon name="list-checks" class="i sm" />Filter{findOn(find) ? ' · on' : ''}
        </button>
      </div>
      {filters ? <div class="ds-filters ds-qfilters" role="group" aria-label="Filters"><FindChips f={find} set={setFind} owner={owner} /></div> : null}
      <ul class="ds-qlist">
        {list.loading && !rows.length ? <li class="ds-meta ds-qnote">Loading…</li> : null}
        {list.error ? <li class="ds-qnote">{list.error.detail} <button type="button" class="linkish" onClick={() => list.reload()}>Try again</button></li> : null}
        {!list.loading && !list.error && !rows.length ? <li class="ds-meta ds-qnote">{list.data?.closed_reason ? 'Calls are closed right now.' : 'Nobody to ring in this list right now.'}</li> : null}
        {rows.map((r) => {
          const busy = r.lock && !r.lock.mine;
          return (
            <li key={r.id}>
              <button type="button" class={`ds-qrow${sel?.id === r.id ? ' on' : ''}`} aria-current={sel?.id === r.id ? 'true' : undefined} onClick={() => { stopBetween(); setSel({ id: r.id }); }}>
                <span class="ds-avatar" aria-hidden="true">{ini(r.initials)}</span>
                <span class="t">
                  <span class="nm"><span>{r.name}</span><span class="d">{short(r.signed_up_at)}</span></span>
                  <span class="sub">{source(r)}</span>
                  <span class="why">{whyNow(r)}</span>
                  <span class="tags">
                    {busy ? <span class="ds-tag neutral">{r.lock!.user.name} is on this call</span> : null}
                    {needTags(r).map((t) => <span class="ds-tag" key={t}>{t}</span>)}
                    {r.best_time ? <span class="ds-tag neutral">{r.best_time}</span> : null}
                  </span>
                </span>
              </button>
            </li>
          );
        })}
      </ul>
    </section>
  );

  return (
    <div class={`ds-calls${card ? ' card' : ''}`}>
      {phone ? (
        <div class="ds-ph-top">
          {sel || between ? <button type="button" class="ds-btn secondary icon" aria-label="Back to the list" onClick={() => { stopBetween(); setSel(null); }}><Icon name="chevron-left" class="i" /></button> : null}
          <label class="ds-cat">
            <span class="t" aria-hidden="true">{TABS.find(([k]) => k === cat)![1]}</span>
            {counts ? <span class="c" aria-hidden="true">{counts[cat]}</span> : null}
            <Icon name="chevron-down" class="i" />
            <Pick class="ov" face={false} label="Which list" value={cat} options={TABS.map(([k, l]) => [k, `${l}${counts ? ` (${counts[k]})` : ''}`] as const)} onChange={(k) => { setSel(null); go(k === 'all' ? '/calls' : `/calls/${k}`); }} />
          </label>
          {can('outcomes.log') ? <button type="button" class="ds-btn secondary icon" aria-label="They rang us" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}><Icon name="phone-incoming" class="i" /></button> : null}
          <button type="button" class="ds-btn secondary icon" aria-label="Find someone" onClick={() => searchStore.set({ focusAt: Date.now(), rang: false })}><Icon name="search" class="i" /></button>
        </div>
      ) : null}
      {card && sel ? (
        <div class="ds-posbar">
          {outside ? <span>Not in today's queue</span> : <><span><b>{pos || 1}</b> of {Math.max(total, pos || 1)}</span>
            <progress class="bar" max={Math.max(total, 1)} value={pos || 1} aria-hidden="true" /></>}
          {next ? <button type="button" class="next" onClick={() => setSel({ id: next.id })}>Next: <b>{next.first_name}</b><Icon name="chevron-right" class="i sm" /></button> : null}
        </div>
      ) : null}
      {phone ? <h1 class="vh">Calls</h1> : null}
      <header class="ds-page-head">
        <h1>Calls</h1>
        <span class="sub">{counts?.all ?? total} {(counts?.all ?? total) === 1 ? 'person' : 'people'} to call</span>
        {/* V1.2 C1: the search and "They rang us" live in the top bar on a computer (as on every page); a phone keeps them here. */}
        {phone ? (
          <div class="end">
            {can('outcomes.log') ? <button type="button" class="ds-btn ghost sm" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}><Icon name="phone-incoming" class="i sm" />They rang us</button> : null}
            <SearchBox />
          </div>
        ) : null}
      </header>
      <nav class="ds-tabs ds-desk-only" aria-label="Lists">
        {TABS.map(([k, l]) => (
          <a key={k} class={`ds-tab${cat === k ? ' on' : ''}`} href={`#/calls${k === 'all' ? '' : '/' + k}`} aria-current={cat === k ? 'page' : undefined}>
            {l}{counts ? <span class="c">{counts[k]}</span> : null}
          </a>
        ))}
      </nav>
      <div class={`ds-calls-body${phone && (sel || between) ? ' one' : ''}`}>
        {phone && (sel || between) ? null : queue}
        {between ? (
          <section class="ds-detail ds-between" aria-live="polite">
            <div class="ds-card ds-between-card">
              <span class="ds-eyebrow">Logged</span>
              <p class="nx">Next: <b>{between.name || 'the next person'}</b></p>
              <p class="ds-meta">Opening in a moment. Undo is still on the message at the bottom.</p>
              <button type="button" class="ds-btn secondary" onClick={openBetween}>Open now<Icon name="chevron-right" class="i sm" /></button>
            </div>
          </section>
        ) : sel ? (
          <PersonPanel key={sel.id} id={sel.id} cat={cat} first={sel.card} pos={pos} total={total} next={next} outside={outside}
            phone={phone} onBack={undefined} onNext={() => (next ? setSel({ id: next.id }) : void claimNext())}
            onLogged={onLogged} onUndone={(id) => { stopBetween(); void list.reload(); setSel(null); setTimeout(() => setSel({ id }), 0); }} />
        ) : phone ? null : (
          <section class="ds-detail ds-blank"><Empty title={empty ? 'Nobody to open' : 'Pick someone from the list'} text={empty || 'Click a name to open them.'} /></section>
        )}
      </div>
      {team ? <TeamSheet onClose={() => setTeam(false)} /> : null}
    </div>
  );
}

// ------------------------------------------------------------ the person
type Mode = 'loading' | 'card' | 'view' | 'error';
type SheetKind = null | 'details' | 'address' | 'family' | 'callback' | 'notint' | 'stop' | 'more' | 'text' | 'whatsapp' | 'staff' | 'wrong' | 'prefers' | 'hamza' | 'erase';

/** The running call timer (V1.2 A10): its own component, so only it re-renders each second. */
function CallTimer({ from }: { from: number }) {
  const [, tick] = useState(0);
  useEffect(() => { const t = setInterval(() => tick((x) => x + 1), 1000); return () => clearInterval(t); }, []);
  const s = Math.max(0, Math.floor((Date.now() - from) / 1000));
  return <span class="ds-num">{Math.floor(s / 60)}:{String(s % 60).padStart(2, '0')}</span>;
}

function PersonPanel({ id, cat, first, pos, total, next, outside = false, phone = false, onBack, onNext, onLogged, onUndone }: {
  id: string; cat: CallCategory; first?: QueueCard; pos: number; total: number; next: LeadRow | null; outside?: boolean; phone?: boolean; onBack?: () => void; onNext: () => void;
  onLogged: (id: string) => void; onUndone: (id: string) => void;
}) {
  const practice = id === PRACTICE;
  const [mode, setMode] = useState<Mode>(first ? 'card' : 'loading');
  const [card, setCard] = useState<QueueCard | null>(first || null);
  const [view, setView] = useState<LeadDetail | null>(null);
  const [why, setWhy] = useState<string | null>(null);
  const [lost, setLost] = useState(false);
  const [sheet, setSheet] = useState<SheetKind>(null);
  const [busy, setBusy] = useState(false);
  // The mock opens on step 2 (What we need): Hello is said the same way every time; it stays one click away.
  const [step, setStep] = useState(first?.script.variant ? 0 : 1);
  const [ask, setAsk] = useState<{ note: string; erasure: boolean }>({ note: '', erasure: false });
  const logged = useRef(false);
  /** When Call (or Copy for CallSwitch) was pressed: the on-call state and the real call length (V1.2 A10). */
  const [callAt, setCallAt] = useState<number | null>(null);

  const loadView = async (reason: string | null) => {
    try { setView(await api.lead(id)); setWhy(reason); setMode('view'); } catch (e) { setWhy(errMsg(e)); setMode('error'); }
  };
  const claim = async (quiet = false): Promise<boolean> => {
    if (!quiet) setMode('loading');
    logged.current = false;
    try {
      const r = await api.claim(practice ? { practice: true } : { lead_id: id, category: cat });
      if (r.card) { setCard(r.card); setLost(false); setMode('card'); return true; }
      if (!quiet) await loadView(r.empty_text || null);
      return false;
    } catch (e) {
      if (!quiet) await loadView(e instanceof ApiError ? e.detail : errMsg(e));
      return false;
    }
  };
  useEffect(() => { if (!first) void claim(); }, [id]);

  // Keep the hold while open and visible (every 30 s); let go when leaving without an outcome.
  const leadId = card?.lead.id, token = card?.lock.token;
  useEffect(() => {
    if (!leadId || !token) return;
    const t = setInterval(() => {
      if (document.visibilityState !== 'visible') return;
      void api.renewLock(leadId, token).catch((e) => { if (e instanceof ApiError && e.code === 'lock_held') setLost(true); });
    }, 30000);
    return () => { clearInterval(t); if (!logged.current) void api.releaseLock(leadId, token).catch(() => {}); };
  }, [leadId, token]);
  // On someone else's call: look again every 20 s.
  useEffect(() => {
    if (mode !== 'view' || !view?.lead.lock || view.lead.lock.mine) return;
    const t = setInterval(() => { void claim(true); }, 20000);
    return () => clearInterval(t);
  }, [mode, view]);

  const submit = async (o: Outcome, extra?: Record<string, unknown>, version?: number) => {
    if (!card) return;
    setBusy(true);
    try {
      let r;
      try {
        r = await api.outcome(card.lead.id, { outcome: o, version: version ?? card.lead.version, lock_token: card.lock.token, dial_source: 'other_phone', extra,
          ...(callAt !== null ? { call_seconds: Math.min(14400, Math.round((Date.now() - callAt) / 1000)) } : {}) });
      } catch (e) {
        // Details given when a call isn't allowed now can only mean they rang us: log an inbound call (review drive-4).
        if (o === 'got_details' && e instanceof ApiError && (e.code === 'tries_exhausted' || e.code === 'outside_window')) {
          r = await api.inboundCall(card.lead.id, { version: version ?? card.lead.version, outcome: 'got_details', extra });
        } else throw e;
      }
      logged.current = true;
      setSheet(null);
      const name = card.lead.first_name, lid = card.lead.id;
      toast(`${name} · ${r.toast}`, r.undo_until ? {
        undo: async () => { try { const u = await api.undo(r.activity_id); toast(u.toast || `Undone: ${name}`); onUndone(practice ? PRACTICE : lid); } catch (x) { toast(errMsg(x)); } },
      } : {});
      onLogged(practice ? PRACTICE : lid);
    } catch (e) {
      if (o === 'got_details' && e instanceof ApiError && (e.code === 'validation_failed' || e.code === 'duplicate')) throw e;
      if (isConflict(e) || (e instanceof ApiError && e.code === 'lock_held')) {
        if (o === 'got_details') {
          const ok = await claim(true);
          throw new ApiError({ status: 409, code: 'version_conflict', detail: ok ? 'This person was just updated. Check the details and press Save again.' : 'Someone else is on this call now. Your typing is still here: tell Hamza.' });
        }
        toast(errMsg(e)); await claim(); return;
      }
      if (o === 'got_details') throw e instanceof ApiError ? e : new ApiError({ status: 0, code: 'client', detail: errMsg(e) });
      toast(errMsg(e));
    } finally { setBusy(false); }
  };

  /** A change that is not an outcome (That's everyone, the staff-only line): keep the hold, refresh the card. */
  const patch = async (b: Record<string, unknown>, done: string) => {
    const l = card?.lead ?? view?.lead;
    if (!l) return;
    try {
      const r = await api.patchLead(l.id, { version: l.version, ...b });
      if (card) setCard({ ...card, lead: r.lead }); else if (view) setView({ ...view, lead: r.lead });
      toast(done);
    } catch (e) { toast(errMsg(e)); if (card) await claim(true); }
  };

  /** What they've told us (F1): like patch, but errors go back to the inline editor. */
  const saveTold = async (b: Record<string, unknown>, done: string) => {
    const l = card?.lead ?? view?.lead;
    if (!l) return;
    const r = await api.patchLead(l.id, { version: l.version, ...b });
    if (card) setCard({ ...card, lead: r.lead }); else if (view) setView({ ...view, lead: r.lead });
    toast(done);
  };

  /** After a change that is not an outcome (Save only, Add family, a text): the card again, the hold kept. */
  const refresh = async () => {
    try {
      const r = await api.lead(id);
      if (card) setCard((c) => (c ? { ...c, lead: r.lead, persons: r.persons, history: r.history } : c)); else setView(r);
    } catch { /* the next poll or outcome shows the truth */ }
  };
  // A card without the texts panel (older servers send it only on GET /leads/{id}): fetch it once so Text works.
  useEffect(() => { if (card && !card.lead.texts) void refresh(); }, [card?.lead.id]);
  /** Take details › Save & next: a new phone or email first (PATCH /leads), then the got_details outcome with the new version. */
  const saveNext = async (save: DetailsSave, contact: ContactChange | null) => {
    if (!card) return;
    let v = card.lead.version;
    if (contact) {
      const r = await api.patchLead(card.lead.id, { version: v, ...contact });
      v = r.lead.version;
      setCard((c) => (c ? { ...c, lead: r.lead } : c));
    }
    await submit('got_details', { details: { ...save, version: v } }, v);
  };

  const lead: LeadDetailLead | null = mode === 'card' ? card!.lead : mode === 'view' ? view!.lead : null;
  const live = mode === 'card' && !!lead && !lead.stop.all && !lead.stop.call;
  const canCall = !!lead && lead.allowed.call && !!lead.phone && !lead.stop.all && !lead.stop.call && !lead.hold_detail; // V1.2 B9: on hold, don't call
  const num = lead?.phone ? lead.phone.replace(/\s+/g, '') : '';
  const startCall = () => { if (callAt === null) setCallAt(Date.now()); };
  /** Call dials (a tel: link: the laptop's or phone's calling app); Copy for CallSwitch is the second option. */
  const call = () => { if (num && canCall && live) { startCall(); const a = document.createElement('a'); a.href = `tel:${num}`; a.click(); } };
  const copyCall = () => { if (num && canCall && live) { startCall(); void copyText(num, 'Number copied: paste it into CallSwitch'); } };

  useKeys((e) => {
    if (typing(e) || e.ctrlKey || e.metaKey || e.altKey || document.querySelector('.layer') || busy) return;
    const k = e.key.toLowerCase();
    const act: Record<string, () => void> = live ? {
      c: call, d: () => setSheet('details'), n: () => void submit('no_answer'), b: () => setSheet('callback'),
      x: () => setSheet('notint'), m: () => setSheet('more'),
    } : {};
    if (act[k]) { e.preventDefault(); act[k](); }
  });

  if (mode === 'loading') return <section class="ds-detail" aria-busy="true"><p class="ds-meta">Loading…</p></section>;
  if (mode === 'error' || !lead) return <section class="ds-detail">{onBack ? <BackBtn onBack={onBack} /> : null}<Banner kind="bad">{why || 'Could not open this person.'}</Banner></section>;

  const persons: Person[] = mode === 'card' ? card!.persons : view!.persons;
  const history = (mode === 'card' ? card!.history : view!.history).filter((a) => !a.undone && a.kind !== 'system' && !a.old_tracker);
  const someoneElse = mode === 'view' && !!lead.lock && !lead.lock.mine;
  const main = persons.find((p) => p.role === 'main') || null;

  const bar = (
    <footer class={`ds-outcome${phone ? '' : ' inline'}`} aria-label="What happened">
      <div class="pos">{outside ? <span>Not in today's queue</span> : <><b>{pos || 1}</b> of {Math.max(total, pos || 1)}<progress class="bar" max={Math.max(total, 1)} value={pos || 1} aria-hidden="true" /></>}</div>
      <OBtn k="D" cls="primary" icon="check" on={live} busy={busy} onClick={() => setSheet('details')}>Take details</OBtn>
      <OBtn k="N" on={live && canCall} busy={busy} onClick={() => void submit('no_answer')}>No answer</OBtn>
      <OBtn k="B" on={live} busy={busy} onClick={() => setSheet('callback')}>Call back</OBtn>
      <OBtn k="X" on={live} busy={busy} onClick={() => setSheet('notint')}>Not interested</OBtn>
      <OBtn k="M" cls="ghost more" icon="ellipsis" on={mode === 'card' || mode === 'view'} busy={busy} onClick={() => setSheet('more')} label="More">{phone ? null : 'More'}</OBtn>
      {next ? <button type="button" class="next" onClick={onNext}>Next<b>{next.first_name || next.name}</b><Icon name="chevron-right" class="i" /></button> : null}
    </footer>
  );

  return (
    <>
      <section class="ds-detail" aria-label={lead.name}>
        {onBack ? <BackBtn onBack={onBack} /> : null}
        {practice ? <Banner kind="info">Practice call: a safe pretend person. Nothing here rings anyone or reaches Dentally.</Banner> : null}
        {lost ? <Banner kind="lock" actions={<Btn kind="secondary" size="sm" onClick={() => void claim(true)}>Take it back</Btn>}>Your hold ran out, so a colleague could open this person too. Take it back to carry on.</Banner> : null}
        {mode === 'view' && why ? <Banner kind="lock" actions={someoneElse ? <Btn kind="secondary" size="sm" onClick={() => void claim(true)}>Try again</Btn> : undefined}>{why}</Banner> : null}
        <Hero lead={lead} main={main} canCall={canCall} onCall={call} onCopy={copyCall} callAt={callAt} onWhatsApp={() => setSheet('whatsapp')} onText={() => setSheet('text')}
          onNeed={(k) => live && setSheet(k)} live={live} phone={phone}
          told={<><ToldUs lead={lead} save={saveTold} canEdit={can('leads.write') && !practice} inbox /><OpenQuestions lead={lead} canEdit={can('leads.write') && !practice} onDone={() => void refresh()} /></>}
          say={phone && mode === 'card' ? <SayThis lead={lead} persons={persons} script={card!.script} step={step} setStep={setStep} /> : null}
          outcome={phone ? null : bar} />
        <SignupFacts lead={lead} main={main} history={history} />
        <FamilyCard lead={lead} persons={persons} live={live} onAdd={() => setSheet('family')}
          onEveryone={() => (lead.family_closed ? void api.familyAsked(lead.id, lead.version, 'no_one').then(() => { toast('Noted: no one else'); void refresh(); }, (e) => toast(errMsg(e)))
            : void patch({ family_closed: true }, "Family marked as everyone"))} />
      </section>
      <aside class="ds-rail" aria-label="Script and history">
        {mode === 'card' && !phone ? <ScriptSteps lead={lead} persons={persons} script={card!.script} step={step} setStep={setStep} /> : null}
        {mode === 'card' ? <TheyAsked lead={lead} script={card!.script} onAsk={(note) => { setAsk({ note, erasure: false }); setSheet('hamza'); }} onFamily={() => setSheet('family')} onLogged={() => void refresh()} /> : null}
        <HistoryMini items={history} />
      </aside>
      {phone ? bar : null}

      {sheet === 'details' || sheet === 'address' ? (
        <TakeDetails lead={lead} persons={persons} focus={sheet === 'address' ? 'address' : 'dob'} onClose={() => setSheet(null)}
          familyAsked={!!lead.family_closed || lead.family_asked === true}
          onNext={saveNext} onSaved={() => { setSheet(null); void refresh(); }} />
      ) : null}
      {sheet === 'family' ? <AddFamily lead={lead} persons={persons} onClose={() => setSheet(null)} onAdded={() => void refresh()} /> : null}
      {sheet === 'callback' && card ? (
        <CallBack lead={lead} quick={card.callback_options} onClose={() => setSheet(null)} onPick={(v) => submit('callback', { at: v.at, said: v.said })} />
      ) : null}
      {sheet === 'notint' ? <NotInterested lead={lead} persons={persons} onClose={() => setSheet(null)} onStop={() => setSheet('stop')} onSubmit={(v) => submit('not_interested', v)} /> : null}
      {sheet === 'erase' ? <EraseConfirm lead={lead} onClose={() => setSheet(null)} onConfirm={(note) => submit('ask_hamza', { note, erasure: true })} /> : null}
      {sheet === 'stop' ? <StopConfirm lead={lead} persons={persons} onClose={() => setSheet(null)} onConfirm={(v) => submit('stop', v)} /> : null}
      {sheet === 'wrong' ? <WrongConfirm lead={lead} onClose={() => setSheet(null)} onConfirm={() => submit('wrong_number')} /> : null}
      {sheet === 'prefers' ? <PrefersMessages lead={lead} onClose={() => setSheet(null)} onConfirm={(channel) => submit('prefers_messages', { channel })} /> : null}
      {sheet === 'hamza' ? <AskHamza lead={lead} prefill={ask.note} erasure={ask.erasure} onClose={() => { setSheet(null); setAsk({ note: '', erasure: false }); }}
        onSend={(note) => submit('ask_hamza', ask.erasure ? { note, erasure: true } : { note })} /> : null}
      {sheet === 'whatsapp' ? <WhatsAppFlow lead={lead} onClose={() => setSheet(null)} onDone={() => setSheet(null)} /> : null}
      {sheet === 'text' && lead.texts ? <SendText lead={lead} onClose={() => setSheet(null)} onSent={() => { setSheet(null); void refresh(); }} /> : null}
      {sheet === 'staff' ? (
        <PromptSheet title="Staff-only note" label="Also a patient at another practice?" hint="The practice name only, no health details. Staff only: never said to them, never in a message. Leave empty to remove."
          initial={lead.other_practice || ''} cta="Save" onClose={() => setSheet(null)}
          onSubmit={async (v) => { await patch({ other_practice: v || null }, v ? 'Staff-only note saved' : 'Staff-only note removed'); setSheet(null); }} />
      ) : null}
      {sheet === 'more' ? (
        <MoreMenu live={live} canCall={canCall} onClose={() => setSheet(null)}
          onPick={(k) => {
            if (k === 'v') void submit('voicemail');
            else if (k === 'k') void submit('skip', { reason: 'not_now' });
            else setSheet(k === 'w' ? 'wrong' : k === 't' ? 'prefers' : k === 'h' ? 'hamza' : k === 's' ? 'stop' : k === 'e' ? 'erase' : 'staff');
          }} />
      ) : null}
    </>
  );
}

function BackBtn({ onBack }: { onBack: () => void }) {
  return <button type="button" class="ds-btn ghost sm ds-back" onClick={onBack}><Icon name="chevron-left" class="i sm" />Back to the list</button>;
}

function OBtn({ k, cls = 'secondary', icon, on, busy, onClick, children, label }: {
  k: string; cls?: string; icon?: 'check' | 'ellipsis'; on: boolean; busy: boolean; onClick: () => void; children: ComponentChildren; label?: string;
}) {
  return (
    <button type="button" class={`ds-btn ${cls}`} disabled={!on || busy} onClick={onClick} aria-keyshortcuts={k} aria-label={label}>
      {icon ? <Icon name={icon} class="i" /> : null}{children}<span class="ds-kbd" aria-hidden="true">{k}</span>
    </button>
  );
}


/** 7 Dec (Hamza): the caller must see WHY she is ringing before she presses Call. One plain line built from the
 *  call-back, what is still missing and any question they're waiting on. */
export function ringFor(lead: LeadDetailLead, needs: Array<[string, string]>): { why: string; wait: string } {
  const ns = lead.next_step;
  const cb = ns?.type === 'callback' && ns.at ? `Call-back they asked for${ns.note ? ` (${ns.note})` : ''} · ` : '';
  let what: string;
  if (needs.length) what = 'Get their ' + needs.map(([l]) => l.charAt(0).toLowerCase() + l.slice(1)).join(' + ');
  else if (!lead.family_asked && !lead.family_closed) what = 'Ask if anyone else in the family wants to join';
  else what = 'Check their details are right';
  const q = lead.open_questions?.[0]?.text
    || (lead.told_us?.lines || []).map((l) => card(l.text)).filter((c) => c.status === 'us').map((c) => (c.rows.find((r) => r[0] === 'Asked') || [])[1]).find(Boolean) || '';
  return { why: cb + what, wait: q ? `They're waiting for an answer: "${q}". Take a note: Hamza will reply.` : '' };
}

// ------------------------------------------------------------ hero
function Hero({ lead, main, canCall, live, onCall, onCopy, callAt, onWhatsApp, onText, onNeed, phone = false, say, told, outcome }: {
  lead: LeadDetailLead; main: Person | null; canCall: boolean; live: boolean; onCall: () => void; onCopy: () => void; callAt: number | null; onWhatsApp: () => void; onText: () => void; onNeed: (k: 'details' | 'address' | 'family') => void;
  phone?: boolean; say?: ComponentChildren; told?: ComponentChildren; outcome?: ComponentChildren;
}) {
  const onCallNow = callAt !== null ? <span class="ds-oncall" role="status"><span class="dot" />On call · <CallTimer from={callAt} /><span class="ds-meta">log what happened below</span></span> : null;
  const copyBtn = <button type="button" class="ds-btn ghost sm" onClick={onCopy} disabled={!live}><Icon name="copy" class="i sm" />Copy for CallSwitch</button>;
  const stop = lead.stop.all;
  const noCalls = !stop && lead.stop.call;
  const pill = stop ? <span class="ds-pill stop"><span class="dot" />Do not contact</span>
    : noCalls ? <span class="ds-pill stop"><span class="dot" />No calls</span>
    : lead.allowed.call ? <span class="ds-pill ok"><span class="dot" />OK to call now</span>
    : <span class="ds-pill wait"><span class="dot" />{plainWords(lead.allowed.reasons.call) || 'Not now'}</span>;
  const needs: Array<[string, 'details' | 'address' | 'family']> = [];
  if (main?.needs.includes('dob') || !main) needs.push(['Date of birth', 'details']);
  if (main?.needs.includes('address') || !main) needs.push(['First line of address', 'address']);
  for (const n of lead.needs) if (n.person_id !== main?.id && n.need === 'dob' && n.first_name) needs.push([`${n.first_name}'s date of birth`, 'details']);
  if (lead.needs.some((n) => n.need === 'family' || n.need === 'name_and_dob')) needs.push(['Family names', 'family']);
  // Why Text is off, in words she can read (a hover title never shows on a phone). "Not in Dentally yet" is the
  // usual reason on Calls: the queue is people still missing details.
  // V1.2 B4 + D6: one rule on every card; the server's reason, word for word (the person page shows the same text).
  const tr = textRule(lead);
  const textWhy = tr.why;
  const have = [lead.phone ? 'Phone' : null, lead.email ? 'Email' : null, lead.postcode ? 'Postcode' : null].filter(Boolean) as string[];
  const staff = lead.other_practice ? (
    <div class="ds-staff-strip" role="note"><Icon name="lock" class="i" /><span class="txt"><b>Staff only</b> · {lead.other_practice}. Don't mention it.</span></div>
  ) : null;
  const needsBox = (
    <div class="needs-box">
      <div class="top">
        <span class="ds-eyebrow gold">Needs</span>
        <span class="ds-meta">{needs.length ? (phone ? 'Tap one to fill it in' : 'Click one to fill it in') : 'Nothing missing'}</span>
        {phone ? null : <span class="ds-ml-auto ds-row ds-gap-12">{have.map((h) => <span class="ds-have" key={h}><Icon name="check" class="i" />{h}</span>)}</span>}
      </div>
      {needs.length ? (
        <div class="chips">
          {needs.map(([l, k]) => <button type="button" class="ds-need" key={l} disabled={!live} onClick={() => onNeed(k)}><span class="ring" />{l}</button>)}
        </div>
      ) : null}
      {say}
    </div>
  );
  if (phone) {
    // design-mocks/09-phone: name and the OK-to-call pill, the staff-only line, one big Call, the needs with the
    // words to say inside, then WhatsApp / Text and the contact details.
    return (
      <div class="ds-card ds-hero ph">
        <div class="who">
          <span class="ds-avatar gold xl" aria-hidden="true">{ini(lead.initials)}</span>
          <div class="ds-min0"><h2 class="ds-display">{lead.name}{lead.age !== null ? <small>{lead.age}</small> : null}</h2>{pill}</div>
        </div>
        {told}
        {staff}
        {lead.hold_detail ? <Banner kind="warn" icon="hand"><b>On hold – don't call.</b> {lead.hold_detail.reason || ''}</Banner> : null}
        {stop ? <Banner kind="stop">They said stop. Don't contact them.</Banner> : noCalls ? <Banner kind="stop">They asked not to be rung. Don't call them.</Banner> : canCall ? (
          <>
            {onCallNow || <button type="button" class="ds-btn primary callbtn" onClick={onCall} disabled={!live}><Icon name="phone" class="i" />Call {lead.first_name}<span class="numtxt">{lead.phone}</span></button>}
            {copyBtn}
          </>
        ) : null}
        {needsBox}
        {stop ? null : (
          <div class="sub-acts">
            <button type="button" class="ds-btn secondary" onClick={onWhatsApp} disabled={!lead.allowed.whatsapp} title={plainWords(lead.allowed.reasons.whatsapp) || undefined}><Icon name="message-circle" class="i" />WhatsApp</button>
            <button type="button" class="ds-btn secondary" onClick={onText} disabled={!tr.ok} aria-describedby={textWhy ? 'text-why' : undefined}><Icon name="message-square-text" class="i" />Text</button>
          </div>
        )}
        {!stop && textWhy ? <p class="why-off ph-why" id="text-why"><Icon name="info" class="i sm" />{textWhy}</p> : null}
        <div class="contact">
          {lead.email ? <span><Icon name="mail" class="i" />{lead.email}</span> : null}
          {lead.postcode ? <span><Icon name="map-pin" class="i" />{lead.postcode}</span> : null}
        </div>
      </div>
    );
  }
  // V1.2 A1 (verifier, 7 Dec): on a computer the outcome bar sits right under the Call row, so it is on screen at
  // 1280×800 before any scrolling; the told-us note, open questions and needs follow in a second card under it.
  // Staff only, On hold and Stop stay above the Call button: they decide whether to ring at all.
  return (
    <>
    <div class="ds-card ds-hero">
      <div class="who">
        <span class="ds-avatar gold xl" aria-hidden="true">{ini(lead.initials)}</span>
        <div>
          <h2 class="ds-display">{lead.name}{lead.age !== null ? <small>{lead.age}</small> : null}</h2>
          <div class="contact">
            {lead.phone ? <span><Icon name="phone" class="i" />{lead.phone}</span> : null}
            {lead.email ? <span><Icon name="mail" class="i" />{lead.email}</span> : null}
            {lead.postcode ? <span><Icon name="map-pin" class="i" />{lead.postcode}</span> : null}
          </div>
        </div>
      </div>
      {!stop && !noCalls && !lead.hold_detail ? <RingFor lead={lead} needs={needs} /> : null}
      {staff}
      {lead.hold_detail ? <Banner kind="warn" icon="hand"><b>On hold – don't call.</b> {lead.hold_detail.reason || ''}</Banner> : null}
      {noCalls ? <Banner kind="stop">They asked not to be rung. Don't call them.</Banner> : null}
      {stop ? <Banner kind="stop">They said stop. Don't contact them.</Banner> : (
        <div class="acts">
          {canCall ? (onCallNow || <button type="button" class="ds-btn primary" onClick={onCall} aria-keyshortcuts="C" disabled={!live}><Icon name="phone" class="i" />Call {lead.first_name}<span class="ds-kbd" aria-hidden="true">C</span></button>) : null}
          {canCall ? copyBtn : null}
          <button type="button" class="ds-btn secondary" onClick={onWhatsApp} disabled={!lead.allowed.whatsapp} title={plainWords(lead.allowed.reasons.whatsapp) || undefined}><Icon name="message-circle" class="i" />WhatsApp</button>
          <button type="button" class="ds-btn secondary" onClick={onText} disabled={!tr.ok} aria-describedby={textWhy ? 'text-why' : undefined}><Icon name="message-square-text" class="i" />Text</button>
          <span class="ds-ml-auto">{pill}</span>
          {textWhy ? <p class="why-off" id="text-why"><Icon name="info" class="i sm" />{textWhy}</p> : null}
        </div>
      )}
    </div>
    {outcome}
    <div class="ds-card ds-hero-more">
      {told}
      {needsBox}
    </div>
    </>
  );
}


function RingFor({ lead, needs }: { lead: LeadDetailLead; needs: Array<[string, string]> }) {
  const r = ringFor(lead, needs);
  return (
    <div class="ring-for" role="note">
      <span class="ds-eyebrow">Ringing to</span>
      <b>{r.why}</b>
      {r.wait ? <span class="rf-wait">{r.wait}</span> : null}
    </div>
  );
}

// ------------------------------------------------------------ sign-up facts
const WHO_FOR: Record<string, string> = { adult: 'Just me', child: 'My child', family: 'Me and my family' };
const CH: Record<string, string> = { call_out: 'call', whatsapp: 'WhatsApp', email: 'email', text: 'text' };

/** "Text + email, 13 Nov" and "No reply", from the history (the newest contact day). */
function lastContact(lead: LeadDetailLead, history: Activity[]): [string, string] {
  const out = history.filter((a) => CH[a.kind]);
  if (!out.length && !lead.contact.last_at) return ['None yet', ''];
  const at = out[0]?.at || lead.contact.last_at!;
  const sameDay = out.filter((a) => short(a.at) === short(at));
  const chans = [...new Set(sameDay.map((a) => CH[a.kind]))];
  const words = chans.length ? chans.join(' + ') : lead.contact.last_channel || 'contact';
  const replied = history.some((a) => (a.kind === 'reply' || a.kind === 'call_in') && a.at > at) || (lead.attempts.reached_at || '') >= at;
  const lastCall = sameDay.find((a) => a.kind === 'call_out');
  const sub = replied ? 'Spoke to them' : lastCall?.outcome === 'no_answer' ? 'No answer' : 'No reply';
  return [`${words[0].toUpperCase()}${words.slice(1)}, ${short(at)}`, sub];
}

function SignupFacts({ lead, main, history }: { lead: LeadDetailLead; main: Person | null; history: Activity[] }) {
  const [lc, lcSub] = lastContact(lead, history);
  return (
    <div class="ds-card">
      <div class="ds-card-head"><Icon name="file-text" class="i" /><h3>Sign-up</h3>{lead.form.who_for ? <span class="end">Form: {WHO_FOR[lead.form.who_for]}</span> : null}</div>
      <dl class="ds-kv kv3">
        <div><dt>Signed up</dt><dd>{fullDate(lead.sign_up.at)}</dd></div>
        <div><dt>Source</dt><dd>{source(lead)}</dd></div>
        <div><dt>Last contact</dt><dd>{lc}</dd>{lcSub ? <div class="ds-meta">{lcSub}</div> : null}</div>
        <div><dt>Best time</dt><dd>{lead.best_time || (lead.attempts.try_next ? `Try ${lead.attempts.try_next}` : 'Any time')}</dd></div>
        <div><dt>Still needed</dt><dd><DentallyWord p={main} /></dd></div>
      </dl>
      <FormAnswers lead={lead} />
    </div>
  );
}

// ------------------------------------------------------------ family
function FamilyCard({ lead, persons, live, onAdd, onEveryone }: { lead: LeadDetailLead; persons: Person[]; live: boolean; onAdd: () => void; onEveryone: () => void }) {
  const phone = useMedia('(max-width: 899px)');
  const named = persons.filter((p) => p.first_name || p.role === 'main');
  const n = named.length + (lead.family_closed ? 0 : lead.placeholders);
  return (
    <div class="ds-card ds-fam">
      <div class="ds-card-head">
        <Icon name="users" class="i" /><h3>Family</h3><span class="ds-meta">{n} {n === 1 ? 'person' : 'people'}</span>
        <span class="ds-ml-auto ds-row ds-gap-8">
          <button type="button" class="ds-btn dashed sm" disabled={!live} onClick={onAdd}><Icon name="plus" class="i sm" />Add family member</button>
          {lead.family_closed && lead.family_asked !== false
            ? <span class="ds-pill ok sm"><Icon name="check" class="i sm" />That's everyone</span>
            : <button type="button" class="ds-btn secondary sm" disabled={!live} onClick={onEveryone}><Icon name="check" class="i sm" />That's everyone</button>}
        </span>
      </div>
      <table class="ds-table">
        <thead><tr><th>Name</th><th class="ds-desk-only">Relationship</th><th>Age</th><th>Still needed</th></tr></thead>
        <tbody>
          {named.map((p) => {
            const nm = [p.first_name, p.last_name].filter(Boolean).join(' ') || lead.name;
            return (
              <tr key={p.id}>
                <td><div class="who"><span class="ds-avatar sm" aria-hidden="true">{nm.split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase()}</span>{nm}<span class="rel show">{[phone && p.role !== 'main' ? relWord(p) : '', p.phone].filter(Boolean).join(' · ')}</span></div></td>
                <td class="ds-desk-only">{relWord(p)}</td>
                <td class="ds-num">{p.age ?? '–'}</td>
                <td><DentallyWord p={p} /></td>
              </tr>
            );
          })}
          {Array.from({ length: lead.family_closed ? 0 : lead.placeholders }, (_, i) => (
            <tr key={`ph${i}`}><td><div class="who"><span class="ds-avatar sm" aria-hidden="true">?</span><div class="nmh">Name needed{phone && lead.family_slots?.[i] ? <span class="rel show">{lead.family_slots[i]}</span> : null}</div></div></td><td class="ds-desk-only">{lead.family_slots?.[i] || '–'}</td><td class="ds-num">–</td><td><span class="ds-status missing">Missing: name, DOB</span></td></tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

// ------------------------------------------------------------ script
/** Step 2 in the person's own terms: only what they still need, the needed words highlighted. */
function needSentence(lead: LeadDetailLead, persons: Person[]): ComponentChildren {
  const main = persons.find((p) => p.role === 'main');
  const bits: Array<[string, string, string?]> = [];
  if (!main || main.needs.includes('dob')) bits.push(['your ', 'date of birth']);
  if (!main || main.needs.includes('address')) bits.push(['the ', 'first line of your address']);
  for (const n of lead.needs) if (n.person_id && n.person_id !== main?.id && n.need === 'dob' && n.first_name) bits.push([`${n.first_name}'s `, 'date of birth']);
  if (lead.needs.some((n) => n.need === 'family' || n.need === 'name_and_dob')) bits.push(['the ', 'names of anyone joining', ' with you']);
  if (!bits.length) return <>“You joined our waiting list. I'm just checking we have everything right for you.”</>;
  return (
    <>“You joined our waiting list. To finish it off, I just need {bits.map(([a, b, c], i) => (
      <span key={i}>{i ? (i === bits.length - 1 ? ', and ' : ', ') : ''}{a}<span class="ds-fill">{b}</span>{c || ''}</span>
    ))}.”</>
  );
}

function buildSteps(lead: LeadDetailLead, persons: Person[], script: Script): Array<{ h: string; meta: string; text: ComponentChildren }> {
  const sec = (k: string) => script.sections.find((s) => s.key === k);
  // Anyone else in the family? One question, then thank them.
  if (script.variant === 'anyone_else') return [
    { h: 'Hello', meta: 'Anyone else at home?', text: <>“{fill(sec('S1F')?.text || '')}”<span class="ds-meta ds-say-hint">Yes: press Add family member. No: press That's everyone.</span></> },
    { h: 'Close', meta: 'Thank them', text: `“${fill(sec('S5')?.text || '')}”` },
  ];
  const famHint = <span class="ds-meta ds-say-hint">Yes: press Add family member. No: press That's everyone.</span>;
  const steps: Array<{ h: string; meta: string; text: ComponentChildren }> = [
    // On the Anyone else tab with details still owed, the family Hello leads and What we need still follows.
    sec('S1F') ? { h: 'Hello', meta: 'Anyone else at home?', text: <>“{fill(sec('S1F')!.text)}”{famHint}</> }
      : { h: 'Hello', meta: 'Who you are', text: `“${fill(sec('S1')?.text || '')}”` },
    { h: 'What we need', meta: 'Only what is missing', text: needSentence(lead, persons) },
  ];
  // Never asked about family: the one question that list is for. Gone once That's everyone is pressed.
  if (sec('S3N') && lead.family_asked !== true && !lead.family_closed) steps.push({ h: 'Family', meta: 'Anyone else?', text: <>“{fill(sec('S3N')!.text)}”{famHint}</> });
  if (script.show_family && !lead.family_closed && sec('S3')) steps.push({ h: 'Family', meta: 'Names and ages', text: `“${fill(sec('S3')!.text)}”` });
  if (sec('S4')) steps.push({ h: 'Read back', meta: 'Check spelling', text: `“${fill(sec('S4')!.text)}”` });
  if (sec('S5')) steps.push({ h: 'Close', meta: 'Thank them', text: `“${fill(sec('S5')!.text)}”` });
  // V1.2 E6: no best time on file yet: a small prompt under What we need (the step the card opens on).
  if (!lead.best_time && !lead.next_step?.said) steps[1].text = <>{steps[1].text}<span class="ds-meta ds-say-hint">Ask: best time to call?</span></>;
  return steps;
}

/** Phone (design-mocks/09-phone): the current step's words inside the needs box, big. */
function SayThis({ lead, persons, script, step, setStep }: { lead: LeadDetailLead; persons: Person[]; script: Script; step: number; setStep: (n: number) => void }) {
  const steps = buildSteps(lead, persons, script);
  const now = Math.min(step, steps.length - 1);
  return (
    <div class="say">
      <div class="h"><Icon name="message-square-quote" class="i sm" />Say this<span class="ds-meta">Step {now + 1} of {steps.length}</span></div>
      <p class="p">{steps[now].text}</p>
      <div class="ds-row ds-gap-8">
        {now > 0 ? <button type="button" class="ds-btn ghost sm" onClick={() => setStep(now - 1)}><Icon name="chevron-left" class="i sm" />Back</button> : null}
        {now < steps.length - 1 ? <button type="button" class="ds-btn ghost sm" onClick={() => setStep(now + 1)}>Next step: {steps[now + 1].h}<Icon name="chevron-right" class="i sm" /></button> : null}
      </div>
    </div>
  );
}

function ScriptSteps({ lead, persons, script, step, setStep }: { lead: LeadDetailLead; persons: Person[]; script: Script; step: number; setStep: (n: number) => void }) {
  const steps = buildSteps(lead, persons, script);
  const now = Math.min(step, steps.length - 1);
  return (
    <div class="ds-script">
      <div class="ds-card-head"><Icon name="message-square-quote" class="i" /><h3>Script</h3><span class="end">Step {now + 1} of {steps.length}</span></div>
      <ol class="ds-steps">
        {steps.map((s, i) => (
          <li key={s.h} class={`ds-step${i < now ? ' done' : i === now ? ' now' : ''}`}>
            <span class="n">{i < now ? <Icon name="check" class="i sm" /> : i + 1}</span>
            {i === now ? (
              <div><div class="h">{s.h}</div><p class="p">{s.text}</p>
                {i < steps.length - 1 ? <button type="button" class="ds-btn ghost sm ds-step-next" onClick={() => setStep(i + 1)}>Next step<Icon name="chevron-right" class="i sm" /></button> : null}
              </div>
            ) : (
              <button type="button" class="h" onClick={() => setStep(i)}>{s.h}<span class="ds-meta">{s.meta}</span></button>
            )}
          </li>
        ))}
      </ol>
    </div>
  );
}

// ------------------------------------------------------------ they asked
/** The approved answers (§12.4) as chips under the script. V1.2 A5/A6: tapping a chip only shows the answer, in a
 *  pop-over right under that chip (never below the fold), and writes nothing; "Log that they asked" writes the
 *  question. Something else opens Ask Hamza. Delete my details lives in More (red, with a confirm). */
function TheyAsked({ lead, script, onAsk, onFamily, onLogged }: { lead: LeadDetailLead; script: Script; onAsk: (note: string) => void; onFamily: () => void; onLogged: () => void }) {
  const [shown, setShown] = useState<{ key: QuestionKey; text: string; chip: string } | null>(null);
  const [busy, setBusy] = useState(false);
  const body = useRef<HTMLDivElement>(null);
  const pop = useRef<HTMLDivElement>(null);
  // Anchor the pop-over under the tapped chip (set through the DOM: no inline styles under the CSP).
  useEffect(() => {
    if (!shown || !pop.current || !body.current) return;
    const chip = body.current.querySelector<HTMLElement>(`[data-q="${shown.key}"]`);
    if (!chip) return;
    // Under the chip, or above it when that would run below the bottom of the screen (a 13-inch laptop, 1280×800).
    const below = chip.getBoundingClientRect().bottom + 6 + pop.current.offsetHeight > innerHeight - 8;
    pop.current.style.top = `${below ? chip.offsetTop - pop.current.offsetHeight - 6 : chip.offsetTop + chip.offsetHeight + 6}px`;
    // A6: the chip may sit low in the rail (a tall script above it): bring the answer itself into view.
    pop.current.scrollIntoView?.({ block: 'nearest' });
  }, [shown]);
  const log = async () => {
    if (!shown) return;
    if (shown.key === 'Q_OTHER') { onAsk('They asked: '); setShown(null); return; }
    setBusy(true);
    try {
      await api.question(lead.id, shown.key);
      toast(`Logged: ${lead.first_name} asked "${shown.chip}"`);
      if (shown.key === 'Q_FAMILY') onFamily();
      setShown(null);
      onLogged();
    } catch (e) { toast(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <div class="ds-card ds-asked">
      <div class="ds-card-head"><Icon name="circle-help" class="i" /><h3>They asked</h3><span class="end">Tap to see the answer</span></div>
      <div class="ds-card-body" ref={body}>
        <div class="chips" role="group" aria-label="They asked">
          {script.answers.filter((a) => a.key !== 'Q_NHS' && a.key !== 'Q_DELETE').map((a) => (
            <button type="button" key={a.key} data-q={a.key} class={`ds-btn ${shown?.key === a.key ? 'outline' : 'secondary'} sm`} aria-expanded={shown?.key === a.key}
              onClick={() => setShown(shown?.key === a.key ? null : { key: a.key, text: a.text, chip: a.chip })}>{a.chip}</button>
          ))}
        </div>
        {shown ? (
          <div class="ds-answer-pop" ref={pop} role="dialog" aria-label={shown.chip} onKeyDown={(e) => { if (e.key === 'Escape') { e.stopPropagation(); setShown(null); } }}>
            <p class="ds-answer" aria-live="polite">“{fill(shown.text)}”</p>
            <div class="ds-row ds-gap-8">
              <button type="button" class="ds-btn secondary sm" disabled={busy} onClick={() => void log()}>{shown.key === 'Q_OTHER' ? 'Ask Hamza about it' : busy ? 'Logging…' : 'Log that they asked'}</button>
              <button type="button" class="ds-btn ghost sm" onClick={() => setShown(null)}>Close</button>
            </div>
          </div>
        ) : null}
      </div>
    </div>
  );
}

// ------------------------------------------------------------ history
/** Plain words for receptionists: automatic messages read as sent by us, never by name of the tool; no internal
 *  bits like "(the one text)", "(pm)" or the call length (design-mocks/01: "Text + email sent", "No reply"). */
const plainLabel = (s: string) => {
  const t = plainWords(s).replace(/\s*\((?:the one text|opener|am|pm|eve|morning|afternoon|evening)\)/gi, '').replace(/\s*·\s*\d+\s*(?:min|mins|s|sec)\b/gi, '')
    .replace(/·\s*([a-z])/g, (_m, c: string) => `· ${c.toUpperCase()}`);
  return t.charAt(0).toUpperCase() + t.slice(1);
};

function HistoryMini({ items }: { items: Activity[] }) {
  const shown = items.slice(0, 4);
  return (
    <div class="ds-card ds-hist">
      <div class="ds-card-head"><Icon name="clock" class="i" /><h3>History</h3><span class="end">{items.length} · sign-up above</span></div>
      <div class="ds-card-body">
        {shown.length ? (
          <ol class="ds-timeline">
            {shown.map((a) => (
              <li key={a.id}>
                <span class={`pt${a.kind === 'details' || a.outcome === 'got_details' ? ' green' : ''}`} />
                <div><b>{plainLabel(a.label)}</b>{a.text && a.kind === 'note' ? <div class="s">{a.text}</div> : a.actor.type === 'user' ? <div class="s">{a.actor.name}</div> : null}</div>
                <time>{short(a.at)}</time>
              </li>
            ))}
          </ol>
        ) : <p class="ds-meta">Nothing yet.</p>}
      </div>
    </div>
  );
}

// ------------------------------------------------------------ calls by caller (owner)
function TeamSheet({ onClose }: { onClose: () => void }) {
  const [d, setD] = useState<'today' | 'yesterday'>('today');
  const poll = usePoll<TeamDay>(() => api.team(d), [d], 60000);
  const people = poll.data?.people || [];
  return (
    <Sheet title="Calls by caller" onClose={onClose} variant="center">
      <div class="ds-segmented" role="tablist">
        {(['today', 'yesterday'] as const).map((k) => <button key={k} type="button" role="tab" aria-selected={d === k} class={d === k ? 'on' : ''} onClick={() => setD(k)}>{k === 'today' ? 'Today' : 'Yesterday'}</button>)}
      </div>
      {poll.loading && !poll.data ? <p class="ds-meta">Loading…</p> : null}
      {poll.error ? <Banner kind="bad">{poll.error.detail}</Banner> : null}
      {poll.data ? (people.length ? (
        <table class="ds-table">
          <thead><tr><th>Caller</th><th>Called</th><th>Answered</th><th>Details taken</th><th>Call-backs</th></tr></thead>
          <tbody>{people.map((p) => (
            <tr key={p.user.id}><td>{p.user.name}</td><td>{p.dialled + p.outcome_no_dial}</td><td>{p.reached}</td><td>{p.details_people}</td><td>{p.callbacks.kept} of {p.callbacks.due}</td></tr>
          ))}</tbody>
        </table>
      ) : <p class="ds-meta">No calls logged {d === 'today' ? 'yet today' : 'yesterday'}.</p>) : null}
      <p class="ds-meta">One call = one button pressed after a call.</p>
    </Sheet>
  );
}
