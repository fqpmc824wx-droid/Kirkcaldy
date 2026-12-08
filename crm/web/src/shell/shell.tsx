// The shell (approved redesign, design-mocks/01-calls … 08-numbers): the navy side menu with five items and counts
// (Calls, Call-backs, People, Messages, Numbers), the Today card for callers, and the user's name at the foot, which
// opens the menu with Settings and the rest. On a phone: a navy header and five bottom tabs; the menu opens from the header.
import type { ComponentChildren } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { LeadRow, SearchResult } from '../api/types';
import { Btn, CallingPill, Icon, Sheet, Skeleton, StagePill, StopPill, useModalOpen } from '../ui/kit';
import type { IconName } from '../ui/sprite.gen';
import { addStore, can, isOwner, meStore, netStore, peopleQ, searchStore, shellStore } from '../lib/state';
import { useStore } from '../lib/store';
import { go, href, useRoute } from '../lib/router';
import { noMatch } from '../lib/labels';
import { useDesktop, useMedia, usePoll } from '../lib/hooks';
import { dayTime, syncServerTime, time } from '../lib/time';
import { signOut } from '../app-actions';

interface NavItem { to: string; label: string; icon: IconName; count?: number; match: string }

/** The same five items for every role (owner, Dec 2026). Settings and the rest live in the menu under the user's name. */
export function navFor(): NavItem[] {
  const c = shellStore.get()?.counts;
  return [
    { to: '/calls', label: 'Calls', icon: 'phone', count: c?.ring_next, match: 'calls' },
    { to: '/callbacks', label: 'Call-backs', icon: 'history', count: c?.callbacks_due ?? c?.follow_ups, match: 'callbacks' },
    { to: '/people', label: 'People', icon: 'users', match: 'people' },
    { to: '/messages', label: 'Messages', icon: 'message-square-text', count: c?.replies, match: 'messages' },
    { to: '/numbers', label: 'Numbers', icon: 'chart-bar', match: 'numbers' },
  ];
}

/** The menu under the user's name. Owner-only pages appear for the owner only. */
function menuFor(): NavItem[] {
  const owner = isOwner();
  const items: NavItem[] = [
    { to: owner ? '/settings/team' : '/settings/account', label: 'Settings', icon: 'settings', match: 'settings' },
  ];
  if (owner) {
    items.push({ to: '/team', label: 'Team', icon: 'user-check', match: 'team' });
    items.push({ to: '/calls?team=1', label: 'Calls by caller', icon: 'list-checks', match: '-' });
    items.push({ to: '/audit', label: 'Audit log', icon: 'shield', match: 'audit' });
    items.push({ to: '/claude', label: 'Claude & rules', icon: 'sparkles', match: 'claude' });
  }
  items.push({ to: '/board', label: 'Board (stages)', icon: 'columns-3', match: '-' });
  items.push({ to: '/messages/script', label: 'What to say', icon: 'book-open', match: 'say' });
  items.push({ to: '/rules', label: 'What we never say', icon: 'circle-help', match: 'rules' });
  if (can('outcomes.log')) items.push({ to: '/calls?p=__practice', label: 'Practice call (safe test)', icon: 'phone', match: '-' });
  return items;
}

export function activeKey(path: string[]): string {
  const p = path[0] || '';
  if (p === 'p' || p === 'board') return 'people';
  if (p === 'overview') return 'numbers';
  if (p === 'messages' && path[1] === 'script') return 'say';
  return p;
}

/** Polls /api/shell (30 s, visible only) for the counts and the calling pill. */
function useShellPoll() {
  const poll = usePoll(() => api.shell(), [], 30000);
  const route = useRoute();
  const where = route.path.join('/');
  useEffect(() => {
    if (poll.data) { shellStore.set(poll.data); syncServerTime(poll.data.server_time); }
  }, [poll.data]);
  // A fresh pill and counts on every screen change (ETag'd: usually a 304).
  useEffect(() => { void poll.reload(); }, [where]);
  // …and straight after an outcome or an undo, so the side menu never lags behind the page.
  useChanged(() => void poll.reload());
}

/** Runs `fn` whenever an outcome, undo or details save lands (the 'kd:changed' event from api/endpoints). */
function useChanged(fn: () => void) {
  const ref = useRef(fn); ref.current = fn;
  useEffect(() => {
    const on = () => ref.current();
    window.addEventListener('kd:changed', on);
    return () => window.removeEventListener('kd:changed', on);
  }, []);
}

const initials = (name?: string) => (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

/** The caller's day so far (from /api/my-day). The bar is the share of calls that were answered. */
function TodayCard() {
  const poll = usePoll(() => api.myDay(), [], 60000);
  useChanged(() => void poll.reload());
  const m = poll.data;
  if (!m) return null;
  const made = m.dialled + m.outcome_no_dial;
  const noAnswer = Math.max(0, made - m.reached);
  return (
    <>
      <div class="ds-nav-label" id="today-h">Today</div>
      <section class="ds-today" aria-labelledby="today-h">
        <div class="big"><b class="tnum">{made}</b><span>{made === 1 ? 'call made' : 'calls made'}</span></div>
        <progress class="track" max={Math.max(1, made)} value={m.reached} aria-label={`${m.reached} of ${made} answered`} />
        <div class="ds-row"><span>Details got</span><b>{m.details_people}</b></div>
        <div class="ds-row"><span>Call-backs done</span><b>{m.callbacks.kept} of {m.callbacks.due}</b></div>
        <div class="ds-row"><span>No answer</span><b>{noAnswer}</b></div>
      </section>
    </>
  );
}

function Sidebar({ onMenu }: { onMenu: () => void }) {
  const route = useRoute();
  const me = useStore(meStore);
  useStore(shellStore);
  const key = activeKey(route.path);
  const owner = isOwner();
  return (
    <nav class="ds-sidebar" aria-label="Main">
      <div class="ds-wordmark"><div class="w">KIRKCALDY</div><div class="s">Dental &amp; Implant Clinic</div></div>
      <div class="ds-nav">
        {navFor().map((it) => (
          <a key={it.to} href={href(it.to)} class={key === it.match ? 'on' : undefined} aria-current={key === it.match ? 'page' : undefined}>
            <Icon name={it.icon} class="i" />
            <span class="label-text">{it.label}</span>
            {it.count ? <span class="count">{it.count}</span> : null}
          </a>
        ))}
      </div>
      {!owner && can('outcomes.log') ? <TodayCard /> : null}
      <button type="button" class="ds-me" onClick={onMenu} aria-haspopup="dialog" aria-label={`${me?.user.name ?? ''}: menu with Settings and Sign out`}>
        <span class="ds-avatar on-navy" aria-hidden="true">{initials(me?.user.name)}</span>
        <span class="who"><b>{me?.user.name}</b><span>{owner ? 'Owner' : 'Front desk'}</span></span>
        <Icon name="chevron-down" size={16} class="i" />
      </button>
    </nav>
  );
}

function NeedsCount() {
  const s = useStore(shellStore);
  const owner = isOwner();
  const n = owner ? s?.counts.needs_you : s?.counts.callbacks_due ?? s?.counts.follow_ups;
  const label = owner ? `Needs you: ${n ?? 0}` : `Call-backs today: ${n ?? 0}`;
  return (
    <a class={`needs-count${owner && n ? ' alert' : ''}`} href={href(owner ? '/numbers?needs=1' : '/callbacks')} aria-label={label} title={label}>
      <Icon name={owner ? 'circle-alert' : 'history'} size={16} /><span class="nc-word" aria-hidden="true">{owner ? 'Needs you' : 'Call-backs'}</span><span class="tnum">{n ?? 0}</span>
    </a>
  );
}

function TopBar() {
  const s = useStore(shellStore);
  const me = useStore(meStore);
  return (
    <header class="topbar">
      {can('outcomes.log') ? <Btn kind="secondary" icon="phone-incoming" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}>They rang us</Btn> : null}
      {can('leads.write') ? <Btn kind="secondary" icon="plus" onClick={() => addStore.set({ open: true })}>Add someone</Btn> : null}
      <div class="right row">
        <CallingPill calling={s?.calling ?? me?.practice?.calling} />
        <NeedsCount />
        <SearchBox />
      </div>
    </header>
  );
}

function PhoneHeader({ title, onSearch, onMenu }: { title: string; onSearch: () => void; onMenu: () => void }) {
  const me = useStore(meStore);
  return (
    <header class="ph-header">
      <div class="ph-title" aria-hidden="true">{title}</div>
      <button type="button" class="iconbtn" onClick={onSearch} aria-label="Find someone"><Icon name="search" /></button>
      <NeedsCount />
      <button type="button" class="iconbtn" onClick={onMenu} aria-label={`${me?.user.name ?? ''}: menu with Settings and Sign out`}>
        <span class="ds-avatar on-navy" aria-hidden="true">{initials(me?.user.name)}</span>
      </button>
    </header>
  );
}

function TabBar() {
  const route = useRoute();
  useStore(shellStore);
  const key = activeKey(route.path);
  return (
    <nav class="tabbar" aria-label="Main">
      {navFor().map((t) => (
        <a key={t.to} class="tab" href={href(t.to)} aria-current={key === t.match ? 'page' : undefined}>
          <Icon name={t.icon} />
          <span>{t.label}</span>
          {t.count ? <span class="tab-count"><span class="badge">{t.count}</span></span> : null}
        </a>
      ))}
    </nav>
  );
}

type Theme = 'light' | 'dark' | 'auto';
export function applyTheme(t?: Theme) {
  let theme = t;
  if (!theme) { try { theme = (localStorage.getItem('kd.theme') as Theme) || 'light'; } catch { theme = 'light'; } }
  if (theme === 'auto') document.documentElement.removeAttribute('data-theme');
  else document.documentElement.setAttribute('data-theme', theme);
  if (t) { try { localStorage.setItem('kd.theme', t); } catch { /* private mode: fine */ } }
}
function currentTheme(): Theme {
  try { return (localStorage.getItem('kd.theme') as Theme) || 'light'; } catch { return 'light'; }
}

function UserMenu({ onClose, phone }: { onClose: () => void; phone: boolean }) {
  const key = activeKey(useRoute().path);
  const [theme, setTheme] = useState<Theme>(currentTheme());
  const me = meStore.get();
  return (
    <Sheet title={me?.user.name ?? 'Menu'} onClose={onClose} variant={phone ? 'bottom' : 'center'}>
      <ul class="more-list">
        {phone && can('leads.write') ? (
          <li><button type="button" onClick={() => { onClose(); addStore.set({ open: true }); }}><Icon name="plus" />Add someone</button></li>
        ) : null}
        {phone && can('outcomes.log') ? (
          <li><button type="button" onClick={() => { onClose(); searchStore.set({ focusAt: Date.now(), rang: true }); }}><Icon name="phone-incoming" />They rang us</button></li>
        ) : null}
        {menuFor().map((it) => (
          <li key={it.to}><a href={href(it.to)} onClick={onClose} aria-current={key === it.match ? 'page' : undefined}><Icon name={it.icon} />{it.label}</a></li>
        ))}
      </ul>
      <div class="section-head"><h3 class="eyebrow">Theme</h3></div>
      <div class="seg" role="radiogroup" aria-label="Theme">
        {(['light', 'dark', 'auto'] as Theme[]).map((t) => (
          <label key={t}>
            <input type="radio" name="theme" checked={theme === t} onChange={() => { setTheme(t); applyTheme(t); }} />
            <span><Icon name={t === 'light' ? 'sun' : t === 'dark' ? 'moon' : 'sun-moon'} size={16} />&nbsp;{t === 'light' ? 'Light' : t === 'dark' ? 'Dark' : 'Auto'}</span>
          </label>
        ))}
      </div>
      <div class="hr" />
      <ul class="more-list"><li><button type="button" onClick={signOut}><Icon name="log-out" />Sign out</button></li></ul>
    </Sheet>
  );
}

// ------------------------------------------------------------ search (§3.3, §5.9)
export function useSearch(q: string) {
  const [res, setRes] = useState<SearchResult | null>(null);
  const [err, setErr] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    const t = q.trim();
    const digits = t.replace(/\D/g, '');
    if (t.length < 2 || (/^[\d\s+()-]+$/.test(t) && digits.length < 4)) { setRes(null); setErr(null); return; }
    setBusy(true);
    let live = true;
    // V1.2 A13: a search that can't reach the server tries again once, quietly, before saying so.
    const flaky = (e: unknown) => !(e instanceof ApiError) || e.status === 0 || e.status >= 500;
    const once = () => api.search(t).catch((e) => (flaky(e) ? new Promise<SearchResult>((ok) => setTimeout(ok, 700)).then(() => api.search(t)) : Promise.reject(e)));
    const h = setTimeout(() => {
      once().then((r) => { if (live) { setRes(r); setErr(null); } }).catch((e) => { if (live) setErr(e instanceof ApiError ? e : null); }).finally(() => { if (live) setBusy(false); });
    }, 250);
    return () => { live = false; clearTimeout(h); };
  }, [q]);
  return { res, err, busy };
}

export function ResultRow({ r }: { r: LeadRow }) {
  const stopped = r.stop.all || r.stop.call;
  return (
    <>
      <div class="grow">
        <div class="row-name ellipsis">{r.name}{r.family_badge ? <span class="meta"> +{r.family_badge}</span> : null}{r.age !== null ? <span class="meta"> · {r.age}</span> : null}</div>
        <div class="meta ellipsis"><span class="phone-no">{r.phone || '—'}</span>{r.postcode ? ` · ${r.postcode}` : ''}</div>
      </div>
      {stopped ? <StopPill /> : <StagePill stage={r.stage} />}
    </>
  );
}

function SearchResults({ q, rang, onPick, sel }: { q: string; rang: boolean; onPick: (r: LeadRow) => void; sel: number }) {
  const { res, err, busy } = useSearch(q);
  if (err) return <div class="search-empty meta">{err.detail}</div>;
  if (!res) return busy ? <div class="search-empty"><Skeleton kind="line" label="Looking" /></div> : null;
  if (!res.rows.length) {
    return (
      <div class="search-empty stack-sm">
        <p>{res.empty_text || noMatch(q)}</p>
        {can('leads.write') ? (
          <Btn kind="secondary" icon="plus" onClick={() => addStore.set({ open: true, phone: res.add_prefill?.phone, name: res.add_prefill?.name })}>
            {res.add_prefill?.phone ? `Add someone with ${res.add_prefill.phone}` : res.add_prefill?.name ? `Add ${res.add_prefill.name}` : 'Add someone'}
          </Btn>
        ) : null}
      </div>
    );
  }
  return (
    <div role="listbox" id="search-list" aria-label={rang ? 'Who rang?' : 'Matches'}>
      {res.rows.map((r, i) => (
        <div key={r.id} id={`sr-${i}`} role="option" aria-selected={i === sel} onMouseDown={(e) => e.preventDefault()} onClick={() => onPick(r)}>
          <ResultRow r={r} />
        </div>
      ))}
    </div>
  );
}

function pickResult(r: LeadRow, rang: boolean) {
  go(`/p/${r.id}${rang ? `?rang=${Date.now()}` : ''}`);
}

/** How many SearchBoxes are on screen. With none (People, and anywhere without the top bar), "They rang us" opens
 *  the find sheet instead (V1.2 B1: on People the button used to do nothing). */
let searchBoxes = 0;

/** Desktop top-bar search: "/" or Ctrl/Cmd-K focuses it. "They rang us" focuses it with the caller-ID hint. */
export function SearchBox() {
  const req = useStore(searchStore);
  useEffect(() => { searchBoxes++; return () => { searchBoxes--; }; }, []);
  const [q, setQ] = useState('');
  const [open, setOpen] = useState(false);
  const [sel, setSel] = useState(-1);
  const ref = useRef<HTMLInputElement>(null);
  const xl = useMedia('(min-width: 1440px)');
  const { res } = useSearch(q);
  useEffect(() => { if (req.focusAt) { ref.current?.focus(); setOpen(true); } }, [req.focusAt]);
  useEffect(() => {
    const f = (e: KeyboardEvent) => {
      const t = e.target as HTMLElement;
      const inField = t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT');
      if ((e.key === '/' && !inField) || ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k')) {
        if (document.querySelector('.layer')) return;
        e.preventDefault();
        ref.current?.focus();
        setOpen(true);
        searchStore.set({ focusAt: Date.now(), rang: false });
      }
    };
    addEventListener('keydown', f);
    return () => removeEventListener('keydown', f);
  }, []);
  const rows = res?.rows ?? [];
  const onKey = (e: KeyboardEvent) => {
    if (e.key === 'ArrowDown') { e.preventDefault(); setSel((s) => Math.min(rows.length - 1, s + 1)); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); setSel((s) => Math.max(-1, s - 1)); }
    else if (e.key === 'Escape') { setOpen(false); setQ(''); ref.current?.blur(); }
    else if (e.key === 'Enter') {
      e.preventDefault();
      const r = sel >= 0 ? rows[sel] : rows.length === 1 ? rows[0] : null;
      if (r) { pickResult(r, req.rang); setOpen(false); setQ(''); }
      else if (q.trim()) { peopleQ.set(q.trim()); go('/people'); setOpen(false); }
    }
  };
  return (
    <div class="search" role="search">
      <Icon name="search" class="s-icon" />
      <label for="top-search" class="vh">Find someone</label>
      <input ref={ref} id="top-search" class="input" type="search" autocomplete="off" spellcheck={false}
        placeholder={req.rang ? 'Last digits on caller ID' : xl ? 'Find a person, phone or postcode' : 'Person, phone or postcode'}
        value={q} onInput={(e) => { setQ((e.target as HTMLInputElement).value); setOpen(true); setSel(-1); }}
        onFocus={() => setOpen(true)} onBlur={() => setTimeout(() => { setOpen(false); if (!q) searchStore.set({ focusAt: 0, rang: false }); }, 150)}
        onKeyDown={onKey} role="combobox" aria-expanded={open && !!q} aria-controls="search-list" aria-activedescendant={sel >= 0 ? `sr-${sel}` : undefined} />
      <span class="s-key kbd" aria-hidden="true">/</span>
      {open && q.trim().length >= 2 ? (
        <div class="search-pop">
          <SearchResults q={q} rang={req.rang} sel={sel} onPick={(r) => { pickResult(r, req.rang); setOpen(false); setQ(''); }} />
        </div>
      ) : null}
    </div>
  );
}

/** Phone search: a full-screen sheet. On a computer page with no search box (People) it opens as a centred sheet. */
function PhoneSearch({ onClose, rang, desktop }: { onClose: () => void; rang: boolean; desktop?: boolean }) {
  const [q, setQ] = useState('');
  const { res } = useSearch(q);
  const rows = res?.rows ?? [];
  return (
    <Sheet title={rang ? 'They rang us' : 'Find someone'} onClose={onClose} variant={desktop ? 'center' : 'full'}>
      {rang ? <p class="meta">Type the last digits you see on caller ID.</p> : null}
      <div class="search">
        <Icon name="search" class="s-icon" />
        <label for="ph-search" class="vh">Find someone</label>
        <input id="ph-search" class="input" type="search" inputMode={rang ? 'numeric' : 'search'} autocomplete="off" data-autofocus
          placeholder={rang ? 'Last digits on caller ID' : 'Name, number or postcode'}
          value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)}
          onKeyDown={(e) => { if (e.key === 'Enter' && rows.length === 1) { e.preventDefault(); onClose(); pickResult(rows[0], rang); } }} />
      </div>
      <div class="stack" />
      <SearchResults q={q} rang={rang} sel={-1} onPick={(r) => { onClose(); pickResult(r, rang); }} />
    </Sheet>
  );
}

/** V1.2 C3: a red bar on every page while the automatic checks haven't run (never, or not for 75 minutes), saying in
 * plain words what isn't happening meanwhile. The heartbeat comes with /api/shell. */
function AutomationBar() {
  const c = useStore(shellStore)?.claude;
  if (!isOwner() || !c || c.heartbeat === 'ok') return null;
  const since = c.heartbeat === 'never' || !c.last_run_at ? "The automatic checks haven't run yet." : `The automatic checks haven't run since ${dayTime(c.last_run_at)}.`;
  return (
    <div class="auto-bar" role="alert">
      <Icon name="circle-alert" size={16} />
      <span><b>{since}</b> Until they do, no first emails go out, no one is put into Dentally, waiting texts don't send and there's no daily summary from the CRM itself.</span>
    </div>
  );
}

const TITLES: Record<string, string> = {
  calls: 'Calls', callbacks: 'Call-backs', p: 'Person', people: 'People', messages: 'Messages', numbers: 'Numbers',
  team: 'Team', claude: 'Claude & rules', settings: 'Settings', audit: 'Audit log', rules: 'What we never say',
};

export function Shell({ children, callmode, personPage, flush = false, bare = false }: { children: ComponentChildren; callmode: boolean; personPage: boolean; flush?: boolean; bare?: boolean }) {
  useShellPoll();
  const route = useRoute();
  const desktop = useDesktop();
  const modal = useModalOpen();
  const net = useStore(netStore);
  const shell = useStore(shellStore);
  const sreq = useStore(searchStore);
  const [menu, setMenu] = useState(false);
  const [phSearch, setPhSearch] = useState<null | { rang: boolean }>(null);
  // On a phone, and on a computer page with no search box (People), "They rang us" / Find opens the find sheet (V1.2 B1).
  useEffect(() => { if (sreq.focusAt && (!desktop || searchBoxes === 0)) setPhSearch({ rang: sreq.rang }); }, [sreq.focusAt]);
  const title = route.path[0] === 'messages' && route.path[1] === 'script' ? 'What to say' : TITLES[route.path[0] || 'calls'] || 'Team';
  const quiet = shell?.banners.find((b) => b.kind === 'quiet_hours')?.text
    ?? (shell && !shell.calling.open ? `Quiet hours until ${shell.calling.start}. You can read and add notes.` : null);
  return (
    <>
      <div id="app-main" class={`app-main${callmode ? ' callmode' : ''}`} inert={modal}>
        <a class="vh skip" href="#main" onClick={(e) => { e.preventDefault(); document.getElementById('main')?.focus(); }}>Skip to content</a>
        {desktop ? <Sidebar onMenu={() => setMenu(true)} /> : callmode ? null : <PhoneHeader title={title} onSearch={() => setPhSearch({ rang: false })} onMenu={() => setMenu(true)} />}
        <div class="col">
          {desktop && !bare ? <TopBar /> : null}
          <AutomationBar />
          {!net.online ? <div class="offline-bar" role="status"><Icon name="wifi-off" size={16} />No signal. Showing what we had at {time(new Date(net.lastOkAt))}. We'll keep trying.</div> : null}
          {quiet && !callmode ? <div class="quiet-bar"><Icon name="clock" size={16} />{quiet}</div> : null}
          {shell?.banners.filter((b) => b.kind === 'shift_end').map((b) => <div class="quiet-bar" key={b.text}>{b.text}</div>)}
          <main id="main" tabIndex={-1} class={`content${callmode || flush ? ' flush' : ''}`}>{children}</main>
        </div>
        {!desktop && !callmode && !personPage ? <TabBar /> : null}
      </div>
      {menu ? <UserMenu phone={!desktop} onClose={() => setMenu(false)} /> : null}
      {phSearch ? <PhoneSearch rang={phSearch.rang} desktop={desktop} onClose={() => { setPhSearch(null); searchStore.set({ focusAt: 0, rang: false }); }} /> : null}
    </>
  );
}
