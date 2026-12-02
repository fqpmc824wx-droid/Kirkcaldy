// The simple desk (owner, 2 Dec 2026): ONE screen. The list on the left (To ring · Call-backs · Everyone, plus search),
// the person on the right: their number big with Copy (calls are made on CallSwitch, not from here), four outcome
// buttons, their details and family typed straight in (Save goes into Dentally through Claude's next run), a note,
// the last tries and one line of what to say. A tiny numbers line at the top; the owner can open calls by caller.
import { useEffect, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { LeadDetail, LeadDetailLead, LeadRow, Outcome, Person, QueueCard, TeamDay } from '../api/types';
import { Banner, Btn, Empty, Sheet, toast, copyText } from '../ui/kit';
import { usePoll, useMedia } from '../lib/hooks';
import { useStore } from '../lib/store';
import { addStore, isOwner, meStore } from '../lib/state';
import { go } from '../lib/router';
import { signOut } from '../app-actions';
import { time, day } from '../lib/time';
import { CallbackPicker, NotInterestedSheet, StopSheet, errMsg, isConflict } from './common';
import { DetailsSheet } from './details';
import logoH from '../assets/brand/logo-horizontal.svg';

type Tab = 'ring' | 'callbacks' | 'all';

/** What still needs getting, in plain words ("Needs DOB, address, 2 family"). */
export function needsText(r: LeadRow): string {
  if (r.stop.all) return 'Said stop';
  if (r.phone_status === 'wrong') return 'Wrong number';
  if (r.stage === 'lost') return 'Not going ahead';
  if (!r.needs.length) return r.stage === 'complete' || r.stage === 'booked' ? '✓ Done' : '';
  const parts: string[] = [];
  let fam = 0;
  for (const n of r.needs) {
    if (n.need === 'family') fam += n.count || 1;
    else if (n.person_id && n.first_name && r.needs.filter((x) => x.need !== 'family').some((x) => x.person_id !== n.person_id)) {
      // Someone other than the main person: name them so the caller knows who.
      parts.push(`${n.first_name}'s ${n.need === 'dob' ? 'DOB' : n.need === 'address' ? 'address' : 'name & DOB'}`);
    } else parts.push(n.need === 'dob' ? 'DOB' : n.need === 'address' ? 'address' : 'name & DOB');
  }
  if (fam) parts.push(`${fam} family`);
  return `Needs ${[...new Set(parts)].join(', ')}`;
}

function rowSub(r: LeadRow): string {
  const bits: string[] = [];
  if (r.next_step?.type === 'callback' && r.next_step.at) bits.push(`Call back ${day(r.next_step.at)} ${time(r.next_step.at)}`);
  else if (r.phone) bits.push(r.phone);
  if (r.postcode) bits.push(r.postcode);
  if (r.household_size > 1) bits.push(`family of ${r.household_size}`);
  return bits.join(' · ');
}

export function Desk() {
  const me = useStore(meStore);
  const owner = isOwner();
  const phone = useMedia('(max-width: 899px)');
  const [tab, setTab] = useState<Tab>('ring');
  const [q, setQ] = useState('');
  const [sq, setSq] = useState('');
  const [sel, setSel] = useState<string | null>(null);
  const [menu, setMenu] = useState(false);
  const [team, setTeam] = useState(false);

  useEffect(() => { const t = setTimeout(() => setSq(q.trim()), 300); return () => clearTimeout(t); }, [q]);

  const list = usePoll<LeadRow[]>(async () => {
    if (sq) return (await api.people({ q: sq, per_page: 100 })).rows;
    if (tab === 'ring') return (await api.queue()).rows.map((r) => r.lead);
    if (tab === 'callbacks') return (await api.people({ list: 'callbacks-today', per_page: 100 })).rows;
    return (await api.people({ per_page: 200 })).rows;
  }, [tab, sq], 30000);
  const my = usePoll(() => api.myDay(), [], 60000);
  const counts = usePoll(() => api.lists(), [], 60000);
  const count = (k: string) => counts.data?.lists.find((l) => l.key === k)?.count;

  const rows = list.data || [];
  const pickNext = (afterId: string) => {
    const i = rows.findIndex((r) => r.id === afterId);
    const next = rows.slice(i + 1).find((r) => r.id !== afterId && !(r.lock && !r.lock.mine));
    setSel(next ? next.id : null);
  };
  const refresh = () => { void list.reload(); void my.reload(); void counts.reload(); };

  const m = my.data;
  const called = m ? m.dialled + m.outcome_no_dial : 0;
  const statsLine = m ? `Today: ${called} called · ${m.reached} answered · ${m.details_people} details taken` : '';

  const listPane = (
    <aside class="desk-list" aria-label="People">
      <div class="desk-tabs" role="tablist">
        {([['ring', 'To ring', count('ring-today')], ['callbacks', 'Call-backs', count('callbacks-today')], ['all', 'Everyone', undefined]] as const).map(([k, l, n]) => (
          <button key={k} type="button" role="tab" aria-selected={tab === k && !sq} class={tab === k && !sq ? 'on' : ''}
            onClick={() => { setTab(k); setQ(''); }}>{l}{typeof n === 'number' ? <b>{n}</b> : null}</button>
        ))}
      </div>
      {sq ? <p class="desk-searchnote">Results for "{sq}" <button type="button" class="linkish" onClick={() => setQ('')}>Clear</button></p> : null}
      <ul class="desk-rows">
        {list.loading && !rows.length ? <li class="desk-empty">Loading…</li> : null}
        {list.error ? <li class="desk-empty">{list.error.detail} <button type="button" class="linkish" onClick={() => list.reload()}>Try again</button></li> : null}
        {!list.loading && !list.error && !rows.length ? <li class="desk-empty">{sq ? 'Nobody found.' : tab === 'ring' ? 'Nobody to ring right now.' : tab === 'callbacks' ? 'No call-backs today.' : 'Nobody yet.'}</li> : null}
        {rows.map((r) => {
          const nt = needsText(r);
          const busy = r.lock && !r.lock.mine;
          return (
            <li key={r.id}>
              <button type="button" class={`desk-row${sel === r.id ? ' on' : ''}${busy ? ' busy' : ''}`} onClick={() => setSel(r.id)} aria-current={sel === r.id ? 'true' : undefined}>
                <span class="n"><b>{r.name}</b><small>{busy ? `${r.lock!.user.name} is on this call` : rowSub(r)}</small></span>
                <span class={`m${nt.startsWith('✓') ? ' ok' : ''}`}>{nt}</span>
              </button>
            </li>
          );
        })}
      </ul>
    </aside>
  );

  return (
    <div class="desk">
      <header class="desk-top">
        <img class="desk-logo" src={logoH} alt="Kirkcaldy Dental & Implant Clinic" width="168" height="28" />
        <input class="desk-search" type="search" placeholder="Search name, phone or postcode" aria-label="Search" value={q}
          onInput={(e) => setQ((e.target as HTMLInputElement).value)} />
        <span class="desk-stats" aria-live="polite">{statsLine}</span>
        <button type="button" class="desk-add" onClick={() => addStore.set({ open: true })}>+ Add person</button>
        <div class="desk-me">
          <button type="button" aria-haspopup="menu" aria-expanded={menu} onClick={() => setMenu(!menu)}>{me?.user.name || 'Me'} ▾</button>
          {menu ? (
            <div class="desk-menu" role="menu" onClick={() => setMenu(false)}>
              {owner ? <button type="button" role="menuitem" onClick={() => setTeam(true)}>Calls by caller</button> : null}
              <button type="button" role="menuitem" onClick={() => { setSel(null); go('/next?practice=1'); }}>Practice call</button>
              <button type="button" role="menuitem" onClick={() => go('/rules')}>What we never say</button>
              <button type="button" role="menuitem" onClick={() => go('/settings')}>Settings</button>
              <button type="button" role="menuitem" onClick={() => void signOut()}>Sign out</button>
            </div>
          ) : null}
        </div>
      </header>
      <div class="desk-body">
        {phone && sel ? null : listPane}
        {sel ? (
          <PersonPanel key={sel} id={sel} onBack={phone ? () => setSel(null) : undefined}
            onLogged={(id) => { refresh(); pickNext(id); }} onChanged={refresh} />
        ) : phone ? null : (
          <section class="desk-panel desk-blank"><Empty title="Pick someone from the list" text="Tap a name to see their number and log the call." /></section>
        )}
      </div>
      {team ? <TeamSheet onClose={() => setTeam(false)} /> : null}
    </div>
  );
}

// ------------------------------------------------------------ the person
type Mode = 'loading' | 'card' | 'view' | 'error';

function PersonPanel({ id, onBack, onLogged, onChanged }: { id: string; onBack?: () => void; onLogged: (id: string) => void; onChanged: () => void }) {
  const [mode, setMode] = useState<Mode>('loading');
  const [card, setCard] = useState<QueueCard | null>(null);
  const [view, setView] = useState<LeadDetail | null>(null);
  const [why, setWhy] = useState<string | null>(null);
  const [sheet, setSheet] = useState<null | 'callback' | 'notint' | 'stop'>(null);
  const [busy, setBusy] = useState(false);
  const [note, setNote] = useState('');
  const [formKey, setFormKey] = useState(0);
  const logged = useRef(false);

  const loadView = async (reason: string | null) => {
    try { setView(await api.lead(id)); setWhy(reason); setMode('view'); } catch (e) { setWhy(errMsg(e)); setMode('error'); }
  };
  const claim = async () => {
    setMode('loading'); logged.current = false;
    try {
      const r = await api.claim({ lead_id: id });
      if (r.card) { setCard(r.card); setMode('card'); }
      else await loadView(r.empty_text || null);
    } catch (e) {
      // Someone else is on this call, or it can't be rung right now: show them read-only with the reason.
      await loadView(e instanceof ApiError ? e.detail : errMsg(e));
    }
  };
  useEffect(() => { void claim(); }, [id]);

  // Keep the hold on this person while the panel is open (30 s, like the ring screen); let go when leaving.
  useEffect(() => {
    if (!card) return;
    const t = setInterval(() => { void api.renewLock(card.lead.id, card.lock.token).catch(() => {}); }, 30000);
    return () => { clearInterval(t); if (!logged.current) void api.releaseLock(card.lead.id, card.lock.token).catch(() => {}); };
  }, [card]);

  const submit = async (o: Outcome, extra?: Record<string, unknown>) => {
    if (!card) return;
    setBusy(true);
    try {
      const r = await api.outcome(card.lead.id, { outcome: o, version: card.lead.version, lock_token: card.lock.token, dial_source: 'other_phone', extra });
      logged.current = true;
      setSheet(null);
      const first = card.lead.first_name;
      toast(`${first} · ${r.toast}`, {
        undo: async () => {
          try { const u = await api.undo(r.activity_id); toast(u.toast || `Undone: ${first}`); onChanged(); } catch (e) { toast(errMsg(e)); }
        },
      });
      onLogged(card.lead.id);
    } catch (e) {
      if (o === 'got_details' && e instanceof ApiError && (e.code === 'validation_failed' || e.code === 'duplicate')) throw e;
      if (isConflict(e) || (e instanceof ApiError && e.code === 'lock_held')) { toast(errMsg(e)); await claim(); return; }
      toast(errMsg(e));
    } finally { setBusy(false); }
  };

  const addNote = async () => {
    const t = note.trim();
    if (!t) return;
    try { await api.note(id, t); setNote(''); toast('Note added'); if (mode === 'card') { const r = await api.lead(id); setCard((c) => (c ? { ...c, lead: r.lead, history: r.history } : c)); } else void loadView(why); }
    catch (e) { toast(errMsg(e)); }
  };

  if (mode === 'loading') return <section class="desk-panel" aria-busy="true"><p class="meta">Loading…</p></section>;
  if (mode === 'error') return <section class="desk-panel">{onBack ? <BackBtn onBack={onBack} /> : null}<Banner kind="bad">{why || 'Could not open this person.'}</Banner></section>;

  const lead: LeadDetailLead = mode === 'card' ? card!.lead : view!.lead;
  const persons: Person[] = mode === 'card' ? card!.persons : view!.persons;
  const history = (mode === 'card' ? card!.history : view!.history).filter((a) => !a.claude && a.kind !== 'system');
  const tries = history.filter((a) => a.kind === 'call_out' || a.kind === 'call_in').slice(0, 3);
  const notes = history.filter((a) => a.kind === 'note').slice(0, 3);
  const say = mode === 'card' ? card!.script.sections.filter((s) => s.key === 'S1' || s.key === 'S2').map((s) => s.text.replace(/\{(dob_words|line1|postcode|last)\}/g, '…')).join(' ') : '';
  const num = lead.phone || '';

  return (
    <section class="desk-panel" aria-label={lead.name}>
      {onBack ? <BackBtn onBack={onBack} /> : null}
      <div class="desk-box">
        <h2 class="desk-name">{lead.name}</h2>
        <p class="desk-sub">{[lead.postcode, `signed up ${day(lead.signed_up_at)}`, lead.household_size > 1 ? `family of ${lead.household_size}` : null].filter(Boolean).join(' · ')}</p>
        {lead.stop.all ? <Banner kind="stop">They said stop. Don't contact them.</Banner> : null}
        {mode === 'view' && why ? <Banner kind="lock">{why}</Banner> : null}
        <div class="desk-num">
          <span class="tnum">{num || 'No number'}</span>
          {num ? <Btn kind="secondary" onClick={() => void copyText(num.replace(/\s+/g, ''), 'Number copied: paste it into CallSwitch')}>Copy</Btn> : null}
        </div>
        {tries.length ? <p class="desk-tries">Tried: {tries.map((a) => `${day(a.at)} ${a.label.toLowerCase()}`).join(' · ')}</p> : null}
        {mode === 'card' && !lead.stop.all ? (
          <>
            <p class="desk-hint">After the call, tap what happened:</p>
            <div class="desk-outs">
              <button type="button" class="desk-out" disabled={busy} onClick={() => void submit('no_answer')}>No answer</button>
              <button type="button" class="desk-out" disabled={busy} onClick={() => setSheet('callback')}>Call back</button>
              <button type="button" class="desk-out" disabled={busy} onClick={() => setSheet('notint')}>Not interested</button>
              <button type="button" class="desk-out" disabled={busy} onClick={() => void submit('wrong_number')}>Wrong number</button>
            </div>
            <p class="desk-more">More: <button type="button" class="linkish" disabled={busy} onClick={() => void submit('voicemail')}>Left voicemail</button> · <button type="button" class="linkish" onClick={() => setSheet('stop')}>They said stop</button></p>
          </>
        ) : null}
      </div>

      {mode === 'card' && !lead.stop.all ? (
        <div class="desk-box">
          <h3 class="desk-h">Got their details? Type them here</h3>
          <DetailsSheet key={formKey} inline lead={lead} persons={persons} mode="call" onClose={() => setFormKey((k) => k + 1)}
            onSave={(save) => submit('got_details', { details: save })} />
        </div>
      ) : null}

      <div class="desk-box">
        <h3 class="desk-h">Notes</h3>
        {notes.length ? <ul class="desk-notes">{notes.map((n) => <li key={n.id}><span>{n.text || n.label}</span><small>{day(n.at)} · {n.actor.name}</small></li>)}</ul> : null}
        <div class="desk-noteadd">
          <input class="input" maxLength={300} placeholder="e.g. Prefers evenings" value={note} onInput={(e) => setNote((e.target as HTMLInputElement).value)}
            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void addNote(); } }} aria-label="Add a note" />
          <Btn kind="secondary" onClick={() => void addNote()}>Add note</Btn>
        </div>
      </div>

      {say ? <p class="desk-say"><b>Say:</b> "{say}"</p> : null}

      {sheet === 'callback' && card ? (
        <CallbackPicker leadId={card.lead.id} quick={card.callback_options} onClose={() => setSheet(null)}
          onPick={(v) => submit('callback', { at: v.at, said: v.said })} />
      ) : null}
      {sheet === 'notint' ? <NotInterestedSheet onClose={() => setSheet(null)} onSubmit={(v) => submit('not_interested', v)} /> : null}
      {sheet === 'stop' ? <StopSheet name={lead.first_name} onClose={() => setSheet(null)} onConfirm={(v) => submit('stop', v)} /> : null}
    </section>
  );
}

function BackBtn({ onBack }: { onBack: () => void }) {
  return <button type="button" class="desk-back" onClick={onBack}>‹ Back to the list</button>;
}

// ------------------------------------------------------------ calls by caller (owner)
function TeamSheet({ onClose }: { onClose: () => void }) {
  const [d, setD] = useState<'today' | 'yesterday'>('today');
  const poll = usePoll<TeamDay>(() => api.team(d), [d], 60000);
  const people = poll.data?.people || [];
  return (
    <Sheet title="Calls by caller" onClose={onClose} variant="center">
      <div class="desk-tabs small" role="tablist">
        {(['today', 'yesterday'] as const).map((k) => <button key={k} type="button" role="tab" aria-selected={d === k} class={d === k ? 'on' : ''} onClick={() => setD(k)}>{k === 'today' ? 'Today' : 'Yesterday'}</button>)}
      </div>
      {poll.loading && !poll.data ? <p class="meta">Loading…</p> : null}
      {poll.error ? <Banner kind="bad">{poll.error.detail}</Banner> : null}
      {poll.data ? (
        people.length ? (
          <table class="desk-team">
            <thead><tr><th>Caller</th><th>Called</th><th>Answered</th><th>Details taken</th><th>Call-backs</th></tr></thead>
            <tbody>{people.map((p) => (
              <tr key={p.user.id}><td>{p.user.name}</td><td>{p.dialled + p.outcome_no_dial}</td><td>{p.reached}</td><td>{p.details_people}</td><td>{p.callbacks.kept} of {p.callbacks.due}</td></tr>
            ))}</tbody>
          </table>
        ) : <p class="meta">No calls logged {d === 'today' ? 'yet today' : 'yesterday'}.</p>
      ) : null}
      <p class="meta">One call = one button pressed after a call.</p>
    </Sheet>
  );
}
