// Boot and routing by session state (CONTRACT.md §2 "Flow (front end)").
import { useEffect, useState } from 'preact/hooks';
import { api } from './api/endpoints';
import { ApiError, clearCache, setCsrf } from './api/client';
import { meStore, addStore, curtainStore, isOwner, peopleQ, signedOutNote } from './lib/state';
import { useStore } from './lib/store';
import { go, goPath, useRoute } from './lib/router';
import { syncServerTime } from './lib/time';
import { SIGNED_OUT, homePath } from './app-actions';
import { Curtain, HouseRulesCard, Invite, Login, ReauthDialog, TotpSetupScreen } from './screens/auth';
import { Shell } from './shell/shell';
import { Toasts, Empty, Btn, NO_SERVER } from './ui/kit';
import logoIcon from './assets/brand/logo-icon.svg';
import { RingNext } from './screens/ringnext';
import { PersonPage } from './screens/person';
import { People } from './screens/people';
import { Messages } from './screens/messages';
import { Settings } from './screens/settings';
import { AuditLog } from './screens/audit';
import { TeamScreen, ClaudeRules, HouseRulesPage } from './screens/misc';
import { Numbers } from './screens/numbers';
import { AddSomeone } from './screens/add';
import { Calls } from './screens/calls';
import { FollowUps } from './screens/followups';
import { BoardScreen } from './screens/board';
import { Overview } from './screens/overview';

type Boot = 'loading' | 'ready' | 'down';

export function App() {
  const me = useStore(meStore);
  const route = useRoute();
  const add = useStore(addStore);
  const curtain = useStore(curtainStore);
  const [boot, setBoot] = useState<Boot>('loading');
  const [downText, setDownText] = useState<string | null>(null);

  const load = async () => {
    // V1.2 D9: straight after Sign out, show the sign-in screen even if the server couldn't end the session.
    let out = false;
    try { out = sessionStorage.getItem(SIGNED_OUT) === '1' || localStorage.getItem(SIGNED_OUT) === '1'; } catch { /* storage blocked */ }
    if (out && !location.pathname.startsWith('/invite/')) { meStore.set(null); setBoot('ready'); return; }
    try {
      const m = await api.me();
      setCsrf(m.session.csrf);
      syncServerTime(m.server_time);
      meStore.set(m);
      setBoot('ready');
    } catch (e) {
      if (e instanceof ApiError && (e.status === 401 || e.status === 403)) {
        meStore.set(null); setBoot('ready');
        // A one-tap-link device that was signed out (or ran out) while closed: say so, never a bare password form (CONTRACT §2.2).
        if (e.problem.sign_in === 'link' && !location.pathname.startsWith('/invite/')) { signedOutNote.text = e.detail; goPath(e.code === 'session_expired' ? '/login?expired=device' : '/login?link=1'); }
        return;
      }
      setDownText(e instanceof ApiError && e.code === 'not_installed' ? e.detail : null);
      setBoot('down');
    }
  };
  useEffect(() => { void load(); }, []);
  useEffect(() => { if (me) { try { sessionStorage.removeItem(SIGNED_OUT); localStorage.removeItem(SIGNED_OUT); } catch { /* storage blocked */ } } }, [!!me]);
  // The idle curtain (V26): forget what the screens fetched and any half-open "Add someone" prefill.
  useEffect(() => { if (curtain.open) { clearCache(); addStore.set({ open: false }); peopleQ.set(''); } }, [curtain.open]);
  useEffect(() => {
    if (boot !== 'down') return;
    const t = setInterval(load, 30000);
    return () => clearInterval(t);
  }, [boot]);

  // Keep the address bar honest about where we are.
  const state = me?.session.state;
  useEffect(() => {
    if (boot !== 'ready' || route.pathRoute === 'invite') return;
    if (!me && route.pathRoute !== 'login') goPath('/login');
    if (state === 'active' && (route.pathRoute === 'login' || (!route.pathRoute && route.path.length === 0))) go(homePath(), true);
  }, [boot, me, state, route.pathRoute, route.path.join('/')]);

  if (boot === 'loading') return <main class="auth" aria-busy="true"><img class="auth-boot" src={logoIcon} alt="" width="40" height="40" /><span class="vh">Loading…</span></main>;
  if (boot === 'down') {
    return (
      <main class="auth"><div class="auth-card">
        <Empty title={downText ? 'Not set up yet' : "Can't reach the server"} text={downText || NO_SERVER}
          action={<Btn kind="secondary" icon="refresh-cw" onClick={load}>Try again</Btn>} />
      </div></main>
    );
  }
  if (route.pathRoute === 'invite' && route.token) {
    // Always the link screen first: it decides (a device link is never used up where someone is signed in).
    return <><Invite token={route.token} signedIn={me ? { state: me.session.state } : null} onDone={() => go(homePath(), true)} /><Toasts /></>;
  }
  if (!me || state === 'mfa_pending') {
    return <><Login onDone={() => go(homePath(), true)} /><Toasts /></>;
  }
  if (state === 'totp_setup') return <><TotpSetupScreen onDone={() => go(homePath(), true)} /><Toasts /></>;
  if (state === 'idle_locked' && !me.permissions) {
    // Booted while locked: the curtain, then load the full profile.
    return <IdleBoot onDone={load} />;
  }
  if (!me.user.rules_ack_at) return <><HouseRulesCard onDone={() => go(homePath(), true)} /><Toasts /></>;

  // While locked, nothing but the curtain is in the page (V26): the screens unmount, so no patient data sits in the
  // DOM behind it. After Unlock they mount again and load fresh; the request that hit the lock is retried.
  if (curtain.open) return <><Curtain /><Toasts /></>;

  const p = route.path;
  // Old addresses still work: they move to the new screens (redesign, Dec 2026), keeping who to open.
  const moved = redirectFor(p, route.query);
  if (moved) return <Redirect to={moved} />;
  // /calls with a dial id is "log a call already made" (Finish these): that still uses the call screen.
  const callmode = p[0] === 'calls' && !!route.query.get('dial');
  const personPage = p[0] === 'p';
  return (
    <>
      {/* V1.2 C1: the same top bar on every page (Calls, People and Numbers too), under their own page heads' titles. */}
      <Shell callmode={callmode} personPage={personPage} flush={['calls', 'people', 'numbers'].includes(p[0])}>
        <Screen path={p} query={route.query} />
      </Shell>
      {add.open ? <AddSomeone prefill={add} onClose={() => addStore.set({ open: false })} /> : null}
      <Toasts />
      <ReauthDialog />
      <Curtain />
    </>
  );
}

/** Where an old address now lives (null: it is a current one). Keeps ?lead=, ?dial= and ?rang= for the call screen. */
export function redirectFor(path: string[], query: URLSearchParams): string | null {
  const keep = () => {
    const q = new URLSearchParams();
    for (const k of ['lead', 'dial', 'rang', 'p']) { const v = query.get(k); if (v) q.set(k, v); }
    if (query.get('practice') === '1') q.set('p', '__practice');
    // Without a dial, "open this person" is the desk's ?p= (it also understands ?lead=).
    if (q.get('lead') && !q.get('dial')) { q.set('p', q.get('lead')!); q.delete('lead'); }
    const s = q.toString();
    return '/calls' + (s ? `?${s}` : '');
  };
  switch (path[0]) {
    case 'desk': case 'next': case 'today': case 'ring': return keep();
    case 'follow-ups': return '/callbacks';
    default: return null;
  }
}

function Redirect({ to }: { to: string }) {
  useEffect(() => { go(to, true); }, [to]);
  return null;
}

function IdleBoot({ onDone }: { onDone: () => void }) {
  useEffect(() => { void api.touch().then(onDone).catch(() => {}); }, []);
  return <><Curtain /><Toasts /></>;
}

function Screen({ path, query }: { path: string[]; query: URLSearchParams }) {
  const owner = isOwner();
  switch (path[0]) {
    case 'calls': {
      const dial = query.get('dial');
      // An old /next?practice=1&dial= link arrives as ?p=__practice: it still reopens as the practice call.
      if (dial) return <RingNext leadId={query.get('lead') || undefined} practice={query.get('p') === '__practice'} dialId={dial} rangAt={query.get('rang') || undefined} />;
      return <Calls tab={path[1]} />;
    }
    case 'callbacks': return <FollowUps />;
    case 'p': return <PersonPage id={path[1]} query={query} key={path[1]} />;
    case 'people': return <People query={query} />;
    // The Board (stage lanes, moves between stages) and the owner's Overview (Team now, Queue, Today by source)
    // stay reachable: People and Numbers link to them (review: regressions 1 and 2).
    case 'board': return <BoardScreen />;
    case 'overview': return owner ? <Overview /> : <Numbers />;
    case 'messages': return <Messages tab={path[1] || 'replies'} />;
    case 'numbers': return <Numbers />;
    case 'team': return owner ? <TeamScreen /> : <Numbers />;
    case 'claude': return owner ? <ClaudeRules /> : <Empty title="Owner only" text="This page is for Hamza." />;
    case 'settings': return <Settings tab={path[1] || (owner ? 'team' : 'account')} devices={query.get('devices')} />;
    case 'audit': return owner ? <AuditLog /> : <Empty title="Owner only" text="The audit log is for Hamza." />;
    case 'rules': return <HouseRulesPage />;
    default: return <Empty title="Not found" text="That page doesn't exist." action={<Btn kind="secondary" onClick={() => go(homePath())}>Go home</Btn>} />;
  }
}
