// Shared components (DESIGN.md §11.7). Small, accessible, keyboard reachable.
import { render, type ComponentChildren, type JSX } from 'preact';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'preact/hooks';
import type { GlyphName, IconName } from './sprite.gen';
import type { CallingStatus, DentallyStatus, Need, NextStep, Stage } from '../api/types';
import { STAGE, plainWords } from '../lib/labels';
import { store, useStore } from '../lib/store';
import logoIconUrl from '../assets/brand/logo-icon.svg';

// ------------------------------------------------------------ icons
export function Icon({ name, size, label, class: cls }: { name: IconName; size?: 16 | 24; label?: string; class?: string }) {
  return (
    <svg class={`icon${size ? ` icon-${size}` : ''}${cls ? ` ${cls}` : ''}`} aria-hidden={label ? undefined : 'true'} role={label ? 'img' : undefined} aria-label={label}>
      <use href={`#i-${name}`} />
    </svg>
  );
}
export type Tone = 'ok' | 'info' | 'warn' | 'bad' | 'ink';
export function Glyph({ name, tone }: { name: GlyphName; tone?: Tone }) {
  return <svg class={`glyph${tone ? ` g-${tone}` : ''}`} aria-hidden="true"><use href={`#g-${name}`} /></svg>;
}

// ------------------------------------------------------------ buttons
type BtnKind = 'primary' | 'secondary' | 'quiet' | 'danger' | 'danger-solid' | 'ruled';
interface BtnProps extends Omit<JSX.IntrinsicElements['button'], 'icon' | 'size' | 'type'> {
  kind?: BtnKind; icon?: IconName; keyHint?: string; busy?: boolean; size?: 'sm' | 'lg'; block?: boolean;
  type?: 'button' | 'submit';
}
export function Btn({ kind = 'secondary', icon, keyHint, busy, size, block, children, class: cls, type = 'button', disabled, ...rest }: BtnProps) {
  const c = `btn btn-${kind}${size ? ` btn-${size}` : ''}${block ? ' btn-block' : ''}${cls ? ` ${cls}` : ''}`;
  return (
    <button type={type} class={c} disabled={disabled || busy} aria-busy={busy ? 'true' : undefined} {...rest}>
      {busy ? <span class="spin" aria-hidden="true" /> : icon ? <Icon name={icon} /> : null}
      {children}
      {keyHint ? <span class="kbd" aria-hidden="true">{keyHint}</span> : null}
    </button>
  );
}
/** A button a rule switched off: neutral, with a lock/clock icon and the reason as its label (§11.7). */
export function RuledBtn({ reason, icon = 'lock', size, block }: { reason: string; icon?: IconName; size?: 'sm' | 'lg'; block?: boolean }) {
  return <Btn kind="ruled" icon={icon} size={size} block={block} aria-disabled="true" onClick={(e) => e.preventDefault()}>{reason}</Btn>;
}

// ------------------------------------------------------------ portal + sheets
const modalCount = store(0);
export function useModalOpen() { return useStore(modalCount) > 0; }

function Portal({ children }: { children: ComponentChildren }) {
  const host = useMemo(() => {
    const d = document.createElement('div');
    (document.getElementById('layers') || document.body).appendChild(d);
    return d;
  }, []);
  useLayoutEffect(() => { render(<>{children}</>, host); });
  // A layout effect: a post-paint cleanup is never registered when the layer closes within a frame (a quick Pick).
  useLayoutEffect(() => () => { render(null, host); host.remove(); }, [host]);
  return null;
}

const FOCUSABLE = 'a[href],button:not([disabled]),input:not([disabled]):not([type="hidden"]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])';

interface SheetProps {
  title: ComponentChildren; onClose?: () => void; children: ComponentChildren; foot?: ComponentChildren;
  variant?: 'bottom' | 'side' | 'center' | 'full'; labelId?: string; closeLabel?: string; dismissable?: boolean;
}
/** Focus in, Tab trapped, Esc closes, focus back where it was: shared by Sheet, Drawer and ConfirmDialog. */
function useTrap(ref: { current: HTMLElement | null }, onClose: (() => void) | undefined, dismissable = true) {
  const close = useRef(onClose); close.current = onClose;
  // A layout effect, not a post-paint one: an Esc pressed straight after opening (before the browser paints) is
  // never lost.
  useLayoutEffect(() => {
    // Esc before the focus has moved in (it moves after 20 ms) still closes it, also while the focus is still on the
    // button that opened it (outside every layer).
    const esc = (e: KeyboardEvent) => {
      const a = document.activeElement;
      if (e.key === 'Escape' && dismissable && close.current && (!a || a === document.body || !a.closest('.layer'))) { e.preventDefault(); close.current(); }
    };
    document.addEventListener('keydown', esc);
    return () => document.removeEventListener('keydown', esc);
  }, []);
  useEffect(() => {
    const prev = document.activeElement as HTMLElement | null;
    modalCount.set((n) => n + 1);
    const t = setTimeout(() => {
      const el = ref.current;
      // Someone already typing in the sheet keeps their place (a fast tap or a test filling within the 20 ms).
      if (!el || el.querySelector(':focus')) return;
      // The first field in the body, never the header's Close (×): Enter there would close the sheet.
      const body = el.querySelector<HTMLElement>('.sheet-body, .ds-drawer-body, .ds-modal-body');
      const auto = el.querySelector<HTMLElement>('[data-autofocus]') || body?.querySelector<HTMLElement>(FOCUSABLE) || el.querySelector<HTMLElement>(FOCUSABLE);
      auto?.focus();
    }, 20);
    return () => { clearTimeout(t); modalCount.set((n) => n - 1); prev?.focus?.(); };
  }, []);
  return (e: KeyboardEvent) => {
    if (e.key === 'Escape' && dismissable && onClose) { e.stopPropagation(); e.preventDefault(); onClose(); return; }
    if (e.key !== 'Tab' || !ref.current) return;
    const items = Array.from(ref.current.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((x) => x.offsetParent !== null);
    if (!items.length) return;
    const first = items[0], last = items[items.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  };
}

/** A modal sheet: bottom sheet on the phone, side pane or centred dialog on desktop. Focus is trapped; Esc closes. */
export function Sheet({ title, onClose, children, foot, variant = 'center', closeLabel = 'Close', dismissable = true }: SheetProps) {
  const [id] = useState(() => 's' + Math.random().toString(36).slice(2, 8));
  const ref = useRef<HTMLDivElement>(null);
  const onKey = useTrap(ref, onClose, dismissable);
  const layerCls = variant === 'side' ? 'layer layer-side' : variant === 'center' ? 'layer layer-center' : variant === 'full' ? 'layer layer-side' : 'layer';
  return (
    <Portal>
      <div class={layerCls} onKeyDown={onKey}>
        <div class="scrim" onClick={() => dismissable && onClose?.()} />
        <div ref={ref} class={`sheet${variant === 'full' ? ' sheet-full' : ''}`} role="dialog" aria-modal="true" aria-labelledby={id}>
          <div class="sheet-head">
            <h2 id={id}>{title}</h2>
            {onClose && dismissable ? (
              <button type="button" class="iconbtn" onClick={onClose} aria-label={closeLabel}><Icon name="x" /></button>
            ) : null}
          </div>
          <div class="sheet-body">{children}</div>
          {foot ? <div class="sheet-foot">{foot}</div> : null}
        </div>
      </div>
    </Portal>
  );
}

/** A keyboard hint badge. */
export const Kbd = ({ k }: { k: ComponentChildren }) => <span class="ds-kbd" aria-hidden="true">{k}</span>;
const typingIn = (e: KeyboardEvent) => { const t = e.target as HTMLElement | null; return !!t && (t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || (t.tagName === 'INPUT' && !['radio', 'checkbox'].includes((t as HTMLInputElement).type)) || t.isContentEditable); };

/** The right-hand drawer (design-mocks 02–04, 06): the one panel for data entry. Esc and × close it, focus is trapped,
 *  number keys pick inside it (`pick`), and Enter is left to the panel's own handler. Keeps the `layer` class so the
 *  page's letter keys stay off while it is open. */
export function Drawer({ icon, title, sub, onClose, foot, children, pick, label }: {
  icon: IconName; title: string; sub?: ComponentChildren; onClose: () => void; foot?: ComponentChildren; children: ComponentChildren;
  pick?: (n: number) => void; label?: string;
}) {
  const [id] = useState(() => 'd' + Math.random().toString(36).slice(2, 8));
  const ref = useRef<HTMLDivElement>(null);
  const trap = useTrap(ref, onClose);
  const onKey = (e: KeyboardEvent) => {
    trap(e);
    if (pick && /^[1-9]$/.test(e.key) && !e.ctrlKey && !e.metaKey && !e.altKey && !typingIn(e)) { e.preventDefault(); pick(+e.key); }
  };
  return (
    <Portal>
      <div class="layer layer-drawer" onKeyDown={onKey}>
        <div class="ds-drawer-scrim" onClick={onClose} />
        <div ref={ref} class="ds-drawer" role="dialog" aria-modal="true" aria-labelledby={id} aria-label={label}>
          <div class="ds-drawer-head">
            <span class="ic" aria-hidden="true"><Icon name={icon} /></span>
            <div class="ds-min0"><h2 id={id}>{title}</h2>{sub ? <p>{sub}</p> : null}</div>
            <span class="close"><Kbd k="Esc" /><button type="button" class="ds-btn ghost icon" onClick={onClose} aria-label="Close"><Icon name="x" /></button></span>
          </div>
          <div class="ds-drawer-body">{children}</div>
          {foot ? <div class="ds-modal-foot">{foot}</div> : null}
        </div>
      </div>
    </Portal>
  );
}

/** A centred confirm (They said stop, Wrong number): only stop-type confirms use it. */
export function ConfirmDialog({ icon, tone = 'red', title, sub, onClose, foot, children }: {
  icon: IconName; tone?: 'red' | 'amber'; title: string; sub?: ComponentChildren; onClose: () => void; foot: ComponentChildren; children?: ComponentChildren;
}) {
  const [id] = useState(() => 'c' + Math.random().toString(36).slice(2, 8));
  const ref = useRef<HTMLDivElement>(null);
  const onKey = useTrap(ref, onClose);
  return (
    <Portal>
      <div class="layer layer-center ds-confirm-layer" onKeyDown={onKey}>
        <div class="ds-scrim" onClick={onClose} />
        <div ref={ref} class={`ds-modal ds-confirm ${tone}`} role="alertdialog" aria-modal="true" aria-labelledby={id}>
          <div class="ds-modal-head">
            <span class="badge" aria-hidden="true"><Icon name={icon} /></span>
            <div class="ds-min0"><h2 id={id}>{title}</h2>{sub ? <p>{sub}</p> : null}</div>
            <span class="x"><button type="button" class="ds-btn ghost icon" onClick={onClose} aria-label="Close"><Icon name="x" /></button></span>
          </div>
          {children ? <div class="ds-modal-body">{children}</div> : null}
          <div class="ds-modal-foot">{foot}</div>
        </div>
      </div>
    </Portal>
  );
}

// ------------------------------------------------------------ pick (in place of <select>: the iPhone picker is white)
let pickN = 0;
/** A sage dropdown: a combobox button and a listbox popover (arrows, Home/End, Enter/Space, Esc; closes on an outside
 *  tap or a scroll; flips up when there is no room below). `face` replaces the button's label + chevron. */
export function Pick<T extends string | number>({ value, options, onChange, id, label, class: cls = 'select', face, placeholder = '', disabled }: {
  value: T; options: readonly (readonly [T, string])[]; onChange: (v: T) => void; id?: string; label?: string; class?: string;
  face?: ComponentChildren; placeholder?: string; disabled?: boolean;
}) {
  const [uid] = useState(() => 'pk' + ++pickN);
  const btn = useRef<HTMLButtonElement>(null), list = useRef<HTMLUListElement>(null);
  const [open, setOpen] = useState<null | { a: number; s: JSX.CSSProperties }>(null);
  const cur = options.findIndex(([k]) => k === value), n = options.length;
  const close = () => setOpen(null);
  const show = () => {
    const r = btn.current!.getBoundingClientRect(), vw = innerWidth, vh = innerHeight, w = Math.min(Math.max(r.width, 220), vw - 16);
    const below = vh - r.bottom - 12, above = r.top - 12, up = below < Math.min(n * 44 + 10, 330) && above > below;
    setOpen({ a: Math.max(cur, 0), s: { left: Math.max(8, Math.min(r.left, vw - w - 8)), width: w, maxHeight: Math.min(330, up ? above : below), ...(up ? { bottom: vh - r.top + 4 } : { top: r.bottom + 4 }) } });
  };
  const pick = (i: number) => { close(); const v = options[i]?.[0]; if (v !== undefined && v !== value) onChange(v); };
  useLayoutEffect(() => {
    if (!open) return;
    const off = (e: Event) => { const t = e.target; if (!(t instanceof Node && (list.current?.contains(t) || btn.current?.contains(t)))) close(); };
    document.addEventListener('pointerdown', off, true); document.addEventListener('scroll', off, true); addEventListener('resize', close);
    return () => { document.removeEventListener('pointerdown', off, true); document.removeEventListener('scroll', off, true); removeEventListener('resize', close); };
  }, [!!open]);
  useLayoutEffect(() => { if (open) list.current?.children[open.a]?.scrollIntoView({ block: 'nearest' }); }, [open?.a]);
  const key = (e: KeyboardEvent) => {
    const k = e.key;
    if (!open) { if (['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(k)) { e.preventDefault(); show(); } return; }
    if (k === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); return; }
    if (k === 'Tab') { close(); return; }
    const a = k === 'ArrowDown' ? Math.min(open.a + 1, n - 1) : k === 'ArrowUp' ? Math.max(open.a - 1, 0) : k === 'Home' ? 0 : k === 'End' ? n - 1 : -1;
    if (a >= 0) { e.preventDefault(); setOpen({ ...open, a }); } else if (k === 'Enter' || k === ' ') { e.preventDefault(); pick(open.a); }
  };
  return (
    <>
      <button ref={btn} type="button" id={id} class={`pick ${cls}`} role="combobox" aria-haspopup="listbox" aria-expanded={!!open} aria-controls={open ? uid : undefined}
        aria-activedescendant={open ? `${uid}-${open.a}` : undefined} aria-label={label} disabled={disabled} data-value={String(value)}
        onClick={() => (open ? close() : show())} onKeyDown={key} onKeyUp={(e) => e.key === ' ' && e.preventDefault()}>
        {face ?? <><span class="pick-v">{cur >= 0 ? options[cur][1] : placeholder}</span><Icon name="chevron-down" class="pick-i" /></>}
      </button>
      {open ? (
        <Portal>
          <ul ref={list} id={uid} role="listbox" aria-label={label} class="pick-pop" style={open.s} onMouseDown={(e) => e.preventDefault()}>
            {options.map(([k, l], i) => (
              <li key={String(k)} id={`${uid}-${i}`} role="option" aria-selected={i === cur} data-v={String(k)} class={i === open.a ? 'on' : undefined} onClick={() => pick(i)}>
                {i === cur ? <Icon name="check" class="pick-c" /> : <span class="pick-c" />}{l}
              </li>
            ))}
          </ul>
        </Portal>
      ) : null}
    </>
  );
}

// ------------------------------------------------------------ toasts (aria-live, 10 s, Undo)
export interface ToastItem { id: number; text: string; undo?: () => void | Promise<void>; link?: { label: string; href: string }; until: number; ms: number }
export const toastStore = store<ToastItem[]>([]);
let toastSeq = 0;
export function toast(text: string, opts: { undo?: () => void | Promise<void>; link?: { label: string; href: string }; ms?: number } = {}): number {
  const ms = opts.ms ?? (opts.undo || opts.link ? 10000 : 5000);
  const id = ++toastSeq;
  toastStore.set((l) => [...l.filter((t) => !t.undo || !opts.undo), { id, text: plainWords(text), undo: opts.undo, link: opts.link, until: Date.now() + ms, ms }].slice(-3));
  setTimeout(() => dismissToast(id), ms);
  return id;
}
export function dismissToast(id: number) { toastStore.set((l) => l.filter((t) => t.id !== id)); }
/** Runs the visible Undo (the U key). Returns true if there was one. */
export function runUndo(): boolean {
  const t = [...toastStore.get()].reverse().find((x) => x.undo && x.until > Date.now());
  if (!t) return false;
  dismissToast(t.id);
  void t.undo!();
  return true;
}
export function Toasts() {
  const items = useStore(toastStore);
  return (
    <div class="toasts" aria-live="polite" aria-atomic="false" role="status">
      {items.map((t) => (
        <div class="toast" key={t.id}>
          <div class="grow">{t.text}</div>
          {t.link ? <a class="btn btn-secondary btn-sm" href={t.link.href} onClick={() => dismissToast(t.id)}>{t.link.label}</a> : null}
          {t.undo ? (
            <Btn kind="secondary" size="sm" icon="undo-2" keyHint="U" onClick={() => { dismissToast(t.id); void t.undo!(); }}>Undo</Btn>
          ) : (
            <button type="button" class="iconbtn" aria-label="Dismiss" onClick={() => dismissToast(t.id)}><Icon name="x" /></button>
          )}
        </div>
      ))}
    </div>
  );
}

// ------------------------------------------------------------ status chips (§11.5)
export function StagePill({ stage, days }: { stage: Stage; days?: number }) {
  return <span class="pill">{STAGE[stage]}{days !== undefined ? <span class="muted tnum"> · {days}d</span> : null}</span>;
}
const NEED_WORD: Record<string, string> = { dob: 'DOB', address: 'Address', name_and_dob: 'Name and DOB', family: 'Family', name: 'Name' };
/** V1.2 C2: a UK 24-hour time picker (08:00, 21:00, never AM/PM, whatever the browser's locale): the sage Pick with
 * one option every `step` minutes from `from` to `to`. A stored value off the grid stays listed. */
export function TimePick({ value, onChange, from = '00:00', to = '23:45', step = 15, id, label, disabled }: {
  value: string; onChange: (v: string) => void; from?: string; to?: string; step?: number; id?: string; label?: string; disabled?: boolean;
}) {
  const m = (hm: string) => +hm.slice(0, 2) * 60 + +hm.slice(3, 5);
  const opts: string[] = [];
  for (let t = m(from); t <= m(to); t += step) opts.push(`${String(Math.floor(t / 60)).padStart(2, '0')}:${String(t % 60).padStart(2, '0')}`);
  const v = (value || '').slice(0, 5);
  if (/^\d\d:\d\d$/.test(v) && !opts.includes(v)) { opts.push(v); opts.sort(); }
  return <Pick id={id} label={label} value={v} disabled={disabled} options={opts.map((o) => [o, o] as const)} onChange={onChange} />;
}

export function NeedChips({ needs, names = false, max }: { needs: Need[]; names?: boolean; max?: number }) {
  if (!needs.length) return null;
  const shown = max ? needs.slice(0, max) : needs;
  return (
    <span class="needs">
      {shown.map((n, i) => (
        <span class="status st-plain st-info" key={i}>
          <Glyph name="missing" tone="info" />
          {n.need === 'family' ? `Family ×${n.count ?? 1}` : `${names && n.first_name ? n.first_name + "'s " : ''}${NEED_WORD[n.need] || n.need}`}
        </span>
      ))}
      {max && needs.length > max ? <span class="meta">+{needs.length - max} more</span> : null}
    </span>
  );
}
const DMARK: Record<DentallyStatus, [GlyphName, Tone, string]> = {
  in_dentally: ['in', 'ok', '✓ Complete'], pending: ['going', 'info', '✓ Saved'],
  error: ['error', 'bad', 'Missing: check details'], not_yet: ['missing', 'ink', 'Missing: details'],
};
export function DentallyMarks({ marks }: { marks: DentallyStatus[] }) {
  if (!marks.length) return <span class="muted">–</span>;
  const label = marks.map((m) => DMARK[m][2]).join(', ');
  return <span class="dmarks" role="img" aria-label={label} title={label}>{marks.map((m, i) => <Glyph key={i} name={DMARK[m][0]} tone={DMARK[m][1]} />)}</span>;
}
export function DentallyStatusChip({ status, patientId, error, missing = true }: { status: DentallyStatus; patientId?: string | null; error?: string | null; expectedAt?: string | null; missing?: boolean }) {
  if (status === 'in_dentally') return <span class="status st-plain st-ok">✓ Complete{patientId ? ` #${patientId}` : ''}</span>;
  if (status === 'pending') return <span class="status st-plain st-ok">✓ Saved</span>;
  if (status === 'error') return <span class="status st-plain st-bad"><Glyph name="error" tone="bad" />Error{error ? `: ${error}` : ''}</span>;
  // Not sent yet: "Missing: details" only while something is missing, else "✓ Saved", as on Calls and People.
  if (!missing) return <span class="status st-plain st-ok">✓ Saved</span>;
  return <span class="status st-plain muted"><Glyph name="missing" />Missing: details</span>;
}
export function StopPill() { return <span class="status st-stop"><Glyph name="error" />STOP</span>; }
export function NextStepText({ step }: { step: NextStep | null }) {
  if (!step || step.type === 'none') return <span class="muted">–</span>;
  const tone = step.status === 'late' || step.status === 'missed' ? 'st-bad' : step.status === 'soon' || step.status === 'due' ? '' : 'muted';
  return (
    <span class={`status st-plain ${tone}`}>
      {step.status === 'late' || step.status === 'missed' ? <Glyph name="error" tone="bad" /> : null}
      {step.label}
    </span>
  );
}
export function DaysBadge({ days }: { days: number }) {
  if (days >= 7) return <span class="status st-plain st-bad tnum"><Glyph name="error" tone="bad" />{days}d</span>;
  if (days >= 3) return <span class="status st-plain st-warn tnum"><Glyph name="late" tone="warn" />{days}d</span>;
  return <span class="meta tnum">{days}d</span>;
}
export function Initials({ text, owner }: { text: string; owner?: boolean }) {
  return <span class={`initials${owner ? ' owner' : ''}`} aria-hidden="true">{text}</span>;
}

// ------------------------------------------------------------ calling hours pill (§5.2)
export function CallingPill({ calling }: { calling: CallingStatus | null | undefined }) {
  if (!calling) return null;
  // V1.2 C1: calls have no time limit (call_hours = '0'): never "Calls open until 23:59".
  if (calling.any_time || (calling.open && calling.start === '00:00' && calling.end === '23:59')) return <span class="calling-pill open"><Glyph name="live" tone="ok" />Calls: any time</span>;
  if (!calling.open) return <span class="calling-pill closed"><Icon name="clock" size={16} />Calls open at {calling.start}</span>;
  if (calling.warn) return <span class="calling-pill warn"><Glyph name="late" tone="warn" />{calling.minutes_left} min left</span>;
  return <span class="calling-pill open"><Glyph name="live" tone="ok" />Calls open until {calling.end}</span>;
}

// ------------------------------------------------------------ banners and empty states
export function Banner({ kind, glyph, icon, children, actions }: { kind: 'stop' | 'lock' | 'info' | 'bad' | 'warn' | 'chrome' | 'ok'; glyph?: GlyphName; icon?: IconName; children: ComponentChildren; actions?: ComponentChildren }) {
  return (
    <div class={`banner banner-${kind}`} role={kind === 'stop' || kind === 'bad' ? 'alert' : undefined}>
      {glyph ? <Glyph name={glyph} /> : icon ? <Icon name={icon} /> : null}
      <div class="grow">{children}</div>
      {actions}
    </div>
  );
}
export function Empty({ title, text, action }: { title: string; text?: string; action?: ComponentChildren }) {
  return (
    <div class="empty">
      <img class="watermark" src={logoIconUrl} alt="" />
      <h2 class="display">{title}</h2>
      {text ? <p>{text}</p> : null}
      {action}
    </div>
  );
}
/** Loading: static shapes in the page's layout (no shimmer, §11.4), shown only after 300 ms. The words stay for
 * screen readers. Kinds are presets of shape names (.sk-*); "class:shapes" groups shapes in a box that uses the
 * real page's layout class (today-grid, person-cols, tiles…), and a "root>" prefix adds a class to the root, so
 * the columns are the page's own and nothing jumps when the data arrives. */
const SK = {
  today: 'today-grid>stack-lg:eb h rn strip rows,side:card card', overview: ':h,tiles four:t t t t,ov-grid:rows rows',
  numbers: 'tiles four:t t t t,num-cols:rows rows', person: ':h,person-cols:card rows card', page: 'h rows', list: 'rows', table: 'bar rows',
  board: 'h lanes', call: 'h1 ph why rows', card: 'card', line: 'l l',
};
export function Skeleton({ kind = 'list', label = 'Loading' }: { kind?: keyof typeof SK; label?: string }) {
  const p = SK[kind].split('>'), groups = p.pop()!.split(',');
  const shapes = (t: string) => t.split(' ').map((k, i) => <i key={i} class={`sk-${k}`} />);
  return (
    <div class={`skel skel-${kind} ${p[0] || ''}`} role="status" aria-busy="true"><span class="vh">{label}…</span>
      {groups.map((g, j) => { const [c, t] = g.includes(':') ? g.split(':') : ['', g]; return c ? <div key={j} class={c}>{shapes(t)}</div> : shapes(t); })}</div>
  );
}
export const NO_SERVER = "The tracker can't reach the server. It will try again every 30 seconds. If it lasts more than 10 minutes, tell Hamza.";
/** Error panel for a failed load. (Every screen's endpoint is built: a 501 shows as an error like any other.) */
export function LoadError({ error, retry }: { error: { code: string; detail: string; status: number }; retry?: () => void }) {
  if (error.code === 'forbidden') return <Empty title="Not for this login" text={error.detail} />;
  if (error.code === 'not_found') return <Empty title="Not found" text="It may have been merged or removed. Try searching for them." />;
  return (
    <Empty
      title={error.code === 'network' ? 'No signal' : 'Something went wrong'}
      text={error.code === 'network' || error.status >= 500 ? NO_SERVER : error.detail}
      action={retry ? <Btn kind="secondary" icon="refresh-cw" onClick={retry}>Try again</Btn> : undefined}
    />
  );
}
export function Field({ label, error, hint, children, id }: { label: ComponentChildren; error?: string | null; hint?: ComponentChildren; children: ComponentChildren; id?: string }) {
  return (
    <div class="field">
      <label class="label" for={id}>{label}</label>
      {children}
      {hint ? <div class="hint">{hint}</div> : null}
      {error ? <div class="err" id={id ? `${id}-err` : undefined}>{error}</div> : null}
    </div>
  );
}
/** Copies text and says so. */
export async function copyText(text: string, what = 'Copied') {
  try { await navigator.clipboard.writeText(text); toast(what); } catch { toast("Couldn't copy. Select the text and copy it."); }
}
