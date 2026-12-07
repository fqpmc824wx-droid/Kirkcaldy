// "What they've told us" (V1.2 F1–F3): one short line per channel the person used, at the top of the Calls card and
// the person page; staff edit it inline. On the Calls card a line asks to check the inboxes first while the note is
// empty or 2+ days old (F2). The old tracker's checks ("CONFIRM NAME (could be …)", F3) come with Done.
import { useState } from 'preact/hooks';
import type { LeadDetailLead } from '../api/types';
import { ApiError } from '../api/client';
import { Btn, Icon, toast } from '../ui/kit';
import { day } from '../lib/time';
import { errMsg } from './common';

const CH = { whatsapp: 'WhatsApp', messenger: 'Messenger', text: 'Text (Dentally)', email: 'Email', call: 'Calls' };
type Save = (b: Record<string, unknown>, done: string) => Promise<unknown>;
const SHORT = { whatsapp: 'WhatsApp', messenger: 'Messenger', text: 'Text', email: 'Email', call: 'Call' };

/** 7 Dec (Hamza: "simple and presentable"): pull the date and the "not answered" marker out of a line so the
 *  words read cleanly; the stored line is unchanged. */
export function tidy(raw: string): { text: string; when: string; flag: '' | 'reply' | 'check' } {
  let t = String(raw || '').trim(), when = '', flag: '' | 'reply' | 'check' = '';
  if (/NOT ANSWERED/i.test(t)) { flag = 'reply'; t = t.replace(/\s*[–-]\s*NOT ANSWERED[^.]*\.?/i, '.'); }
  if (/check it was answered/i.test(t)) { flag = flag || 'check'; t = t.replace(/\s*[–-]\s*check it was answered/i, ''); }
  const m = t.match(/\s*\((?:last\s+)?(\d{1,2}\s+[A-Z][a-z]{2})\)/);
  if (m) { when = m[1]; t = t.replace(m[0], ''); }
  t = t.replace(/\s+(on WhatsApp|on Messenger|by text|by email)\b/gi, '').replace(/\s*[–-]\s*details complete\.?/i, ' · details complete')
    .replace(/\s*Hamza to reply\.?/i, '').replace(/\.\s*\./g, '.').replace(/\s{2,}/g, ' ').replace(/[\s.;,]+$/, '').trim();
  return { text: t ? t[0].toUpperCase() + t.slice(1) : t, when, flag };
}

/** 7 Dec (Hamza: cards, "not too simple"). A line written as
 *    "Waiting on us · 26 Nov from her | Asked: … | Said: … | We sent: …"
 *  becomes a card: status chip, "Last 26 Nov · from her", then labelled rows. Any other line (an older one, or a
 *  staff edit in plain words) is shown through tidy() as a single "Note" row. */
export type Card = { status: '' | 'us' | 'them' | 'done' | 'none'; last: string; when: string; rows: Array<[string, string]> };
const STATUS: Record<string, Card['status']> = { 'waiting on us': 'us', 'waiting on them': 'them', done: 'done', 'no reply yet': 'none' };
export function card(raw: string): Card {
  const parts = String(raw || '').split(/\s+\|\s+/);
  const m = parts[0].match(/^(waiting on us|waiting on them|done|no reply yet)(?:\s*·\s*(.+))?$/i);
  if (!m) {
    const v = tidy(raw);
    return { status: v.flag === 'reply' ? 'us' : '', last: '', when: v.when, rows: [['Note', v.text]] };
  }
  const last = (m[2] || '').trim();
  const rows: Array<[string, string]> = [];
  for (const p of parts.slice(1)) {
    const kv = p.match(/^([A-Za-z][A-Za-z ]{1,14}):\s*(.+)$/);
    if (kv) rows.push([kv[1], kv[2]]); else if (p.trim()) rows.push(['Note', p.trim()]);
  }
  return { status: STATUS[m[1].toLowerCase()], last, when: (last.match(/\d{1,2} [A-Z][a-z]{2}/) || [''])[0], rows };
}
/** "26 Nov" → days ago (this year, or last year if that would be in the future). */
export function daysSince(dm: string, now = new Date()): number | null {
  const d = new Date(`${dm} ${now.getFullYear()}`);
  if (isNaN(d.getTime())) return null;
  if (d.getTime() > now.getTime() + 864e5) d.setFullYear(d.getFullYear() - 1);
  return Math.max(0, Math.floor((now.getTime() - d.getTime()) / 864e5));
}
const CHIP: Record<string, [string, string]> = { us: ['Waiting on us', 'tu-st-us'], them: ['Waiting on them', 'tu-st-them'], done: ['Done', 'tu-st-done'], none: ['No reply yet', 'tu-st-none'] };

/** The old tracker's checks (F3): staff only clear them (Done); the import is the only way in. */
export function TrackerChecks({ lead, save, canEdit }: { lead: LeadDetailLead; save: Save; canEdit: boolean }) {
  const list = lead.tracker_checks || [];
  return list.length ? (
    <div class="tu-checks">
      <span class="ds-meta">To check:</span>
      {list.map((c) => (
        <span class="tu-check" key={c}>{c}
          {canEdit ? <button type="button" class="link" aria-label={`Done: ${c}`}
            onClick={() => save({ tracker_checks: list.filter((x) => x !== c) }, 'Check done').catch((e) => toast(errMsg(e)))}>Done</button> : null}
        </span>
      ))}
    </div>
  ) : null;
}

type Line = { channel: string; label: string; text: string };
function summary(lines: Line[]): string {
  const days = lines.map((l) => card(l.text).when).filter(Boolean).map((w) => [w, daysSince(w)] as const).filter((x) => x[1] !== null);
  const latest = days.sort((a, b) => (a[1]! - b[1]!))[0];
  return `${lines.length} app${lines.length > 1 ? 's' : ''}${latest ? ` · last message ${latest[0]}` : ''}`;
}

function Cards({ lines }: { lines: Line[] }) {
  const cs = lines.map((l) => ({ l, c: card(l.text) }));
  const owed = cs.filter((x) => x.c.status === 'us');
  const first = owed[0];
  const d = first && first.c.when ? daysSince(first.c.when) : null;
  const what = first ? (first.c.rows.find((r) => r[0] === 'Asked') || first.c.rows[0] || ['', ''])[1] : '';
  return (
    <>
      {first ? (
        <p class="tu-owed" role="status"><Icon name="info" class="i sm" />
          <span>Waiting on us{d !== null ? ` for ${d} day${d === 1 ? '' : 's'}` : ''}
            {owed.length > 1 ? ` on ${owed.map((x) => SHORT[x.l.channel as keyof typeof SHORT] || x.l.label).join(' and ')}` : what ? `: ${what}` : ''}</span></p>
      ) : null}
      <div class="tu-cards">{cs.map(({ l, c }) => (
        <div class={`tu-card${c.status === 'us' ? ' tu-need' : ''}`} key={l.channel}>
          <div class="tu-ch">
            <span class={`tu-app tu-${l.channel}`}>{SHORT[l.channel as keyof typeof SHORT] || l.label}</span>
            {c.last ? <span class="tu-when">Last {c.last.replace(/\s+from\s+/, ' · from ')}</span> : c.when ? <span class="tu-when">{c.when}</span> : null}
            {c.status && CHIP[c.status] ? <span class={`tu-st ${CHIP[c.status][1]}`}>{CHIP[c.status][0]}</span> : null}
          </div>
          <dl class="tu-rows">{c.rows.map(([k, v], i) => <><dt key={`k${i}`}>{k}</dt><dd key={`v${i}`} class={k === 'Asked' ? 'tu-ask' : undefined}>{v}</dd></>)}</dl>
        </div>
      ))}</div>
    </>
  );
}

export function ToldUs({ lead, save, canEdit, inbox = false, checks = true }: {
  lead: LeadDetailLead; save: Save; canEdit: boolean; inbox?: boolean; checks?: boolean;
}) {
  const tu = lead.told_us;
  const [edit, setEdit] = useState<Record<string, string> | null>(null);
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  if (!tu) return null; // an older server
  const was = (c: string) => tu.lines.find((l) => l.channel === c)?.text || '';
  const submit = async (e: Event) => {
    e.preventDefault();
    const b: Record<string, string | null> = {};
    for (const c in CH) if ((edit![c] || '').trim() !== was(c)) b[c] = edit![c].trim() || null;
    setBusy(true); setErr('');
    try { if (Object.keys(b).length) await save({ told_us: b }, "Saved: what they've told us"); setEdit(null); }
    catch (x) { setErr(x instanceof ApiError && Object.keys(x.fields).length ? Object.values(x.fields).join(' ') : errMsg(x)); }
    finally { setBusy(false); }
  };
  // Calls and People never say "Claude" or "AI" (house wording): the overnight sweep reads as "automatically".
  const by = tu.updated_by?.type === 'claude' ? 'automatically' : `by ${tu.updated_by?.name}`;
  return (
    <section class={`toldus${inbox ? ' tu-compact' : ''}`}>
      <div class="tu-head">
        <h3 class="ds-eyebrow">What they've told us</h3>
        {tu.lines.length ? <span class="ds-meta">{summary(tu.lines)}</span> : null}
        {tu.updated_at && tu.updated_by?.type !== 'claude' ? <span class="ds-meta">Edited {day(tu.updated_at)} {by}</span> : null}
        {canEdit && !edit ? <button type="button" class="link" onClick={() => { setErr(''); setEdit(Object.fromEntries(Object.keys(CH).map((c) => [c, was(c)]))); }}>{tu.lines.length ? 'Edit' : 'Add'}</button> : null}
      </div>
      {edit ? (
        <form class="tu-form" onSubmit={submit}>
          {Object.entries(CH).map(([c, label]) => (
            <label class="tu-row" key={c}>{label}
              <textarea class="textarea" rows={2} maxLength={600} value={edit[c]} placeholder="Only if they used it" onInput={(e) => setEdit({ ...edit, [c]: (e.target as HTMLTextAreaElement).value })} />
            </label>
          ))}
          <p class="ds-meta">Only the apps they used. Card format: "Waiting on us · 26 Nov from her | Asked: … | Gave: …", or plain words. No health details or other practice names.</p>
          {err ? <p class="tu-err" role="alert">{err}</p> : null}
          <div class="row-wrap">
            <Btn size="sm" onClick={() => setEdit(null)}>Cancel</Btn>
            <Btn kind="primary" size="sm" type="submit" busy={busy}>Save</Btn>
          </div>
        </form>
      ) : tu.lines.length ? <Cards lines={tu.lines} /> : <p class="ds-meta">Nothing yet.</p>}
      {!edit && tu.lines.some((l) => /\bNHS\b/i.test(l.text)) ? <p class="tu-nhs">This was said before. Don't mention NHS to them. If they ask: "We'll share all the details about that before we open, and everyone on the waiting list will be the first to know."</p> : null}
      {checks ? <TrackerChecks lead={lead} save={save} canEdit={canEdit} /> : null}
    </section>
  );
}
