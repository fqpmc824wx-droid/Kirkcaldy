// Pieces shared by Today, Overview, Ring next, the person page and the Board.
import type { ComponentChildren } from 'preact';
import { useEffect, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type {
  CallbackOption, CallingStatus, Flag, LeadDetailLead, LeadRow, LostReason, QuestionKey, StopChannel, StopHow, Template, WhatsAppKey, EmailKey,
} from '../api/types';
import { Banner, Btn, DentallyMarks, Field, Glyph, Icon, NeedChips, Pick, NextStepText, RuledBtn, Sheet, Skeleton, StagePill, StopPill, toast } from '../ui/kit';
import { LOST_REASONS, LOST_REASONS_OWNER, SKIP_REASONS, SOURCE, STOP_CHOICES, STOP_HOW, plainWords } from '../lib/labels';
import { can, isOwner, meStore } from '../lib/state';
import { go, href } from '../lib/router';
import { londonToIso, londonToday, serverNow, ymd } from '../lib/time';
import type { SkipReason } from '../api/types';

export const errMsg = (e: unknown) => (e instanceof ApiError ? plainWords(e.detail) : 'Something went wrong. Try again.');
/** A toast with the 10-second Undo when the server says the change is undoable (§15.2). */
export function toastWithUndo(text: string, r: { activity_id?: string; undo_until?: string | null } | undefined | void, after?: () => void) {
  if (r && r.activity_id && r.undo_until) {
    const aid = r.activity_id;
    toast(text, { undo: async () => { try { const u = await api.undo(aid); toast(u.toast || 'Undone'); after?.(); } catch (e) { toast(errMsg(e)); } } });
  } else toast(text);
}
/**
 * One Text rule on every card (V1.2 B4, D6): the Calls card, the person page and People all show Text blocked, with
 * the reason, until the details are in Dentally (and the server's other checks pass) and it is texting hours.
 */
export function textRule(lead: { texts?: LeadDetailLead['texts'] }): { ok: boolean; why: string | null } {
  const t = lead.texts;
  if (!t) return { ok: false, why: null };
  // V1.2 D6: the server's reason, word for word (it also blocks outside texting hours, code outside_hours).
  if (!t.allowed) return { ok: false, why: plainWords(t.blocked?.text) || (t.blocked?.code === 'not_in_dentally' ? 'Text opens once their details are in Dentally (✓ Complete).' : 'No texts for them.') };
  if (!t.window.open && !t.practice) return { ok: false, why: `Texts only go ${t.window.start}–${t.window.end} (Sundays from 11:00). Try again then.` };
  return { ok: true, why: null };
}
/** V1.2 B9: "On hold" pill (don't call). */
export const HoldPill = ({ on }: { on?: boolean }) => (on ? <span class="ds-status hold">On hold</span> : null);
export const isConflict = (e: unknown) => e instanceof ApiError && e.code === 'version_conflict';

/** The server clock decides; between polls we also flip to closed once closes_at has passed. */
export function callingOpen(c: CallingStatus | null | undefined): boolean {
  if (!c) return false;
  if (!c.open) return false;
  if (c.closes_at && serverNow().getTime() >= Date.parse(c.closes_at)) return false;
  return true;
}
/** Re-render every `ms` (for clocks and the calling window). */
export function useTick(ms = 15000) {
  const [, set] = useState(0);
  useEffect(() => { const t = setInterval(() => set((x) => x + 1), ms); return () => clearInterval(t); }, [ms]);
}

// ------------------------------------------------------------ rows
export function PersonCardRow({ r, right, sub }: { r: LeadRow; right?: ComponentChildren; sub?: ComponentChildren }) {
  const stopped = r.stop.all || r.stop.call;
  const late = r.next_step && (r.next_step.status === 'late' || r.next_step.status === 'missed');
  return (
    <a class={`prow${stopped ? ' stopped' : late ? ' late' : ''}`} href={href(`/p/${r.id}`)}>
      <div class="grow">
        <div class="between">
          <span class="row-name ellipsis">{r.name}{r.family_badge ? <span class="meta"> +{r.family_badge}</span> : null}{r.age !== null ? <span class="meta"> · {r.age}</span> : null}</span>
          {right ?? (r.next_step && r.next_step.type !== 'none' ? <span class="meta tnum"><NextStepText step={r.next_step} /></span> : null)}
        </div>
        <div class="row-wrap meta">
          {stopped ? <StopPill /> : <StagePill stage={r.stage} />}
          <NeedChips needs={r.needs} max={3} />
        </div>
        {sub ?? <div class="meta ellipsis"><span class="phone-no">{r.phone || '—'}</span>{r.postcode ? ` · ${r.postcode.split(' ')[0]}` : ''} · {SOURCE[r.source]}</div>}
      </div>
      <Icon name="chevron-right" class="chev" />
    </a>
  );
}
export function LeadCells({ r }: { r: LeadRow }) {
  return (
    <>
      <td><a href={href(`/p/${r.id}`)}>{r.name}</a>{r.family_badge ? <span class="meta"> +{r.family_badge}</span> : null}{r.stop.all || r.stop.call ? <> <StopPill /></> : null}</td>
      <td class="tnum">{r.age ?? '–'}</td>
      <td class="phone-no">{r.phone || '———'}</td>
      <td><StagePill stage={r.stage} days={r.stage_days} /></td>
      <td><NeedChips needs={r.needs} max={1} /></td>
      <td><DentallyMarks marks={r.dentally} /></td>
      <td><NextStepText step={r.next_step} /></td>
      <td>{r.owner ? r.owner.initials : '–'}</td>
    </>
  );
}

// ------------------------------------------------------------ Needs you (flags)
/** Kinds not listed (missed_callback, dentally_error, reply_to_check, login_lockout, outbox_failed, audit_broken, stop_undo_request, unreadable) show ['error', 'bad']. */
const FLAG_GLYPH: Record<string, [Parameters<typeof Glyph>[0]['name'], 'bad' | 'info' | 'warn' | 'ink']> = {
  not_reached: ['late', 'warn'], cant_reach: ['wrong', 'bad'], duplicate: ['dup', 'info'], claude_down: ['claude', 'bad'], details_differ: ['dup', 'info'],
  retention_review: ['late', 'warn'], ask_hamza: ['missing', 'ink'], meta_down: ['missing', 'ink'], new_device: ['error', 'warn'],
};
/** Needs you: each flag with one-tap resolutions. Only the first item's primary action may be gold (§5.9). */
export function FlagList({ flags, gold, onChanged, initialsOnly }: { flags: Flag[]; gold: boolean; onChanged: () => void; initialsOnly?: boolean }) {
  const [rebook, setRebook] = useState<Flag | null>(null);
  const [answer, setAnswer] = useState<Flag | null>(null);
  const [busy, setBusy] = useState<string | null>(null);
  const resolve = async (f: Flag, action: string, extra: { at?: string; note?: string } = {}) => {
    setBusy(f.id + action);
    try {
      await api.resolveFlag(f.id, { action, version: f.version, ...extra });
      if (action === 'ring_now' && f.lead) go(`/calls?p=${f.lead.id}`);
      else toast('Done');
      onChanged();
    } catch (e) { toast(errMsg(e)); onChanged(); } finally { setBusy(null); }
  };
  if (!flags.length) return null;
  return (
    <div class="rows" role="list">
      {flags.map((f, i) => {
        const [g, tone] = FLAG_GLYPH[f.kind] || ['error', 'bad'];
        return (
          <div class="flag-item" role="listitem" key={f.id}>
            <div class="row">
              {f.kind === 'ask_hamza' ? <Icon name="at-sign" size={16} /> : <Glyph name={g} tone={tone} />}
              <div class="grow">{plainWords(f.text)}</div>
            </div>
            <div class="row-wrap">
              {f.actions.map((a, j) => {
                const primary = gold && i === 0 && (a.primary || j === 0);
                const onClick = () => {
                  // V1.2 A11: a missed call-back opens the Calls card (script + outcome bar), not the person page.
                  if (a.key === 'open' || a.key === 'compare') { if (f.lead) go(f.kind === 'missed_callback' && a.key === 'open' ? `/calls?p=${f.lead.id}` : `/p/${f.lead.id}`); return; }
                  if (a.key === 'devices') { go(`/settings/team?devices=${f.suggested?.user_id}`); return; }
                  if (a.key === 'rebook') { setRebook(f); return; }
                  if (f.kind === 'ask_hamza' && a.key === 'done') { setAnswer(f); return; }
                  void resolve(f, a.key);
                };
                return <Btn key={a.key} kind={primary ? 'primary' : 'secondary'} size="sm" busy={busy === f.id + a.key} onClick={onClick}>{a.label}</Btn>;
              })}
              {f.lead && !f.actions.some((a) => a.key === 'open') ? (
                <a class="btn btn-quiet btn-sm" href={href(f.kind === 'missed_callback' ? `/calls?p=${f.lead.id}` : `/p/${f.lead.id}`)}>Open{initialsOnly ? ` ${f.lead.initials}` : ''}</a>
              ) : null}
            </div>
          </div>
        );
      })}
      {answer ? (
        <PromptSheet title={`Answer ${answer.created_by?.name || 'the team'}`} label="Your answer (shown on their timeline)" required multiline cta="Send answer"
          onClose={() => setAnswer(null)} onSubmit={async (note) => { const f = answer; setAnswer(null); await resolve(f, 'done', { note }); }} />
      ) : null}
      {rebook && rebook.lead ? (
        <CallbackPicker leadId={rebook.lead.id} title={`Rebook the call-back · ${rebook.lead.initials}`}
          onClose={() => setRebook(null)} onPick={async ({ at }) => { const f = rebook; setRebook(null); await resolve(f, 'rebook', { at }); }} />
      ) : null}
    </div>
  );
}

// ------------------------------------------------------------ call-back picker (§5.5, CONTRACT §9.8)
const SLOTS: string[] = [];
for (let h = 8; h <= 20; h++) for (const m of [0, 15, 30, 45]) { if (h === 20 && m > 45) break; SLOTS.push(`${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`); }

export function CallbackPicker({ leadId, quick, onPick, onClose, title = 'Call back…', withSaid = true }: {
  leadId: string; quick?: CallbackOption[]; onPick: (v: { at: string; said?: string }) => void | Promise<void>; onClose: () => void; title?: string; withSaid?: boolean;
}) {
  const [opts, setOpts] = useState<CallbackOption[] | null>(quick?.length ? quick : null);
  const [chosen, setChosen] = useState<string | null>(null);
  const [date, setDate] = useState(ymd(serverNow()));
  const [slot, setSlot] = useState('');
  const [check, setCheck] = useState<{ ok: boolean; reason?: string; message?: string; assignee?: string } | null>(null);
  const [said, setSaid] = useState('');
  const [busy, setBusy] = useState(false);
  const last = meStore.get()?.practice?.last_callback_time || '20:45';
  useEffect(() => {
    if (opts) return;
    api.callbackOptions(leadId).then((r) => setOpts(r.quick)).catch(() => setOpts([]));
  }, [leadId]);
  useEffect(() => {
    if (!slot || !date) { setCheck(null); return; }
    const at = londonToIso(date, slot);
    setChosen(at);
    api.callbackOptions(leadId, at).then((r) => setCheck(r.check ? { ok: r.check.ok, reason: r.check.reason, message: r.check.message, assignee: r.check.assignee?.name } : null))
      .catch((e) => setCheck({ ok: false, reason: errMsg(e) }));
  }, [slot, date]);
  const t = londonToday();
  const minDate = `${t.y}-${String(t.m).padStart(2, '0')}-${String(t.d).padStart(2, '0')}`;
  const submit = async () => {
    if (!chosen) return;
    setBusy(true);
    try { await onPick({ at: chosen, said: said.trim() || undefined }); } finally { setBusy(false); }
  };
  return (
    <Sheet title={title} onClose={onClose} variant="bottom"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} disabled={!chosen || (check !== null && !check.ok && !!slot)} onClick={submit}>Book call-back</Btn></>}>
      <div class="stack">
        <p class="meta">Times 08:00–{last} only. Sundays only if someone is on the rota.</p>
        <div class="seg" role="radiogroup" aria-label="Quick picks">
          {(opts || []).map((o) => (
            <label key={o.at}>
              <input type="radio" name="cbq" checked={chosen === o.at && !slot} onChange={() => { setSlot(''); setChosen(o.at); setCheck(null); }} />
              <span>{o.label}{o.assignee ? ` · ${o.assignee.name}` : ''}</span>
            </label>
          ))}
          {opts === null ? <Skeleton kind="line" label="Loading times" /> : null}
        </div>
        {chosen && !slot ? (() => { const o = opts?.find((x) => x.at === chosen); return o?.note ? <p class="small">{o.note}</p> : null; })() : null}
        <div class="row-wrap">
          <Field id="cb-date" label="Or pick a day">
            <input id="cb-date" class="input" type="date" min={minDate} value={date} onInput={(e) => setDate((e.target as HTMLInputElement).value)} />
          </Field>
          <Field id="cb-time" label="Time">
            <Pick id="cb-time" value={slot} options={[['', 'Choose…'], ...SLOTS.filter((s) => s <= last).map((s) => [s, s] as const)]} onChange={setSlot} />
          </Field>
        </div>
        {slot && check ? (
          check.ok
            ? <p class="small">{check.message || (check.assignee ? `Goes to ${check.assignee}.` : 'Goes to whoever is on shift.')}</p>
            : <p class="err">{check.reason || "That time can't be booked."}</p>
        ) : null}
        {withSaid ? (
          <Field id="cb-said" label="What they said (optional)" hint='For example "ring after the school run".'>
            <input id="cb-said" class="input" autocomplete="off" maxLength={140} value={said} onInput={(e) => setSaid((e.target as HTMLInputElement).value)} />
          </Field>
        ) : null}
      </div>
    </Sheet>
  );
}

// ------------------------------------------------------------ They said stop (§5.8): choose, then confirm
export function StopSheet({ name, onConfirm, onClose }: { name: string; onConfirm: (v: { channels: StopChannel[]; how: StopHow; note?: string }) => Promise<void>; onClose: () => void }) {
  const [ch, setCh] = useState<StopChannel>('all');
  const [how, setHow] = useState<StopHow>('phone');
  const [note, setNote] = useState('');
  const [confirm, setConfirm] = useState(false);
  const [busy, setBusy] = useState(false);
  const what = ch === 'all' ? 'all calls, WhatsApps and emails' : ch === 'call' ? 'calls' : ch === 'whatsapp' ? 'WhatsApps' : 'emails';
  const go2 = async () => {
    setBusy(true);
    try { await onConfirm({ channels: [ch], how, note: note.trim() || undefined }); } finally { setBusy(false); }
  };
  return (
    <Sheet title={`They said stop · ${name}`} onClose={onClose} variant="bottom"
      foot={confirm
        ? <><Btn kind="secondary" onClick={() => setConfirm(false)}>Back</Btn><Btn kind="danger-solid" icon="ban" busy={busy} onClick={go2} data-autofocus>Yes, stop {what}</Btn></>
        : <><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="danger" icon="ban" onClick={() => setConfirm(true)}>Next</Btn></>}>
      {confirm ? (
        <div class="stack">
          <Banner kind="bad" glyph="error"><strong>Stop {what} for {name}?</strong> It happens at once. Nobody messages them on those channels. Only Hamza can undo it.</Banner>
        </div>
      ) : (
        <div class="stack">
          <fieldset class="field"><legend class="label">What should stop?</legend>
            <div class="seg">{STOP_CHOICES.map(([k, l]) => <label key={k}><input type="radio" name="stopch" checked={ch === k} onChange={() => setCh(k)} /><span>{l}</span></label>)}</div>
          </fieldset>
          <fieldset class="field"><legend class="label">How did they ask?</legend>
            <div class="seg">{STOP_HOW.map(([k, l]) => <label key={k}><input type="radio" name="stophow" checked={how === k} onChange={() => setHow(k)} /><span>{l}</span></label>)}</div>
          </fieldset>
          <Field id="stop-note" label="Note (optional)" hint='Their words, for example "asked us not to ring".'>
            <input id="stop-note" class="input" autocomplete="off" maxLength={200} value={note} onInput={(e) => setNote((e.target as HTMLInputElement).value)} />
          </Field>
        </div>
      )}
    </Sheet>
  );
}

/** Owner only: undo Stop needs a reason and a re-auth (the client asks for the password/code). */
export function UnstopSheet({ lead, onDone, onClose }: { lead: LeadDetailLead; onDone: () => void; onClose: () => void }) {
  const current: StopChannel[] = lead.stop.all ? ['all'] : (['call', 'whatsapp', 'email'] as StopChannel[]).filter((c) => lead.stop[c as 'call']);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const submit = async () => {
    if (!reason.trim()) { setErr('Write why Stop is being undone.'); return; }
    setBusy(true);
    try { await api.unstop(lead.id, { version: lead.version, channels: current, reason: reason.trim() }); toast('Stop undone. Logged.'); onDone(); }
    catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <Sheet title="Undo Stop" onClose={onClose} variant="center"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="danger" busy={busy} onClick={submit}>Undo Stop</Btn></>}>
      <div class="stack">
        <p>Only undo this if the person asked to be contacted again. It's logged with your name.</p>
        <Field id="unstop-reason" label="Why?" error={err}>
          <input id="unstop-reason" class="input" autocomplete="off" maxLength={200} value={reason} onInput={(e) => setReason((e.target as HTMLInputElement).value)} />
        </Field>
      </div>
    </Sheet>
  );
}

// ------------------------------------------------------------ Not interested / Not going ahead (§5.7)
export function NotInterestedSheet({ title = 'Not interested', onSubmit, onClose }: { title?: string; onSubmit: (v: { reason: LostReason; note?: string; no_more_contact: boolean }) => Promise<void>; onClose: () => void }) {
  const [reason, setReason] = useState<LostReason | ''>('');
  const [note, setNote] = useState('');
  const [nmc, setNmc] = useState<boolean | null>(null);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const reasons = isOwner() ? LOST_REASONS_OWNER : LOST_REASONS;
  const submit = async () => {
    if (!reason) { setErr('Pick a reason.'); return; }
    if (nmc === null) { setErr('Do they want no more contact? Pick Yes or No.'); return; }
    if (reason === 'other' && !note.trim()) { setErr('Add a short note for "Other".'); return; }
    setBusy(true);
    try { await onSubmit({ reason, note: note.trim() || undefined, no_more_contact: nmc }); } finally { setBusy(false); }
  };
  return (
    <Sheet title={title} onClose={onClose} variant="bottom"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="danger" busy={busy} onClick={submit}>Not going ahead</Btn></>}>
      <div class="stack">
        <fieldset class="field"><legend class="label">Reason</legend>
          <div class="seg">{reasons.map(([k, l]) => <label key={k}><input type="radio" name="lost" checked={reason === k} onChange={() => setReason(k)} /><span>{l}</span></label>)}</div>
        </fieldset>
        {reason === 'other' ? <Field id="lost-note" label="Note"><input id="lost-note" class="input" autocomplete="off" maxLength={200} value={note} onInput={(e) => setNote((e.target as HTMLInputElement).value)} /></Field> : null}
        <fieldset class="field"><legend class="label">Do they want no more contact?</legend>
          <div class="seg">
            <label><input type="radio" name="nmc" checked={nmc === true} onChange={() => setNmc(true)} /><span>Yes: Stop everything</span></label>
            <label><input type="radio" name="nmc" checked={nmc === false} onChange={() => setNmc(false)} /><span>No</span></label>
          </div>
        </fieldset>
        {err ? <p class="err">{err}</p> : null}
      </div>
    </Sheet>
  );
}

export function ReasonSheet({ title, reasons, needNote, onSubmit, onClose, cta }: {
  title: string; reasons: Array<[string, string]>; needNote?: (k: string) => boolean; onSubmit: (v: { reason: string; note?: string }) => Promise<void>; onClose: () => void; cta: string;
}) {
  const [reason, setReason] = useState('');
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const submit = async () => {
    if (!reason) { setErr('Pick a reason.'); return; }
    if (needNote?.(reason) && !note.trim()) { setErr('Add a short note.'); return; }
    setBusy(true);
    try { await onSubmit({ reason, note: note.trim() || undefined }); } finally { setBusy(false); }
  };
  return (
    <Sheet title={title} onClose={onClose} variant="bottom" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="secondary" busy={busy} onClick={submit}>{cta}</Btn></>}>
      <div class="stack">
        <div class="seg" role="radiogroup" aria-label="Reason">{reasons.map(([k, l]) => <label key={k}><input type="radio" name="reason" checked={reason === k} onChange={() => setReason(k)} /><span>{l}</span></label>)}</div>
        <Field id="reason-note" label="Note (optional)"><input id="reason-note" class="input" autocomplete="off" maxLength={200} value={note} onInput={(e) => setNote((e.target as HTMLInputElement).value)} /></Field>
        {err ? <p class="err">{err}</p> : null}
      </div>
    </Sheet>
  );
}
export const SkipSheet = (p: { onSubmit: (v: { reason: SkipReason; note?: string }) => Promise<void>; onClose: () => void }) => (
  <ReasonSheet title="Skip for now" reasons={SKIP_REASONS} needNote={(k) => k === 'other'} cta="Skip" onClose={p.onClose}
    onSubmit={(v) => p.onSubmit({ reason: v.reason as SkipReason, note: v.note })} />
);

/** A one-line text prompt (Ask Hamza, Who answered?, a note). */
export function PromptSheet({ title, label, hint, initial = '', required, cta, onSubmit, onClose, multiline }: {
  title: string; label: string; hint?: string; initial?: string; required?: boolean; cta: string; multiline?: boolean;
  onSubmit: (v: string) => Promise<void>; onClose: () => void;
}) {
  const [v, setV] = useState(initial);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const submit = async (e?: Event) => {
    e?.preventDefault();
    if (required && !v.trim()) { setErr('Write a short note first.'); return; }
    setBusy(true);
    try { await onSubmit(v.trim()); } catch (x) { setErr(errMsg(x)); } finally { setBusy(false); }
  };
  return (
    <Sheet title={title} onClose={onClose} variant="bottom" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="secondary" busy={busy} onClick={() => submit()}>{cta}</Btn></>}>
      <form onSubmit={submit}>
        <Field id="prompt-v" label={label} hint={hint} error={err}>
          {multiline
            ? <textarea id="prompt-v" class="textarea" maxLength={2000} value={v} onInput={(e) => setV((e.target as HTMLTextAreaElement).value)} data-autofocus />
            : <input id="prompt-v" class="input" autocomplete="off" maxLength={300} value={v} onInput={(e) => setV((e.target as HTMLInputElement).value)} data-autofocus />}
        </Field>
      </form>
    </Sheet>
  );
}

// ------------------------------------------------------------ WhatsApp and email (§5.11). No text button anywhere.
const ANSWER_CHIPS: Array<[QuestionKey, string]> = [
  ['Q_NHS', 'What kind of practice is it?'], ['Q_PRIVATE', 'Private?'], ['Q_OPEN', 'When do you open?'], ['Q_WHERE', 'Where are you?'],
  ['Q_REGISTER', 'Does this register me?'], ['Q_FAMILY', 'Can my family join?'], ['Q_LEAVE', 'Do I need to leave my dentist?'],
  ['Q_NUMBER', 'How did you get my number?'],
];
function openExternal(url: string) {
  const a = document.createElement('a');
  a.href = url;
  a.rel = 'noopener noreferrer';
  if (url.startsWith('https:')) a.target = '_blank';
  document.body.appendChild(a);
  a.click();
  a.remove();
}
export function telTo(url: string) { openExternal(url); }

type MsgStep =
  | { k: 'device' } | { k: 'pick' } | { k: 'warn'; compose: { message_id: string; url: string | null; practice?: string; text: string; warnings: Array<{ code: string; text: string; options?: string[] }> } }
  | { k: 'sent'; messageId: string; channel: 'whatsapp' | 'email'; cancelClaude?: boolean; practice?: string };

/** WhatsApp: clinic-device question → approved template picker (chat bubble) → warnings → wa.me → "Sent?". */
export function WhatsAppFlow({ lead, suggested, onClose, onDone }: { lead: LeadDetailLead | LeadRow; suggested?: string; onClose: () => void; onDone?: () => void }) {
  const me = meStore.get();
  const [step, setStep] = useState<MsgStep>(me?.session.is_clinic_device === null || me?.session.is_clinic_device === undefined ? { k: 'device' } : { k: 'pick' });
  const [tpls, setTpls] = useState<Template[] | null>(null);
  const [key, setKey] = useState<string>(suggested || 'W1');
  const [answer, setAnswer] = useState<QuestionKey>('Q_NHS');
  const [num, setNum] = useState<'main' | 'alt'>('main');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const alt = 'alt_contact' in lead ? lead.alt_contact : null;
  useEffect(() => {
    if (step.k !== 'pick' || tpls) return;
    api.templates({ channel: 'whatsapp', lead_id: lead.id }).then((r) => setTpls(r.templates.filter((t) => t.channel === 'whatsapp' && t.status === 'approved')))
      .catch((e) => { setTpls([]); setErr(errMsg(e)); });
  }, [step.k]);
  const markDevice = async (v: boolean) => {
    try {
      await api.device(v);
      const m = meStore.get();
      if (m) meStore.set({ ...m, session: { ...m.session, is_clinic_device: v } });
    } catch { /* asked again next time */ }
    setStep({ k: 'pick' });
  };
  const compose = async () => {
    setBusy(true); setErr(null);
    try {
      const r = await api.whatsapp(lead.id, { template_key: key as WhatsAppKey, number: num, answer_key: key === 'W6' ? answer : undefined });
      const blocking = r.warnings.filter((w) => w.code !== 'not_clinic_device');
      if (blocking.length || r.warnings.length) setStep({ k: 'warn', compose: { message_id: r.message_id, url: r.wa_url, practice: r.practice_text, text: r.text, warnings: r.warnings } });
      else launch(r.message_id, r.wa_url, false, r.practice_text);
    } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  const launch = (messageId: string, url: string | null, cancelClaude: boolean, practiceText?: string) => {
    if (!url || lead.is_practice) { setStep({ k: 'sent', messageId, channel: 'whatsapp', cancelClaude, practice: practiceText || 'Practice: this would open WhatsApp on 07700 900000.' }); return; }
    openExternal(url);
    setStep({ k: 'sent', messageId, channel: 'whatsapp', cancelClaude });
  };
  if (step.k === 'device') {
    return (
      <Sheet title="WhatsApp" onClose={onClose} variant="bottom"
        foot={<><Btn kind="secondary" onClick={() => markDevice(false)}>Not a clinic device</Btn><Btn kind="secondary" onClick={() => markDevice(true)}>This is a clinic device</Btn></>}>
        <p>Use the clinic phone's WhatsApp Business, never a personal number.</p>
      </Sheet>
    );
  }
  if (step.k === 'sent') return <SentSheet {...step} onClose={onClose} onDone={onDone} />;
  if (step.k === 'warn') {
    const c = step.compose;
    const claudeSoon = c.warnings.find((w) => w.code === 'claude_email_soon');
    return (
      <Sheet title="Before you send" onClose={onClose} variant="bottom"
        foot={claudeSoon ? (
          <>
            <Btn kind="secondary" onClick={() => { void api.confirmMessage(c.message_id, { result: 'not_sent' }).catch(() => {}); onClose(); }}>Don't send</Btn>
            <Btn kind="secondary" onClick={() => launch(c.message_id, c.url, true, c.practice)}>Cancel the email we're about to send</Btn>
            <Btn kind="secondary" onClick={() => launch(c.message_id, c.url, false, c.practice)}>Send anyway</Btn>
          </>
        ) : (
          <>
            <Btn kind="secondary" onClick={() => { void api.confirmMessage(c.message_id, { result: 'not_sent' }).catch(() => {}); onClose(); }}>Don't send</Btn>
            <Btn kind="secondary" icon="message-circle" onClick={() => launch(c.message_id, c.url, false, c.practice)}>Open WhatsApp</Btn>
          </>
        )}>
        <div class="stack">
          {c.warnings.map((w) => <Banner key={w.code} kind={w.code === 'not_clinic_device' ? 'warn' : 'info'} glyph="late">{plainWords(w.text)}</Banner>)}
          <div class="answer-box tpl-body">{c.text}</div>
        </div>
      </Sheet>
    );
  }
  const sel = tpls?.find((t) => t.key === key);
  return (
    <Sheet title={`WhatsApp ${lead.first_name}`} onClose={onClose} variant="bottom"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="secondary" icon="message-circle" busy={busy} disabled={!tpls?.length} onClick={compose}>Open WhatsApp</Btn></>}>
      <div class="stack">
        <p class="meta">Approved messages only. The names and details are filled in for you.</p>
        {tpls === null ? <Skeleton kind="line" label="Loading messages" /> : null}
        <div class="seg" role="radiogroup" aria-label="Message">
          {(tpls || []).map((t) => <label key={t.key}><input type="radio" name="tpl" checked={key === t.key} onChange={() => setKey(t.key)} /><span>{t.name}</span></label>)}
        </div>
        {key === 'W6' ? (
          <Field id="wa-answer" label="Which approved answer?">
            <Pick id="wa-answer" value={answer} options={ANSWER_CHIPS} onChange={setAnswer} />
          </Field>
        ) : null}
        {sel ? <div class="answer-box tpl-body" aria-label="Preview">{sel.rendered?.body ?? sel.body}</div> : null}
        {alt ? (
          <fieldset class="field"><legend class="label">Send to</legend>
            <div class="seg">
              <label><input type="radio" name="num" checked={num === 'main'} onChange={() => setNum('main')} /><span>{lead.phone}</span></label>
              <label><input type="radio" name="num" checked={num === 'alt'} onChange={() => setNum('alt')} /><span>{alt.name} · {alt.phone}</span></label>
            </div>
          </fieldset>
        ) : null}
        {me?.session.is_clinic_device === false ? <Banner kind="warn" glyph="late">This isn't marked as a clinic device.</Banner> : null}
        {err ? <p class="err">{err}</p> : null}
      </div>
    </Sheet>
  );
}

/** Email on Monday: mailto: from info@ on this device, then "Sent?". */
export function EmailFlow({ lead, suggested, onClose, onDone }: { lead: LeadDetailLead | LeadRow; suggested?: string; onClose: () => void; onDone?: () => void }) {
  const [tpls, setTpls] = useState<Template[] | null>(null);
  const [key, setKey] = useState(suggested || 'E3');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [sent, setSent] = useState<{ messageId: string; practice?: string } | null>(null);
  // The double-contact warnings (cool-off, Claude about to email) come first, as for WhatsApp (D9).
  const [warn, setWarn] = useState<{ r: Awaited<ReturnType<typeof api.email>> } | null>(null);
  useEffect(() => {
    api.templates({ channel: 'email', lead_id: lead.id }).then((r) => setTpls(r.templates.filter((t) => ['E1', 'E2', 'E3'].includes(t.key))))
      .catch((e) => { setTpls([]); setErr(errMsg(e)); });
  }, []);
  if (sent) return <SentSheet k="sent" channel="email" messageId={sent.messageId} practice={sent.practice} onClose={onClose} onDone={onDone} />;
  const open = (r: Awaited<ReturnType<typeof api.email>>) => {
    if (!r.mailto_url || lead.is_practice) setSent({ messageId: r.message_id, practice: r.practice_text || 'Practice: this would open an email to the Practice Patient.' });
    else { openExternal(r.mailto_url); setSent({ messageId: r.message_id }); }
  };
  const compose = async () => {
    if (warn) { open(warn.r); return; }
    setBusy(true); setErr(null);
    try {
      const r = await api.email(lead.id, key as EmailKey);
      if (r.warnings?.length) setWarn({ r }); else open(r);
    } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  const sel = tpls?.find((t) => t.key === key);
  return (
    <Sheet title={`Email ${lead.first_name}`} onClose={onClose} variant="bottom"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="secondary" icon="mail" busy={busy} disabled={!tpls?.length} onClick={compose}>{warn ? 'Open email anyway' : 'Open email'}</Btn></>}>
      <div class="stack">
        <p class="meta">Opens an email from info@ on this device. Approved wording only.</p>
        {warn?.r.warnings?.map((w) => <Banner key={w.code} kind="info" glyph="late">{plainWords(w.text)}</Banner>)}
        <div class="seg" role="radiogroup" aria-label="Email">
          {(tpls || []).map((t) => <label key={t.key}><input type="radio" name="etpl" checked={key === t.key} onChange={() => { setKey(t.key); setWarn(null); }} /><span>{t.name}</span></label>)}
        </div>
        {sel ? <div class="answer-box"><p class="small"><strong>{sel.rendered?.subject ?? sel.subject}</strong></p><div class="tpl-body">{sel.rendered?.body ?? sel.body}</div></div> : null}
        {err ? <p class="err">{err}</p> : null}
      </div>
    </Sheet>
  );
}

function SentSheet({ messageId, channel, cancelClaude, practice, onClose, onDone }: { k: 'sent'; messageId: string; channel: 'whatsapp' | 'email'; cancelClaude?: boolean; practice?: string; onClose: () => void; onDone?: () => void }) {
  const [busy, setBusy] = useState<string | null>(null);
  const answer = async (result: 'sent' | 'not_sent' | 'not_on_whatsapp') => {
    setBusy(result);
    try {
      await api.confirmMessage(messageId, { result, cancel_claude_email: cancelClaude || undefined });
      toast(result === 'sent' ? (channel === 'whatsapp' ? 'WhatsApp logged' : 'Email logged') : result === 'not_on_whatsapp' ? 'Marked: not on WhatsApp' : 'Not sent. Nothing logged.');
      onDone?.();
      onClose();
    } catch (e) { toast(errMsg(e)); } finally { setBusy(null); }
  };
  return (
    <Sheet title="Sent?" onClose={onClose} variant="bottom"
      foot={<>
        <Btn kind="secondary" busy={busy === 'not_sent'} onClick={() => answer('not_sent')}>Didn't send</Btn>
        {channel === 'whatsapp' ? <Btn kind="secondary" busy={busy === 'not_on_whatsapp'} onClick={() => answer('not_on_whatsapp')}>Not on WhatsApp</Btn> : null}
        <Btn kind="secondary" icon="check" busy={busy === 'sent'} onClick={() => answer('sent')} data-autofocus>Yes, sent</Btn>
      </>}>
      <div class="stack">
        {practice ? <Banner kind="info" icon="sparkles">{plainWords(practice)}</Banner> : null}
        <p>Did the {channel === 'whatsapp' ? 'WhatsApp' : 'email'} go?</p>
        {channel === 'whatsapp' ? <p class="meta">If you close this without answering, it waits in Messages › WhatsApps to confirm.</p> : null}
      </div>
    </Sheet>
  );
}

/** Copy the number, with the reason when calls are off. */
export function CallUnavailable({ reason }: { reason: string }) { return <RuledBtn reason={reason} icon="lock" />; }
export { can };
