// The Calls drawers and confirms (approved redesign, design-mocks/02–06): Take details, Add family member, Call back,
// Not interested, More, They said stop, Wrong number, Prefers messages, Ask Hamza and Send a text. Each one is wired to an
// API action that already exists; the server keeps every rule (calling hours, read-back, Stop, 08:00–21:00 and 3 texts).
// No consent tick anywhere. Health details stay out of notes by the hints on every note box ("No health details");
// the server checks only the staff-only practice line for health words (PeopleController, other_practice).
import type { ComponentChildren } from 'preact';
import { useEffect, useMemo, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { CallbackOption, DetailsPerson, DetailsSave, LeadDetailLead, LostReason, Person, PersonDuplicateMatch, Relationship } from '../api/types';
import { ConfirmDialog, Drawer, Icon, Kbd, toast } from '../ui/kit';
import type { IconName } from '../ui/sprite.gen';
import { checkDob, firstLineError, normPostcode, postcodeError, type DobParts } from '../lib/dob';
import { LOST_REASONS, plainWords, relWord } from '../lib/labels';
import { meStore } from '../lib/state';
import { londonToIso, londonToday, serverNow, time } from '../lib/time';
import { DobInput } from './details';
import { plain, smsLen, smsProblem } from './texts';
import { errMsg, textRule } from './common';
import { DentallyWord } from './calls';

const noDob = (): DobParts => ({ dd: '', mm: '', yyyy: '' });
const nameOf = (p: Person | null | undefined, fb = '') => [p?.first_name, p?.last_name].filter(Boolean).join(' ') || fb;
const initials = (n: string) => n.split(/\s+/).map((w) => w[0] || '').slice(0, 2).join('').toUpperCase();
const val = (e: Event) => (e.target as HTMLInputElement).value;
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

function Sec({ state, children }: { state: 'ok' | 'now' | ''; children: ComponentChildren }) {
  return <div class="ds-sec"><span class={`ds-sdot ${state}`} aria-hidden="true">{state === 'ok' ? <Icon name="check" /> : null}</span><div class="ds-min0 ds-stack-8">{children}</div></div>;
}
function Label({ html, children, req, opt }: { html?: string; children: ComponentChildren; req?: boolean; opt?: string }) {
  return <label class="ds-label" for={html}>{children}{req ? <span class="req" aria-hidden="true">*</span> : null}{opt ? <span class="opt">{opt}</span> : null}</label>;
}
function Switch({ on, set, label }: { on: boolean; set: (v: boolean) => void; label: string }) {
  return <button type="button" class="ds-switch" role="switch" aria-checked={on} aria-label={label} onClick={() => set(!on)} />;
}
function Check({ on, set, children, id }: { on: boolean; set: (v: boolean) => void; children: ComponentChildren; id?: string }) {
  return (
    <label class={`ds-check${on ? ' on' : ''}`} for={id}>
      <input id={id} type="checkbox" class="vh" checked={on} onChange={(e) => set((e.target as HTMLInputElement).checked)} />
      <span class="box" aria-hidden="true" />{children}
    </label>
  );
}
function Radio({ on, pick, k, children, sub, name }: { on: boolean; pick: () => void; k?: number; children: ComponentChildren; sub?: ComponentChildren; name: string }) {
  return (
    <label class={`ds-radio-card${on ? ' on' : ''}`}>
      <input type="radio" class="vh" name={name} checked={on} onChange={pick} />
      <span class="dot" aria-hidden="true" />
      <span class="t"><b>{children}</b>{sub ? <span>{sub}</span> : null}</span>
      {k ? <span class="k"><Kbd k={k} /></span> : null}
    </label>
  );
}
const Foot = ({ left, children }: { left?: ComponentChildren; children: ComponentChildren }) => <>{left}<span class="end">{children}</span></>;
const Enter = () => <span class="ds-kbd" aria-hidden="true"><Icon name="corner-down-left" class="i sm" /></span>;
const KeysHint = ({ n, what = 'pick, inside this panel' }: { n: number; what?: string }) => <span class="ds-keys-hint"><Kbd k="1" />–<Kbd k={n} />{what}</span>;
function useEnter(fn: () => void, deps: unknown[]) {
  const ref = useRef(fn); ref.current = fn;
  return useMemo(() => (e: KeyboardEvent) => {
    if (e.key !== 'Enter' || e.shiftKey || (e.target as HTMLElement)?.tagName === 'TEXTAREA' || (e.target as HTMLElement)?.tagName === 'BUTTON') return;
    e.preventDefault(); ref.current();
  }, deps);
}

// ------------------------------------------------------------ 02 Take details
export interface ContactChange { phone?: string; email?: string }
interface FamRow { k: number; first: string; last: string; dob: DobParts }
export function TakeDetails({ lead, persons, focus, onNext, onSaved, onClose, familyAsked = true }: {
  lead: LeadDetailLead; persons: Person[]; focus?: 'dob' | 'address';
  /** The script's family question is answered (That's everyone, or asked already): Save & next needs no family step. */
  familyAsked?: boolean;
  /** Save & next: the got_details outcome (read-back required), then the next person. */
  onNext: (save: DetailsSave, contact: ContactChange | null) => Promise<void>;
  /** Save only: the details go in, the call carries on (no outcome logged). */
  onSaved: () => void;
  onClose: () => void;
}) {
  const main = persons.find((p) => p.role === 'main') || null;
  const needDob = !main || !main.has_dob;
  const needAddr = !main || !main.has_address;
  const members = persons.filter((p) => p.role === 'member' && p.first_name && !p.has_dob);
  const [dob, setDob] = useState(noDob());
  const [editDob, setEditDob] = useState(needDob);
  const [pc, setPc] = useState(main?.postcode || lead.postcode || '');
  const [line1, setLine1] = useState('');
  const [editAddr, setEditAddr] = useState(needAddr);
  const [mdob, setMdob] = useState<Record<string, DobParts>>({});
  const [alt, setAlt] = useState(false);
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [ok, setOk] = useState(false);
  const [errs, setErrs] = useState<Record<string, string>>({});
  const [formErr, setFormErr] = useState<string | null>(null);
  const [dups, setDups] = useState<PersonDuplicateMatch[]>([]);
  const [ack, setAck] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState<'' | 'only' | 'next'>('');
  // V1.2 A4: the name as on file, editable (fix a spelling at read-back), and family rows in the same panel.
  const name0 = { first: main?.first_name || lead.first_name, last: main?.last_name || lead.name.split(/\s+/).slice(1).join(' ') };
  const [nm, setNm] = useState(name0);
  const [editName, setEditName] = useState(false);
  const [fam, setFam] = useState<FamRow[]>([]);
  const [noOne, setNoOne] = useState(false);
  const [famStep, setFamStep] = useState(false);
  const [discard, setDiscard] = useState(false);
  const famSurname = surnameOf(nm.last);
  const first = nm.first.trim() || lead.first_name;
  const nameChanged = !!main && (nm.first.trim() !== (name0.first || '') || nm.last.trim() !== (name0.last || '')) && !!nm.first.trim();
  const famFilled = fam.filter((r) => r.first.trim());
  /** Anything typed: Cancel asks before throwing it away. */
  const dirty = !!(dob.dd || dob.mm || dob.yyyy || line1.trim() || phone.trim() || email.trim() || nameChanged || famFilled.length
    || Object.values(mdob).some((v) => v.dd || v.mm || v.yyyy) || normPostcode(pc) !== normPostcode(main?.postcode || lead.postcode || ''));
  const close = () => { if (dirty && !busy) setDiscard(true); else onClose(); };

  const d = checkDob(dob);
  const pcOk = !!pc.trim() && !postcodeError(pc);
  const l1Ok = !!line1.trim() && !firstLineError(line1);
  const phoneE = phone.trim() && !/^(\+44|0)\d[\d\s]{8,12}$/.test(phone.trim()) ? 'Use a UK number, like 07700 900123.' : '';
  const emailBad = !!email.trim() && !EMAIL.test(email.trim());
  const contact: ContactChange | null = alt && ((phone.trim() && !phoneE) || (email.trim() && !emailBad))
    ? { ...(phone.trim() && !phoneE ? { phone: phone.trim() } : {}), ...(email.trim() && !emailBad ? { email: email.trim() } : {}) } : null;

  /** The persons sent, each only with what is new. */
  const build = (): DetailsPerson[] => {
    const out: DetailsPerson[] = [];
    const m: DetailsPerson = { id: main?.id ?? null, role: 'main' };
    let any = false;
    if (editDob && d.iso) { m.dob = d.iso; any = true; }
    if (editAddr && line1.trim()) { m.address_line1 = line1.trim(); any = true; }
    if (pc.trim() && normPostcode(pc) !== normPostcode(main?.postcode || lead.postcode || '')) { m.postcode = normPostcode(pc); any = true; }
    if (nameChanged) { m.first_name = nm.first.trim(); m.last_name = nm.last.trim() || undefined; any = true; }
    if (main && ack[main.id]) m.duplicate_ack = ack[main.id];
    if (any) out.push(m);
    for (const p of members) {
      const r = checkDob(mdob[p.id] || noDob());
      if (r.iso) out.push({ id: p.id, role: 'member', dob: r.iso, ...(ack[p.id] ? { duplicate_ack: ack[p.id] } : {}) });
    }
    for (const f of famFilled) {
      const r = checkDob(f.dob);
      out.push({ role: 'member', first_name: f.first.trim(), last_name: f.last.trim() || undefined, ...(r.iso ? { dob: r.iso } : {}) });
    }
    return out;
  };
  const validate = () => {
    const e: Record<string, string> = {};
    if (editDob && d.error && !d.empty) e.dob = d.error;
    if (editAddr && line1.trim()) { const fl = firstLineError(line1); if (fl) e.line1 = fl; }
    const pe = postcodeError(pc); if (pe) e.pc = pe;
    for (const p of members) { const r = checkDob(mdob[p.id] || noDob()); if (r.error && !r.empty) e[p.id] = r.error; }
    for (const f of fam) { const r = checkDob(f.dob); if (f.first.trim() && r.error && !r.empty) e[`f${f.k}`] = r.error; if (!f.first.trim() && !r.empty) e[`fn${f.k}`] = 'Add their first name, or remove this row.'; }
    if (editName && !nm.first.trim()) e.first = 'Their first name.';
    if (phoneE) e.phone = phoneE;
    setErrs(e);
    if (Object.keys(e).length) setTimeout(() => document.querySelector<HTMLElement>('.ds-drawer [aria-invalid="true"]')?.focus(), 0);
    return !Object.keys(e).length;
  };
  const fail = (e: unknown) => {
    if (e instanceof ApiError && e.code === 'duplicate') { setDups((e.problem.matches as PersonDuplicateMatch[]) || []); return; }
    if (e instanceof ApiError && e.code === 'validation_failed') {
      const map: Record<string, string> = {};
      for (const [k, v] of Object.entries(e.fields)) {
        if (/dob/.test(k)) map.dob = v; else if (/address_line1/.test(k)) map.line1 = v; else if (/postcode/.test(k)) map.pc = v; else if (/phone/.test(k)) map.phone = v; else setFormErr(v);
      }
      setErrs(map); return;
    }
    setFormErr(errMsg(e));
  };
  const next = async () => {
    setFormErr(null);
    if (!validate()) return;
    const persons = build();
    if (!persons.length && !contact && !noOne) { setFormErr('Add at least one detail. One is enough to save.'); return; }
    // The family step is never skipped (V1.2 A4): with the script's family question unanswered, Save goes there first.
    if (!familyAsked && !famFilled.length && !noOne && !famStep) {
      setFamStep(true);
      setTimeout(() => { const el = document.getElementById('td-fam'); el?.scrollIntoView?.({ block: 'center' }); document.getElementById('td-fam-add')?.focus(); }, 0);
      return;
    }
    if (!ok) { setFormErr(`Read it back to ${first}, then tick They confirmed.`); document.getElementById('td-ok')?.focus(); return; }
    setBusy('next');
    try { await onNext({ version: lead.version, persons, confirmed_read_back: true, source: 'call', ...(noOne && !famFilled.length ? { family_closed: true } : {}) }, contact); } catch (e) { fail(e); } finally { setBusy(''); }
  };
  const only = async () => {
    setFormErr(null);
    if (!validate()) return;
    const ps = build();
    if (!ps.length && !contact) { setFormErr('Add at least one detail. One is enough to save.'); return; }
    if (ps.some((p) => !p.id) || nameChanged) { setFormErr('Use Save & next for this one.'); return; }
    setBusy('only');
    try {
      let v = lead.version;
      if (contact) v = (await api.patchLead(lead.id, { version: v, ...contact })).lead.version;
      for (const p of ps) {
        const was = persons.find((x) => x.id === p.id)!;
        await api.patchPerson(p.id!, { version: was.version, dob: p.dob, address_line1: p.address_line1, postcode: p.postcode, source: 'call', confirmed_read_back: ok });
      }
      toast(`${first}'s details saved`);
      onSaved();
    } catch (e) { fail(e); } finally { setBusy(''); }
  };
  const onKey = useEnter(() => void next(), []);
  const altKey = (e: KeyboardEvent) => { if (e.altKey && (e.key === 'c' || e.key === 'C')) { e.preventDefault(); setOk((x) => !x); } };

  // The read-back sentence, the needed words in bold.
  const bits: ComponentChildren[] = [<b key="n">{[nm.first.trim(), nm.last.trim()].filter(Boolean).join(' ') || lead.name}</b>];
  if (editDob && d.readBack) bits.push(<b key="d">{d.words?.replace(/^[A-Za-z]+day /, '')}</b>);
  if (editAddr && line1.trim()) bits.push(<b key="l">{line1.trim()}</b>);
  if (pc.trim() && pcOk) bits.push(<b key="p">{normPostcode(pc)}</b>);
  for (const p of members) { const r = checkDob(mdob[p.id] || noDob()); if (r.words) bits.push(<span key={p.id}>{p.first_name} born <b>{r.words.replace(/^[A-Za-z]+day /, '')}</b></span>); }
  for (const f of famFilled) { const r = checkDob(f.dob); bits.push(<span key={`f${f.k}`}><b>{`${f.first.trim()} ${f.last.trim()}`.trim()}</b>{r.words ? <> born <b>{r.words.replace(/^[A-Za-z]+day /, '')}</b></> : null}</span>); }
  const setRow = (k: number, v: Partial<FamRow>) => setFam((l) => l.map((r) => (r.k === k ? { ...r, ...v } : r)));
  const addRow = () => { const k = Date.now(); setFam((l) => [...l, { k, first: '', last: famSurname, dob: noDob() }]); setNoOne(false); setTimeout(() => document.getElementById(`td-f${k}-first`)?.focus(), 0); };
  const left = alt && emailBad ? <span class="ds-help warn"><Icon name="circle-alert" />Other email will be left out</span> : formErr ? <span class="ds-help err" role="alert">{formErr}</span> : null;

  return (
    <Drawer icon="check" title="Take details" sub={<>{lead.name} · type as {first} says it</>} onClose={close}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={close}>Cancel</button>}>
        {left}
        <button type="button" class="ds-btn secondary" disabled={!!busy || !main} onClick={only}>{busy === 'only' ? 'Saving…' : 'Save only'}</button>
        <button type="button" class="ds-btn primary" disabled={!!busy} onClick={next}>{busy === 'next' ? 'Saving…' : famStep || familyAsked || famFilled.length || noOne ? 'Save & next' : 'Next: family'}<Enter /></button>
      </Foot>}>
      <div class="ds-form" onKeyDown={(e) => { altKey(e); onKey(e); }}>
        {discard ? (
          <div class="ds-note warn" role="alertdialog" aria-label="Discard what you typed?">
            <span><b>Discard what you typed?</b> Nothing has been saved yet.</span>
            <span class="ds-row ds-gap-8">
              <button type="button" class="ds-btn secondary sm" data-autofocus ref={(el) => el?.focus()} onClick={() => setDiscard(false)}>Keep typing</button>
              <button type="button" class="ds-btn danger sm" onClick={onClose}>Discard</button>
            </span>
          </div>
        ) : null}
        <Sec state={nameChanged ? 'ok' : ''}>
          {editName ? (
            <div class="ds-grid2">
              <div class="ds-field"><Label html="td-first" req>First name</Label>
                <input id="td-first" class={`ds-input${errs.first ? ' is-error' : ''}`} autocomplete="off" value={nm.first} aria-invalid={errs.first ? 'true' : undefined} onInput={(e) => setNm({ ...nm, first: val(e) })} />
                {errs.first ? <div class="ds-help err">{errs.first}</div> : null}</div>
              <div class="ds-field"><Label html="td-last">Last name</Label>
                <input id="td-last" class="ds-input" autocomplete="off" value={nm.last} onInput={(e) => setNm({ ...nm, last: val(e) })} /></div>
            </div>
          ) : (
            // 7 Dec (Hamza): the whole Name row opens the name fields, not only "Fix spelling".
            <div class="ds-row ds-gap-12" role={main ? 'button' : undefined} tabIndex={main ? 0 : undefined} style={main ? { cursor: 'pointer' } : undefined}
              onClick={main ? () => { setEditName(true); setTimeout(() => document.getElementById('td-first')?.focus(), 0); } : undefined}
              onKeyDown={main ? (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); setEditName(true); setTimeout(() => document.getElementById('td-first')?.focus(), 0); } } : undefined}>
              <span class="ds-label">Name</span><span>{lead.name}</span>
              {main ? <span class="ds-btn ghost sm" aria-hidden="true">Fix spelling</span> : null}</div>
          )}
        </Sec>
        {dups.map((x) => (
          <div class="ds-note warn" key={x.person_id}>
            <span>{x.name}, {x.dob_display}, is already on {x.lead_name}'s sign-up.</span>
            <button type="button" class="ds-btn secondary sm" onClick={() => { const p = persons.find((y) => nameOf(y).toLowerCase() === x.name.toLowerCase()) || main; if (p) setAck({ ...ack, [p.id]: x.person_id }); setDups(dups.filter((y) => y !== x)); }}>Still save</button>
          </div>
        ))}
        <Sec state={!editDob || d.iso ? 'ok' : focus !== 'address' ? 'now' : ''}>
          {editDob ? (
            <DobInput ds req id="td-dob" label="Date of birth" value={dob} error={errs.dob} onChange={setDob} autofocus={focus !== 'address'} />
          ) : (
            <div class="ds-row ds-gap-12"><span class="ds-label">Date of birth</span><span class="ds-num">{main?.dob_masked} · on file</span>
              <button type="button" class="ds-btn ghost sm" onClick={() => setEditDob(true)}>Change</button></div>
          )}
        </Sec>
        <Sec state={pcOk ? 'ok' : ''}>
          <Label html="td-pc" req>Postcode</Label>
          <div class="ds-row ds-gap-8">
            <input id="td-pc" class={`ds-input ds-w-pc${errs.pc ? ' is-error' : pcOk ? ' ok' : ''}`} autocomplete="off" value={pc} aria-invalid={errs.pc ? 'true' : undefined}
              onInput={(e) => setPc(val(e).toUpperCase())} />
            {pc.trim() && pcOk && !/^KY/i.test(pc.trim()) ? <span class="ds-help warn">Outside the KY area: check it</span> : null}
          </div>
          {errs.pc ? <div class="ds-help err">{errs.pc}</div> : null}
        </Sec>
        <Sec state={!editAddr || l1Ok ? 'ok' : focus === 'address' ? 'now' : ''}>
          {editAddr ? (
            <>
              <Label html="td-l1" req>First line of address</Label>
              <div class="ds-control">
                <input id="td-l1" class={`ds-input lg${errs.line1 ? ' is-error' : l1Ok ? ' ok' : ''}`} autocomplete="off" value={line1} placeholder="House number or name, and the street"
                  aria-invalid={errs.line1 ? 'true' : undefined} data-autofocus={focus === 'address' ? '' : undefined}
                  onInput={(e) => setLine1(val(e))} onBlur={(e) => { const v = val(e); setErrs((x) => { const n = { ...x }; const fl = v.trim() ? firstLineError(v) : null; if (fl) n.line1 = fl; else delete n.line1; return n; }); }} />
                {l1Ok ? <span class="trail ok"><Icon name="check" /></span> : null}
              </div>
              {errs.line1 ? <div class="ds-help err">{errs.line1}</div> : <div class="ds-help">Typed as they say it. No address finder yet.</div>}
            </>
          ) : (
            <div class="ds-row ds-gap-12"><span class="ds-label">First line</span><span>{main?.address_masked} · on file</span>
              <button type="button" class="ds-btn ghost sm" onClick={() => setEditAddr(true)}>Change</button></div>
          )}
        </Sec>
        {members.map((p) => {
          const r = checkDob(mdob[p.id] || noDob());
          return (
            <Sec key={p.id} state={r.iso ? 'ok' : ''}>
              <DobInput ds id={`td-${p.id}`} label={`${p.first_name}'s date of birth`} value={mdob[p.id] || noDob()} error={errs[p.id]} onChange={(v) => setMdob({ ...mdob, [p.id]: v })} />
            </Sec>
          );
        })}
        <Sec state={famFilled.length || noOne || familyAsked ? 'ok' : famStep ? 'now' : ''}>
          <div id="td-fam" class="ds-stack-8">
            <div class="ds-row ds-gap-12"><span class="ds-label">Family joining {first}</span>
              {familyAsked ? <span class="ds-meta">{lead.family_closed ? "That's everyone" : 'Asked already'}</span> : <span class="ds-meta">Ask: is anyone else joining?</span>}</div>
            {famStep && !famFilled.length && !noOne ? <div class="ds-help warn" role="alert"><Icon name="circle-alert" />Ask about family first: add them below, or tick No one else. Press Save again to skip.</div> : null}
            {fam.map((f) => (
              <div class="ds-fam-row" key={f.k}>
                <div class="ds-grid2">
                  <div class="ds-field"><Label html={`td-f${f.k}-first`}>First name</Label>
                    <input id={`td-f${f.k}-first`} class={`ds-input${errs[`fn${f.k}`] ? ' is-error' : ''}`} autocomplete="off" value={f.first} onInput={(e) => setRow(f.k, { first: val(e) })} />
                    {errs[`fn${f.k}`] ? <div class="ds-help err">{errs[`fn${f.k}`]}</div> : null}</div>
                  <div class="ds-field"><Label html={`td-f${f.k}-last`}>Last name</Label>
                    <input id={`td-f${f.k}-last`} class="ds-input" autocomplete="off" value={f.last} onInput={(e) => setRow(f.k, { last: val(e) })} /></div>
                </div>
                <div class="ds-row ds-gap-8 ds-wrap">
                  <DobInput ds id={`td-f${f.k}`} label="Date of birth (if they know it)" value={f.dob} error={errs[`f${f.k}`]} onChange={(v) => setRow(f.k, { dob: v })} />
                  <button type="button" class="ds-btn ghost sm" onClick={() => setFam((l) => l.filter((r) => r.k !== f.k))}><Icon name="x" class="i sm" />Remove</button>
                </div>
              </div>
            ))}
            <div class="ds-row ds-gap-12 ds-wrap">
              <button type="button" id="td-fam-add" class="ds-btn dashed sm" onClick={addRow}><Icon name="plus" class="i sm" />Add a family member</button>
              {!familyAsked && !famFilled.length ? <Check id="td-noone" on={noOne} set={setNoOne}>No one else</Check> : null}
            </div>
          </div>
        </Sec>
        <Sec state={alt ? 'now' : ''}>
          <button type="button" class="ds-toggle" aria-expanded={alt} onClick={() => setAlt(!alt)}>
            <Icon name="chevron-down" class={`i sm${alt ? '' : ' rot'}`} />Different phone or email?<span class="opt">Optional</span>
          </button>
          {alt ? (
            <div class="ds-grid2">
              <div class="ds-field">
                <Label html="td-ph">Other phone</Label>
                <input id="td-ph" class={`ds-input${errs.phone ? ' is-error' : ''}`} inputMode="tel" autocomplete="off" placeholder="e.g. 07700 900123" value={phone} onInput={(e) => setPhone(val(e))} aria-invalid={errs.phone ? 'true' : undefined} />
                <div class={`ds-help${errs.phone ? ' err' : ''}`}>{errs.phone || (lead.phone ? `Replaces ${lead.phone}. Leave blank to keep it.` : 'Their number.')}</div>
              </div>
              <div class="ds-field">
                <Label html="td-em">Other email</Label>
                <div class="ds-control">
                  <input id="td-em" class={`ds-input${emailBad ? ' is-warn' : ''}`} inputMode="email" autocomplete="off" placeholder="name@example.com" value={email} onInput={(e) => setEmail(val(e))} />
                  {emailBad ? <span class="trail warn"><Icon name="circle-alert" /></span> : null}
                </div>
                <div class={`ds-help${emailBad ? ' warn' : ''}`}>{emailBad ? "Needs an ending, like .com. Won't block saving." : lead.email ? `Replaces ${lead.email}.` : 'Optional.'}</div>
              </div>
            </div>
          ) : null}
        </Sec>
        <Sec state={ok ? 'ok' : ''}>
          <div class="ds-readback">
            <span class="ds-eyebrow gold">Read it back</span>
            <q>So that's {bits.map((b, i) => <span key={i}>{i ? ', ' : ''}{b}</span>)}?</q>
            <div class="foot">
              <Check id="td-ok" on={ok} set={setOk}><b>They confirmed</b></Check>
              <span class="ds-keys-hint">Click, or <Kbd k="Alt" /> + <Kbd k="C" /></span>
              <span class="ds-meta">Shows ✓ Complete once saved</span>
            </div>
          </div>
        </Sec>
      </div>
    </Drawer>
  );
}

// ------------------------------------------------------------ 03 Add family member
/** The family surname: the last word with any particles before it, as the server sorts (Find::surname). A sign-up
 *  name is split at the first space, so "Mary Jane Smith" has last_name "Jane Smith": her family are Smiths. */
const PARTICLES = new Set(['van', 'von', 'der', 'den', 'de', 'del', 'della', 'di', 'da', 'du', 'le', 'la', 'ten', 'ter', 'bin', 'al', 'el', 'st', 'st.']);
export function surnameOf(last: string): string {
  const w = last.trim().split(/\s+/).filter(Boolean);
  if (w.length < 2) return w[0] || '';
  const out = [w.pop()!];
  while (w.length && PARTICLES.has(w[w.length - 1].toLowerCase())) out.unshift(w.pop()!);
  return out.join(' ');
}
const RELS: Array<[Relationship, string]> = [['partner', 'Partner'], ['child', 'Child'], ['parent', 'Parent'], ['sibling', 'Sibling'], ['other', 'Other']];
export function AddFamily({ lead, persons, onAdded, onClose }: { lead: LeadDetailLead; persons: Person[]; onAdded: () => void; onClose: () => void }) {
  const main = persons.find((p) => p.role === 'main') || null;
  const mainFirst = main?.first_name || lead.first_name;
  const surname = surnameOf(main?.last_name || lead.name.split(/\s+/).slice(1).join(' '));
  const [firstN, setFirst] = useState('');
  const [last, setLast] = useState(surname);
  const [dob, setDob] = useState(noDob());
  const [later, setLater] = useState(false);
  const [same, setSame] = useState(true);
  const [rel, setRel] = useState<Relationship | null>(null);
  const [samePhone, setSamePhone] = useState(true);
  const [ph, setPh] = useState('');
  const [line1, setLine1] = useState('');
  const [pc, setPc] = useState('');
  const [err, setErr] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const [version, setVersion] = useState(lead.version);
  const [added, setAdded] = useState<string[]>([]);
  const named = persons.filter((p) => p.first_name || p.role === 'main');
  const d = checkDob(dob);

  const reset = () => { setFirst(''); setLast(surname); setDob(noDob()); setLater(false); setSame(true); setRel(null); setSamePhone(true); setPh(''); setLine1(''); setPc(''); setErr({}); setTimeout(() => document.getElementById('af-first')?.focus(), 0); };
  const add = async (another: boolean) => {
    const e: Record<string, string> = {};
    if (!firstN.trim()) e.first = 'Add their first name.';
    if (!later && d.error && !d.empty) e.dob = d.error;
    if (!same) {
      const fl = line1.trim() ? firstLineError(line1) : 'Add their first line, or switch on Same address.'; if (fl) e.line1 = fl;
      const pe = pc.trim() ? postcodeError(pc) : 'Add their postcode, or switch on Same address.'; if (pe) e.pc = pe;
    }
    if (!samePhone && ph.trim() && ph.replace(/\D/g, '').length < 10) e.ph = 'Use a UK phone number, like 07700 900123.';
    setErr(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try {
      const person: DetailsPerson = { role: 'member', first_name: firstN.trim(), last_name: last.trim() || undefined, phone_same: samePhone };
      if (rel) person.relationship = rel;
      if (!samePhone && ph.trim()) person.phone = ph.trim();
      if (!later && d.iso) person.dob = d.iso;
      if (!same) { person.address_line1 = line1.trim(); person.postcode = normPostcode(pc); }
      const r = await api.addPerson(lead.id, { version, person });
      setVersion(r.lead.version);
      const nm = `${firstN.trim()} ${last.trim()}`.trim();
      toast(`${nm} added${r.person.age !== null ? ` (age ${r.person.age})` : ''}`);
      setAdded([...added, nm]);
      onAdded();
      if (another) reset(); else onClose();
    } catch (x) {
      if (x instanceof ApiError && x.code === 'validation_failed') {
        const m: Record<string, string> = {};
        for (const [k, v] of Object.entries(x.fields)) m[/dob/.test(k) ? 'dob' : /first/.test(k) ? 'first' : /address/.test(k) ? 'line1' : /postcode/.test(k) ? 'pc' : /phone/.test(k) ? 'ph' : 'form'] = v;
        setErr(m);
      } else setErr({ form: errMsg(x) });
    } finally { setBusy(false); }
  };
  const onKey = useEnter(() => void add(false), []);
  const total = named.length + added.length + (firstN.trim() ? 1 : 0);
  // The same count as the Family card behind: names still to get count too, until That's everyone.
  const toGet = lead.family_closed ? 0 : Math.max(0, lead.placeholders - added.length);
  const count = named.length + added.length + toGet;

  return (
    <Drawer icon="users" title="Add family member" sub={`Someone joining with ${lead.name}.`} onClose={onClose}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}>
        {err.form ? <span class="ds-help err" role="alert">{err.form}</span> : null}
        <button type="button" class="ds-btn secondary" disabled={busy} onClick={() => add(true)}>Add another</button>
        <button type="button" class="ds-btn primary" disabled={busy} onClick={() => add(false)}><Icon name="plus" class="i" />{busy ? 'Adding…' : 'Add to family'}<Enter /></button>
      </Foot>}>
      <div class="ds-form" onKeyDown={onKey}>
        <div class="ds-fam-mini">
          <div class="hd"><span class="ds-eyebrow">{mainFirst}'s family</span><span class="ds-meta">{count} {count === 1 ? 'person' : 'people'}, counting {mainFirst}{toGet ? ` · ${toGet} still to name` : ''}</span></div>
          {named.map((p) => {
            const nm = nameOf(p, lead.name);
            return <div class="r" key={p.id}><span class="ds-avatar sm" aria-hidden="true">{initials(nm)}</span><b>{nm}</b><span class="rel">{relWord(p)}</span><span class="age">{p.age ?? ''}</span><DentallyWord p={p} /></div>;
          })}
          {added.map((nm) => <div class="r" key={nm}><span class="ds-avatar sm" aria-hidden="true">{initials(nm)}</span><b>{nm}</b><span class="rel">Just added</span></div>)}
          {(lead.family_slots || []).slice(added.length, added.length + toGet).map((h, i) => h ? <div class="r" key={`h${i}`}><span class="ds-avatar sm" aria-hidden="true">?</span><b>Name needed</b><span class="rel">{h}</span></div> : null)}
          {firstN.trim() ? <div class="r new"><span class="ds-avatar sm" aria-hidden="true">{initials(`${firstN} ${last}`)}</span><b>{`${firstN.trim()} ${last.trim()}`}</b><span class="rel">adding now, will make {total}</span></div> : null}
        </div>
        <div class="ds-grid2">
          <div class="ds-field">
            <Label html="af-first" req>First name</Label>
            <input id="af-first" class={`ds-input lg${err.first ? ' is-error' : ''}`} autocomplete="off" value={firstN} data-autofocus onInput={(e) => setFirst(val(e))} aria-invalid={err.first ? 'true' : undefined} />
            <div class={`ds-help${err.first ? ' err' : ''}`}>{err.first || "As they'd like to be called"}</div>
          </div>
          <div class="ds-field">
            <Label html="af-last" req>Last name</Label>
            <input id="af-last" class="ds-input lg" autocomplete="off" value={last} onInput={(e) => setLast(val(e))} />
            {last && last === surname ? <div class="ds-help"><Icon name="check" />Filled from {mainFirst}, change if needed</div> : null}
          </div>
        </div>
        <div class="ds-dob-row">
          {later ? <div class="ds-field"><span class="ds-label">Date of birth</span><span class="ds-meta">Left for later. It shows as Missing: DOB.</span></div>
            : <DobInput ds req id="af-dob" label="Date of birth" value={dob} error={err.dob} onChange={setDob} />}
          <Check id="af-later" on={later} set={setLater}>Don't know yet</Check>
        </div>
        <div class="ds-field">
          <span class="ds-label" id="af-rel">Relationship to {mainFirst}<span class="opt">optional</span></span>
          <div class="ds-segmented full" role="radiogroup" aria-labelledby="af-rel">
            {RELS.map(([k, l]) => <button key={k} type="button" role="radio" aria-checked={rel === k} class={rel === k ? 'on' : ''} onClick={() => setRel(rel === k ? null : k)}>{l}</button>)}
          </div>
        </div>
        <div class={`ds-tg${same ? ' on' : ''}`}>
          <Switch on={same} set={setSame} label={`Same address as ${mainFirst}`} />
          <div class="txt">
            <b>Same address as {mainFirst}</b>
            <span>{same ? `Updates for both if ${mainFirst}'s address changes` : 'Off, so add their own first line and postcode'}</span>
            {same ? (
              <div class="ds-addr-mini"><Icon name="map-pin" />
                <div>{main?.has_address ? <>{main.address_masked}</> : <span class="miss"><Icon name="circle-alert" />First line still to get from {mainFirst}</span>}
                  <div>{main?.postcode || lead.postcode || ''}</div></div>
              </div>
            ) : (
              <div class="ds-grid2 ds-mt-8">
                <div class="ds-field"><Label html="af-l1">First line</Label><input id="af-l1" class={`ds-input${err.line1 ? ' is-error' : ''}`} autocomplete="off" value={line1} onInput={(e) => setLine1(val(e))} />{err.line1 ? <div class="ds-help err">{err.line1}</div> : null}</div>
                <div class="ds-field"><Label html="af-pc">Postcode</Label><input id="af-pc" class={`ds-input${err.pc ? ' is-error' : ''}`} autocomplete="off" value={pc} onInput={(e) => setPc(val(e).toUpperCase())} />{err.pc ? <div class="ds-help err">{err.pc}</div> : null}</div>
              </div>
            )}
          </div>
        </div>
        <div class={`ds-tg${samePhone ? ' on' : ''}`}>
          <Switch on={samePhone} set={setSamePhone} label={`Same phone as ${mainFirst}`} />
          <div class="txt">
            <b>Same phone as {mainFirst}</b>
            <span>{samePhone ? `We ring ${mainFirst}'s number for them` : `Off, so add ${firstN.trim() || 'their'}${firstN.trim() ? "'s" : ''} own number, or leave it blank`}</span>
            {samePhone ? null : (
              <div class="ds-control ds-mt-8"><span class="lead"><Icon name="phone" class="i" /></span>
                <input class={`ds-input${err.ph ? ' is-error' : ''}`} inputMode="tel" autocomplete="off" placeholder="e.g. 07700 900456" aria-label="Their own phone, optional" value={ph} onInput={(e) => setPh(val(e))} /></div>
            )}
            {err.ph ? <div class="ds-help err">{err.ph}</div> : null}
          </div>
        </div>
      </div>
    </Drawer>
  );
}

// ------------------------------------------------------------ 04 Call back
const fDayMonth = new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'Europe/London' });
const fNow = new Intl.DateTimeFormat('en-GB', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: 'Europe/London' });
const fMonth = new Intl.DateTimeFormat('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' });
const isoDay = (y: number, m: number, d: number) => `${y}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`;

export function CallBack({ lead, quick, onPick, onClose }: { lead: LeadDetailLead; quick?: CallbackOption[]; onPick: (v: { at: string; said?: string }) => Promise<void>; onClose: () => void }) {
  const [opts, setOpts] = useState<CallbackOption[] | null>(quick?.length ? quick : null);
  const [at, setAt] = useState<string | null>(null);
  const [custom, setCustom] = useState(false);
  const t = londonToday();
  const today = isoDay(t.y, t.m, t.d);
  const [month, setMonth] = useState({ y: t.y, m: t.m });
  const [day, setDay] = useState(today);
  const [slot, setSlot] = useState('');
  const [check, setCheck] = useState<{ ok: boolean; reason?: string; message?: string; assignee?: string } | null>(null);
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const last = meStore.get()?.practice?.last_callback_time || '20:45';
  useEffect(() => { if (!opts) api.callbackOptions(lead.id).then((r) => setOpts(r.quick)).catch(() => setOpts([])); }, [lead.id]);
  useEffect(() => {
    if (!at) { setCheck(null); return; }
    let live = true;
    api.callbackOptions(lead.id, at).then((r) => live && setCheck(r.check ? { ok: r.check.ok, reason: r.check.reason, message: r.check.message, assignee: r.check.assignee?.name } : null))
      .catch((e) => live && setCheck({ ok: false, reason: errMsg(e) }));
    return () => { live = false; };
  }, [at]);
  const quickList = (opts || []).slice(0, 4);
  const pickQuick = (o: CallbackOption) => { setCustom(false); setSlot(''); setAt(o.at); };
  const pick = (n: number) => { if (n <= quickList.length) pickQuick(quickList[n - 1]); else if (n === quickList.length + 1) setCustom(true); };
  const slots: string[] = [];
  for (let h = 8; h <= 21; h++) for (const m of [0, 30]) { const s = `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`; if (s <= '21:00') slots.push(s); }
  const nowHm = time(serverNow());
  const slotOff = (s: string) => s > last || (day === today && s <= nowHm);
  const lastSlot = [...slots].reverse().find((s) => s <= last);
  // Month grid, Monday first.
  const first = new Date(Date.UTC(month.y, month.m - 1, 1));
  const lead0 = (first.getUTCDay() + 6) % 7;
  const cells = Array.from({ length: 42 }, (_, i) => { const dt = new Date(Date.UTC(month.y, month.m - 1, 1 + i - lead0)); return { iso: isoDay(dt.getUTCFullYear(), dt.getUTCMonth() + 1, dt.getUTCDate()), d: dt.getUTCDate(), out: dt.getUTCMonth() + 1 !== month.m }; });
  const rows = cells.slice(35).every((c) => c.out) ? cells.slice(0, 35) : cells;
  const shift = (n: number) => { const m = month.m + n; setMonth({ y: month.y + Math.floor((m - 1) / 12), m: ((m - 1 + 12) % 12) + 1 }); };
  const chooseSlot = (s: string) => { setSlot(s); setAt(londonToIso(day, s)); };
  const submit = async () => { if (!at || (check && !check.ok)) return; setBusy(true); try { await onPick({ at, said: note.trim() || undefined }); } finally { setBusy(false); } };
  const onKey = useEnter(() => void submit(), []);
  const bestTime = lead.best_time;

  return (
    <Drawer icon="history" title="Call back" pick={pick} onClose={onClose}
      sub={<>{lead.name}{bestTime ? ` · best time ${bestTime.toLowerCase()}` : ''} · now {fNow.format(serverNow()).replace(',', '')}</>}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}>
        {at ? <span class="ds-summary">{check && !check.ok ? <span class="ds-help err">{check.reason || "That time can't be booked."}</span> : <>Ring {lead.first_name} <b>{fDayMonth.format(new Date(at)).replace(',', '')}, {time(at)}</b></>}</span> : null}
        <button type="button" class="ds-btn primary" disabled={!at || busy || (!!check && !check.ok)} onClick={submit}>{busy ? 'Booking…' : 'Set call-back'}<Enter /></button>
      </Foot>}>
      <div class="ds-form" onKeyDown={onKey}>
        <div class="ds-row"><span class="ds-label">When</span><span class="ds-ml-auto"><KeysHint n={quickList.length + 1} /></span></div>
        <div class="ds-picks">
          {quickList.map((o, i) => (
            <button type="button" key={o.at} class={`ds-pick${at === o.at && !custom ? ' on' : ''}`} aria-pressed={at === o.at && !custom} onClick={() => pickQuick(o)}>
              {o.label.replace(/\s*\d{1,2}:\d{2}.*$/, '')}<span class="w">{time(o.at)}</span>
              {bestTime && o.note && /best/i.test(o.note) ? <span class="best">Best time</span> : null}
              <Kbd k={i + 1} />
            </button>
          ))}
          <button type="button" class={`ds-pick${custom ? ' on' : ''}`} aria-pressed={custom} onClick={() => setCustom(true)}><Icon name="calendar" class="i" />Pick a time<Kbd k={quickList.length + 1} /></button>
          {opts === null ? <span class="ds-meta">Loading times…</span> : null}
        </div>
        {custom ? (
          <div class="ds-pickwhen">
            <div class="ds-calwrap">
              <div class="ds-calcard">
                <div class="head"><b>{fMonth.format(first)}</b>
                  <span class="ds-row ds-gap-4">
                    <button type="button" class="ds-btn secondary icon sm" aria-label="Last month" disabled={month.y === t.y && month.m === t.m} onClick={() => shift(-1)}><Icon name="chevron-left" class="i sm" /></button>
                    <button type="button" class="ds-btn secondary icon sm" aria-label="Next month" onClick={() => shift(1)}><Icon name="chevron-right" class="i sm" /></button>
                  </span>
                </div>
                <div class="ds-grid7" role="grid" aria-label="Pick a day">
                  {['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].map((w) => <span class="dow" key={w}>{w}</span>)}
                  {rows.map((c) => {
                    const past = c.iso < today;
                    return (
                      <button type="button" key={c.iso} class={`d${c.out ? ' out' : ''}${past ? ' past' : ''}${c.iso === today ? ' tdy' : ''}${c.iso === day ? ' sel' : ''}`}
                        disabled={past} aria-pressed={c.iso === day} aria-label={c.iso} onClick={() => { setDay(c.iso); setSlot(''); setAt(null); }}>{c.d}</button>
                    );
                  })}
                </div>
                <div class="foot"><span><i class="tdy" />Today</span><span><i class="sel" />Chosen</span></div>
              </div>
              <div class="ds-slots">
                <div class="head"><b>{fDayMonth.format(new Date(day + 'T12:00:00Z')).replace(',', '')}</b><span class="ds-meta">30 min</span></div>
                <div class="list" ref={(el) => { if (el && !slot) el.scrollTop = 0; }}>
                  {slots.map((s) => {
                    const off = slotOff(s);
                    return (
                      <button type="button" key={s} class={`slot${slot === s ? ' sel' : ''}${off ? ' off' : ''}`} disabled={off} aria-pressed={slot === s} onClick={() => chooseSlot(s)}>
                        {s}{slot === s ? <Icon name="check" class="i sm s" /> : s === lastSlot ? <span class="s">Last slot</span> : off && s > last ? <span class="s">Closed</span> : bestTime && s === '17:00' && /5|after work|evening/i.test(bestTime) ? <span class="s">Best time</span> : null}
                      </button>
                    );
                  })}
                </div>
              </div>
            </div>
            <p class="ds-help"><Icon name="clock" />Calls and texts only go out 08:00–21:00. Last call-back slot {lastSlot || last}.</p>
          </div>
        ) : null}
        <div class="ds-grid2">
          <div class="ds-field">
            <Label html="cb-note" opt="optional">Note</Label>
            <input id="cb-note" class="ds-input" autocomplete="off" maxLength={80} placeholder="e.g. They asked to ring after work" value={note} onInput={(e) => setNote(val(e))} />
            <div class="ds-counter"><span>Shows on Call-backs. No health details.</span><span class="n">{note.length} / 80</span></div>
          </div>
          <div class="ds-field">
            <span class="ds-label">Goes to</span>
            <div class="ds-goes"><Icon name="user" class="i" />{check?.assignee || (at && !custom ? opts?.find((x) => x.at === at)?.assignee?.name : null) || (at ? 'Whoever is on shift' : 'Pick a time first')}</div>
            <div class="ds-help">{check?.message || 'Set by the rota for that time.'}</div>
          </div>
        </div>
      </div>
    </Drawer>
  );
}

// ------------------------------------------------------------ 05 More menu (popover over the outcome bar)
export type MoreKey = 'v' | 'w' | 't' | 'h' | 's' | 'o' | 'k' | 'e';
/** V1.2 A3: nothing is pre-highlighted (Enter never logs Left voicemail by accident); Skip for now moves on with no
 *  call outcome; the two red ones (Delete my details, They said stop) have no single-key shortcut and each confirms. */
export function MoreMenu({ live, canCall, onPick, onClose }: { live: boolean; canCall: boolean; onPick: (k: MoreKey) => void; onClose: () => void }) {
  const items: Array<[MoreKey, IconName, string, string, boolean, boolean?]> = [
    ['v', 'voicemail', 'Left voicemail', 'Try again another day', live && canCall],
    ['k', 'arrow-right', 'Skip for now', 'No outcome · back in about 2 hours', live],
    ['w', 'phone-off', 'Wrong number', 'Mark the number as wrong', live],
    ['t', 'message-square-text', 'Prefers messages', 'WhatsApp or email from now on', live],
    ['h', 'circle-help', 'Ask Hamza', 'Send to Hamza with a note', live],
    ['o', 'lock', 'Staff-only note', 'Also a patient somewhere else', true],
    ['e', 'x', 'Delete my details', 'They asked us to delete them: Hamza does it', live, true],
    ['s', 'hand', 'They said stop', 'Nobody contacts them again. Permanent', live, true],
  ];
  const red = (k: MoreKey) => k === 's' || k === 'e';
  const [i, setI] = useState(-1);
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const prev = document.activeElement as HTMLElement | null;
    // Above the More button (design-mocks/05), not over the script: anchored through the DOM (no inline styles in CSP).
    const btn = document.querySelector<HTMLElement>('.ds-outcome .more');
    if (btn && ref.current && innerWidth >= 900) {
      const r = btn.getBoundingClientRect();
      ref.current.style.right = `${Math.max(16, innerWidth - r.right - 8)}px`;
      ref.current.style.bottom = `${innerHeight - r.top + 10}px`;
    }
    ref.current?.focus();
    return () => prev?.focus?.();
  }, []);
  const go = (k: MoreKey) => { onClose(); onPick(k); };
  const onKey = (e: KeyboardEvent) => {
    const k = e.key.toLowerCase();
    if (k === 'escape' || k === 'm') { e.preventDefault(); e.stopPropagation(); onClose(); return; }
    if (k === 'arrowdown' || k === 'arrowup') {
      e.preventDefault();
      let n = i < 0 && k === 'arrowup' ? 0 : i;
      for (let s = 0; s < items.length; s++) { n = (n + (k === 'arrowdown' ? 1 : -1) + items.length) % items.length; if (items[n][4]) break; }
      setI(n); return;
    }
    if (k === 'enter') { e.preventDefault(); if (i >= 0 && items[i]?.[4]) go(items[i][0]); return; }
    const m = items.find((x) => x[0] === k && x[4] && !red(x[0]));
    if (m) { e.preventDefault(); go(m[0]); }
  };
  return (
    <div class="layer ds-menu-layer" onKeyDown={onKey}>
      <div class="ds-menu-scrim" onClick={onClose} />
      <div ref={ref} class="ds-menu" role="menu" aria-label="More" tabIndex={-1} aria-activedescendant={i >= 0 ? `mi-${items[i]?.[0]}` : undefined}>
        {items.flatMap(([k, ic, h, sub, on, stop], n) => [
          stop && k === 'e' ? <div class="sep" role="separator" key="sep" /> : null,
          <button type="button" role="menuitem" id={`mi-${k}`} key={k} class={`mi${stop ? ' stop' : ''}${n === i ? ' hover' : ''}`} disabled={!on} onMouseEnter={() => on && setI(n)} onClick={() => go(k)}>
            <span class="ic" aria-hidden="true"><Icon name={ic} /></span><span class="t"><b>{h}</b><span>{sub}</span></span>{red(k) ? null : <Kbd k={k.toUpperCase()} />}
          </button>,
        ])}
        <div class="mf"><Kbd k="↑" /><Kbd k="↓" />to move · <Kbd k={<Icon name="corner-down-left" class="i sm" />} />to pick · <Kbd k="Esc" />to close</div>
      </div>
    </div>
  );
}

// ------------------------------------------------------------ 05 Not interested
export function NotInterested({ lead, persons, onSubmit, onStop, onClose }: {
  lead: LeadDetailLead; persons: Person[]; onSubmit: (v: { reason: LostReason; note?: string; no_more_contact: boolean }) => Promise<void>; onStop: () => void; onClose: () => void;
}) {
  const [reason, setReason] = useState<LostReason | ''>('');
  const [note, setNote] = useState('');
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  const others = persons.filter((p) => p.role === 'member' && p.first_name);
  const submit = async () => {
    if (!reason) { setErr('Pick a reason.'); return; }
    if (reason === 'other' && !note.trim()) { setErr('Add a short note for Other.'); document.getElementById('ni-note')?.focus(); return; }
    setBusy(true);
    try { await onSubmit({ reason, note: note.trim() || undefined, no_more_contact: false }); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  const onKey = useEnter(() => void submit(), []);
  const famWord = others.length ? `${lead.first_name} and ${others.map((p) => p.first_name).join(', ').replace(/, ([^,]*)$/, ' and $1')} leave` : `${lead.first_name} leaves`;
  return (
    <Drawer icon="ban" title="Not interested" sub={[lead.name, lead.age ?? null, lead.postcode].filter((x) => x !== null && x !== '').join(' · ')} onClose={onClose}
      pick={(n) => { const r = LOST_REASONS[n - 1]; if (r) { setReason(r[0]); setErr(''); } }}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}>
        {err ? <span class="ds-help err" role="alert">{err}</span> : null}
        <button type="button" class="ds-btn primary" disabled={busy} onClick={submit}>{busy ? 'Saving…' : 'Save & next'}<Enter /></button>
      </Foot>}>
      <div class="ds-form" onKeyDown={onKey}>
        <div class="ds-row"><Label req>Why not?</Label><span class="ds-ml-auto"><KeysHint n={LOST_REASONS.length} /></span></div>
        <div class="ds-radio-cards two" role="radiogroup" aria-label="Why not?">
          {LOST_REASONS.map(([k, l], n) => <Radio key={k} name="ni" on={reason === k} pick={() => { setReason(k); setErr(''); }} k={n + 1}>{l.replace(' (note)', '')}</Radio>)}
        </div>
        <div class="ds-field">
          <Label html="ni-note" opt={reason === 'other' ? 'needed for Other' : 'optional'}>Note</Label>
          <textarea id="ni-note" class="ds-textarea" maxLength={200} value={note} onInput={(e) => setNote(val(e))} placeholder="Their words, in short. No health details." />
          <div class="ds-counter"><span>Staff only. Never sent to them.</span><span class="n">{note.length} / 200</span></div>
        </div>
        <div class="ds-check-box">
          <h4><Icon name="info" />Before you save</h4>
          <ul>
            <li>{famWord} every call list (the whole sign-up).</li>
            <li>Any message waiting to go to them is cancelled.</li>
            <li>Undo for 10 seconds from the message at the bottom.</li>
          </ul>
        </div>
        <p class="ds-meta">They want no contact at all? <button type="button" class="linkish" onClick={onStop}>Use They said stop</button>.</p>
      </div>
    </Drawer>
  );
}

// ------------------------------------------------------------ 05 They said stop / Wrong number / Prefers messages / Ask Hamza
export function StopConfirm({ lead, persons, onConfirm, onClose }: { lead: LeadDetailLead; persons: Person[]; onConfirm: (v: { channels: ['all']; how: 'phone'; note?: string }) => Promise<void>; onClose: () => void }) {
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const others = persons.filter((p) => p.role === 'member' && p.first_name);
  const go = async () => { setBusy(true); try { await onConfirm({ channels: ['all'], how: 'phone', note: note.trim() || undefined }); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); } };
  return (
    <ConfirmDialog icon="hand" title={`Stop all contact with ${lead.name}?`} onClose={onClose}
      sub={`${lead.first_name} asked us to stop. This is permanent: nobody at the clinic will call, text, WhatsApp or email ${others.length ? 'this sign-up' : 'them'} again.`}
      foot={<><button type="button" class="ds-btn secondary" onClick={onClose} data-autofocus>Go back<Kbd k="Esc" /></button>
        <span class="end">{err ? <span class="ds-help err">{err}</span> : null}<button type="button" class="ds-btn danger solid" disabled={busy} onClick={go}>{busy ? 'Stopping…' : 'Stop all contact'}<Enter /></button></span></>}>
      <div class="ds-what">
        <div class="r"><Icon name="list" /><span>Removed from <b>every call list</b>, today and later.</span></div>
        <div class="r"><Icon name="clock" /><span>Any message waiting to go is cancelled.</span></div>
        <div class="r"><Icon name="lock" /><span>Marked <b>Do not contact</b> for good. Only Hamza can look at it again.</span></div>
        {others.length ? <div class="r"><Icon name="users" /><span>Covers everyone on the sign-up: {others.map((p) => p.first_name).join(', ')} too.</span></div> : null}
      </div>
      <div class="ds-field">
        <Label html="st-note" opt="optional">What did they say?</Label>
        <input id="st-note" class="ds-input" autocomplete="off" maxLength={200} placeholder="e.g. Please take me off the list" value={note} onInput={(e) => setNote(val(e))}
          onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void go(); } }} />
        <div class="ds-help">Saved to history for staff. Not sent.</div>
      </div>
    </ConfirmDialog>
  );
}

/** V1.2 A5: Delete my details (from More): a red confirm naming the person; it goes to Hamza (only he can erase). */
export function EraseConfirm({ lead, onConfirm, onClose }: { lead: LeadDetailLead; onConfirm: (note: string) => Promise<void>; onClose: () => void }) {
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const go = async () => { setBusy(true); try { await onConfirm(['They asked us to delete their details.', note.trim()].filter(Boolean).join(' ')); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); } };
  return (
    <ConfirmDialog icon="x" title={`Delete ${lead.name}'s details?`} onClose={onClose}
      sub={`${lead.first_name} asked us to delete their details. Only Hamza can do it: this sends him the request and takes them off your list.`}
      foot={<><button type="button" class="ds-btn secondary" onClick={onClose} data-autofocus>Go back<Kbd k="Esc" /></button>
        <span class="end">{err ? <span class="ds-help err">{err}</span> : null}<button type="button" class="ds-btn danger solid" disabled={busy} onClick={go}>{busy ? 'Sending…' : 'Send delete request'}</button></span></>}>
      <div class="ds-field">
        <Label html="er-note" opt="optional">Anything Hamza should know?</Label>
        <input id="er-note" class="ds-input" autocomplete="off" maxLength={200} value={note} onInput={(e) => setNote(val(e))} />
        <div class="ds-help">No health details.</div>
      </div>
    </ConfirmDialog>
  );
}

export function WrongConfirm({ lead, onConfirm, onClose }: { lead: LeadDetailLead; onConfirm: () => Promise<void>; onClose: () => void }) {
  const [busy, setBusy] = useState(false);
  const email = !!lead.email && !lead.stop.email;
  const go = async () => { setBusy(true); try { await onConfirm(); } finally { setBusy(false); } };
  return (
    <ConfirmDialog icon="phone-off" tone="amber" title={`Mark ${lead.phone || 'this number'} as wrong?`} onClose={onClose}
      sub={`${lead.first_name} comes off the call list until we hear back.`}
      foot={<><button type="button" class="ds-btn secondary" onClick={onClose}>Go back<Kbd k="Esc" /></button>
        <span class="end"><button type="button" class="ds-btn primary" disabled={busy} onClick={go} data-autofocus>{email ? 'Mark wrong, try email' : 'Mark wrong'}<Enter /></button></span></>}>
      <ul class="ds-plain-list">
        <li>Any text waiting for this number is cancelled.</li>
        <li>{email ? <>Next try: {lead.email}</> : 'No email on file, so Hamza is told.'}</li>
      </ul>
    </ConfirmDialog>
  );
}

export function PrefersMessages({ lead, onConfirm, onClose }: { lead: LeadDetailLead; onConfirm: (channel: 'whatsapp' | 'email') => Promise<void>; onClose: () => void }) {
  const [ch, setCh] = useState<'whatsapp' | 'email'>(lead.allowed.whatsapp ? 'whatsapp' : 'email');
  const [busy, setBusy] = useState(false);
  const go = async () => { setBusy(true); try { await onConfirm(ch); } finally { setBusy(false); } };
  const onKey = useEnter(() => void go(), []);
  return (
    <Drawer icon="message-square-text" title="Prefers messages" sub={`${lead.name} would rather not be rung.`} onClose={onClose} pick={(n) => setCh(n === 2 ? 'email' : 'whatsapp')}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}><button type="button" class="ds-btn primary" disabled={busy} onClick={go}>Save & next<Enter /></button></Foot>}>
      <div class="ds-form" onKeyDown={onKey}>
        <div class="ds-row"><span class="ds-label">How should we reach them?</span><span class="ds-ml-auto"><KeysHint n={2} /></span></div>
        <div class="ds-radio-cards two">
          <Radio name="pm" on={ch === 'whatsapp'} pick={() => setCh('whatsapp')} k={1} sub="Messages from the clinic WhatsApp">WhatsApp</Radio>
          <Radio name="pm" on={ch === 'email'} pick={() => setCh('email')} k={2} sub={lead.email || 'No email on file'}>Email</Radio>
        </div>
        <p class="ds-meta">They come off the call list. Calls stop unless they ask again.</p>
      </div>
    </Drawer>
  );
}

export function AskHamza({ lead, onSend, onClose, prefill = '', erasure = false }: { lead: LeadDetailLead; onSend: (note: string) => Promise<void>; onClose: () => void; prefill?: string; erasure?: boolean }) {
  const [note, setNote] = useState(prefill);
  const [err, setErr] = useState('');
  const [busy, setBusy] = useState(false);
  const go = async () => { if (!note.trim()) { setErr('Write a one-line note for Hamza.'); return; } setBusy(true); try { await onSend(note.trim()); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); } };
  return (
    <Drawer icon="circle-help" title={erasure ? 'Delete request for Hamza' : 'Ask Hamza'} sub={erasure ? `Only Hamza can delete ${lead.first_name}'s details. He'll sort it.` : `About ${lead.name}`} onClose={onClose}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}>{err ? <span class="ds-help err">{err}</span> : null}<button type="button" class="ds-btn primary" disabled={busy} onClick={go}>Send to Hamza<Enter /></button></Foot>}>
      <div class="ds-field">
        <Label html="ah-note" req>Your note</Label>
        <input id="ah-note" class="ds-input lg" autocomplete="off" maxLength={300} value={note} data-autofocus onInput={(e) => setNote(val(e))} onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); void go(); } }} />
        <div class="ds-help">One line. No health details.</div>
      </div>
    </Drawer>
  );
}

// ------------------------------------------------------------ 06 Send a text
/** The second line of a template card (design-mocks/06): what it asks for, without the greeting and the clinic's name. */
const tplSub = (b: string) => { const t = plain(b).replace(/^[^.!:]*Clinic[^.!:]*[.!:]\s*/i, '').replace(/^Hi \{?\w*\}?,?\s*/i, ''); return t ? t[0].toUpperCase() + t.slice(1) : 'Your own words after the greeting'; };
export function SendText({ lead, onSent, onClose }: { lead: LeadDetailLead; onSent: () => void; onClose: () => void }) {
  const t = lead.texts;
  const tpls = t.templates;
  const [key, setKey] = useState(tpls[0]?.key || '');
  const [body, setBody] = useState(tpls[0] ? plain(tpls[0].body) : '');
  const [pv, setPv] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState('');
  const x6 = tpls.find((x) => x.key === 'X6');
  const problem = x6 && plain(body) === plain(x6.body) ? 'Write your message after the greeting.' : smsProblem(body);
  const n = smsLen(plain(body));
  const choose = (k: string) => { const x = tpls.find((y) => y.key === k); if (!x) return; setKey(k); setBody(plain(x.body)); setErr(''); };
  const rule = textRule(lead); // one rule on every card (V1.2 B4): details in Dentally and texting hours
  const send = async () => {
    if (problem || !rule.ok) return;
    setBusy(true); setErr('');
    try {
      const r = await api.sendText(lead.id, { template_key: key || undefined, body: plain(body), override: t.can_override || undefined });
      toast(plainWords(r.practice_text) || `Text to ${lead.first_name} is queued. It goes out through Dentally shortly.`);
      onSent();
    } catch (e) { setErr(e instanceof ApiError ? e.detail : errMsg(e)); } finally { setBusy(false); }
  };
  const lastItem = t.items[0];
  const now = time(serverNow());
  const used = t.sent + t.waiting;
  return (
    <Drawer icon="message-square-text" title="Send a text" sub={<>{lead.name}{lead.phone ? ` · ${lead.phone}` : ''}</>} onClose={onClose} pick={(i) => tpls[i - 1] && choose(tpls[i - 1].key)}
      foot={<Foot left={<button type="button" class="ds-btn secondary" onClick={onClose}>Cancel</button>}>
        {err ? <span class="ds-help err" role="alert">{err}</span> : null}
        <button type="button" class="ds-btn primary" disabled={busy || !!problem || !rule.ok} onClick={send}><Icon name="message-square-text" class="i" />{busy ? 'Sending…' : t.can_override ? 'Send anyway (owner)' : 'Send now'}<Enter /></button>
      </Foot>}>
      <div class="ds-form" onKeyDown={(e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); void send(); } }}>
        <div class="ds-sent">
          <span class="lbl">Texts sent so far</span>
          <span class="pips" aria-hidden="true">{Array.from({ length: t.cap }, (_, i) => <i key={i} class={i < used ? 'on' : ''} />)}</span>
          <span class="n">{used} of {t.cap}</span>
          {t.earlier ? <span class="ds-meta">+{t.earlier} before the Lead Desk</span> : null}
          {lastItem ? <span class="ds-meta ds-ml-auto">Last: {fDayMonth.format(new Date(lastItem.at)).replace(/^\w+,? /, '')} · {plainWords(lastItem.label).toLowerCase()}</span> : null}
        </div>
        {t.blocked && rule.ok ? <div class="ds-note warn"><Icon name="circle-alert" />{plainWords(t.blocked.text)}</div> : null}
        {rule.why ? <div class="ds-note warn"><Icon name="circle-alert" />{rule.why}</div> : null}
        {rule.ok ? (
          <>
            <div class="ds-row"><span class="ds-label">Template</span><span class="ds-ml-auto"><KeysHint n={Math.min(tpls.length, 9)} what="pick, inside this panel only" /></span></div>
            <div class="ds-radio-cards two" role="radiogroup" aria-label="Template">
              {tpls.map((x, i) => <Radio key={x.key} name="tx" on={key === x.key} pick={() => choose(x.key)} k={i < 9 ? i + 1 : undefined}
                sub={<span class="tpl-sub">{tplSub(x.body)}</span>}>{x.name}</Radio>)}
            </div>
            <div class="ds-field">
              <Label html="tx-body">Message</Label>
              <textarea id="tx-body" class={`ds-textarea${problem && body ? ' is-error' : ''}`} maxLength={480} value={body} onInput={(e) => { setBody(val(e)); setErr(''); }} />
              <div class="ds-meter" aria-hidden="true"><i style={{ width: `${Math.min(100, (n / 160) * 100)}%` }} /></div>
              <div class="ds-counter"><span class={problem ? 'err' : ''} aria-live="polite">{problem || `1 text · ${160 - n} characters left`}</span><span class={`n${n > 160 ? ' over' : n > 140 ? ' warn' : ''}`}>{n} / 160</span></div>
            </div>
            <button type="button" class="ds-pv" aria-expanded={pv} onClick={() => setPv(!pv)}><Icon name="message-square-text" class="i" />Show how {lead.first_name} sees it<span class="ds-meta ds-ml-auto">Preview</span><Icon name="chevron-down" class={`i sm${pv ? ' up' : ''}`} /></button>
            {pv ? <div class="ds-bubble"><p>{plain(body)}</p></div> : null}
          </>
        ) : null}
        <div class={`ds-deliver${t.window.open && !t.paused ? '' : ' wait'}`}>
          <Icon name="clock" />
          <span><b>Texts go out {t.window.start}–{t.window.end}.</b> {t.paused ? 'Sending is paused: it waits until it is back on.' : t.window.open ? `It's ${now}, so this goes out at the next send (within about 15 minutes).` : `It's ${now}, so no texts now. Send it from ${t.window.start}.`}</span>
        </div>
      </div>
    </Drawer>
  );
}

