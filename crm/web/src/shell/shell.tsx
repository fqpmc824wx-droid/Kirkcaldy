// The shell (DESIGN.md §3.2–§3.4): charcoal rail on desktop, top bar with search, phone header,
// bottom tabs with the charcoal Ring next disc (no gold fill in the bar; the current tab, or More for a page
// reached through it, has a 3px gold marker, GOLD.md), and the More sheet (its current page marked too).
import type { ComponentChildren } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { LeadRow, SearchResult } from '../api/types';
import { Btn, CallingPill, Glyph, Icon, Sheet, Skeleton, StagePill, StopPill, useModalOpen } from '../ui/kit';
import type { IconName } from '../ui/sprite.gen';
import { addStore, can, isOwner, meStore, netStore, searchStore, shellStore } from '../lib/state';
import { useStore } from '../lib/store';
import { go, href, useRoute } from '../lib/router';
import { useDesktop, useMedia, usePoll, useWide } from '../lib/hooks';
import { syncServerTime, time } from '../lib/time';
import { signOut } from '../app-actions';
import logoH from '../assets/brand/logo-horizontal.svg';
import logoIcon from '../assets/brand/logo-icon.svg';

interface NavItem { to: string; label: string; icon: IconName; count?: number; match: string }

export function navFor(): { groups: Array<[string, NavItem[]]>; tabs: NavItem[]; more: NavItem[] } {
  const owner = isOwner();
  const c = shellStore.get()?.counts;
  const ring: NavItem = { to: '/next', label: 'Ring next', icon: 'phone', count: c?.ring_next, match: 'next' };
  const today: NavItem = { to: '/today', label: 'Today', icon: 'house', match: 'today' };
  const follow: NavItem = { to: '/follow-ups', label: 'Follow-ups', icon: 'list-checks', count: c?.follow_ups, match: 'follow-ups' };
  const messages: NavItem = { to: '/messages/replies', label: 'Messages', icon: 'inbox', count: c?.replies, match: 'messages' };
  const people: NavItem = { to: '/people', label: 'People', icon: 'list', match: 'people' };
  const board: NavItem = { to: '/board', label: 'Board', icon: 'columns-3', match: 'board' };
  const overview: NavItem = { to: '/overview', label: 'Overview', icon: 'layout-dashboard', match: 'overview' };
  const team: NavItem = { to: '/team', label: 'Team', icon: 'user-check', match: 'team' };
  const numbers: NavItem = { to: '/numbers/overview', label: 'Numbers', icon: 'chart-bar', match: 'numbers' };
  const say: NavItem = { to: '/messages/script', label: 'What to say', icon: 'message-square-text', match: 'say' };
  const rules: NavItem = { to: '/rules', label: 'House rules', icon: 'book-open', match: 'rules' };
  const claude: NavItem = { to: '/claude', label: 'Claude & rules', icon: 'sparkles', match: 'claude' };
  const settings: NavItem = { to: owner ? '/settings/team' : '/settings/account', label: 'Settings', icon: 'settings', match: 'settings' };
  const audit: NavItem = { to: '/audit', label: 'Audit log', icon: 'shield', match: 'audit' };
  if (owner) {
    return {
      groups: [['OWNER', [overview, team, numbers]], ['WORK', [today, ring, follow, messages]], ['PEOPLE', [people, board]], ['SYSTEM', [claude, settings, audit]]],
      tabs: [overview, today, ring, team],
      more: [people, board, follow, messages, numbers, say, rules, claude, settings, audit],
    };
  }
  return {
    groups: [['WORK', [today, ring, follow, messages]], ['PEOPLE', [people, board]], ['HELP', [say, rules]]],
    tabs: [today, people, ring, follow],
    more: [board, messages, numbers, say, rules, { ...settings, label: 'My account' }],
  };
}

export function activeKey(path: string[]): string {
  const p = path[0] || '';
  if (p === 'p') return 'people';
  if (p === 'messages' && path[1] === 'script') return 'say';
  return p;
}

/** Polls /api/shell (30 s, visible only) for counts, the pill and Claude's heartbeat. */
function useShellPoll() {
  const poll = usePoll(() => api.shell(), [], 30000);
  const route = useRoute();
  const where = route.path.join('/');
  useEffect(() => {
    if (poll.data) { shellStore.set(poll.data); syncServerTime(poll.data.server_time); }
  }, [poll.data]);
  // A fresh pill and counts on every screen change (ETag'd: usually a 304).
  useEffect(() => { void poll.reload(); }, [where]);
}

function Heartbeat() {
  const s = useStore(shellStore);
  if (!s) return null;
  const late = s.claude.heartbeat !== 'ok';
  return (
    <div class={`heartbeat${late ? ' late' : ''}`} title={s.claude.text}>
      <Glyph name="claude" />
      <span class="hb-text">{s.claude.text}</span>
    </div>
  );
}

function Rail({ onMenu }: { onMenu: () => void }) {
  const route = useRoute();
  const me = useStore(meStore);
  useStore(shellStore);
  const key = activeKey(route.path);
  const nav = navFor();
  const owner = isOwner();
  return (
    <nav class="rail" aria-label="Main">
      <img class="logo" src={logoH} alt="Kirkcaldy Dental & Implant Clinic" width="168" height="28" />
      <img class="logo-icon" src={logoIcon} alt="" width="36" height="36" hidden />
      <div class="clinic" aria-hidden="true">Dental &amp; Implant Clinic</div>
      <div class="product">Team</div>
      {nav.groups.map(([g, items]) => (
        <div key={g}>
          <div class="rail-group">{g}</div>
          {items.map((it) => (
            <a key={it.to} href={href(it.to)} aria-current={key === it.match ? 'page' : undefined} title={it.label}>
              <Icon name={it.icon} />
              <span class="label-text">{it.label}</span>
              {it.count ? <span class="count">{it.count}</span> : null}
            </a>
          ))}
        </div>
      ))}
      <div class="spacer" />
      <div class="divider" />
      {!owner ? (
        <a href={href('/numbers/overview')} aria-current={key === 'numbers' ? 'page' : undefined} title="Numbers">
          <Icon name="chart-bar" /><span class="label-text">Numbers</span>
        </a>
      ) : null}
      <Heartbeat />
      <button type="button" class="rail-item me-line" onClick={onMenu} aria-label={`${me?.user.name ?? ''}, account menu`}>
        <span class={`initials${owner ? ' owner' : ''}`}>{(me?.user.name || '?').slice(0, 1)}</span>
        <span class="me-name">{me?.user.name} · {owner ? 'Owner' : 'Reception'}</span>
        <Icon name="chevron-down" size={16} />
      </button>
    </nav>
  );
}

function NeedsCount() {
  const s = useStore(shellStore);
  const owner = isOwner();
  const n = owner ? s?.counts.needs_you : s?.counts.my_callbacks_today;
  const label = owner ? `Needs you: ${n ?? 0}` : `My call-backs today: ${n ?? 0}`;
  return (
    <a class={`needs-count${owner && n ? ' alert' : ''}`} href={href(owner ? '/overview' : '/today')} aria-label={label} title={label}>
      <Icon name="circle-alert" size={16} /><span class="tnum">{n ?? 0}</span>
    </a>
  );
}

function TopBar({ onMenu }: { onMenu: () => void }) {
  const s = useStore(shellStore);
  const me = useStore(meStore);
  return (
    <header class="topbar">
      <SearchBox />
      {can('outcomes.log') ? <Btn kind="secondary" icon="phone-incoming" onClick={() => searchStore.set({ focusAt: Date.now(), rang: true })}>They rang us</Btn> : null}
      {can('leads.write') ? <Btn kind="secondary" icon="plus" onClick={() => addStore.set({ open: true })}>Add someone</Btn> : null}
      <div class="right row">
        <CallingPill calling={s?.calling ?? me?.practice?.calling} />
        <NeedsCount />
        <button type="button" class="btn btn-quiet" onClick={onMenu} aria-label="Account menu">{me?.user.name}<Icon name="chevron-down" size={16} /></button>
      </div>
    </header>
  );
}

function PhoneHeader({ title, onSearch }: { title: string; onSearch: () => void }) {
  return (
    <header class="ph-header">
      <img class="logo-icon" src={logoIcon} alt="" width="28" height="28" />
      <div class="ph-title" aria-hidden="true">{title}</div>
      <button type="button" class="iconbtn" onClick={onSearch} aria-label="Find someone"><Icon name="search" /></button>
      <NeedsCount />
    </header>
  );
}

function TabBar({ onMore }: { onMore: () => void }) {
  const route = useRoute();
  useStore(shellStore);
  const key = activeKey(route.path);
  const { tabs, more } = navFor();
  const inMore = !tabs.some((t) => t.match === key) && more.some((m) => m.match === key);
  return (
    <nav class="tabbar" aria-label="Main">
      {tabs.map((t, i) => i === 2 ? (
        <a key={t.to} class="tab" href={href(t.to)} aria-current={key === t.match ? 'page' : undefined} aria-label={`Ring next${t.count ? `, ${t.count} to ring` : ''}`}>
          <span class="tab-disc"><Icon name="phone" />{t.count ? <span class="badge">{t.count}</span> : null}</span>
        </a>
      ) : (
        <a key={t.to} class="tab" href={href(t.to)} aria-current={key === t.match ? 'page' : undefined}>
          <Icon name={t.icon} />
          <span>{t.label}</span>
          {t.count ? <span class="tab-count"><span class="badge">{t.count}</span></span> : null}
        </a>
      )).reduce<ComponentChildren[]>((acc, el, i) => { acc.push(el); if (i === 3) acc.push(
        <button key="more" type="button" class={`tab${inMore ? ' in-more' : ''}`} onClick={onMore}><Icon name="ellipsis" /><span>More</span></button>); return acc; }, [])}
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

function MoreSheet({ onClose, phone }: { onClose: () => void; phone: boolean }) {
  const nav = navFor();
  const key = activeKey(useRoute().path);
  const [theme, setTheme] = useState<Theme>(currentTheme());
  const items = phone ? nav.more : [];
  return (
    <Sheet title={phone ? 'More' : meStore.get()?.user.name ?? 'Account'} onClose={onClose} variant={phone ? 'bottom' : 'center'}>
      <ul class="more-list">
        {phone && can('leads.write') ? (
          <li><button type="button" onClick={() => { onClose(); addStore.set({ open: true }); }}><Icon name="plus" />Add someone</button></li>
        ) : null}
        {phone && can('outcomes.log') ? (
          <li><button type="button" onClick={() => { onClose(); searchStore.set({ focusAt: Date.now(), rang: true }); }}><Icon name="phone-incoming" />They rang us</button></li>
        ) : null}
        {items.map((it) => (
          <li key={it.to}><a href={href(it.to)} onClick={onClose} aria-current={key === it.match ? 'page' : undefined}><Icon name={it.icon} />{it.label}{it.count ? <span class="badge">{it.count}</span> : null}</a></li>
        ))}
        {!phone ? <li><a href={href('/settings/account')} onClick={onClose}><Icon name="user" />My account</a></li> : null}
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
      <p class="hint">Dark is a preview until week 2.</p>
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
    const h = setTimeout(() => {
      api.search(t).then((r) => { setRes(r); setErr(null); }).catch((e) => setErr(e instanceof ApiError ? e : null)).finally(() => setBusy(false));
    }, 250);
    return () => clearTimeout(h);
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
  if (err) return <div class="search-empty meta">{err.code === 'not_implemented' ? "Search isn't built yet." : err.detail}</div>;
  if (!res) return busy ? <div class="search-empty"><Skeleton kind="line" label="Looking" /></div> : null;
  if (!res.rows.length) {
    return (
      <div class="search-empty stack-sm">
        <p>{res.empty_text || `No one matches '${q}'. Try the last 6 digits of their number, or their postcode.`}</p>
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

/** Desktop top-bar search: "/" or Ctrl/Cmd-K focuses it. "They rang us" focuses it with the caller-ID hint. */
function SearchBox() {
  const req = useStore(searchStore);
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
      else if (q.trim()) { go(`/people?q=${encodeURIComponent(q.trim())}`); setOpen(false); }
    }
  };
  return (
    <div class="search" role="search">
      <Icon name="search" class="s-icon" />
      <label for="top-search" class="vh">Find someone</label>
      <input ref={ref} id="top-search" class="input" type="search" autocomplete="off" spellcheck={false}
        placeholder={req.rang ? (xl ? 'Type the last digits you see on caller ID' : 'Last digits on caller ID') : xl ? 'Find someone: name, number, postcode' : 'Name, number, postcode'}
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

/** Phone search: a full-screen sheet. */
function PhoneSearch({ onClose, rang }: { onClose: () => void; rang: boolean }) {
  const [q, setQ] = useState('');
  return (
    <Sheet title={rang ? 'They rang us' : 'Find someone'} onClose={onClose} variant="full">
      <div class="search">
        <Icon name="search" class="s-icon" />
        <label for="ph-search" class="vh">Find someone</label>
        <input id="ph-search" class="input" type="search" inputMode={rang ? 'numeric' : 'search'} autocomplete="off" data-autofocus
          placeholder={rang ? 'Type the last digits you see on caller ID' : 'Name, any part of the number, postcode'}
          value={q} onInput={(e) => setQ((e.target as HTMLInputElement).value)} />
      </div>
      <div class="stack" />
      <SearchResults q={q} rang={rang} sel={-1} onPick={(r) => { onClose(); pickResult(r, rang); }} />
    </Sheet>
  );
}

const TITLES: Record<string, string> = {
  overview: 'Overview', today: 'Today', next: 'Ring next', p: 'Person', people: 'People', board: 'Board',
  'follow-ups': 'Follow-ups', messages: 'Messages', numbers: 'Numbers', team: 'Team', claude: 'Claude & rules',
  settings: 'Settings', audit: 'Audit log', rules: 'House rules',
};

export function Shell({ children, callmode, personPage }: { children: ComponentChildren; callmode: boolean; personPage: boolean }) {
  useShellPoll();
  const route = useRoute();
  const desktop = useDesktop();
  const wide = useWide();
  const modal = useModalOpen();
  const net = useStore(netStore);
  const shell = useStore(shellStore);
  const sreq = useStore(searchStore);
  const [menu, setMenu] = useState(false);
  const [phSearch, setPhSearch] = useState<null | { rang: boolean }>(null);
  useEffect(() => { if (!desktop && sreq.focusAt) setPhSearch({ rang: sreq.rang }); }, [sreq.focusAt]);
  const title = route.path[0] === 'messages' && route.path[1] === 'script' ? 'What to say' : TITLES[route.path[0] || 'today'] || 'Team';
  const quiet = shell?.banners.find((b) => b.kind === 'quiet_hours')?.text
    ?? (shell && !shell.calling.open ? `Quiet hours until ${shell.calling.start}. You can read and add notes.` : null);
  return (
    <>
      <div id="app-main" class={`app-main${wide && !callmode ? ' wide' : ''}${callmode ? ' callmode' : ''}`} inert={modal}>
        <a class="vh skip" href="#main" onClick={(e) => { e.preventDefault(); document.getElementById('main')?.focus(); }}>Skip to content</a>
        {desktop ? <Rail onMenu={() => setMenu(true)} /> : callmode ? null : <PhoneHeader title={title} onSearch={() => setPhSearch({ rang: false })} />}
        <div class="col">
          {desktop ? <TopBar onMenu={() => setMenu(true)} /> : null}
          {!net.online ? <div class="offline-bar" role="status"><Icon name="wifi-off" size={16} />No signal. Showing what we had at {time(new Date(net.lastOkAt))}. We'll keep trying.</div> : null}
          {quiet && route.path[0] !== 'next' ? <div class="quiet-bar"><Icon name="clock" size={16} />{quiet}</div> : null}
          {shell?.banners.filter((b) => b.kind === 'shift_end').map((b) => <div class="quiet-bar" key={b.text}>{b.text}</div>)}
          <main id="main" tabIndex={-1} class={`content${callmode ? ' flush' : ''}`}>{children}</main>
        </div>
        {!desktop && !callmode && !personPage ? <TabBar onMore={() => setMenu(true)} /> : null}
      </div>
      {menu ? <MoreSheet phone={!desktop} onClose={() => setMenu(false)} /> : null}
      {phSearch ? <PhoneSearch rang={phSearch.rang} onClose={() => { setPhSearch(null); searchStore.set({ focusAt: 0, rang: false }); }} /> : null}
    </>
  );
}
