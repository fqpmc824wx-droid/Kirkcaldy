// The patient file (V1.2 section E): Open questions with Answered (E2, top of the person page and the Calls card),
// Form answers as they typed them (E3), and the Dentally ID as a link to the patient in Dentally (E7).
// Old tracker notes (E1) never reach reception: the server leaves them out; the owner's toggle is in the History.
import { useState } from 'preact/hooks';
import type { LeadDetailLead, Person } from '../api/types';
import { api } from '../api/endpoints';
import { toast } from '../ui/kit';
import { day } from '../lib/time';
import { errMsg } from './common';

export function OpenQuestions({ lead, canEdit, onDone }: { lead: LeadDetailLead; canEdit: boolean; onDone: () => void }) {
  const [busy, setBusy] = useState('');
  const list = lead.open_questions || [];
  if (!list.length) return null;
  const answered = async (id: string) => {
    setBusy(id);
    try { await api.answered(lead.id, id); toast('Marked as answered'); onDone(); }
    catch (e) { toast(errMsg(e)); } finally { setBusy(''); }
  };
  return (
    <section class="pf-box" aria-label="Open questions">
      <h3 class="ds-eyebrow">Open questions</h3>
      <ul class="pf-list">
        {list.map((q) => (
          <li key={q.id}>
            <span class="grow">{q.text}{q.ask_hamza && !/Ask Hamza\.?$/.test(q.text) ? ' (ask Hamza)' : ''}<span class="ds-meta"> · {q.from}, {day(q.at)}</span></span>
            {canEdit ? <button type="button" class="link" disabled={busy === q.id} aria-label={`Answered: ${q.text}`} onClick={() => void answered(q.id)}>Answered</button> : null}
          </li>
        ))}
      </ul>
    </section>
  );
}

/** "Family – 4+ people" is what the queue counts; this is what they actually typed. */
export function FormAnswers({ lead }: { lead: LeadDetailLead }) {
  const fa = lead.form_answers;
  if (!fa || !fa.fields.length) return null;
  return (
    <section class="pf-box" aria-label="Form answers">
      <h3 class="ds-eyebrow">Form answers</h3>
      <dl class="pf-kv">{fa.fields.map((f, i) => <div key={i}><dt>{f.label}</dt><dd>{f.value}</dd></div>)}</dl>
    </section>
  );
}

/** The number of people for headings: what they typed when we have it, else the queue's 1–4 ("4+"). */
export const peopleWord = (lead: LeadDetailLead) => lead.form_answers?.people ?? (lead.form.people === 4 ? '4+' : lead.form.people);

/** "#4471234", opening the patient in Dentally in a new tab (E7). */
export function DentallyId({ p }: { p: Person | null }) {
  const id = p?.dentally.patient_id;
  if (!id) return null;
  return p!.dentally.url ? <a class="pf-dl" href={p!.dentally.url} target="_blank" rel="noopener noreferrer" title="Open in Dentally (new tab)">#{id}</a> : <span class="pf-dl">#{id}</span>;
}
