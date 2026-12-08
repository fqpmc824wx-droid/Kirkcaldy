// Person page (DESIGN.md §4.6, CONTRACT §9.4–§9.22): household cards with masked DOB/address and a
// logged Show, the timeline with ◆ Claude, banners, the opener meter, Send a text (via Claude and
// Dentally), phone health, next step, Stop (buttons removed), optimistic concurrency.
import { useEffect, useMemo, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError, http } from '../api/client';
import type { Activity, LeadBanner, LeadDetail, LeadDetailLead, NextStepType, Person, Stage, StopChannel } from '../api/types';
import {
  Banner, Btn, DentallyStatusChip, Empty, Field, Glyph, Icon, LoadError, NeedChips, Pick, RuledBtn, Sheet, Skeleton, copyText, toast,
} from '../ui/kit';
import { usePoll, useDesktop, randomId } from '../lib/hooks';
import { go, href } from '../lib/router';
import { can, isOwner, meStore } from '../lib/state';
import { BAND, BAND_SHORT, FIXED_TAGS, NEXT_TYPE, SOURCE, STAGE, plainWords, relWord } from '../lib/labels';
import { dayTime, fullDate, serverNow, time, ymd, londonToIso } from '../lib/time';
import {
  CallbackPicker, EmailFlow, NotInterestedSheet, PromptSheet, StopSheet, UnstopSheet, WhatsAppFlow, callingOpen, errMsg, HoldPill, isConflict, toastWithUndo,
} from './common';
import { DetailsSheet } from './details';
import { ToldUs, TrackerChecks } from './toldus';
import { DentallyId, FormAnswers, OpenQuestions, peopleWord } from './patientfile';
import { TextPanel } from './texts';
import { shellStore } from '../lib/state';
import { useStore } from '../lib/store';

type PSheet = null | 'wa' | 'email' | 'stop' | 'unstop' | 'next' | 'callback' | 'details' | 'addmember' | 'fix' | 'ask' | 'menu' | 'lost' | 'hold'
  | 'inbound' | 'in-callback' | 'in-details' | 'in-prefers' | 'in-notint' | 'in-stop' | 'in-question' | 'contact' | 'stage';

const HISTORY_FILTERS: Array<[string, string, (a: Activity) => boolean]> = [
  ['all', 'All', () => true],
  ['calls', 'Calls', (a) => a.kind === 'call_out' || a.kind === 'call_in'],
  ['claude', 'Automatic', (a) => a.claude],
  ['replies', 'Replies', (a) => a.kind === 'reply'],
];

export function PersonPage({ id, query }: { id: string; query: URLSearchParams }) {
  const poll = usePoll((bg) => api.lead(id, bg), [id], 30000);
  const desktop = useDesktop();
  const shell = useStore(shellStore);
  const viewId = useMemo(() => randomId(), [id]);
  const [sheet, setSheet] = useState<PSheet>(null);
  const [conflict, setConflict] = useState(false);
  const [fixPerson, setFixPerson] = useState<string | null>(null);
  const [older, setOlder] = useState<{ items: Activity[]; next: string | null } | null>(null);
  const [guard, setGuard] = useState<string | null>(null);
  const rang = query.get('rang');

  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="person" />;
  const d: LeadDetail = poll.data;
  const lead = d.lead;
  const calling = shell?.calling ?? meStore.get()?.practice?.calling;
  const open = callingOpen(calling);
  const stopCovers = (ch: 'call' | 'whatsapp' | 'email') => lead.stop.all || lead.stop[ch];
  const anyStop = lead.stop.all || lead.stop.call || lead.stop.whatsapp || lead.stop.email;
  const lockedByOther = lead.lock && !lead.lock.mine;

  /** Runs a write; a version conflict shows "Someone else just updated this. [Reload]". */
  const write = async (fn: () => Promise<unknown>, ok?: string): Promise<boolean> => {
    try { await fn(); if (ok) toast(ok); setConflict(false); await poll.reload(); return true; }
    catch (e) {
      if (isConflict(e)) { setConflict(true); setSheet(null); return false; }
      if (e instanceof ApiError && (e.code === 'validation_failed' || e.code === 'duplicate')) throw e;
      toast(errMsg(e)); return false;
    }
  };

  // ------------------------------------------------------------ action buttons (Stop removes, rules explain)
  const held = lead.hold_detail || null;
  const callBtn = stopCovers('call') ? null
    : held ? <RuledBtn reason="On hold – don't call" icon="hand" />
    : !lead.allowed.call ? <RuledBtn reason={lead.allowed.reasons.call || 'Calls are off'} />
    : !open && !lead.is_practice ? <RuledBtn reason={`Calls open at ${calling?.start ?? '08:00'}`} icon="clock" />
    : <Btn kind="primary" icon="phone" keyHint={desktop ? 'C' : undefined} onClick={() => go(`/calls?p=${lead.id}`)}>Call</Btn>;
  const waBtn = stopCovers('whatsapp') ? null
    : !lead.allowed.whatsapp ? (lead.allowed.reasons.whatsapp ? <RuledBtn reason={lead.allowed.reasons.whatsapp} /> : null)
    : !open && !lead.is_practice ? <RuledBtn reason={`WhatsApp from ${calling?.start ?? '08:00'}`} icon="clock" />
    : <Btn kind="secondary" icon="message-circle" onClick={() => setSheet('wa')}>WhatsApp</Btn>;
  const emailBtn = stopCovers('email') ? null
    : !lead.allowed.email ? (lead.allowed.reasons.email ? <RuledBtn reason={lead.allowed.reasons.email} /> : null)
    : <Btn kind="secondary" icon="mail" onClick={() => setSheet('email')}>Email</Btn>;
  const happenedBtn = lead.stop.all ? null : <Btn kind="secondary" onClick={() => go(`/calls?p=${lead.id}`)}>What happened</Btn>;

  const banners = renderBanners(d.banners, lead, {
    breakLock: () => write(() => api.breakLock(lead.id), 'Lock broken. Logged.'),
    unstop: () => setSheet('unstop'),
    askMerge: () => setSheet('ask'),
    compare: () => lead.duplicates[0] && go(`/p/${lead.duplicates[0].id}`),
  });

  const stageSel = (
    <label class="row">
      <span class="vh">Stage</span>
      <Pick value={lead.stage} label="Stage" options={(Object.keys(STAGE) as Stage[]).filter((s) => s !== 'booked' || lead.stage === 'booked').map((s) => [s, STAGE[s]] as const)} onChange={(s) => {
        if (s === lead.stage) return;
        if (s === 'lost') { setSheet('lost'); return; }
        void (async () => {
          try { const r = await api.setStage(lead.id, { stage: s, version: lead.version }); toastWithUndo(`Moved to ${STAGE[s]}`, r, poll.reload); setGuard(null); await poll.reload(); }
          catch (err) {
            if (isConflict(err)) setConflict(true);
            else if (err instanceof ApiError && err.code === 'not_allowed_now') setGuard(err.detail);
            else toast(errMsg(err));
          }
        })();
      }} />
    </label>
  );

  const header = (
    <header class="stack-sm person-header">
      <div class="person-head">
        <div class="grow">
          <h1 class="person-name">{lead.name}{lead.age !== null ? <span class="muted"> · {lead.age}</span> : null}<span class="meta"><span class="sep"> · </span>household of {lead.household_size}</span></h1>
          {lead.is_practice ? <span class="chip">Practice Patient</span> : null}
          <HoldPill on={!!held} />
          <SignUpLine lead={lead} persons={d.persons} />
        </div>
        {desktop ? <div class="row-wrap">{callBtn}{waBtn}{emailBtn}{happenedBtn}</div> : (
          <button type="button" class="iconbtn" aria-label="More actions" onClick={() => setSheet('menu')}><Icon name="ellipsis" /></button>
        )}
      </div>
      <div class="row-wrap small">
        {stageSel}
        <span class="meta tnum">{lead.stage_days}d</span>
        <span><span class="sep">· </span>Next: {lead.next_step && lead.next_step.type !== 'none' ? lead.next_step.label : 'nothing set'}{lead.next_step?.assigned_to ? ` · ${lead.next_step.assigned_to.name}` : ''}</span>
        {can('leads.write') && !lead.is_practice && (held || !lead.stop.all) ? (
          // V1.2 B9: the switch. On asks for the reason (required); off takes the hold off at once.
          <button type="button" class={`hold-switch${held ? ' on' : ''}`} role="switch" aria-checked={!!held}
            onClick={() => held ? write(() => api.patchLead(lead.id, { version: lead.version, hold: null }), 'Hold taken off. They are back on the call lists.') : setSheet('hold')}>
            <span class="knob" aria-hidden="true" />Hold – don't call
          </button>
        ) : null}
        {lead.owner?.id !== meStore.get()?.user.id ? (
          <button type="button" class="link" onClick={() => write(() => api.patchLead(lead.id, { version: lead.version, owner_user_id: meStore.get()?.user.id }), "You're looking after them now")}>Take it</button>
        ) : <span class="meta"><span class="sep">· </span>You're looking after them</span>}
      </div>
      <p class="small"><Glyph name="claude" tone="info" /> {willText(lead.claude.will)}</p>
    </header>
  );

  // What they've told us and the old tracker's checks (V1.2 F1, F3): edited in place, errors back to the editor.
  const canNote = can('leads.write') && !lead.is_practice;
  const saveNote = async (b: Record<string, unknown>, done: string) => {
    await api.patchLead(lead.id, { version: lead.version, ...b }); toast(done); setConflict(false); await poll.reload();
  };
  const stillNeeded = (
    <section aria-labelledby="sn-h">
      <h2 id="sn-h" class="eyebrow">Still needed</h2>
      {lead.needs.length ? <NeedChips needs={lead.needs} names /> : (lead.tracker_checks || []).length ? null : <p class="status st-plain st-ok"><Glyph name="in" tone="ok" />Nothing missing</p>}
      <TrackerChecks lead={lead} save={saveNote} canEdit={canNote} />
    </section>
  );
  const household = (
    <section aria-labelledby="hh-h" class="stack-sm">
      <h2 id="hh-h" class="eyebrow">Household{lead.form.people ? ` (${peopleWord(lead)} on form)` : ''}</h2>
      {d.persons.map((p) => <HouseholdCard key={p.id} p={p} viewId={viewId} onFix={() => { setFixPerson(p.id); setSheet('fix'); }} />)}
      {Array.from({ length: lead.placeholders || 0 }, (_, i) => (
        <div class="hcard placeholder" key={i}><div class="row-name">{d.persons.length + i + 1}{['st', 'nd', 'rd'][((d.persons.length + i + 1) % 10) - 1] || 'th'} person · {lead.family_slots?.[i] ? `${lead.family_slots[i]} · ` : ''}name needed</div>
          <div class="status st-plain st-info"><Glyph name="missing" tone="info" />Name and DOB still needed</div></div>
      ))}
      {can('details.write') ? (
        <div class="row-wrap">
          <Btn kind="secondary" icon="plus" size="sm" onClick={() => setSheet('addmember')}>Add family member</Btn>
          <Btn kind="secondary" size="sm" onClick={() => setSheet('details')}>Add details</Btn>
        </div>
      ) : null}
    </section>
  );
  const contact = (
    <section aria-labelledby="ct-h" class="stack-sm">
      <h2 id="ct-h" class="eyebrow">Contact</h2>
      <div class="row ct-row">
        <span class="grow"><span class="phone-no">{lead.phone || '—'}</span>
        <span class="meta">{lead.phone_type}</span>
        {lead.phone_status === 'wrong' ? <span class="status st-bad-soft"><Glyph name="wrong" tone="bad" />Wrong number</span>
          : lead.phone_status === 'ok' ? <Glyph name="in" tone="ok" /> : null}</span>
        {lead.phone && !anyStop ? <button type="button" class="iconbtn" aria-label="Copy number" title="Copy number" onClick={() => copyText((lead.phone || '').replace(/\s/g, ''), 'Number copied')}><Icon name="copy" /></button> : null}
      </div>
      <div class="row ct-row">
        <span class="grow"><span>{lead.email || 'No email'}</span>
        {lead.email_status === 'bounced' ? <span class="status st-bad-soft"><Glyph name="error" tone="bad" />Bounced</span> : lead.email ? <Glyph name="in" tone="ok" /> : null}</span>
        {lead.email ? <button type="button" class="iconbtn" aria-label="Copy email" title="Copy email" onClick={() => copyText(lead.email || '', 'Email copied')}><Icon name="copy" /></button> : null}
      </div>
      <div class="row-wrap">
        <span>Other contact: {lead.alt_contact ? <>{lead.alt_contact.name} · <span class="phone-no">{lead.alt_contact.phone}</span></> : '–'}</span>
        {can('leads.write') ? <Btn kind="quiet" size="sm" onClick={() => setSheet('contact')}>{lead.alt_contact ? 'Change' : 'Add'}</Btn> : null}
      </div>
      <p class="small">Prefers: {lead.preferred_channel ? { call: 'a call', whatsapp: 'WhatsApp', email: 'email' }[lead.preferred_channel] : '–'}</p>
      <p class="small">Allowed: {(['call', 'whatsapp', 'email'] as const).map((c) => (
        <span key={c} class={lead.allowed[c] ? 'st-ok' : 'st-bad'}>{lead.allowed[c] ? '✓' : '✕'} {c === 'call' ? 'call' : c === 'whatsapp' ? 'WA' : 'email'} </span>
      ))}</p>
      {!lead.stop.all && can('stop.set') ? <Btn kind="danger" icon="ban" onClick={() => setSheet('stop')}>They said stop</Btn> : null}
    </section>
  );
  const allHistory = [...d.history, ...(older?.items || [])];
  const historyEl = <History items={allHistory} leadId={lead.id} onNote={poll.reload} background={lead.background_notes} backgroundOld={lead.background_notes_old}
    more={(older ? older.next : d.history_next) ? async () => {
      try {
        const r = await api.leadHistoryBefore(lead.id, (older ? older.next : d.history_next)!);
        setOlder({ items: [...(older?.items || []), ...r.history], next: r.history_next });
      } catch (e) { toast(errMsg(e)); }
    } : undefined} />;
  const nextPanel = (
    <section class="card pad stack-sm" aria-labelledby="ns-h">
      <h2 id="ns-h" class="eyebrow">Next step</h2>
      <p class="row-name">{lead.next_step && lead.next_step.type !== 'none' ? lead.next_step.label : 'Nothing set'}</p>
      {lead.next_step?.said ? <p class="small patient-words">"{lead.next_step.said}"</p> : null}
      {lead.next_step?.note ? <p class="small">{lead.next_step.note}</p> : null}
      {can('leads.write') && !lead.stop.all ? (
        <div class="row-wrap">
          <Btn kind="secondary" size="sm" onClick={() => setSheet('next')}>Change</Btn>
          {lead.next_step && lead.next_step.type !== 'none' ? (
            <Btn kind="quiet" size="sm" onClick={() => write(async () => { const r = await api.setNextStep(lead.id, { version: lead.version, type: 'none' }); toastWithUndo('Next step cleared', r, poll.reload); })}>Clear</Btn>
          ) : null}
        </div>
      ) : null}
      <p class="small tnum">Tries {lead.attempts.total}{lead.attempts.bands_tried.length ? ` · ${lead.attempts.bands_tried.map((b) => BAND_SHORT[b]).join(', ')}` : ''}</p>
      {lead.attempts.try_next ? <p class="small">Try next: {lead.attempts.try_next}</p> : null}
      {lead.attempts.voicemail_left_at ? <p class="small">Voicemail left {dayTime(lead.attempts.voicemail_left_at)}</p> : null}
    </section>
  );
  const claudePanel = <ClaudePanel lead={lead} />;
  // Stop removes contact buttons rather than greying them (§1 rule 3): no text panel at all then.
  const textPanel = lead.stop.all || !lead.texts || !can('texts.send') || !isOwner() ? null : <TextPanel lead={lead} onChange={poll.reload} />;
  // B7 (owner, after a re-auth): one person's data as a file, or Erase with their name typed to confirm (CONTRACT §9.30–9.32):
  // the whole sign-up, or one family member by their first name. The server sets the reason ('retention' while the 6-month
  // review flag is open, else 'asked').
  const privacy = async () => {
    const n = prompt(`Type EXPORT for their data, ${lead.name} to erase them and their family, or one member's first name.`);
    if (!n) return;
    try {
      if (n === 'EXPORT') {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([JSON.stringify(await http.post(`/api/leads/${lead.id}/export`, { reason: prompt('Why? (for the log)') }))]));
        a.download = lead.id + '.json';
        a.click();
      } else { alert('Erased. Still to do:\n' + (await http.post<{ still_to_do: string[] }>(`/api/leads/${lead.id}/erase`, { confirm: n })).still_to_do.join('\n')); go('/people'); }
    } catch (e) { toast(errMsg(e)); }
  };
  const signUp = (
    <section class="card pad stack-sm" aria-labelledby="su-h">
      <h2 id="su-h" class="eyebrow">Sign-up</h2>
      <dl class="kv">
        <dt>When</dt><dd>{fullDate(lead.sign_up.at)} {time(lead.sign_up.at)}</dd>
        <dt>Where</dt><dd>{SOURCE[lead.sign_up.source]}{lead.sign_up.ad_name ? ` · ${lead.sign_up.ad_name}` : ''}</dd>
        <dt>Who it's for</dt><dd>{lead.form.who_for ? { adult: 'Adult', child: 'Child', family: 'Family' }[lead.form.who_for] : '–'}{lead.form.people ? ` · ${peopleWord(lead)} people` : ''}</dd>
        <dt>Registered elsewhere</dt><dd>{lead.form.registered_elsewhere ? { yes: 'Yes', no: 'No', not_sure: 'Not sure' }[lead.form.registered_elsewhere] : '–'}</dd>
        <dt>Consent</dt><dd>{consentLabel(lead.consent.source)}{lead.consent.at ? ` ${dayTime(lead.consent.at)}` : ''}</dd>
        <dt>Marketing opt-in</dt><dd>{lead.consent.marketing_opt_in ? 'Yes' : 'No'}</dd>
      </dl>
      <Tags lead={lead} write={write} />
      {can('erase') ? <Btn kind="quiet" size="sm" onClick={privacy}>Export or erase</Btn> : null}
    </section>
  );
  const flagsPanel = d.flags.length ? (
    <section class="card pad stack-sm"><h2 class="eyebrow">Open flags</h2>
      <ul class="stack-sm">{d.flags.map((f) => <li key={f.id} class="small">{plainWords(f.text)}</li>)}</ul>
    </section>
  ) : null;

  const topBanners = (
    <div class="banners">
      {rang ? <Banner kind="info" icon="phone-incoming" actions={<Btn kind="secondary" size="sm" onClick={() => setSheet('inbound')}>Log the call</Btn>}>They rang us · {time(new Date(Number(rang) || Date.now()))}</Banner> : null}
      {held ? (
        <Banner kind="warn" icon="hand" actions={can('leads.write') ? <>
          <Btn kind="secondary" size="sm" onClick={() => setSheet('hold')}>Change reason</Btn>
          <Btn kind="secondary" size="sm" onClick={() => write(() => api.patchLead(lead.id, { version: lead.version, hold: null }), 'Hold taken off. They are back on the call lists.')}>Take off hold</Btn>
        </> : undefined}>
          <b>On hold – don't call.</b> {held.reason || ''}<span class="meta"> · since {dayTime(held.at)}{held.by?.name ? ` · ${held.by.name}` : ''}</span>
        </Banner>
      ) : null}
      {conflict ? <Banner kind="info" glyph="dup" actions={<Btn kind="secondary" size="sm" onClick={() => { setConflict(false); void poll.reload(); }}>Reload</Btn>}>Someone else just updated this. Nothing was overwritten.</Banner> : null}
      {guard ? <Banner kind="warn" glyph="late" actions={<Btn kind="secondary" size="sm" onClick={() => { setGuard(null); setSheet('details'); }}>Open Got details</Btn>}>{guard}</Banner> : null}
      {banners}
    </div>
  );

  return (
    <div class="stack">
      {desktop ? <a class="backlink" href={href('/people')}><Icon name="chevron-left" size={16} />People</a> : null}
      {header}
      <ToldUs lead={lead} canEdit={canNote} save={saveNote} checks={false} />
      <OpenQuestions lead={lead} canEdit={canNote} onDone={poll.reload} />
      {topBanners}
      {desktop ? (
        <div class="person-cols">
          <div class="stack-lg">{stillNeeded}<FormAnswers lead={lead} />{household}{contact}</div>
          <div class="card pad">{historyEl}</div>
          <div class="stack">{nextPanel}{textPanel}{claudePanel}{flagsPanel}{signUp}</div>
        </div>
      ) : (
        <div class="stack-lg">
          {stillNeeded}
          <FormAnswers lead={lead} />
          {household}
          <details class="collapse card pad"><summary>Contact<Icon name="chevron-right" /></summary>{contact}</details>
          {nextPanel}
          {textPanel ? <details class="collapse card pad"><summary>Send a text<Icon name="chevron-right" /></summary>{textPanel}</details> : null}
          <details class="collapse card pad"><summary>Sign-up<Icon name="chevron-right" /></summary>{signUp}</details>
          <details class="collapse card pad" open><summary>History<Icon name="chevron-right" /></summary>{historyEl}</details>
          <details class="collapse card pad"><summary>Automatic messages<Icon name="chevron-right" /></summary>{claudePanel}</details>
          {!lead.stop.all ? (
            <div class="sticky-actions">{callBtn}{waBtn || emailBtn}{happenedBtn}</div>
          ) : null}
        </div>
      )}
      {lockedByOther ? null : null}

      {/* ------------------------------------------------------------ sheets */}
      {sheet === 'menu' ? (
        <Sheet title={lead.name} onClose={() => setSheet(null)} variant="bottom">
          <ul class="more-list">
            <li><button type="button" onClick={() => setSheet('stage')}><Icon name="columns-3" />Move stage</button></li>
            {can('details.write') ? <li><button type="button" onClick={() => setSheet('addmember')}><Icon name="users" />Add family</button></li> : null}
            {can('leads.write') && !lead.stop.all ? <li><button type="button" onClick={() => setSheet('next')}><Icon name="calendar-clock" />Set next step</button></li> : null}
            {can('leads.write') && !lead.is_practice && !lead.stop.all ? <li><button type="button" onClick={() => setSheet('hold')}><Icon name="hand" />{held ? 'Change hold reason' : "Hold – don't call"}</button></li> : null}
            {emailBtn ? <li><button type="button" onClick={() => setSheet('email')}><Icon name="mail" />Email</button></li> : null}
            <li><button type="button" onClick={() => setSheet('ask')}><Icon name="at-sign" />Ask Hamza</button></li>
            {!lead.stop.all && can('stop.set') ? <li><button type="button" class="st-bad" onClick={() => setSheet('stop')}><Icon name="ban" />They said stop</button></li> : null}
            {anyStop && can('stop.undo') ? <li><button type="button" onClick={() => setSheet('unstop')}><Icon name="undo-2" />Undo Stop (owner)</button></li> : null}
          </ul>
        </Sheet>
      ) : null}
      {sheet === 'stage' ? (
        <Sheet title="Move to…" onClose={() => setSheet(null)} variant="bottom">
          <ul class="more-list">
            {(Object.keys(STAGE) as Stage[]).filter((s) => s !== 'booked' && s !== lead.stage).map((s) => (
              <li key={s}><button type="button" onClick={async () => {
                if (s === 'lost') { setSheet('lost'); return; }
                setSheet(null);
                try { const r = await api.setStage(lead.id, { stage: s, version: lead.version }); toastWithUndo(`Moved to ${STAGE[s]}`, r, poll.reload); await poll.reload(); }
                catch (err) { if (isConflict(err)) setConflict(true); else if (err instanceof ApiError && err.code === 'not_allowed_now') setGuard(err.detail); else toast(errMsg(err)); }
              }}>{STAGE[s]}</button></li>
            ))}
          </ul>
        </Sheet>
      ) : null}
      {sheet === 'lost' ? (
        <NotInterestedSheet title="Not going ahead" onClose={() => setSheet(null)} onSubmit={async (v) => {
          if (await write(async () => { const r = await api.setStage(lead.id, { stage: 'lost', version: lead.version, lost_reason: v.reason, lost_note: v.note, no_more_contact: v.no_more_contact }); toastWithUndo('Moved to Not going ahead', r, poll.reload); })) setSheet(null);
        }} />
      ) : null}
      {sheet === 'wa' ? <WhatsAppFlow lead={lead} onClose={() => setSheet(null)} onDone={poll.reload} /> : null}
      {sheet === 'email' ? <EmailFlow lead={lead} onClose={() => setSheet(null)} onDone={poll.reload} /> : null}
      {sheet === 'stop' ? (
        <StopSheet name={lead.first_name} onClose={() => setSheet(null)} onConfirm={async (v) => {
          if (await write(() => api.stop(lead.id, { version: lead.version, ...v }), 'Stop is on. The contact buttons are gone.')) { setSheet(null); window.scrollTo(0, 0); }
        }} />
      ) : null}
      {sheet === 'unstop' ? <UnstopSheet lead={lead} onClose={() => setSheet(null)} onDone={() => { setSheet(null); void poll.reload(); }} /> : null}
      {sheet === 'next' ? <NextStepSheet lead={lead} onClose={() => setSheet(null)} onCallback={() => setSheet('callback')}
        onSave={async (b) => { if (await write(async () => { const r = await api.setNextStep(lead.id, { version: lead.version, ...b }); toastWithUndo(r.message || 'Next step set', r, poll.reload); })) setSheet(null); }} /> : null}
      {sheet === 'callback' ? (
        <CallbackPicker leadId={lead.id} onClose={() => setSheet(null)} onPick={async (v) => {
          if (await write(async () => { const r = await api.setNextStep(lead.id, { version: lead.version, type: 'callback', at: v.at, said: v.said }); toastWithUndo(r.message || `Call-back set for ${dayTime(v.at)}`, r, poll.reload); })) setSheet(null);
        }} />
      ) : null}
      {sheet === 'details' || sheet === 'addmember' || sheet === 'fix' ? (
        <DetailsSheet lead={lead} persons={sheet === 'fix' ? d.persons.filter((p) => p.id === fixPerson || p.role === 'main') : d.persons} mode="page"
          addMember={sheet === 'addmember'} focusFamily={sheet === 'addmember'} onClose={() => setSheet(null)}
          onSave={async (save) => { if (await write(async () => { const r = await api.saveDetails(lead.id, save); toastWithUndo('✓ Saved', r, poll.reload); })) setSheet(null); }} />
      ) : null}
      {sheet === 'ask' ? (
        <PromptSheet title="Ask Hamza" label="What do you need Hamza to answer?" required cta="Send to Hamza" onClose={() => setSheet(null)}
          onSubmit={async (v) => { await api.askHamza(lead.id, v); toast('Sent to Hamza. They leave Ring next until he answers.'); setSheet(null); void poll.reload(); }} />
      ) : null}
      {sheet === 'hold' ? (
        <PromptSheet title={held ? 'Change the hold reason' : "Hold – don't call"} label="Why are they on hold?" required initial={held?.reason || ''}
          hint={'For example "Hamza to decide" or "hearing impaired – text or email only". They leave Calls, Ring today and Call-backs until the hold is taken off.'}
          cta={held ? 'Save' : 'Put on hold'} onClose={() => setSheet(null)}
          onSubmit={async (v) => {
            try { await api.patchLead(lead.id, { version: lead.version, hold: v }); }
            catch (e) { if (e instanceof ApiError && e.fields.hold) throw new ApiError({ ...e.problem, detail: e.fields.hold }); throw e; }
            toast(held ? 'Hold reason saved' : "On hold. They won't come up in Calls."); setSheet(null); setConflict(false); await poll.reload();
          }} />
      ) : null}
      {sheet === 'contact' ? <ContactSheet lead={lead} onClose={() => setSheet(null)} write={write} /> : null}
      {sheet === 'inbound' ? (
        <Sheet title={`They rang us · ${lead.first_name}`} onClose={() => setSheet(null)} variant="bottom">
          <p class="meta">Logged as a call in. It isn't a try, but it counts as a reach.</p>
          <ul class="more-list">
            <li><button type="button" onClick={() => setSheet('in-details')}><Icon name="check" />Got details</button></li>
            <li><button type="button" onClick={() => setSheet('in-callback')}><Icon name="calendar-clock" />Call back</button></li>
            <li><button type="button" onClick={() => setSheet('in-prefers')}><Icon name="message-circle" />Prefers messages</button></li>
            <li><button type="button" onClick={() => setSheet('in-notint')}><Icon name="x" />Not interested</button></li>
            <li><button type="button" class="st-bad" onClick={() => setSheet('in-stop')}><Icon name="ban" />They said stop</button></li>
            <li><button type="button" onClick={() => setSheet('in-question')}><Icon name="circle-help" />Just a question (note)</button></li>
          </ul>
        </Sheet>
      ) : null}
      {sheet?.startsWith('in-') ? (
        <InboundSub kind={sheet} lead={lead} persons={d.persons} onClose={() => setSheet(null)} onDone={() => { setSheet(null); go(`/p/${lead.id}`, true); void poll.reload(); }} />
      ) : null}
    </div>
  );
}

/** "We will email her at about 15:05 …" — server labels start with "Claude will"; the front desk reads plain words. */
export function willText(will: Array<{ label: string }>): string {
  if (!will.length) return 'Next automatic message: nothing queued';
  return will.map((w) => (/^claude will/i.test(w.label) ? plainWords(w.label) : `Next automatic message: ${plainWords(w.label)}`)).join(' · ');
}

function consentLabel(s: string): string {
  return ({ meta_form: 'Lead form', website_form: 'Website form', staff_phone: 'By phone (staff)', staff_in_person: 'In person (staff)', import: 'Imported' } as Record<string, string>)[s] || s;
}

function renderBanners(list: LeadBanner[], lead: LeadDetailLead, act: { breakLock: () => void; unstop: () => void; askMerge: () => void; compare: () => void }) {
  // Copy is server-written (CONTRACT §9.4); a full Stop replaces every other banner.
  const full = lead.stop.all ? list.find((b) => b.kind === 'stop') : undefined;
  // The shell already draws the quiet-hours bar across the top of every screen but Ring next: don't say it twice.
  const shellQuiet = !!shellStore.get()?.banners.some((b) => b.kind === 'quiet_hours');
  const shown = full ? [full] : list.filter((b) => !(b.kind === 'quiet_hours' && shellQuiet)).slice(0, 2);
  return shown.map((b, i) => {
    switch (b.kind) {
      case 'stop': {
        if (!lead.stop.all) {
          return <Banner key={i} kind="bad" glyph="error" actions={can('stop.undo') ? <Btn kind="secondary" size="sm" onClick={act.unstop}>Undo Stop</Btn> : undefined}>{plainWords(b.text)}</Banner>;
        }
        const text = plainWords(b.text).replace(/^stop\s*·\s*do not contact\.?\s*/i, '');
        return (
          <div class="banner banner-stop" role="alert" key={i}>
            <strong><Glyph name="error" /> STOP · DO NOT CONTACT</strong>
            <span>{text}</span>
            {/Only Hamza can undo/i.test(text) ? null : <div>Calls, WhatsApp and email are off. No automatic messages either. Only Hamza can undo this.</div>}
            {can('stop.undo') ? <div class="row-wrap"><Btn kind="secondary" size="sm" onClick={act.unstop}>Undo Stop</Btn></div> : null}
          </div>
        );
      }
      case 'lock':
        return <Banner key={i} kind="lock" glyph="live" actions={can('lock.break') ? <Btn kind="secondary" size="sm" onClick={act.breakLock}>Break lock</Btn> : undefined}>{plainWords(b.text)}</Banner>;
      case 'cooloff': return <Banner key={i} kind="info" icon="clock">{plainWords(b.text)}</Banner>;
      case 'claude_will': return <Banner key={i} kind="info" glyph="claude">{plainWords(b.text)}</Banner>;
      case 'duplicate':
        return <Banner key={i} kind="info" glyph="dup" actions={<>
          {lead.duplicates[0] ? <Btn kind="secondary" size="sm" onClick={act.compare}>Compare</Btn> : null}
          {!isOwner() ? <Btn kind="secondary" size="sm" onClick={act.askMerge}>Ask Hamza to merge</Btn> : null}
        </>}>{plainWords(b.text)}</Banner>;
      case 'wrong_number': return <Banner key={i} kind="bad" glyph="wrong">{plainWords(b.text)}</Banner>;
      case 'quiet_hours': return <Banner key={i} kind="chrome" icon="clock">{plainWords(b.text)}</Banner>;
      default: return <Banner key={i} kind="info">{plainWords(b.text)}</Banner>;
    }
  });
}

// ------------------------------------------------------------ household card with a logged Show (D19)
function HouseholdCard({ p, viewId, onFix }: { p: Person; viewId: string; onFix: () => void }) {
  return (
    <div class="hcard stack-sm">
      <div class="row-name">{[p.first_name, p.last_name].filter(Boolean).join(' ') || 'Name needed'}{p.age !== null ? ` · ${p.age}` : ''} <span class="meta">· {p.role === 'main' ? 'main' : p.relationship ? relWord(p).toLowerCase() : p.is_child ? 'child' : 'adult'}{p.phone ? ` · ${p.phone}` : ''}</span></div>
      {p.has_dob ? <Masked personId={p.id} field="dob" masked={`Born ${p.dob_masked}`} viewId={viewId} /> : null}
      {p.role === 'main' && p.has_address ? <Masked personId={p.id} field="address_line1" masked={p.address_masked || '••'} viewId={viewId} /> : null}
      {!p.has_dob || (p.role === 'main' && !p.has_address) ? (
        <div class="needs">
          {!p.has_dob ? <span class="status st-plain st-info"><Glyph name="missing" tone="info" />DOB</span> : null}
          {p.role === 'main' && !p.has_address ? <span class="status st-plain st-info"><Glyph name="missing" tone="info" />Address</span> : null}
        </div>
      ) : null}
      <div class="row-wrap">
        {p.needs.length && p.dentally.status !== 'error' ? null : <DentallyStatusChip status={p.dentally.status} patientId={p.dentally.url ? null : p.dentally.patient_id} error={p.dentally.error} expectedAt={p.dentally.expected_at} missing={p.needs.length > 0} />}
        {p.dentally.url ? <DentallyId p={p} /> : null}
        {p.dentally.status === 'error' && can('details.write') ? <Btn kind="secondary" size="sm" onClick={onFix}>Fix</Btn> : null}
      </div>
      {p.details_taken ? <p class="meta">Details taken by {p.details_taken.by.name}, {dayTime(p.details_taken.at)}{p.confirmed_read_back ? ' · read back' : ''}</p> : null}
    </div>
  );
}

function Masked({ personId, field, masked, viewId }: { personId: string; field: 'dob' | 'address_line1'; masked: string; viewId: string }) {
  const [shown, setShown] = useState<{ text: string; until: number } | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    if (!shown) return;
    const t = setTimeout(() => setShown(null), Math.max(0, shown.until - Date.now()));
    return () => clearTimeout(t);
  }, [shown]);
  const reveal = async () => {
    setBusy(true);
    try {
      const r = await api.reveal(personId, field, viewId);
      let text = r.value;
      if (field === 'dob' && /^\d{4}-\d{2}-\d{2}$/.test(r.value)) { const [y, m, dd] = r.value.split('-'); text = `Born ${dd}/${m}/${y}${r.words ? ` · ${r.words}` : ''}`; }
      const until = Math.min(Date.parse(r.reveal_until) - (serverNow().getTime() - Date.now()) || Infinity, Date.now() + 5 * 60000);
      setShown({ text, until: Number.isFinite(until) ? until : Date.now() + 5 * 60000 });
    } catch (e) { toast(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <div class="masked">
      <span class="tnum">{shown ? shown.text : masked}</span>
      {!shown && can('sensitive.reveal') ? <Btn kind="quiet" size="sm" icon="eye" busy={busy} onClick={reveal} aria-label={`Show ${field === 'dob' ? 'date of birth' : 'first line'}`}>Show</Btn> : null}
    </div>
  );
}

// ------------------------------------------------------------ timeline with filters and notes
function History({ items, leadId, onNote, background, backgroundOld, more }: { items: Activity[]; leadId: string; onNote: () => void; background: string | null; backgroundOld?: string | null; more?: () => void }) {
  const [filter, setFilter] = useState('all');
  // V1.2 E1: old tracker notes (other-practice / group / NHS wording) reach the owner only, hidden until asked for.
  const [old, setOld] = useState(false);
  const nOld = items.filter((a) => a.old_tracker).length + (backgroundOld ? 1 : 0);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const pick = HISTORY_FILTERS.find((f) => f[0] === filter)![2];
  // 7 Dec (Hamza): the import's own bookkeeping ("Imported/Updated from the prototype tracker") is never shown.
  const fn = (a: Activity) => (old || !a.old_tracker) && !(a.kind === 'system' && /prototype tracker/i.test(a.label || '')) && pick(a);
  const save = async (e: Event) => {
    e.preventDefault();
    if (!note.trim()) return;
    setBusy(true);
    try {
      const r = await api.note(leadId, note.trim());
      setNote('');
      toast(r.flag ? 'Note saved. Hamza will see it on Needs you.' : 'Note saved');
      onNote();
    } catch (x) { toast(errMsg(x)); } finally { setBusy(false); }
  };
  return (
    <section aria-labelledby="hist-h" class="stack">
      <div class="between"><h2 id="hist-h" class="sec-h">History</h2>
        <div class="filters" role="group" aria-label="Filter history">
          {HISTORY_FILTERS.map(([k, l]) => <button type="button" key={k} aria-pressed={filter === k} onClick={() => setFilter(k)}>{l}</button>)}
        </div>
      </div>
      {can('leads.write') ? (
        <form onSubmit={save} class="stack-sm">
          <label for={`note-${leadId}`} class="vh">Add a note</label>
          <textarea id={`note-${leadId}`} class="textarea" maxLength={2000} placeholder="Add a note… type @Hamza to flag" value={note}
            onInput={(e) => setNote((e.target as HTMLTextAreaElement).value)} />
          {note.trim() ? <Btn kind="secondary" size="sm" type="submit" busy={busy}>Save note</Btn> : null}
        </form>
      ) : null}
      <ol class="timeline">
        {items.filter(fn).map((a) => (
          <li key={a.id} class={a.old_tracker ? 'pf-old' : undefined}>
            <time class="when" dateTime={a.at}>{dayTime(a.at)}{a.old_tracker ? ' · old tracker' : ''}</time>
            <div>
              <div class="who">{a.claude ? <span class="claude-badge"><Glyph name="claude" />Automatic</span> : a.actor.type === 'claude' ? 'Automatic' : a.actor.name}</div>
              <div class={a.undone ? 'undone' : ''}>{plainWords(a.label).replace(/^Earlier: system$/i, 'Earlier note')}{a.undone ? ' (undone)' : ''}</div>
              {a.text ? <p class={`small${a.kind === 'reply' ? ' patient-words' : ''}`}>{a.kind === 'reply' ? `"${a.text}"` : plainWords(a.text)}</p> : null}
            </div>
          </li>
        ))}
      </ol>
      {!items.filter(fn).length ? <p class="empty-line">Nothing here yet.</p> : null}
      {more ? <Btn kind="quiet" size="sm" icon="history" onClick={more}>Show older</Btn> : null}
      {nOld ? <Btn kind="quiet" size="sm" aria-pressed={old} onClick={() => setOld(!old)}>{old ? 'Hide' : 'Show'} old tracker notes ({nOld}, owner only)</Btn> : null}
      {old && backgroundOld ? <p class="small tpl-body pf-old">{backgroundOld}</p> : null}
      {background ? (
        <details class="collapse"><summary>Earlier notes (before the tracker)<Icon name="chevron-right" /></summary><p class="small tpl-body">{background}</p></details>
      ) : null}
    </section>
  );
}

/** The one-text meter, Claude's first email and what Claude will do next (§1.4, CONTRACT §5.11). */
function ClaudePanel({ lead }: { lead: LeadDetailLead }) {
  const c = lead.claude;
  return (
    <section class="card pad stack-sm" aria-labelledby="cl-h">
      <h2 id="cl-h" class="eyebrow"><Glyph name="claude" tone="info" /> Automatic messages</h2>
      <p class="meter">{plainWords(c.text_label)}</p>
      <p class="small">Email: {c.first_email_sent_at ? `sent ${dayTime(c.first_email_sent_at)}` : 'not sent yet'}</p>
      <p class="small">{willText(c.will)}</p>
      <p class="meta">The opener text came from the sign-up form.{isOwner() ? ' Any other text goes from Send a text, through Dentally, 08:00–21:00.' : ''}</p>
    </section>
  );
}

function Tags({ lead, write }: { lead: LeadDetailLead; write: (fn: () => Promise<unknown>, ok?: string) => Promise<boolean> }) {
  const have = new Set(lead.tags.map((t) => t.key));
  const avail = FIXED_TAGS.filter(([k]) => !have.has(k));
  return (
    <div class="stack-sm">
      <h3 class="eyebrow">Tags</h3>
      <div class="row-wrap">
        {lead.tags.map((t) => (
          <span class="chip" key={t.key}>{t.label}
            {can('leads.write') ? <button type="button" class="iconbtn" aria-label={`Remove tag ${t.label}`} onClick={() => write(() => api.removeTag(lead.id, t.key, lead.version), 'Tag removed')}><Icon name="x" size={16} /></button> : null}
          </span>
        ))}
        {!lead.tags.length ? <span class="meta">None</span> : null}
      </div>
      {can('leads.write') && avail.length ? (
        <Pick label="Add a tag" value="" options={[['', '+ Tag from the fixed list'], ...avail]} onChange={(v) => { if (v) void write(() => api.addTag(lead.id, v, lead.version), 'Tag added'); }} />
      ) : null}
    </div>
  );
}

function NextStepSheet({ lead, onClose, onSave, onCallback }: { lead: LeadDetailLead; onClose: () => void; onCallback: () => void; onSave: (b: { type: NextStepType; at?: string; band?: 'A' | 'B' | 'C' | null; note?: string }) => Promise<void> }) {
  const [type, setType] = useState<NextStepType>(lead.next_step?.type && lead.next_step.type !== 'none' && lead.next_step.type !== 'callback' ? lead.next_step.type : 'ring');
  const [date, setDate] = useState(ymd(serverNow()));
  const [band, setBand] = useState<'A' | 'B' | 'C'>('A');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const submit = async () => {
    setBusy(true);
    const start = band === 'A' ? '08:00' : band === 'B' ? '12:00' : '17:00';
    try { await onSave({ type, at: londonToIso(date, start), band, note: note.trim() || undefined }); } finally { setBusy(false); }
  };
  return (
    <Sheet title="Set next step" onClose={onClose} variant="bottom" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} onClick={submit}>Save</Btn></>}>
      <div class="stack">
        <div class="seg" role="radiogroup" aria-label="Type">
          {(['ring', 'whatsapp', 'email', 'check_reply'] as NextStepType[]).map((t) => <label key={t}><input type="radio" name="nst" checked={type === t} onChange={() => setType(t)} /><span>{NEXT_TYPE[t]}</span></label>)}
          <label><input type="radio" name="nst" onChange={onCallback} /><span>Call-back at a set time…</span></label>
        </div>
        <Field id="ns-date" label="Day" hint="Follow-ups never land on a Sunday: they move to Monday.">
          <input id="ns-date" class="input" type="date" value={date} onInput={(e) => setDate((e.target as HTMLInputElement).value)} />
        </Field>
        <fieldset class="field"><legend class="label">Time of day</legend>
          <div class="seg">{(['A', 'B', 'C'] as const).map((b) => <label key={b}><input type="radio" name="nsb" checked={band === b} onChange={() => setBand(b)} /><span>{BAND[b]}</span></label>)}</div>
        </fieldset>
        <Field id="ns-note" label="Note (optional)"><input id="ns-note" class="input" autocomplete="off" maxLength={200} value={note} onInput={(e) => setNote((e.target as HTMLInputElement).value)} /></Field>
      </div>
    </Sheet>
  );
}

function ContactSheet({ lead, onClose, write }: { lead: LeadDetailLead; onClose: () => void; write: (fn: () => Promise<unknown>, ok?: string) => Promise<boolean> }) {
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [altName, setAltName] = useState(lead.alt_contact?.name || '');
  const [altPhone, setAltPhone] = useState(lead.alt_contact?.phone || '');
  const [busy, setBusy] = useState(false);
  const save = async () => {
    const b: Record<string, unknown> & { version: number } = { version: lead.version };
    if (phone.trim()) b.phone = phone.trim();
    if (email.trim()) b.email = email.trim();
    if (altName.trim() || altPhone.trim()) b.alt_contact = { name: altName.trim(), phone: altPhone.trim() };
    else if (lead.alt_contact) b.alt_contact = null;
    setBusy(true);
    try { if (await write(() => api.patchLead(lead.id, b), 'Contact details saved')) onClose(); } finally { setBusy(false); }
  };
  return (
    <Sheet title="Contact details" onClose={onClose} variant="bottom" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} onClick={save}>Save</Btn></>}>
      <div class="stack">
        <Field id="ct-phone" label="New main number (leave empty to keep)" hint={lead.phone_status === 'wrong' ? 'A new number moves them back to To call. Nothing is texted automatically.' : undefined}>
          <input id="ct-phone" class="input" inputMode="tel" autocomplete="off" value={phone} onInput={(e) => setPhone((e.target as HTMLInputElement).value)} />
        </Field>
        <Field id="ct-email" label="New email (leave empty to keep)">
          <input id="ct-email" class="input" type="email" autocomplete="off" value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} />
        </Field>
        <h3 class="eyebrow">Other contact</h3>
        <p class="meta">For "use my partner's phone". It gets its own Call and WhatsApp buttons.</p>
        <div class="row-wrap">
          <Field id="ct-altn" label="Name"><input id="ct-altn" class="input" autocomplete="off" value={altName} onInput={(e) => setAltName((e.target as HTMLInputElement).value)} /></Field>
          <Field id="ct-altp" label="Number"><input id="ct-altp" class="input" inputMode="tel" autocomplete="off" value={altPhone} onInput={(e) => setAltPhone((e.target as HTMLInputElement).value)} /></Field>
        </div>
      </div>
    </Sheet>
  );
}

function InboundSub({ kind, lead, persons, onClose, onDone }: { kind: string; lead: LeadDetailLead; persons: Person[]; onClose: () => void; onDone: () => void }) {
  const log = async (outcome: string, extra?: Record<string, unknown>, note?: string) => {
    try {
      const r = await api.inboundCall(lead.id, { version: lead.version, outcome, extra, note });
      toast(r.toast, { undo: async () => { try { const u = await api.undo(r.activity_id); toast(u.toast || 'Undone'); } catch (e) { toast(errMsg(e)); } } });
      onDone();
    } catch (e) {
      if (e instanceof ApiError && (e.code === 'validation_failed' || e.code === 'duplicate')) throw e;
      toast(errMsg(e));
    }
  };
  switch (kind) {
    case 'in-details':
      return <DetailsSheet lead={lead} persons={persons} mode="call" onClose={onClose} onSave={(save) => log('got_details', { details: save })} />;
    case 'in-callback':
      return <CallbackPicker leadId={lead.id} onClose={onClose} onPick={(v) => log('callback', { at: v.at, said: v.said })} />;
    case 'in-prefers':
      return (
        <Sheet title="Prefers messages" onClose={onClose} variant="bottom" foot={<>
          <Btn kind="secondary" icon="mail" onClick={() => log('prefers_messages', { channel: 'email' })}>Email</Btn>
          <Btn kind="secondary" icon="message-circle" onClick={() => log('prefers_messages', { channel: 'whatsapp' })}>WhatsApp</Btn>
        </>}><p>How would {lead.first_name} like us to get in touch?</p></Sheet>
      );
    case 'in-notint':
      return <NotInterestedSheet onClose={onClose} onSubmit={(v) => log('not_interested', v)} />;
    case 'in-stop':
      return <StopSheet name={lead.first_name} onClose={onClose} onConfirm={(v) => log('stop', v as unknown as Record<string, unknown>)} />;
    case 'in-question':
      return <PromptSheet title="Just a question" label="What did they ask?" required cta="Log the call" multiline onClose={onClose} onSubmit={(v) => log('question', {}, v)} />;
    default:
      return <Empty title="Unknown" />;
  }
}
export type { StopChannel };

/**
 * Under the name (V1.2 B3): ONE status ("Missing: DOB, Family", "✓ Saved" or "✓ Complete", never two at once), the sign-up
 * date, source and ad, who the form was for and how many people were on it, and family members given vs still missing.
 */
function SignUpLine({ lead, persons }: { lead: LeadDetailLead; persons: Person[] }) {
  const miss = new Set<string>(lead.needs.map((n) => (n.need === 'address' ? 'Address' : n.need === 'family' || n.need === 'name_and_dob' ? 'Family' : 'DOB')));
  const status = miss.size ? <span class="status st-plain st-info"><Glyph name="missing" tone="info" />Missing: {['DOB', 'Address', 'Family'].filter((x) => miss.has(x)).join(', ')}</span>
    : persons.some((p) => p.dentally.status === 'error') ? <span class="status st-plain st-bad"><Glyph name="error" tone="bad" />Missing: check details</span>
    : persons.length && persons.every((p) => p.dentally.status === 'in_dentally') ? <span class="status st-plain st-ok">✓ Complete</span>
    : <span class="status st-plain st-ok">✓ Saved</span>;
  const who = lead.form.who_for ? ({ adult: 'Just them', child: 'A child', family: 'Family' } as Record<string, string>)[lead.form.who_for] || lead.form.who_for : null;
  const onForm = lead.form.people ? `${lead.form.people === 4 ? '4+' : lead.form.people} ${lead.form.people === 1 ? 'person' : 'people'} on the form` : null;
  const given = persons.filter((p) => p.role === 'member' && (p.first_name || '').trim()).length;
  const still = lead.placeholders || 0;
  const family = given || still ? `Family: ${given} given${still ? ` · ${still} still missing` : ''}` : null;
  return (
    <div class="signup-line small">
      {lead.is_practice ? null : status}
      <span>Signed up {dayTime(lead.sign_up.at)} · {SOURCE[lead.sign_up.source] || lead.sign_up.source}{lead.sign_up.ad_name ? ` · Ad: ${lead.sign_up.ad_name}` : ''}</span>
      {who || onForm ? <span>For: {[who, onForm].filter(Boolean).join(', ')}</span> : null}
      {family ? <span>{family}</span> : null}
    </div>
  );
}
