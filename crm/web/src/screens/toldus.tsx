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

/** The old tracker's checks (F3): staff only clear them (Done); the import is the only way in. */
export function TrackerChecks({ lead, save, canEdit }: { lead: LeadDetailLead; save: Save; canEdit: boolean }) {
  const list = lead.tracker_checks || [];
  return list.length ? (
    <div class="tu-checks">
      <span class="ds-meta">From the old tracker:</span>
      {list.map((c) => (
        <span class="tu-check" key={c}>{c}
          {canEdit ? <button type="button" class="link" aria-label={`Done: ${c}`}
            onClick={() => save({ tracker_checks: list.filter((x) => x !== c) }, 'Check done').catch((e) => toast(errMsg(e)))}>Done</button> : null}
        </span>
      ))}
    </div>
  ) : null;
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
    <section class="toldus">
      <div class="tu-head">
        <h3 class="ds-eyebrow">What they've told us</h3>
        {tu.updated_at ? <span class="ds-meta">Updated {day(tu.updated_at)} {by}</span> : null}
        {canEdit && !edit ? <button type="button" class="link" onClick={() => { setErr(''); setEdit(Object.fromEntries(Object.keys(CH).map((c) => [c, was(c)]))); }}>{tu.lines.length ? 'Edit' : 'Add'}</button> : null}
      </div>
      {edit ? (
        <form class="tu-form" onSubmit={submit}>
          {Object.entries(CH).map(([c, label]) => (
            <label class="tu-row" key={c}>{label}
              <input class="input" maxLength={200} value={edit[c]} placeholder="Only if they used it" onInput={(e) => setEdit({ ...edit, [c]: (e.target as HTMLInputElement).value })} />
            </label>
          ))}
          <p class="ds-meta">One short line per channel. No health details or other practice names.</p>
          {err ? <p class="tu-err" role="alert">{err}</p> : null}
          <div class="row-wrap">
            <Btn size="sm" onClick={() => setEdit(null)}>Cancel</Btn>
            <Btn kind="primary" size="sm" type="submit" busy={busy}>Save</Btn>
          </div>
        </form>
      ) : tu.lines.length ? (
        <ul class="tu-lines">{tu.lines.map((l) => <li key={l.channel}><b>{l.label}:</b> {l.text}</li>)}</ul>
      ) : <p class="ds-meta">Nothing yet.</p>}
      {inbox && tu.stale ? <p class="tu-inbox"><Icon name="info" class="i sm" />Check WhatsApp, Messenger and the Dentally inbox before ringing.</p> : null}
      {checks ? <TrackerChecks lead={lead} save={save} canEdit={canEdit} /> : null}
    </section>
  );
}
