// Add someone / walk-ins / They rang us with no match (DESIGN.md §4.16, §5.9; CONTRACT §9.3).
// Name and a phone or email required; the waiting-list consent tick required; marketing never pre-ticked.
import { useEffect, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { AddLead, DuplicateMatch } from '../api/types';
import { Banner, Btn, Field, Pick, Sheet, toast } from '../ui/kit';
import { ADD_SOURCES, SOURCE, STAGE } from '../lib/labels';
import { go } from '../lib/router';
import { checkDob, firstLineError, normPostcode, postcodeError, type DobParts } from '../lib/dob';
import { dayTime } from '../lib/time';
import { DobInput } from './details';

export function AddSomeone({ prefill, onClose }: { prefill: { phone?: string; name?: string }; onClose: () => void }) {
  const [name, setName] = useState(prefill.name || '');
  const [phone, setPhone] = useState(prefill.phone || '');
  const [email, setEmail] = useState('');
  const [postcode, setPostcode] = useState('');
  const [source, setSource] = useState<AddLead['source']>('phone');
  const [whoFor, setWhoFor] = useState<'adult' | 'family'>('adult');
  const [people, setPeople] = useState(2);
  const [consent, setConsent] = useState(false);
  const [how, setHow] = useState<'staff_phone' | 'staff_in_person'>('staff_phone');
  const [marketing, setMarketing] = useState(false);
  const [dob, setDob] = useState<DobParts>({ dd: '', mm: '', yyyy: '' });
  const [line1, setLine1] = useState('');
  const [errs, setErrs] = useState<Record<string, string>>({});
  const [dups, setDups] = useState<DuplicateMatch[] | null>(null);
  const [busy, setBusy] = useState(false);
  // V1.2 B2: the live duplicate check, while she types the mobile or email (before anything is saved).
  const [live, setLive] = useState<DuplicateMatch[]>([]);
  useEffect(() => {
    const ph = phone.replace(/\D/g, '').length >= 10 ? phone.trim() : '';
    const em = /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email.trim()) ? email.trim() : '';
    if (!ph && !em) { setLive([]); return; }
    let on = true;
    const h = setTimeout(() => {
      api.duplicateCheck({ phone: ph || undefined, email: em || undefined }).then((r) => { if (on) setLive(r.matches || []); }).catch(() => { if (on) setLive([]); });
    }, 400);
    return () => { on = false; clearTimeout(h); };
  }, [phone, email]);
  const openExisting = (id: string) => { onClose(); go(`/p/${id}`); };

  const submit = async (ack?: string) => {
    const e: Record<string, string> = {};
    if (!name.trim()) e.name = 'Add their name.';
    if (!phone.trim() && !email.trim()) e.phone = 'Add a phone number or an email.';
    if (!consent) e.consent = 'Tick this once they have asked to join the waiting list.';
    const d = checkDob(dob);
    if (d.error && !d.empty) e.dob = d.error;
    const fl = firstLineError(line1); if (fl) e.line1 = fl;
    const pc = postcodeError(postcode); if (pc) e.postcode = pc;
    setErrs(e);
    if (Object.keys(e).length) return;
    const parts = name.trim().split(/\s+/);
    const body: AddLead = {
      name: name.trim(), phone: phone.trim() || undefined, email: email.trim() || undefined, postcode: postcode.trim() ? normPostcode(postcode) : undefined,
      source, who_for: whoFor, form_people: whoFor === 'family' ? Math.min(4, Math.max(2, people)) : 1,
      consent_waiting_list: true, consent_how: source === 'walk_in' ? 'staff_in_person' : how, marketing_opt_in: marketing,
      duplicate_ack: ack,
    };
    if (d.iso || line1.trim()) {
      body.persons = [{ role: 'main', first_name: parts.slice(0, -1).join(' ') || parts[0], last_name: parts.length > 1 ? parts[parts.length - 1] : undefined, dob: d.iso, address_line1: line1.trim() || undefined }];
    }
    setBusy(true);
    try {
      const r = await api.addLead(body);
      toast(`${r.lead.first_name} added to the list`);
      onClose();
      // From the simple desk, open them on the desk (not in the old screens).
      go(location.hash.startsWith('#/calls') ? `/calls?p=${r.lead.id}` : `/p/${r.lead.id}`);
    } catch (x) {
      if (x instanceof ApiError && x.code === 'duplicate') setDups((x.problem.matches as DuplicateMatch[]) || []);
      else if (x instanceof ApiError && x.code === 'validation_failed') setErrs(Object.fromEntries(Object.entries(x.fields).map(([k, v]) => [k.replace(/^persons\.0\./, ''), v])));
      else toast(x instanceof ApiError ? x.detail : 'Not saved. Try again.');
    } finally { setBusy(false); }
  };

  return (
    <Sheet title="Add someone" onClose={onClose} variant="side"
      foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} onClick={() => submit()}>Add to the list</Btn></>}>
      <div class="stack">
        <p class="meta">For people who phone or walk in. We add them to Dentally at the next check, and won't text them if you already have everything.</p>
        {!dups && live.length ? (
          <div class="stack-sm" role="status" aria-live="polite">
            {live.map((m) => (
              <Banner key={m.id} kind="info" glyph="dup" actions={<Btn kind="secondary" size="sm" onClick={() => openExisting(m.id)}>Open {m.name.split(' ')[0] || 'them'}</Btn>}>
                Already on the list: <a href={`#/p/${m.id}`} onClick={(e) => { e.preventDefault(); openExisting(m.id); }}><b>{m.name}</b></a> ({m.why}, {SOURCE[m.source] || m.source}, signed up {dayTime(m.signed_up_at)}{m.stopped ? ', said stop' : m.stage ? `, ${STAGE[m.stage]}` : ''}). Open them instead of adding again.
              </Banner>
            ))}
          </div>
        ) : null}
        {dups?.map((m) => (
          <Banner key={m.id} kind="info" glyph="dup" actions={<>
            <Btn kind="secondary" size="sm" onClick={() => { onClose(); go(`/p/${m.id}`); }}>Open them instead</Btn>
            <Btn kind="secondary" size="sm" onClick={() => { setDups(null); void submit(m.id); }}>Still add</Btn>
          </>}>Same {m.why.replace(/^same /, '')} as {m.name} ({SOURCE[m.source] || m.source}, {dayTime(m.signed_up_at)}).</Banner>
        ))}
        <Field id="add-name" label="Full name" error={errs.name}>
          <input id="add-name" class="input" autocomplete="off" value={name} onInput={(e) => setName((e.target as HTMLInputElement).value)} data-autofocus aria-invalid={errs.name ? 'true' : undefined} />
        </Field>
        <Field id="add-phone" label="Mobile" error={errs.phone}>
          <input id="add-phone" class="input" inputMode="tel" autocomplete="off" value={phone} onInput={(e) => setPhone((e.target as HTMLInputElement).value)} aria-invalid={errs.phone ? 'true' : undefined} />
        </Field>
        <Field id="add-email" label="Email" error={errs.email}>
          <input id="add-email" class="input" type="email" autocomplete="off" value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} />
        </Field>
        <Field id="add-pc" label="Postcode" error={errs.postcode}>
          <input id="add-pc" class="input" autocomplete="off" value={postcode} onInput={(e) => setPostcode((e.target as HTMLInputElement).value.toUpperCase())} />
        </Field>
        <Field id="add-src" label="How did they hear about us?">
          <Pick id="add-src" value={source} options={ADD_SOURCES} onChange={(v) => setSource(v as AddLead['source'])} />
        </Field>
        <fieldset class="field"><legend class="label">Who is it for?</legend>
          <div class="seg">
            <label><input type="radio" name="whofor" checked={whoFor === 'adult'} onChange={() => setWhoFor('adult')} /><span>Just them</span></label>
            <label><input type="radio" name="whofor" checked={whoFor === 'family'} onChange={() => setWhoFor('family')} /><span>Them and family</span></label>
          </div>
        </fieldset>
        {whoFor === 'family' ? (
          <Field id="add-people" label="How many people, including them?" hint="4 means 4 or more.">
            <input id="add-people" class="input" type="number" min={2} max={4} value={people} onInput={(e) => setPeople(Number((e.target as HTMLInputElement).value) || 2)} />
          </Field>
        ) : null}
        <label class="check"><input type="checkbox" checked={consent} onChange={(e) => setConsent((e.target as HTMLInputElement).checked)} aria-invalid={errs.consent ? 'true' : undefined} />
          <span>They asked to join the waiting list <span class="meta">(required)</span></span></label>
        {errs.consent ? <p class="err">{errs.consent}</p> : null}
        {source !== 'walk_in' ? (
          <div class="seg" role="radiogroup" aria-label="How they asked">
            <label><input type="radio" name="how" checked={how === 'staff_phone'} onChange={() => setHow('staff_phone')} /><span>On the phone</span></label>
            <label><input type="radio" name="how" checked={how === 'staff_in_person'} onChange={() => setHow('staff_in_person')} /><span>In person</span></label>
          </div>
        ) : null}
        <label class="check"><input type="checkbox" checked={marketing} onChange={(e) => setMarketing((e.target as HTMLInputElement).checked)} />
          <span>They'd also like news and offers <span class="meta">(marketing, optional)</span></span></label>
        {/* Open by default (V1.2 B2): a phone-in is exactly when we get the date of birth and address. */}
        <section class="stack" aria-labelledby="add-det-h">
          <h3 id="add-det-h" class="eyebrow">Their details now (if they give them)</h3>
          <DobInput id="add-dob" label="Date of birth" value={dob} onChange={setDob} error={errs.dob} />
          <Field id="add-line1" label="First line of address" error={errs.line1}>
            <input id="add-line1" class="input" autocomplete="off" value={line1} onInput={(e) => setLine1((e.target as HTMLInputElement).value)} />
          </Field>
        </section>
      </div>
    </Sheet>
  );
}
