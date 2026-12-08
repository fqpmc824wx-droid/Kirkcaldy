// Ring next: the call screen (DESIGN.md §4.4, §5.1; CONTRACT §10).
// Claim (atomic, server-side) → lock heartbeat every 30 s while visible → Call (dial, 10-min lock, tel:) →
// back from the dialler the outcome sheet rises → one-tap outcome → toast with Undo (10 s) → next person.
import { useEffect, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { DialResult, Outcome, OutcomeResult, QueueCard, HiddenRow, LeadDetailLead } from '../api/types';
import { Banner, Btn, CallingPill, Empty, Glyph, Icon, LoadError, NeedChips, RuledBtn, Sheet, Skeleton, toast, runUndo, copyText } from '../ui/kit';
import { useDesktop, useKeys, usePoll, useVisible, useWide, typing } from '../lib/hooks';
import { useStore } from '../lib/store';
import { isOwner, meStore, shellStore } from '../lib/state';
import { go, href } from '../lib/router';
import { BAND_SHORT, SOURCE, plainWords } from '../lib/labels';
import { day, dayTime, serverNow, time } from '../lib/time';
import { ordinal } from '../lib/dob';
import {
  CallbackPicker, EmailFlow, NotInterestedSheet, PromptSheet, SkipSheet, StopSheet, WhatsAppFlow, callingOpen, errMsg, isConflict, telTo, useTick,
} from './common';
import { DetailsSheet } from './details';
import { ScriptPanel } from './script';

type SheetKind = null | 'outcome' | 'callback' | 'details' | 'wrong' | 'notint' | 'prefers' | 'skip' | 'ask' | 'stop' | 'other'
  | 'offer' | 'hidden' | 'script' | 'keys' | 'wa' | 'email';
type Phase = 'loading' | 'card' | 'empty' | 'closed' | 'paused' | 'error' | 'practice_done';

const OUTCOMES: Array<{ o: Outcome; key: string; label: string; cls?: string }> = [
  { o: 'no_answer', key: '1', label: 'No answer' },
  { o: 'voicemail', key: '2', label: 'Voicemail' },
  { o: 'callback', key: '3', label: 'Call back…' },
  { o: 'got_details', key: '4', label: 'Got details…', cls: 'got' },
  { o: 'wrong_number', key: '5', label: 'Wrong number', cls: 'destructive' },
  { o: 'not_interested', key: '6', label: 'Not interested', cls: 'destructive' },
];
// §15.2: every call outcome needs a dial or "Rang from another phone?"; only skip and ask_hamza don't.
const NEEDS_DIAL = new Set<Outcome>(['no_answer', 'voicemail', 'callback', 'got_details', 'wrong_number', 'not_interested', 'prefers_messages', 'stop']);

function splitSentence(t: string): [string, string] {
  const i = t.indexOf('. ');
  return i > 0 ? [t.slice(0, i + 1), t.slice(i + 2)] : [t, ''];
}

/** dialId/rangAt: "Finish these → Log it" resumes that dial, so the pad is live and the outcome clears it. */
export function RingNext({ leadId, practice, dialId, rangAt }: { leadId?: string; practice?: boolean; dialId?: string; rangAt?: string }) {
  const desktop = useDesktop();
  const wide = useWide();
  const visible = useVisible();
  const shell = useStore(shellStore);
  useTick(15000);
  const [card, setCard] = useState<QueueCard | null>(null);
  const [phase, setPhase] = useState<Phase>('loading');
  const [msg, setMsg] = useState('');
  const [error, setError] = useState<ApiError | null>(null);
  const [dial, setDial] = useState<DialResult | null>(null);
  /** The dial came from Finish these (rang earlier, outcome not logged), not from pressing Call now. */
  const [resumed, setResumed] = useState(false);
  /** Call was refused by a house rule (tries, window, Stop): "Rang from another phone?" isn't offered then. */
  const [refused, setRefused] = useState<string | null>(null);
  const [away, setAway] = useState<string | null>(null);
  const [sheet, setSheet] = useState<SheetKind>(null);
  const [pending, setPending] = useState<Outcome | null>(null);
  const [otherPhone, setOtherPhone] = useState(false);
  // "Rang from another phone? → Yes, log it" submits No answer / Voicemail in the same tick, before the
  // state update lands, so submit() reads this ref (state alone sent no dial_source → 400 from the server).
  const otherPhoneRef = useRef(false);
  const [logged, setLogged] = useState<OutcomeResult | null>(null);
  const [lockLost, setLockLost] = useState(false);
  const [conflict, setConflict] = useState(false);
  const [askPrefill, setAskPrefill] = useState('');
  const [msgKey, setMsgKey] = useState<string | undefined>();
  const [focusFamily, setFocusFamily] = useState(false);
  const [scriptOpen, setScriptOpen] = useState(() => { try { return localStorage.getItem('kd.scriptPane') !== 'closed'; } catch { return true; } });
  const stats = useRef({ rung: 0, reached: 0, details: 0, callbacks: 0 });
  const lastOutcome = useRef<Outcome | null>(null);
  const advanceTimer = useRef<ReturnType<typeof setTimeout>>();
  const wentHidden = useRef(false);
  const live = useRef<{ card: QueueCard | null; dial: DialResult | null; logged: OutcomeResult | null }>({ card: null, dial: null, logged: null });
  live.current = { card, dial, logged };
  const queue = usePoll(() => api.queue(), [], 30000);
  const calling = queue.data?.calling ?? shell?.calling ?? meStore.get()?.practice?.calling;
  // M16: the Practice Patient rings nobody, so it works outside calling hours.
  const open = callingOpen(calling) || !!card?.practice;

  const reset = () => {
    clearTimeout(advanceTimer.current);
    setLogged(null); setDial(null); setAway(null); setSheet(null); setLockLost(false); setConflict(false); setOtherPhone(false); setPending(null);
    setResumed(false); setRefused(null);
    otherPhoneRef.current = false;
  };
  const claimSeq = useRef(0);
  const claim = async (opts: { lead_id?: string; practice?: boolean } = {}, resume?: { dial: DialResult; resumed: boolean }) => {
    reset();
    setPhase('loading');
    // Only the latest claim may set the card: an earlier one (the auto-advance) answering late must not
    // swap the person on screen.
    const seq = ++claimSeq.current;
    try {
      const r = await api.claim(opts);
      if (seq !== claimSeq.current) return;
      if (r.card) {
        setCard(r.card); setPhase('card');
        // Resume a dial (Finish these, or after Undo): the pad is live and the outcome goes on that dial.
        if (resume) { setDial({ ...resume.dial, lock_expires_at: r.card.lock.expires_at }); setResumed(resume.resumed); }
      }
      else { setCard(null); setMsg(r.empty_text || 'Everyone due today has been rung.'); setPhase('empty'); }
      void queue.reload();
    } catch (e) {
      if (seq !== claimSeq.current) return;
      setCard(null);
      if (e instanceof ApiError && (e.code === 'outside_window' || e.code === 'sunday')) { setMsg(e.detail); setPhase('closed'); }
      else if (e instanceof ApiError && e.code === 'lock_held') {
        const who = (e.problem.held_by as { name?: string } | undefined)?.name;
        setMsg(who ? `${who} is on this call. Wait, or ask ${who} first.` : e.detail);
        setPhase('empty');
      } else { setError(e instanceof ApiError ? e : null); setPhase('error'); }
    }
  };
  useEffect(() => {
    void claim({ lead_id: leadId, practice: practice || undefined },
      leadId && dialId ? { dial: { dial_id: dialId, started_at: rangAt || serverNow().toISOString(), lock_expires_at: '', warnings: [] }, resumed: true } : undefined);
  }, [leadId, practice, dialId]);
  // Leaving without a dial gives the person back at once; after a dial the 10-minute lock and Finish these take over.
  useEffect(() => () => {
    clearTimeout(advanceTimer.current);
    const { card: c, dial: d, logged: l } = live.current;
    if (c && !d && !l) void api.releaseLock(c.lead.id, c.lock.token).catch(() => {});
  }, []);

  // Lock heartbeat (D5): every 30 s while this screen is visible.
  useEffect(() => {
    if (!card || logged || !visible) return;
    const t = setInterval(async () => {
      try { await api.renewLock(card.lead.id, card.lock.token); }
      catch (e) { if (e instanceof ApiError && e.code === 'lock_held') setLockLost(true); }
    }, 30000);
    return () => clearInterval(t);
  }, [card, logged, visible]);
  // Back from the dialler: record it and raise the outcome sheet (phone).
  useEffect(() => {
    if (!visible) { if (dial) wentHidden.current = true; return; }
    if (!dial || logged || !wentHidden.current) return;
    wentHidden.current = false;
    api.dialReturned(dial.dial_id, serverNow().toISOString()).then((r) => setAway(r.label)).catch(() => {});
    if (!desktop && !sheet) setSheet('outcome');
  }, [visible]);

  const advance = () => {
    clearTimeout(advanceTimer.current);
    if (leadId || practice) go('/calls', true); else void claim();
  };
  const scheduleAdvance = () => {
    if (card?.practice) { setPhase('practice_done'); return; }
    advanceTimer.current = setTimeout(advance, 1500);
  };
  const pause = async () => {
    clearTimeout(advanceTimer.current);
    if (card && !dial && !logged) await api.releaseLock(card.lead.id, card.lock.token).catch(() => {});
    reset();
    setCard(null);
    setPhase('paused');
  };

  const call = async (number: 'main' | 'alt' = 'main') => {
    if (!card || !open || logged) return;
    try {
      const d = await api.dial({ lead_id: card.lead.id, lock_token: card.lock.token, number, source: desktop ? 'tool_laptop' : 'tool_phone' });
      setDial(d);
      if (d.lock_token && d.lock_token !== card.lock.token) setCard({ ...card, lock: { ...card.lock, token: d.lock_token, expires_at: d.lock_expires_at } });
      stats.current.rung++;
      d.warnings.forEach((w) => toast(w.text));
      if (d.tel_url && !card.practice) telTo(d.tel_url);
      else toast(d.practice_text || 'Practice: this would ring 07700 900000');
      if (!desktop) setSheet('outcome');
    } catch (e) {
      toast(errMsg(e));
      if (e instanceof ApiError && e.code === 'lock_held') setLockLost(true);
      if (e instanceof ApiError && ['tries_exhausted', 'outside_window', 'stop_on'].includes(e.code)) setRefused(e.detail);
    }
  };
  const abandon = async () => {
    if (!dial) return;
    try { await api.dialAbandon(dial.dial_id); setDial(null); setAway(null); setSheet(null); toast("Not logged. The pad is off again."); }
    catch (e) { toast(errMsg(e)); }
  };

  /** Logs the outcome in one server transaction; validation/duplicate errors go back to the details sheet. */
  const submit = async (o: Outcome, extra?: Record<string, unknown>) => {
    const c = card;
    if (!c) return;
    try {
      const r = await api.outcome(c.lead.id, {
        outcome: o, version: c.lead.version, lock_token: c.lock.token, dial_id: dial?.dial_id ?? null,
        ...((otherPhone || otherPhoneRef.current) && !dial ? { dial_source: 'other_phone' as const } : {}), extra,
      });
      lastOutcome.current = o;
      if (o === 'callback' || o === 'got_details' || o === 'prefers_messages') stats.current.reached++;
      if (o === 'got_details') stats.current.details++;
      if (o === 'callback') stats.current.callbacks++;
      setLogged(r);
      setSheet(null);
      const usedDial = dial;
      const wasResumed = resumed;
      // Every outcome toast names the person: once the next card slides in, Undo must say whose outcome it reverses.
      toast(`${c.lead.first_name} · ${r.toast}`, {
        undo: async () => {
          try {
            const u = await api.undo(r.activity_id);
            void queue.reload();
            if (live.current.card?.lead.id === c.lead.id) {
              // Still on her card: put the screen back as it was before the tap (the server reopened the dial).
              clearTimeout(advanceTimer.current);
              setSheet(null); setLogged(null);
              await claim({ lead_id: c.lead.id, practice: c.practice || undefined }, usedDial ? { dial: usedDial, resumed: wasResumed } : undefined);
              toast(u.toast || `Undone: ${c.lead.first_name}`);
            } else {
              toast(`Undone: ${c.lead.first_name} is back in the queue`, { link: { label: 'Open', href: href(`/p/${c.lead.id}`) } });
            }
          } catch (e) { toast(errMsg(e)); }
        },
      });
      if (o === 'prefers_messages') {
        const ch = (extra?.channel as string) || 'whatsapp';
        setMsgKey(ch === 'whatsapp' ? 'W5' : 'E3');
        setSheet(ch === 'whatsapp' ? 'wa' : 'email');
        return;
      }
      if (r.offer && r.offer.kind === 'whatsapp' && c.lead.allowed.whatsapp) { setMsgKey(r.offer.template_key); setSheet('offer'); return; }
      scheduleAdvance();
    } catch (e) {
      // Only the details sheet maps field errors and duplicates back to its rows; everything else is a toast
      // (rethrowing from a one-tap outcome left an unhandled rejection and no message).
      if (o === 'got_details' && e instanceof ApiError && (e.code === 'validation_failed' || e.code === 'duplicate')) throw e;
      if (isConflict(e)) { setConflict(true); setSheet(null); return; }
      if (e instanceof ApiError && e.code === 'lock_held') { setLockLost(true); setSheet(null); return; }
      toast(errMsg(e));
    }
  };

  const choose = (o: Outcome) => {
    if (!card || logged) return;
    if (NEEDS_DIAL.has(o) && !dial && !otherPhone) {
      // "Rang from another phone?" is a call too: offered only when a call is allowed now (what they said, stop or
      // not interested, can always be logged).
      const recordOnly = o === 'stop' || o === 'not_interested';
      if (!recordOnly && (refused || !card.lead.allowed.call || !open)) {
        toast(refused || card.lead.allowed.reasons.call || `Calls open at ${calling?.start ?? '08:00'}.`);
        return;
      }
      setPending(o); setSheet('other'); return;
    }
    route(o);
  };
  const route = (o: Outcome) => {
    switch (o) {
      case 'no_answer': case 'voicemail': setSheet(null); void submit(o); break;
      case 'callback': setSheet('callback'); break;
      case 'got_details': setFocusFamily(false); setSheet('details'); break;
      case 'wrong_number': setSheet('wrong'); break;
      case 'not_interested': setSheet('notint'); break;
      case 'prefers_messages': setSheet('prefers'); break;
      case 'skip': setSheet('skip'); break;
      case 'ask_hamza': setAskPrefill(''); setSheet('ask'); break;
      case 'stop': setSheet('stop'); break;
    }
  };

  useKeys((e) => {
    if (document.querySelector('.layer')) return; // a sheet has the keyboard
    if (typing(e) || e.altKey || e.metaKey) return;
    const k = e.key;
    if (k === 'Enter' && logged) { e.preventDefault(); advance(); return; }
    if (e.ctrlKey) return;
    if ((k === 'u' || k === 'U') && runUndo()) { e.preventDefault(); return; }
    if (k === '?') { e.preventDefault(); setSheet('keys'); return; }
    if (k === 'Escape') { go('/calls'); return; }
    if (k === 'n' || k === 'N') { e.preventDefault(); if (phase !== 'card' || logged) advance(); return; }
    if (phase !== 'card' || !card || logged) return;
    const lead = card.lead;
    if (k === 'c' || k === 'C') { e.preventDefault(); if (lead.allowed.call) void call(); return; }
    if (k === 'w' || k === 'W') { e.preventDefault(); if (lead.allowed.whatsapp && open) { setMsgKey(card.why_now.tier === 'T5' ? 'W2' : undefined); setSheet('wa'); } return; }
    if (k === 'e' || k === 'E') { e.preventDefault(); if (lead.allowed.email) { setMsgKey(undefined); setSheet('email'); } return; }
    const pad = OUTCOMES.find((x) => x.key === k);
    if (pad) { e.preventDefault(); choose(pad.o); return; }
    if (k === 'm' || k === 'M') { e.preventDefault(); choose('prefers_messages'); return; }
    if (k === 'ArrowRight') { e.preventDefault(); choose('skip'); return; }
    if (k === '@') { e.preventDefault(); choose('ask_hamza'); return; }
    if (k === 'x' || k === 'X') { e.preventDefault(); choose('stop'); return; }
  }, desktop);

  const toggleScript = (v: boolean) => { setScriptOpen(v); try { localStorage.setItem('kd.scriptPane', v ? 'open' : 'closed'); } catch { /* fine */ } };
  const total = queue.data?.total ?? card?.total ?? 0;

  // ------------------------------------------------------------ the queue pane (desktop)
  const queuePane = desktop ? (
    <aside class="call-queue" aria-label="Queue">
      <div class="between"><h2 class="eyebrow">Ring next{card ? ` · ${card.position} of ${card.total}` : total ? ` · ${total}` : ''}</h2></div>
      <CallingPill calling={calling} />
      <ul class="stack-sm" aria-label="Who's next">
        {(queue.data?.rows || []).slice(0, 12).map((r) => {
          const cur = card && r.lead.id === card.lead.id;
          return (
            <li key={r.lead.id} class={`qrow${cur ? ' current' : ''}${r.lead.lock && !r.lead.lock.mine ? ' locked' : ''}`} aria-current={cur ? 'true' : undefined}>
              <div class="between"><span class="row-name ellipsis">{r.lead.name}</span>{r.lead.next_step?.type === 'callback' && r.lead.next_step.at ? <span class="tnum small">{time(r.lead.next_step.at)}</span> : null}</div>
              {r.lead.lock && !r.lead.lock.mine
                ? <span class="status st-chrome"><Glyph name="live" />{r.lead.lock.user.name} is on this call</span>
                : <div class={`why${r.why_now.late ? ' late' : ''}`}>{r.why_now.text}</div>}
            </li>
          );
        })}
      </ul>
      {total > 12 ? <p class="meta">… {total - 12} more</p> : null}
      {queue.data?.hidden_count ? (
        <button type="button" class="btn btn-quiet" onClick={() => setSheet('hidden')}>Hidden right now: {queue.data.hidden_count}<Icon name="chevron-right" size={16} /></button>
      ) : null}
      <div class="spacer" />
      {phase === 'card' ? <Btn kind="secondary" icon="pause" onClick={pause}>Pause ringing</Btn> : null}
    </aside>
  ) : null;

  // ------------------------------------------------------------ states without a card
  if (phase !== 'card' || !card) {
    let body;
    if (phase === 'loading') body = <div class="stack"><p class="meta" aria-busy="true">Finding the next person…</p><Skeleton kind="call" /></div>;
    else if (phase === 'error' && error) body = <LoadError error={error} retry={() => claim()} />;
    else if (phase === 'paused') {
      const s = stats.current;
      body = (
        <div class="card pad summary-card stack">
          <h2 class="display">Ringing paused</h2>
          <p class="section-title tnum">{s.rung} rung · {s.reached} reached · {s.details} details taken · {s.callbacks} call-backs booked.</p>
          <div class="row-wrap">
            <Btn kind="primary" size="lg" icon="phone" keyHint="N" onClick={() => claim()}>Start ringing again</Btn>
            <a class="btn btn-secondary btn-lg" href={href('/calls')}>Back to Calls</a>
          </div>
        </div>
      );
    } else if (phase === 'practice_done') {
      body = (
        <Empty title="Practice done" text="That's the whole loop. Nothing rang anyone, and nothing went to Dentally."
          action={<div class="row-wrap">
            <a class="btn btn-secondary" href={href('/calls')}>Back to Calls</a>
            {isOwner() ? <Btn kind="secondary" onClick={async () => { try { await api.practiceReset(); toast('Practice Patient reset for the next starter'); } catch (e) { toast(errMsg(e)); } }}>Reset the Practice Patient</Btn> : null}
          </div>} />
      );
    } else if (phase === 'closed') {
      body = <Empty title={msg || `Calls open at ${calling?.start ?? '08:00'}.`} text="You can still read and add notes, and the lists are open." action={<a class="btn btn-secondary" href={href('/people')}>Open People</a>} />;
    } else {
      const [t, rest] = splitSentence(msg);
      body = <Empty title={t} text={rest || undefined} action={<a class="btn btn-secondary" href={href('/people?list=family-to-get')}>Family names list</a>} />;
    }
    const sk = phase === 'loading' && wide && scriptOpen;
    return (
      <div class={`call${sk ? ' with-script' : ''}`}>
        {queuePane}
        <section class="call-center">
          {!desktop ? <div class="callmode-bar"><a class="iconbtn" href={href('/calls')} aria-label="Back to Calls"><Icon name="chevron-left" /></a><h1>Ring next</h1></div> : null}
          <div class="call-scroll">{body}</div>
        </section>
        {sk ? <aside class="call-script"><Skeleton kind="card" label="Loading What to say" /></aside> : null}
        {sheet === 'hidden' ? <HiddenSheet onClose={() => setSheet(null)} /> : null}
      </div>
    );
  }

  // ------------------------------------------------------------ the card
  const lead = card.lead;
  const t5 = card.why_now.tier === 'T5';
  const tryN = (lead.tries?.since_reached ?? 0) + 1;
  const last = card.history.find((h) => h.kind === 'call_out');
  const pad = (
    <div class={dial || otherPhone ? '' : 'dim'}>
      <h2 class="eyebrow">What happened?{!dial ? <span class="meta"> · Press Call first. These work after the call.</span> : resumed ? <span class="meta"> · rang {time(dial.started_at)}, log what happened</span> : null}</h2>
      {away ? <p class="meta">{away}</p> : null}
      <div class="outcomes" role="group" aria-label="Outcome">
        {OUTCOMES.map((x) => (
          <button type="button" key={x.o} class={`outcome${x.cls ? ' ' + x.cls : ''}`} onClick={() => choose(x.o)} disabled={!!logged}>
            <span class="kbd">{x.key}</span>{x.label}
          </button>
        ))}
      </div>
      <div class="outcome-secondary">
        <button type="button" class="textbtn" onClick={() => choose('prefers_messages')} disabled={!!logged}>Prefers messages <span class="kbd">M</span></button>
        <button type="button" class="textbtn" onClick={() => choose('skip')} disabled={!!logged}>Skip <span class="kbd">→</span></button>
        <button type="button" class="textbtn" onClick={() => choose('ask_hamza')} disabled={!!logged}>Ask Hamza <span class="kbd">@</span></button>
        <button type="button" class="textbtn st-bad" onClick={() => choose('stop')} disabled={!!logged}>They said stop <span class="kbd">X</span></button>
        {dial && !logged ? <button type="button" class="textbtn" onClick={abandon}>I didn't ring after all</button> : null}
      </div>
    </div>
  );
  const callBtn = !lead.allowed.call
    ? <RuledBtn reason={lead.allowed.reasons.call || 'Calls are off'} size="lg" />
    : !open ? <RuledBtn reason={`Calls open at ${calling?.start ?? '08:00'}`} icon="clock" size="lg" />
    : <Btn kind={t5 ? 'secondary' : 'primary'} size="lg" icon="phone" keyHint="C" onClick={() => call('main')} disabled={!!logged}>Call <span class="phone-no">{lead.phone}</span></Btn>;
  const waBtn = !lead.allowed.whatsapp
    ? (lead.allowed.reasons.whatsapp ? <RuledBtn reason={lead.allowed.reasons.whatsapp} /> : null)
    : !open ? <RuledBtn reason={`WhatsApp from ${calling?.start ?? '08:00'}`} icon="clock" />
    : <Btn kind={t5 ? 'primary' : 'secondary'} size={t5 ? 'lg' : undefined} icon="message-circle" keyHint="W" onClick={() => { setMsgKey(t5 ? 'W2' : undefined); setSheet('wa'); }}>WhatsApp</Btn>;

  return (
    <div class={`call${wide && scriptOpen ? ' with-script' : ''}`}>
      {queuePane}
      <section class="call-center" aria-label={`Calling ${lead.name}`}>
        {!desktop ? (
          <div class="callmode-bar">
            <a class="iconbtn" href={href('/calls')} aria-label="Back to Calls"><Icon name="chevron-left" /></a>
            <h1>Ring next · {card.position} of {card.total}</h1>
            <button type="button" class="btn btn-quiet" onClick={() => choose('skip')}>Skip<Icon name="chevron-right" size={16} /></button>
          </div>
        ) : null}
        <div class="call-scroll stack" key={lead.id}>
          {card.practice ? <Banner kind="info" icon="sparkles">Practice Patient: every button works, but nothing rings anyone or reaches Dentally.</Banner> : null}
          {lockLost ? <Banner kind="lock" glyph="live" actions={<Btn kind="secondary" size="sm" onClick={() => claim({ lead_id: lead.id })}>Try again</Btn>}>Your hold on {lead.first_name} ran out. Someone else may have them now.</Banner> : null}
          {conflict ? <Banner kind="info" glyph="dup" actions={<Btn kind="secondary" size="sm" onClick={() => claim({ lead_id: lead.id })}>Reload</Btn>}>Someone else just updated {lead.first_name}. Nothing was overwritten.</Banner> : null}
          {logged ? (
            <Banner kind="ok" glyph="got" actions={desktop ? <Btn kind="secondary" size="sm" keyHint="Enter" onClick={advance}>Next now</Btn> : <Btn kind="secondary" size="sm" onClick={advance}>Next now</Btn>}>{logged.toast}</Banner>
          ) : null}
          <div class="between">
            <div>
              <h2 class="person-name">{lead.name}{lead.age !== null ? <span class="muted"> · {lead.age}</span> : null}</h2>
              <p class="meta">Household of {lead.household_size} · signed up {day(lead.signed_up_at)}{tryN > 1 ? ` · ${ordinal(tryN)} try` : ''}</p>
            </div>
            {desktop && !(wide && scriptOpen) ? <Btn kind="secondary" icon="message-square-text" onClick={() => (wide ? toggleScript(true) : setSheet('script'))}>Say</Btn> : null}
          </div>
          <div class="row-wrap"><span class="call-phone">{lead.phone}</span>
            {desktop && lead.phone ? <button type="button" class="iconbtn" aria-label="Copy number" title="Copy number" onClick={() => copyText((lead.phone || '').replace(/\s/g, ''), 'Number copied')}><Icon name="copy" /></button> : null}
            <span class="meta">{lead.phone_type}{lead.postcode ? ` · ${lead.postcode.split(' ')[0]}` : ''} · {SOURCE[lead.source]}{lead.ad_name ? ` · ${lead.ad_name}` : ''}</span></div>
          <div class={`whynow${card.why_now.late ? ' late' : ''}`}>
            <div class="eyebrow">Why now</div>
            <div class="text">{card.why_now.text}</div>
          </div>
          <div>
            <h3 class="eyebrow">Still needed</h3>
            {lead.needs.length ? <NeedChips needs={lead.needs} names /> : <p class="small">Nothing missing.</p>}
          </div>
          <div>
            <h3 class="eyebrow">Household{lead.form.people ? ` (${lead.form.people === 4 ? '4+' : lead.form.people} on form)` : ''}</h3>
            <Household lead={lead} persons={card.persons} />
          </div>
          <div>
            <h3 class="eyebrow">Before</h3>
            {card.history.length ? (
              <ul class="small">
                {card.history.slice(0, 5).map((h) => (
                  <li key={h.id} class={h.undone ? 'strike' : ''}>{h.claude ? <Glyph name="claude" tone="info" /> : null} {h.claude ? 'Automatic' : h.actor.name} · {plainWords(h.label)} · <span class="meta">{dayTime(h.at)}</span></li>
                ))}
              </ul>
            ) : <p class="small">No contact yet.</p>}
            {last?.band ? <p class="meta">Last try: {BAND_SHORT[last.band]}</p> : null}
          </div>
          <div>
            <h3 class="eyebrow">Automatic messages</h3>
            <p class="small"><Glyph name="claude" tone="info" /> {lead.claude.will.length ? lead.claude.will.map((w) => plainWords(w.label)).join(' · ') : 'Nothing queued'} · {plainWords(lead.claude.text_label)}</p>
          </div>
          {!desktop ? (
            <button type="button" class="btn btn-secondary btn-block" onClick={() => setSheet('script')}><Icon name="message-square-text" />What to say</button>
          ) : null}
        </div>
        <div class="call-bar">
          <div class="call-bar-row">
            {t5 ? waBtn : callBtn}
            {lead.alt_contact && lead.allowed.call && open && !t5 ? <Btn kind="secondary" icon="phone" onClick={() => call('alt')} disabled={!!logged}>Call {lead.alt_contact.name}</Btn> : null}
            {t5 ? callBtn : waBtn}
            {desktop && lead.allowed.email ? <Btn kind="secondary" icon="mail" keyHint="E" onClick={() => { setMsgKey(undefined); setSheet('email'); }}>Email</Btn> : null}
            {!desktop ? <Btn kind="secondary" onClick={() => setSheet('outcome')} disabled={!!logged}>What happened</Btn> : null}
          </div>
          {desktop ? pad : null}
        </div>
      </section>
      {wide && scriptOpen ? (
        <aside class="call-script" aria-label="What to say">
          <div class="between"><span /><button type="button" class="iconbtn" aria-label="Close What to say" onClick={() => toggleScript(false)}><Icon name="panel-right-close" /></button></div>
          <ScriptPanel script={card.script} leadId={lead.id} onAskHamza={(p) => { setAskPrefill(p); setSheet('ask'); }} onFamily={() => { setFocusFamily(true); setSheet('details'); }} />
        </aside>
      ) : null}

      {/* ------------------------------------------------------------ sheets */}
      {sheet === 'outcome' ? (
        <Sheet title={`How did it go with ${lead.first_name}?`} onClose={() => setSheet(null)} variant="bottom">
          <div class="stack">
            {away ? <p class="meta">{away}</p> : dial ? <p class="meta">Rang {time(dial.started_at)}{resumed ? ' · log what happened' : ''}</p> : null}
            <div class="outcomes">
              {OUTCOMES.map((x) => (
                <button type="button" key={x.o} class={`outcome${x.cls ? ' ' + x.cls : ''}`} onClick={() => choose(x.o)}><span class="kbd">{x.key}</span>{x.label}</button>
              ))}
            </div>
            <div class="outcome-secondary">
              <button type="button" class="textbtn" onClick={() => choose('prefers_messages')}>Prefers messages</button>
              <button type="button" class="textbtn" onClick={() => choose('ask_hamza')}>Ask Hamza</button>
              <button type="button" class="textbtn" onClick={() => choose('skip')}>Skip</button>
            </div>
            <Btn kind="danger" block icon="ban" onClick={() => choose('stop')}>They said stop</Btn>
            {dial ? <button type="button" class="textbtn" onClick={abandon}>I didn't ring after all</button> : null}
          </div>
        </Sheet>
      ) : null}
      {sheet === 'other' && pending ? (
        <Sheet title="Rang from another phone?" onClose={() => { setSheet(null); setPending(null); }} variant="center"
          foot={<><Btn kind="secondary" onClick={() => { setSheet(null); setPending(null); }}>Cancel</Btn><Btn kind="secondary" data-autofocus onClick={() => { otherPhoneRef.current = true; setOtherPhone(true); const o = pending; setPending(null); route(o); }}>Yes, log it</Btn></>}>
          <p>You haven't pressed Call here. If you rang {lead.first_name} from another phone, log it and we'll note that.</p>
        </Sheet>
      ) : null}
      {sheet === 'callback' ? (
        <CallbackPicker leadId={lead.id} quick={card.callback_options} onClose={() => setSheet(dial ? (desktop ? null : 'outcome') : null)}
          onPick={(v) => submit('callback', { at: v.at, said: v.said })} />
      ) : null}
      {sheet === 'details' ? (
        <DetailsSheet lead={lead} persons={card.persons} mode="call" focusFamily={focusFamily} onClose={() => setSheet(null)}
          onSave={(save) => submit('got_details', { details: { ...save, dial_id: dial?.dial_id } })} />
      ) : null}
      {sheet === 'wrong' ? (
        <PromptSheet title="Wrong number" label="Who answered? (optional)" cta="Log wrong number" onClose={() => setSheet(null)}
          onSubmit={(v) => submit('wrong_number', v ? { who_answered: v } : {})} />
      ) : null}
      {sheet === 'notint' ? (
        <NotInterestedSheet onClose={() => setSheet(null)} onSubmit={(v) => submit('not_interested', v)} />
      ) : null}
      {sheet === 'prefers' ? (
        <Sheet title="Prefers messages" onClose={() => setSheet(null)} variant="bottom"
          foot={<>
            <Btn kind="secondary" icon="mail" disabled={!lead.allowed.email} onClick={() => submit('prefers_messages', { channel: 'email' })}>Email</Btn>
            <Btn kind="secondary" icon="message-circle" disabled={!lead.allowed.whatsapp} onClick={() => submit('prefers_messages', { channel: 'whatsapp' })}>WhatsApp</Btn>
          </>}>
          <p>How would {lead.first_name} like us to get in touch? The message opens straight after.</p>
          {!lead.allowed.whatsapp && lead.allowed.reasons.whatsapp ? <p class="meta">{lead.allowed.reasons.whatsapp}</p> : null}
          {!lead.allowed.email && lead.allowed.reasons.email ? <p class="meta">{lead.allowed.reasons.email}</p> : null}
        </Sheet>
      ) : null}
      {sheet === 'skip' ? <SkipSheet onClose={() => setSheet(null)} onSubmit={(v) => submit('skip', v)} /> : null}
      {sheet === 'ask' ? (
        <PromptSheet title="Ask Hamza" label="What do you need Hamza to answer?" initial={askPrefill} required cta="Send to Hamza" onClose={() => setSheet(null)}
          onSubmit={(v) => submit('ask_hamza', { note: v })} />
      ) : null}
      {sheet === 'stop' ? (
        <StopSheet name={lead.first_name} onClose={() => setSheet(null)} onConfirm={(v) => submit('stop', v)} />
      ) : null}
      {sheet === 'offer' ? (
        <OfferSheet template={logged?.offer?.template_key ?? msgKey} outcome={lastOutcome.current} onSend={() => setSheet('wa')} onSkip={() => { setSheet(null); scheduleAdvance(); }} />
      ) : null}
      {sheet === 'wa' ? (
        <WhatsAppFlow lead={lead} suggested={msgKey} onClose={() => { setSheet(null); if (logged) scheduleAdvance(); }} />
      ) : null}
      {sheet === 'email' ? (
        <EmailFlow lead={lead} suggested={msgKey} onClose={() => { setSheet(null); if (logged) scheduleAdvance(); }} />
      ) : null}
      {sheet === 'hidden' ? <HiddenSheet onClose={() => setSheet(null)} /> : null}
      {sheet === 'script' ? (
        <Sheet title="What to say" onClose={() => setSheet(null)} variant={desktop ? 'side' : 'bottom'}>
          <ScriptPanel script={card.script} leadId={lead.id} onAskHamza={(p) => { setAskPrefill(p); setSheet('ask'); }} onFamily={() => { setFocusFamily(true); setSheet('details'); }} />
        </Sheet>
      ) : null}
      {sheet === 'keys' ? <KeysSheet onClose={() => setSheet(null)} /> : null}
    </div>
  );
}

export function Household({ lead, persons }: { lead: LeadDetailLead; persons: QueueCard['persons'] }) {
  const ph = lead.placeholders || 0;
  return (
    <div class="household" role="list">
      {persons.map((p) => {
        const st = p.dentally.status;
        const cls = st === 'pending' ? 'going' : st === 'in_dentally' ? 'in' : st === 'error' ? 'error' : '';
        const label = `${p.first_name ?? ''} ${p.last_name ?? ''}`.trim();
        return (
          <div class="token" role="listitem" key={p.id} aria-label={`${label}${p.age !== null ? `, ${p.age}` : ''}, ${p.role === 'main' ? 'main' : p.is_child ? 'child' : 'adult'}`}>
            <span class={`disc ${cls}`}>
              {((p.first_name || '?')[0] + (p.last_name || '')[0]).toUpperCase()}
              {st === 'in_dentally' ? <Glyph name="in" tone="ok" /> : st === 'error' ? <Glyph name="error" tone="bad" /> : null}
            </span>
            <span class="tnum">{p.role === 'main' ? 'main' : p.age !== null ? p.age : '–'}</span>
          </div>
        );
      })}
      {Array.from({ length: ph }, (_, i) => (
        <div class="token" role="listitem" key={`ph${i}`} aria-label="Family member, name needed">
          <span class="disc placeholder"><Icon name="plus" size={16} /></span>
          <span>{ordinal(persons.length + i + 1)}</span>
        </div>
      ))}
    </div>
  );
}

/** The WhatsApp the server offers after an outcome: W1 after no answer, W2 when family is owed, W3 after a call-back. */
function OfferSheet({ template, outcome, onSend, onSkip }: { template?: string; outcome: Outcome | null; onSend: () => void; onSkip: () => void }) {
  useKeys((e) => {
    if (e.key === 'w' || e.key === 'W') { e.preventDefault(); onSend(); }
    if ((e.key === 'u' || e.key === 'U') && runUndo()) e.preventDefault(); // Undo closes this sheet and restores the card
  });
  const title = template === 'W2' ? "Send the 'family names' WhatsApp?" : template === 'W3' || template === 'W3B' ? "Send the 'call-back set' WhatsApp?" : "Send the free 'missed you' WhatsApp?";
  const body = template === 'W1' || !template ? (outcome === 'voicemail' ? 'The voicemail promised it.' : "It's free.") : "It's free.";
  return (
    <Sheet title={title} onClose={onSkip} variant="bottom"
      foot={<><Btn kind="secondary" onClick={onSkip} keyHint="Esc">Skip</Btn><Btn kind="secondary" icon="message-circle" keyHint="W" onClick={onSend} data-autofocus>Send WhatsApp</Btn></>}>
      <p>{body} A text would cost money.</p>
    </Sheet>
  );
}

function HiddenSheet({ onClose }: { onClose: () => void }) {
  const [rows, setRows] = useState<HiddenRow[] | null>(null);
  const [err, setErr] = useState<ApiError | null>(null);
  useEffect(() => { api.queueHidden().then((r) => setRows(r.rows)).catch((e) => setErr(e)); }, []);
  return (
    <Sheet title="Hidden right now" onClose={onClose} variant="side">
      {err ? <LoadError error={err} /> : !rows ? <Skeleton /> : !rows.length ? <p>Nobody is hidden.</p> : (
        <div class="rows">
          {rows.map((r) => (
            <a key={r.lead.id} class="prow" href={href(`/p/${r.lead.id}`)} onClick={onClose}>
              <div class="grow"><div class="row-name">{r.lead.name}</div><div class="meta">{r.text}</div></div>
              <Icon name="chevron-right" class="chev" />
            </a>
          ))}
        </div>
      )}
      <p class="meta">People skipped by a rule (Stop, cool-off, someone else's call, two tries today, Ask Hamza) and when they come back.</p>
    </Sheet>
  );
}

const KEYS: Array<[string, string]> = [
  ['N', 'Ring next / the next person'], ['C', 'Call'], ['W', 'WhatsApp (suggested message)'], ['E', 'Email (template)'],
  ['1–6', 'Outcomes'], ['M', 'Prefers messages'], ['→', 'Skip (reason needed)'], ['@', 'Ask Hamza'], ['X', 'They said stop (confirm)'],
  ['U', 'Undo (while the toast shows)'], ['Enter / Ctrl+Enter', 'Read back / save and next'], ['Esc', 'Close the sheet or call screen'],
  ['/ or Ctrl+K', 'Search'], ['?', 'Show all keys'],
];
function KeysSheet({ onClose }: { onClose: () => void }) {
  return (
    <Sheet title="Keys" onClose={onClose} variant="center">
      <table class="dt"><tbody>{KEYS.map(([k, d]) => <tr key={k}><td><span class="kbd">{k}</span></td><td>{d}</td></tr>)}</tbody></table>
      <p class="meta">Keys are optional. Every one is also a button.</p>
    </Sheet>
  );
}
