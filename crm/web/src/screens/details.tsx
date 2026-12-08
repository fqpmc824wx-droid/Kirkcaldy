// Got details (DESIGN.md §4.5, CONTRACT §9.10): three-box DOB read back in words, first-line and
// postcode checks, family rows one by one, That's everyone, read-back sentence, then save.
import { useMemo, useRef, useState } from 'preact/hooks';
import type { ComponentChildren } from 'preact';
import { ApiError } from '../api/client';
import type { DetailsPerson, DetailsSave, LeadDetailLead, Person, PersonDuplicateMatch } from '../api/types';
import { Banner, Btn, Field, Glyph, Icon, Sheet } from '../ui/kit';
import { canExpandNow, checkDob, expandYear, firstLineError, normPostcode, outsideKy, postcodeError, splitDigits, type DobParts } from '../lib/dob';
import { useKeys } from '../lib/hooks';
import { go } from '../lib/router';

// ------------------------------------------------------------ DobInput (§11.7)
export function DobInput({ id, value, onChange, error, label, autofocus, ds, req }: { id: string; value: DobParts; onChange: (v: DobParts) => void; error?: string | null; label: ComponentChildren; autofocus?: boolean;
  /** The approved drawer look (design-mocks/02, 03): one boxed DD / MM / YYYY with the age pill. */ ds?: boolean; req?: boolean }) {
  const dd = useRef<HTMLInputElement>(null), mm = useRef<HTMLInputElement>(null), yy = useRef<HTMLInputElement>(null);
  const fixYear = (y: string, final = false) => (y.length === 2 && (final || canExpandNow(y)) ? expandYear(y) : y);
  const spread = (raw: string): boolean => {
    const p = splitDigits(raw);
    if (!p) return false;
    onChange({ dd: p.dd, mm: p.mm, yyyy: fixYear(p.yyyy) });
    setTimeout(() => yy.current?.focus(), 0);
    return true;
  };
  const onDd = (e: Event) => {
    const raw = (e.target as HTMLInputElement).value;
    const digits = raw.replace(/\D/g, '');
    if (digits.length > 2 && spread(raw)) return;
    // Typing over a filled box replaces it (V1.2 A4): the new digits, not the old ones.
    onChange({ ...value, dd: digits.length > 2 ? digits.slice(2, 4) : digits });
    if (digits.length === 2) mm.current?.focus();
  };
  const onMm = (e: Event) => {
    const digits = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    if (digits.length > 2 && value.mm.length === 2) { onChange({ ...value, mm: digits.slice(2, 4) }); return; }
    if (digits.length > 2) { onChange({ ...value, mm: digits.slice(0, 2), yyyy: fixYear(digits.slice(2, 6)) }); yy.current?.focus(); return; }
    onChange({ ...value, mm: digits });
    if (digits.length === 2) yy.current?.focus();
  };
  const onYy = (e: Event) => {
    const all = (e.target as HTMLInputElement).value.replace(/\D/g, '');
    const digits = all.length > 4 && value.yyyy.length === 4 ? all.slice(4, 8) : all.slice(0, 4);
    onChange({ ...value, yyyy: fixYear(digits) });
  };
  const back = (prev: { current: HTMLInputElement | null }) => (e: KeyboardEvent) => {
    if (e.key === 'Backspace' && !(e.target as HTMLInputElement).value) { e.preventDefault(); prev.current?.focus(); }
  };
  const onPaste = (e: ClipboardEvent) => {
    const t = e.clipboardData?.getData('text') || '';
    if (t.replace(/\D/g, '').length >= 5 && spread(t)) e.preventDefault();
  };
  /** Focus selects the box, so a filled date is retyped by typing over it. */
  const selAll = (e: FocusEvent) => { const t = e.target as HTMLInputElement; if (t.value) { t.select(); t.dataset.sel = '1'; } };
  /** A click that focused a filled box keeps the selection (the browser would drop it on mouse-up). */
  const keepSel = (e: MouseEvent) => { const t = e.target as HTMLInputElement; if (t.dataset.sel) { e.preventDefault(); delete t.dataset.sel; } };
  const r = checkDob(value);
  const showErr = error || (r.error && (r.complete || value.yyyy.length === 4) ? r.error : null);
  const errId = `${id}-err`;
  const inv = showErr ? 'true' : undefined;
  const boxes = (cls: string) => (
    <>
      <input ref={dd} id={`${id}-dd`} class={cls} inputMode="numeric" autocomplete="off" placeholder="DD" aria-label="Day" data-autofocus={autofocus ? '' : undefined} onFocus={selAll} onMouseUp={keepSel}
        value={value.dd} onInput={onDd} aria-invalid={inv} aria-describedby={showErr ? errId : undefined} />
      <span class="sep" aria-hidden="true">/</span>
      <input ref={mm} id={`${id}-mm`} class={cls} inputMode="numeric" autocomplete="off" placeholder="MM" aria-label="Month" onFocus={selAll} onMouseUp={keepSel}
        value={value.mm} onInput={onMm} onKeyDown={back(dd)} aria-invalid={inv} />
      <span class="sep" aria-hidden="true">/</span>
      <input ref={yy} id={`${id}-yyyy`} class={`${cls} yyyy y`} inputMode="numeric" autocomplete="off" placeholder="YYYY" aria-label="Year" onFocus={selAll} onMouseUp={keepSel}
        value={value.yyyy} onInput={onYy} onKeyDown={back(mm)} onBlur={() => value.yyyy.length === 2 && onChange({ ...value, yyyy: expandYear(value.yyyy) })}
        aria-invalid={inv} />
    </>
  );
  if (ds) {
    return (
      <fieldset class="ds-field">
        <legend class="ds-label">{label}{req ? <span class="req" aria-hidden="true">*</span> : null}</legend>
        <div class="ds-row ds-gap-12 ds-wrap">
          <div class={`ds-date${showErr ? ' is-error' : r.iso ? ' ok' : ''}`} onPaste={onPaste}>{boxes('')}<span class="cal" aria-hidden="true"><Icon name="calendar" /></span></div>
          {r.words && !showErr ? (
            <span class="ds-age" aria-live="polite" id={`${id}-words`}><Icon name="check" />{r.words.replace(/^[A-Za-z]+day /, '')} · age {r.age}</span>
          ) : null}
        </div>
        {showErr ? <div class="ds-help err" id={errId}>{showErr}</div> : null}
      </fieldset>
    );
  }
  return (
    <fieldset class="field">
      <legend class="label">{label}</legend>
      <div class="row-wrap">
        <div class="dob" onPaste={onPaste}>{boxes('input')}</div>
        {r.words && !showErr ? (
          <span class="dob-words" aria-live="polite" id={`${id}-words`}>= {r.words} · age {r.age}{r.child ? ' · child' : ''}</span>
        ) : null}
      </div>
      {showErr ? <div class="err" id={errId}>{showErr}</div> : null}
    </fieldset>
  );
}

// ------------------------------------------------------------ the sheet
interface Row {
  key: string; id: string | null; role: 'main' | 'member';
  first: string; last: string; dob: DobParts; line1: string; postcode: string;
  hasDob: boolean; dobMasked: string | null; hasAddr: boolean; addrMasked: string | null;
  editDob: boolean; editAddr: boolean; dupAck?: string;
  origFirst: string; origLast: string;
  /** A family member who lives somewhere else (2 Dec): their own first line and postcode are sent. */
  diffAddr?: boolean;
}
const emptyDob = (): DobParts => ({ dd: '', mm: '', yyyy: '' });
let rowSeq = 0;
function splitName(full: string): [string, string] {
  const parts = full.trim().split(/\s+/);
  if (parts.length < 2) return [parts[0] || '', ''];
  return [parts.slice(0, -1).join(' '), parts[parts.length - 1]];
}

export interface DetailsSheetProps {
  lead: LeadDetailLead; persons: Person[]; mode: 'call' | 'page'; focusFamily?: boolean; addMember?: boolean;
  /** Saves; throws ApiError (400 validation_failed with fields, 409 duplicate with matches). */
  onSave: (save: DetailsSave) => Promise<void>;
  onClose: () => void;
  /** The simple desk (2 Dec): the form sits in the page, not in a sheet, and nothing autofocuses. */
  inline?: boolean;
}

export function DetailsSheet({ lead, persons, mode, focusFamily, addMember, onSave, onClose, inline }: DetailsSheetProps) {
  const initial = useMemo<Row[]>(() => {
    const out: Row[] = [];
    const main = persons.find((p) => p.role === 'main');
    const [lf, ll] = splitName(lead.name);
    const mk = (p: Person | null, role: 'main' | 'member', first: string, last: string): Row => ({
      key: `r${++rowSeq}`, id: p?.id ?? null, role, first, last, dob: emptyDob(), line1: '',
      postcode: role === 'main' ? (p?.postcode || lead.postcode || '') : '',
      hasDob: !!p?.has_dob, dobMasked: p?.dob_masked ?? null, hasAddr: !!p?.has_address, addrMasked: p?.address_masked ?? null,
      editDob: !p?.has_dob, editAddr: !p?.has_address, origFirst: first, origLast: last,
    });
    out.push(mk(main ?? null, 'main', main?.first_name ?? lf, main?.last_name ?? ll));
    for (const p of persons.filter((x) => x.role === 'member')) out.push(mk(p, 'member', p.first_name ?? '', p.last_name ?? ''));
    const surname = out[0].last;
    const placeholders = lead.family_closed ? 0 : Math.max(lead.placeholders || 0, addMember ? 1 : 0);
    for (let i = 0; i < placeholders; i++) out.push({ ...mk(null, 'member', '', surname), origLast: '' });
    return out;
  }, []);
  const [rows, setRows] = useState<Row[]>(initial);
  const [closed, setClosed] = useState(lead.family_closed);
  const [phase, setPhase] = useState<'edit' | 'readback'>('edit');
  const [source, setSource] = useState<'whatsapp' | 'email' | 'staff_form'>('whatsapp');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [formErr, setFormErr] = useState<string | null>(null);
  const [dups, setDups] = useState<PersonDuplicateMatch[]>([]);
  const [under16, setUnder16] = useState<'ask' | 'kept' | null>(null);
  const [busy, setBusy] = useState(false);
  const firstFamilyRef = useRef<HTMLInputElement>(null);

  const set = (key: string, patch: Partial<Row>) => setRows((rs) => rs.map((r) => {
    if (r.key !== key) return r;
    const next = { ...r, ...patch };
    // Copy the main person's surname into family rows that haven't been typed in.
    return next;
  }));
  const setMainLast = (v: string) => setRows((rs) => rs.map((r, i) => (i === 0 ? { ...r, last: v } : r.role === 'member' && !r.id && (r.last === rs[0].last || !r.last) ? { ...r, last: v } : r)));

  const formPeople = lead.form.people || 1;
  const named = rows.filter((r) => r.first.trim() && (r.hasDob || checkDob(r.dob).iso)).length;
  const toName = closed ? 0 : Math.max(0, formPeople - named);

  /** The persons actually sent: only rows with something new. Keeps a map back to row keys for server errors. */
  const build = (): { persons: DetailsPerson[]; keys: string[] } => {
    const persons: DetailsPerson[] = [];
    const keys: string[] = [];
    rows.forEach((r, i) => {
      // A new family row with no first name is not a person yet: a copied surname alone never counts as data.
      if (!r.id && r.role === 'member' && !r.first.trim()) return;
      const p: DetailsPerson = { id: r.id, role: r.role };
      let any = false;
      if (r.first.trim() && r.first.trim() !== r.origFirst) { p.first_name = r.first.trim(); any = true; }
      if (r.last.trim() && r.last.trim() !== r.origLast) { p.last_name = r.last.trim(); any = true; }
      if (!r.id && (r.first.trim() || r.last.trim())) { p.first_name = r.first.trim() || undefined; p.last_name = r.last.trim() || undefined; any = any || !!r.first.trim(); }
      const d = checkDob(r.dob);
      if (r.editDob && d.iso) { p.dob = d.iso; any = true; }
      if (r.role === 'main') {
        if (r.editAddr && r.line1.trim()) { p.address_line1 = r.line1.trim(); any = true; }
        const pc = r.postcode.trim();
        if (pc && normPostcode(pc) !== normPostcode(lead.postcode || '')) { p.postcode = normPostcode(pc); any = true; }
      } else if (r.diffAddr) {
        // Only sent with a name: an address alone never makes a family row a person.
        if (r.line1.trim() && (r.id || r.first.trim())) { p.address_line1 = r.line1.trim(); any = true; }
        if (r.postcode.trim() && (r.id || r.first.trim())) { p.postcode = normPostcode(r.postcode.trim()); any = true; }
      }
      if (r.dupAck) p.duplicate_ack = r.dupAck;
      if (r.role !== (i === 0 ? 'main' : 'member')) any = true;
      if (any) { persons.push(p); keys.push(r.key); }
    });
    return { persons, keys };
  };

  const validate = (): Record<string, string> => {
    const e: Record<string, string> = {};
    rows.forEach((r) => {
      const d = checkDob(r.dob);
      if (r.editDob && d.error && !d.empty) e[`${r.key}.dob`] = d.error;
      if (r.role === 'main') {
        const fl = r.editAddr ? firstLineError(r.line1) : null;
        if (fl) e[`${r.key}.line1`] = fl;
        const pc = postcodeError(r.postcode);
        if (pc) e[`${r.key}.postcode`] = pc;
      }
      if (r.role === 'member' && !r.id && !r.first.trim() && d.iso) e[`${r.key}.first`] = 'Add their first name.';
      if (r.role === 'member' && r.diffAddr && (r.line1.trim() || r.postcode.trim())) {
        // A different address needs both parts, or Dentally gets a first line with the main person's postcode.
        const fl = r.line1.trim() ? firstLineError(r.line1) : 'Add their first line, or tick "Same address".';
        if (fl) e[`${r.key}.line1`] = fl;
        const pc = r.postcode.trim() ? postcodeError(r.postcode) : 'Add their postcode, or tick "Same address".';
        if (pc) e[`${r.key}.postcode`] = pc;
      }
    });
    return e;
  };

  const readBack = () => {
    const e = validate();
    setErrors(e);
    setFormErr(null);
    if (Object.keys(e).length) { focusFirstError(); return; }
    const { persons } = build();
    if (!persons.length && closed === lead.family_closed) { setFormErr('Add at least one detail. One detail is enough to save.'); return; }
    const main = rows[0];
    const md = checkDob(main.dob);
    if (md.child && under16 === null && !main.hasDob) { setUnder16('ask'); return; }
    if (mode === 'page') { void save(false); return; }
    setPhase('readback');
  };

  const focusFirstError = () => setTimeout(() => {
    const el = document.querySelector<HTMLElement>('.sheet [aria-invalid="true"], .desk-details [aria-invalid="true"]');
    el?.focus();
  }, 0);

  const sentence = (): string => {
    const parts: string[] = [];
    rows.forEach((r) => {
      const d = checkDob(r.dob);
      const name = `${r.first.trim()} ${r.last.trim()}`.trim();
      const bits: string[] = [];
      if (r.editDob && d.readBack) bits.push(`born the ${d.readBack}`);
      if (r.role === 'main' && r.editAddr && r.line1.trim()) bits.push(`at ${r.line1.trim()}${r.postcode.trim() ? `, ${normPostcode(r.postcode)}` : ''}`);
      else if (r.role === 'member' && r.diffAddr && r.line1.trim()) bits.push(`at ${r.line1.trim()}${r.postcode.trim() ? `, ${normPostcode(r.postcode)}` : ''}`);
      else if (r.role === 'main' && r.postcode.trim() && normPostcode(r.postcode) !== normPostcode(lead.postcode || '')) bits.push(`postcode ${normPostcode(r.postcode)}`);
      // Only people with a first name are read out (a family row with just the copied surname is nobody yet).
      if ((r.role === 'main' ? name : r.first.trim()) && (bits.length || !r.id)) parts.push(`${name}${bits.length ? ', ' + bits.join(', ') : ''}`);
    });
    if (!parts.length) return 'Is that all right?';
    return `So that's ${parts.join(', and ')}. Is that all right?`;
  };

  const save = async (confirmed: boolean) => {
    const { persons, keys } = build();
    setBusy(true); setFormErr(null);
    try {
      await onSave({
        version: lead.version, persons, family_closed: closed !== lead.family_closed ? closed : closed || undefined,
        confirmed_read_back: mode === 'call' ? confirmed : false, source: mode === 'call' ? 'call' : source,
      });
    } catch (e) {
      if (e instanceof ApiError && e.code === 'validation_failed') {
        const mapped: Record<string, string> = {};
        for (const [path, msg] of Object.entries(e.fields)) {
          const m = path.match(/^persons\.(\d+)\.(\w+)$/);
          if (m && keys[+m[1]]) {
            const f = m[2] === 'address_line1' ? 'line1' : m[2] === 'first_name' ? 'first' : m[2];
            mapped[`${keys[+m[1]]}.${f}`] = msg;
          } else setFormErr(msg);
        }
        setErrors(mapped);
        setPhase('edit');
        focusFirstError();
      } else if (e instanceof ApiError && e.code === 'duplicate') {
        setDups((e.problem.matches as PersonDuplicateMatch[]) || []);
        setPhase('edit');
      } else if (e instanceof ApiError) {
        setFormErr(e.detail);
      }
    } finally { setBusy(false); }
  };

  useKeys((e) => {
    if (e.key !== 'Enter') return;
    // On the desk the form is in the page: only Enter typed inside it counts (not the note box, search or another sheet).
    if (inline && !(e.target as HTMLElement | null)?.closest?.('.desk-details')) return;
    if ((e.target as HTMLElement)?.tagName === 'TEXTAREA' || (e.target as HTMLElement)?.tagName === 'BUTTON') return;
    if (phase === 'edit' && !e.ctrlKey && !e.metaKey) { e.preventDefault(); readBack(); }
    else if (phase === 'readback' && (e.ctrlKey || e.metaKey || (e.target as HTMLElement)?.tagName !== 'INPUT')) { e.preventDefault(); void save(true); }
  });

  const addRow = () => {
    setRows((rs) => [...rs, { key: `r${++rowSeq}`, id: null, role: 'member', first: '', last: rs[0].last, dob: emptyDob(), line1: '', postcode: '', hasDob: false, dobMasked: null, hasAddr: false, addrMasked: null, editDob: true, editAddr: true, origFirst: '', origLast: '' }]);
    setTimeout(() => { const els = document.querySelectorAll<HTMLInputElement>('.sheet .fam-first, .desk-details .fam-first'); els[els.length - 1]?.focus(); }, 0);
  };
  const makeParentMain = () => {
    setRows((rs) => [{ key: `r${++rowSeq}`, id: null, role: 'main', first: '', last: rs[0].last, dob: emptyDob(), line1: rs[0].line1, postcode: rs[0].postcode, hasDob: false, dobMasked: null, hasAddr: false, addrMasked: null, editDob: true, editAddr: true, origFirst: '', origLast: '' },
      { ...rs[0], role: 'member' }, ...rs.slice(1)]);
    setUnder16('kept');
  };

  const main = rows[0];
  const title = `Got details · ${lead.name}`;
  // Inline on the simple desk: a plain section with the buttons underneath; otherwise the side sheet as before.
  const wrap = (children: ComponentChildren) => inline
    ? <section class="desk-details" aria-label="Their details">{children}<div class="desk-details-foot">{foot}</div></section>
    : <Sheet title={title} onClose={onClose} variant="side" foot={foot}>{children}</Sheet>;
  const foot = phase === 'readback' ? (
    <>
      <Btn kind="secondary" onClick={() => setPhase('edit')}>Change something</Btn>
      <Btn kind="primary" size="lg" busy={busy} keyHint={inline ? undefined : "Ctrl+Enter"} onClick={() => save(true)} data-autofocus>They said yes: save</Btn>
    </>
  ) : mode === 'page' ? (
    <><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" size="lg" busy={busy} onClick={readBack}>Save details</Btn></>
  ) : inline ? (
    <Btn kind="primary" size="lg" onClick={readBack}>Save</Btn>
  ) : (
    <><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" size="lg" keyHint="Enter" onClick={readBack}>Read it back</Btn></>
  );

  return (
    wrap(<>
      {phase === 'readback' ? (
        <div class="stack" aria-live="polite">
          <h3 class="eyebrow">Read back: say this</h3>
          <p class="answer-text">"{sentence()}"</p>
          {toName ? <Banner kind="warn" glyph="late">{toName} of {formPeople} people still to name. Fine to save, and we'll ask by WhatsApp.</Banner> : null}
        </div>
      ) : (
        <div class="stack-lg">
          {dups.map((d) => (
            <Banner key={d.person_id} kind="info" glyph="dup" actions={<>
              <Btn kind="secondary" size="sm" onClick={() => { onClose(); go(`/p/${d.lead_id}`); }}>Open</Btn>
              <Btn kind="secondary" size="sm" onClick={() => {
                setRows((rs) => rs.map((r) => (`${r.first} ${r.last}`.trim().toLowerCase() === d.name.trim().toLowerCase() ? { ...r, dupAck: d.person_id } : r)));
                setDups((x) => x.filter((y) => y.person_id !== d.person_id));
              }}>Still add</Btn>
            </>}>{d.name}, {d.dob_display}, is already on {d.lead_name}'s sign-up.</Banner>
          ))}
          {under16 === 'ask' ? (
            <Banner kind="warn" glyph="late" actions={<>
              <Btn kind="secondary" size="sm" onClick={makeParentMain}>Yes, add the parent as main</Btn>
              <Btn kind="secondary" size="sm" onClick={() => { setUnder16('kept'); }}>No, keep</Btn>
            </>}>{main.first || 'The main person'} is under 16. Is a parent signing up for them?</Banner>
          ) : null}

          <section class="stack" aria-labelledby="main-h">
            <h3 id="main-h" class="section-title">{`${main.first} ${main.last}`.trim() || 'Main person'} <span class="meta">(main)</span></h3>
            {!main.id ? (
              <div class="row-wrap">
                <Field id={`${main.key}-first`} label="First name" error={errors[`${main.key}.first`]}>
                  <input id={`${main.key}-first`} class="input" autocomplete="off" value={main.first} onInput={(e) => set(main.key, { first: (e.target as HTMLInputElement).value })} />
                </Field>
                <Field id={`${main.key}-last`} label="Last name">
                  <input id={`${main.key}-last`} class="input" autocomplete="off" value={main.last} onInput={(e) => setMainLast((e.target as HTMLInputElement).value)} />
                </Field>
              </div>
            ) : null}
            {main.editDob ? (
              <DobInput id={`${main.key}-dob`} label="Date of birth" value={main.dob} error={errors[`${main.key}.dob`]} onChange={(v) => set(main.key, { dob: v })}
                autofocus={!inline && mode === 'call' && !focusFamily && !!main.id} />
            ) : (
              <div class="between"><span><span class="label">Date of birth</span><span class="tnum">{main.dobMasked} · on file</span></span><Btn kind="quiet" size="sm" onClick={() => set(main.key, { editDob: true })}>Change</Btn></div>
            )}
            {main.editAddr ? (
              <Field id={`${main.key}-line1`} label="First line" error={errors[`${main.key}.line1`]} hint="House number or house name, and the street.">
                <input id={`${main.key}-line1`} class="input" autocomplete="off" value={main.line1} aria-invalid={errors[`${main.key}.line1`] ? 'true' : undefined}
                  data-autofocus={!focusFamily && !!main.id && !main.editDob ? '' : undefined}
                  onInput={(e) => set(main.key, { line1: (e.target as HTMLInputElement).value })} onBlur={() => {
                    const fl = firstLineError(main.line1);
                    setErrors((x) => { const n = { ...x }; if (fl) n[`${main.key}.line1`] = fl; else delete n[`${main.key}.line1`]; return n; });
                  }} />
              </Field>
            ) : (
              <div class="between"><span><span class="label">First line</span>{main.addrMasked} · on file</span><Btn kind="quiet" size="sm" onClick={() => set(main.key, { editAddr: true })}>Change</Btn></div>
            )}
            <Field id={`${main.key}-pc`} label="Postcode" error={errors[`${main.key}.postcode`]}
              hint={outsideKy(main.postcode) ? 'Outside the KY area: keep?' : main.postcode && lead.postcode && normPostcode(main.postcode) === normPostcode(lead.postcode) ? 'From the form. Change it if it\'s wrong.' : undefined}>
              <input id={`${main.key}-pc`} class="input" autocomplete="off" value={main.postcode} aria-invalid={errors[`${main.key}.postcode`] ? 'true' : undefined}
                onInput={(e) => set(main.key, { postcode: (e.target as HTMLInputElement).value.toUpperCase() })} />
            </Field>
          </section>

          <section class="stack" aria-labelledby="fam-h">
            <h3 id="fam-h" class="section-title">Family{lead.form.people && lead.form.people > 1 ? <span class="meta"> · the form said {lead.form.people === 4 ? '4 or more' : lead.form.people} people</span> : null}</h3>
            {rows.slice(1).map((r, i) => {
              const d = checkDob(r.dob);
              return (
                <div class="hcard stack-sm" key={r.key}>
                  <div class="between">
                    <span class="eyebrow">{r.id ? `${r.first} ${r.last}` : `Person ${i + 2}`}{d.iso ? (d.child ? ' · child' : ' · adult') : ''}</span>
                    {!r.id ? <button type="button" class="iconbtn" aria-label={`Remove person ${i + 2}`} onClick={() => setRows((rs) => rs.filter((x) => x.key !== r.key))}><Icon name="x" /></button> : null}
                  </div>
                  {!r.id ? (
                    <div class="row-wrap">
                      <Field id={`${r.key}-first`} label="First name" error={errors[`${r.key}.first`]}>
                        <input id={`${r.key}-first`} ref={i === 0 && focusFamily ? firstFamilyRef : undefined} class="input fam-first" autocomplete="off" value={r.first}
                          aria-invalid={errors[`${r.key}.first`] ? 'true' : undefined} data-autofocus={i === 0 && focusFamily ? '' : undefined}
                          onInput={(e) => set(r.key, { first: (e.target as HTMLInputElement).value })} />
                      </Field>
                      <Field id={`${r.key}-last`} label="Last name" hint={r.last && r.last === rows[0].last ? 'Surname copied' : undefined}>
                        <input id={`${r.key}-last`} class="input" autocomplete="off" value={r.last} onInput={(e) => set(r.key, { last: (e.target as HTMLInputElement).value })} />
                      </Field>
                    </div>
                  ) : null}
                  {r.editDob ? (
                    <DobInput id={`${r.key}-dob`} label="Date of birth" value={r.dob} error={errors[`${r.key}.dob`]} onChange={(v) => set(r.key, { dob: v })} />
                  ) : <div class="between"><span class="tnum">Born {r.dobMasked} · on file</span><Btn kind="quiet" size="sm" onClick={() => set(r.key, { editDob: true })}>Change</Btn></div>}
                  <label class="check">
                    <input type="checkbox" checked={!r.diffAddr} onChange={(e) => set(r.key, { diffAddr: !(e.target as HTMLInputElement).checked })} />
                    <span>Same address as {main.first || 'the main person'}</span>
                  </label>
                  {r.diffAddr ? (
                    <div class="row-wrap">
                      <Field id={`${r.key}-line1`} label="First line" error={errors[`${r.key}.line1`]}>
                        <input id={`${r.key}-line1`} class="input" autocomplete="off" value={r.line1} aria-invalid={errors[`${r.key}.line1`] ? 'true' : undefined}
                          onInput={(e) => set(r.key, { line1: (e.target as HTMLInputElement).value })} />
                      </Field>
                      <Field id={`${r.key}-pc`} label="Postcode" error={errors[`${r.key}.postcode`]}>
                        <input id={`${r.key}-pc`} class="input" autocomplete="off" value={r.postcode} aria-invalid={errors[`${r.key}.postcode`] ? 'true' : undefined}
                          onInput={(e) => set(r.key, { postcode: (e.target as HTMLInputElement).value.toUpperCase() })} />
                      </Field>
                    </div>
                  ) : null}
                </div>
              );
            })}
            <div class="row-wrap">
              <Btn kind="secondary" icon="plus" onClick={addRow}>Add family member</Btn>
              <Btn kind={closed ? 'secondary' : 'secondary'} icon={closed ? 'check' : undefined} aria-pressed={closed} onClick={() => setClosed(!closed)}>
                {closed ? "That's everyone ✓" : "That's everyone"}
              </Btn>
            </div>
            {toName ? <p class="status st-plain st-warn"><Glyph name="late" tone="warn" />{toName} of {formPeople} people still to name. Fine to save, and we'll ask by WhatsApp.</p> : null}
          </section>

          {mode === 'page' ? (
            <fieldset class="field"><legend class="label">Where did these details come from?</legend>
              <div class="seg">
                {([['whatsapp', 'WhatsApp'], ['email', 'Email'], ['staff_form', 'Paper or in person']] as const).map(([k, l]) => (
                  <label key={k}><input type="radio" name="dsrc" checked={source === k} onChange={() => setSource(k)} /><span>{l}</span></label>
                ))}
              </div>
            </fieldset>
          ) : null}
          {formErr ? <p class="err" role="alert">{formErr}</p> : null}
          <p class="meta">One detail is enough to save. Anything you don't have stays on the list of things to get.</p>
        </div>
      )}
    </>)
  );
}
