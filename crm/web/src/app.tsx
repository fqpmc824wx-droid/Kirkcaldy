// Boot and routing by session state (CONTRACT.md §2 "Flow (front end)").
import { useEffect, useState } from 'preact/hooks';
import { api } from './api/endpoints';
import { ApiError, clearCache, setCsrf } from './api/client';
import { meStore, addStore, curtainStore, isOwner, peopleQ, signedOutNote } from './lib/state';
import { useStore } from './lib/store';
import { go, goPath, useRoute } from './lib/router';
import { syncServerTime } from './lib/time';
import { homePath } from './app-actions';
import { Curtain, HouseRulesCard, Invite, Login, ReauthDialog, TotpSetupScreen } from './screens/auth';
import { Shell } from './shell/shell';
import { Toasts, Empty, Btn, NO_SERVER } from './ui/kit';
import logoIcon from './assets/brand/logo-icon.svg';
import { Today } from './screens/today';
import { Overview } from './screens/overview';
import { RingNext } from './screens/ringnext';
import { PersonPage } from './screens/person';
import { People } from './screens/people';
import { BoardScreen } from './screens/board';
import { FollowUps } from './screens/followups';
import { Messages } from './screens/messages';
import { Settings } from './screens/settings';
import { AuditLog } from './screens/audit';
import { Numbers, TeamScreen, ClaudeRules, HouseRulesPage } from './screens/misc';
import { AddSomeone } from './screens/add';
import { Desk } from './screens/desk';

type Boot = 'loading' | 'ready' | 'down';

export function App() {
  const me = useStore(meStore);
  const route = useRoute();
  const add = useStore(addStore);
  const curtain = useStore(curtainStore);
  const [boot, setBoot] = useState<Boot>('loading');
  const [downText, setDownText] = useState<string | null>(null);

  const load = async () => {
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
    // /h is handset mode (a stretch goal, not built yet): it lands on home for now.
    if (state === 'active' && (route.pathRoute === 'login' || route.pathRoute === 'h' || (!route.pathRoute && route.path.length === 0))) go(homePath(), true);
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
  // The simple desk (2 Dec): its own top bar, no side menu. Everything else still opens inside the shell.
  if (p[0] === 'desk' || (p[0] === 'today' && !isOwner())) {
    return (
      <>
        <Desk />
        {add.open ? <AddSomeone prefill={add} onClose={() => addStore.set({ open: false })} /> : null}
        <Toasts />
        <ReauthDialog />
        <Curtain />
      </>
    );
  }
  const callmode = p[0] === 'next';
  const personPage = p[0] === 'p';
  return (
    <>
      <Shell callmode={callmode} personPage={personPage}>
        <Screen path={p} query={route.query} />
      </Shell>
      {add.open ? <AddSomeone prefill={add} onClose={() => addStore.set({ open: false })} /> : null}
      <Toasts />
      <ReauthDialog />
      <Curtain />
    </>
  );
}

function IdleBoot({ onDone }: { onDone: () => void }) {
  useEffect(() => { void api.touch().then(onDone).catch(() => {}); }, []);
  return <><Curtain /><Toasts /></>;
}

function Screen({ path, query }: { path: string[]; query: URLSearchParams }) {
  const owner = isOwner();
  switch (path[0]) {
    case 'overview': return owner ? <Overview /> : <Today />;
    case 'ring': go('/desk', true); return null;
    case 'today': return <Today />;
    case 'next': return <RingNext leadId={query.get('lead') || undefined} practice={query.get('practice') === '1'} dialId={query.get('dial') || undefined} rangAt={query.get('rang') || undefined} />;
    case 'p': return <PersonPage id={path[1]} query={query} key={path[1]} />;
    case 'people': return <People query={query} />;
    case 'board': return <BoardScreen />;
    case 'follow-ups': return <FollowUps />;
    case 'messages': return <Messages tab={path[1] || 'replies'} />;
    case 'numbers': return <Numbers />;
    case 'team': return owner ? <TeamScreen /> : <Numbers />;
    case 'claude': return <ClaudeRules />;
    case 'settings': return <Settings tab={path[1] || (owner ? 'team' : 'account')} devices={query.get('devices')} />;
    case 'audit': return owner ? <AuditLog /> : <Empty title="Owner only" text="The audit log is for Hamza." />;
    case 'rules': return <HouseRulesPage />;
    default: return <Empty title="Not found" text="That page doesn't exist." action={<Btn kind="secondary" onClick={() => go(homePath())}>Go home</Btn>} />;
  }
}
