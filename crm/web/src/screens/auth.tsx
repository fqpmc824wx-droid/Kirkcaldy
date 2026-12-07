// Sign-in, the 6-digit code, owner 2FA set-up, set password (/invite), the house-rules card,
// the idle curtain and re-auth (DESIGN.md §4.1, §4.17; CONTRACT.md §2, §6).
import { useEffect, useState } from 'preact/hooks';
import type { ComponentChildren } from 'preact';
import { api } from '../api/endpoints';
import { ApiError, clearClientState, setCsrf } from '../api/client';
import type { AuthResult, InviteInfo, Me, TotpSetup } from '../api/types';
import { Banner, Btn, Field, Icon, Sheet, toast } from '../ui/kit';
import { curtainStore, meStore, reauthStore, shellStore, signedOutNote } from '../lib/state';
import { useStore } from '../lib/store';
import { dateTimeFull, syncServerTime, time } from '../lib/time';
import logoStacked from '../assets/brand/logo-stacked-deepgold.svg';

export function applyAuth(r: AuthResult | Me, after?: () => void) {
  if ('state' in r && 'csrf' in r && !('session' in r)) {
    setCsrf(r.csrf);
    syncServerTime(r.me?.server_time); // the server clock decides the calling window, also straight after sign-in
    if (r.me) meStore.set(r.me);
    else meStore.set({ user: { id: '', name: '', role: 'reception' }, session: { state: r.state, csrf: r.csrf, expires_at: '', idle_minutes: 30 }, server_time: '' });
  } else {
    const me = r as Me;
    setCsrf(me.session.csrf);
    meStore.set(me);
  }
  after?.();
}

function AuthCard({ title, children }: { title: string; children: ComponentChildren }) {
  return (
    <main class="auth">
      <div class="auth-card">
        <img class="logo-stacked" src={logoStacked} alt="Kirkcaldy Dental & Implant Clinic" width="160" height="90" />
        <h1>{title}</h1>
        {children}
      </div>
    </main>
  );
}

export function PasswordInput({ id, value, onInput, autocomplete, invalid, describedBy, autofocus }: {
  id: string; value: string; onInput: (v: string) => void; autocomplete: string; invalid?: boolean; describedBy?: string; autofocus?: boolean;
}) {
  const [show, setShow] = useState(false);
  return (
    <div class="input-wrap">
      <input id={id} class="input" type={show ? 'text' : 'password'} value={value} autocomplete={autocomplete}
        onInput={(e) => onInput((e.target as HTMLInputElement).value)} aria-invalid={invalid ? 'true' : undefined}
        aria-describedby={describedBy} data-autofocus={autofocus ? '' : undefined} autoFocus={autofocus} required />
      <button type="button" class="eye" onClick={() => setShow(!show)} aria-label={show ? 'Hide password' : 'Show password'} aria-pressed={show}>
        <Icon name={show ? 'eye-off' : 'eye'} />
      </button>
    </div>
  );
}

function errText(e: unknown): string {
  if (e instanceof ApiError) {
    if (e.code === 'account_locked') {
      const until = (e.problem.locked_until as string | undefined);
      return until ? `Too many tries. This login is locked until ${time(until)}. Ask Hamza if you need in sooner.` : e.detail;
    }
    if (e.code === 'rate_limited') return 'Too many tries from here. Wait a few minutes, then try again.';
    return e.detail;
  }
  return 'Something went wrong. Try again.';
}

/** /login: email + password, then the 6-digit code for anyone with 2FA. ?expired=device / ?link=1: a one-tap-link device was signed out. */
export function Login({ onDone }: { onDone: () => void }) {
  const me = useStore(meStore);
  const codeStep = me?.session.state === 'mfa_pending';
  const q = new URLSearchParams(location.search);
  const out = q.get('expired') === 'device' ? "This device's sign-in has run out. Ask Hamza for a new link." : q.has('link') ? "You've been signed out on this device. Ask Hamza for a new link." : null;
  const [form, setForm] = useState(!out);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(q.get('expired') === '1' ? 'You were signed out after 12 hours. Sign in again.' : null);

  const submit = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      const r = codeStep ? await api.totp(code.replace(/\s/g, '')) : await api.login(email.trim(), password);
      applyAuth(r, onDone);
      setPassword('');
    } catch (err) {
      setError(errText(err));
      if (codeStep) setCode('');
    } finally { setBusy(false); }
  };

  if (codeStep) {
    return (
      <AuthCard title="Team sign-in">
        <form onSubmit={submit} noValidate class="stack">
          <Field id="code" label="Enter the 6-digit code from your authenticator app" error={error}>
            <input id="code" class="input code-input" inputMode="numeric" autocomplete="one-time-code" maxLength={14}
              value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value.replace(/[^\d ]/g, ''))}
              aria-invalid={error ? 'true' : undefined} aria-describedby={error ? 'code-err' : undefined} autoFocus required />
          </Field>
          <p class="hint">The code changes every 30 seconds. Use the newest one.</p>
          <Btn kind="primary" type="submit" size="lg" block busy={busy}>Continue</Btn>
        </form>
        <p class="auth-note"><button type="button" class="link" onClick={async () => { await api.logout().catch(() => {}); meStore.set(null); }}>Use a different login</button></p>
      </AuthCard>
    );
  }
  if (!form) {
    return (
      <AuthCard title="Signed out on this device">
        <p>{signedOutNote.text || out}</p>
        <p class="auth-note"><button type="button" class="link" onClick={() => setForm(true)}>Sign in with a password</button></p>
      </AuthCard>
    );
  }
  return (
    <AuthCard title="Team sign-in">
      {/* V1.2 D9 (verifier): Sign out couldn't reach the server, so the session may still be open there. */}
      {q.has('unconfirmed') ? <Banner kind="warn">We couldn't reach the server to end the session. On a shared computer, close the browser.</Banner> : null}
      <form onSubmit={submit} noValidate class="stack">
        <Field id="email" label="Email">
          <input id="email" class="input" type="email" autocomplete="username" value={email}
            onInput={(e) => setEmail((e.target as HTMLInputElement).value)} autoFocus required />
        </Field>
        <Field id="password" label="Password" error={error}>
          <PasswordInput id="password" value={password} onInput={setPassword} autocomplete="current-password" invalid={!!error} describedBy={error ? 'password-err' : undefined} />
        </Field>
        <Btn kind="primary" type="submit" size="lg" block busy={busy}>Sign in</Btn>
      </form>
      <p class="auth-note">For Kirkcaldy Dental staff. Every sign-in is recorded.<br />No password, or locked out? Ask Hamza for a new link.</p>
    </AuthCard>
  );
}

/** Owner without 2FA: the only thing this session can do is set it up (CONTRACT F7). */
export function TotpSetupScreen({ onDone }: { onDone: () => void }) {
  return (
    <AuthCard title="Set up your code">
      <TotpSetupBox onEnabled={(r) => applyAuth(r as AuthResult, onDone)} intro="The owner login needs a 6-digit code as well as the password. Scan this with an authenticator app, then type the code it shows." />
      <p class="auth-note"><button type="button" class="link" onClick={async () => { await api.logout().catch(() => {}); meStore.set(null); }}>Sign out</button></p>
    </AuthCard>
  );
}

export function TotpSetupBox({ onEnabled, intro }: { onEnabled: (r: AuthResult & { totp_enabled?: boolean }) => void; intro: string }) {
  const [setup, setSetup] = useState<TotpSetup | null>(null);
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const start = async () => {
    setBusy(true); setError(null);
    try { setSetup(await api.totpSetup()); } catch (e) { setError(errText(e)); } finally { setBusy(false); }
  };
  useEffect(() => { void start(); }, []);
  const enable = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setError(null);
    try { const r = await api.totpEnable(code.replace(/\s/g, '')); showCodes(r.recovery_codes); onEnabled(r); } catch (err) { setError(errText(err)); setCode(''); } finally { setBusy(false); }
  };
  return (
    <form onSubmit={enable} class="stack" noValidate>
      <p>{intro}</p>
      {setup ? (
        <>
          <img class="qr" src={setup.qr_svg_data_uri} alt="QR code for your authenticator app" width="200" height="200" />
          <p class="meta">Can't scan? Type this key into the app instead:</p>
          <p class="secret tnum">{setup.secret}</p>
        </>
      ) : busy ? <p class="meta">Making your code…</p> : null}
      <Field id="totp-code" label="6-digit code" error={error}>
        <input id="totp-code" class="input code-input" inputMode="numeric" autocomplete="one-time-code" maxLength={7}
          value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value.replace(/[^\d ]/g, ''))} required />
      </Field>
      <Btn kind="primary" type="submit" size="lg" block busy={busy} disabled={!setup}>Turn on the code</Btn>
    </form>
  );
}

/** Recovery codes (B5): shown once, in a box the person has to close, so they write them down. */
export function showCodes(c?: string[]) {
  if (c?.length) alert(`Write these recovery codes down now. If you lose your phone, each signs you in once. Shown only once.\n\n${c.join('\n')}`);
}

/** A rough strength score for the meter (the server checks length and the common-password list). */
export function strength(pw: string, min = 12): { score: 0 | 1 | 2 | 3 | 4; text: string } {
  if (!pw) return { score: 0, text: '' };
  if (pw.length < min) return { score: 1, text: `Too short: at least ${min} characters.` };
  let s = 2;
  const kinds = [/[a-z]/, /[A-Z]/, /\d/, /[^A-Za-z0-9]/].filter((r) => r.test(pw)).length;
  if (pw.length >= 16 || kinds >= 3) s = 3;
  if (pw.length >= 20 && kinds >= 2) s = 4;
  if (/^(.)\1+$/.test(pw) || /password|kirkcaldy|dental|qwerty|123456/i.test(pw)) s = 1;
  return { score: s as 1 | 2 | 3 | 4, text: s === 1 ? 'Too easy to guess.' : s === 2 ? 'OK. Longer is stronger.' : 'Strong.' };
}
export function StrengthMeter({ pw, min }: { pw: string; min?: number }) {
  const st = strength(pw, min);
  return (
    <div aria-live="polite">
      <div class={`strength s${st.score}`} aria-hidden="true"><i /><i /><i /><i /></div>
      {st.text ? <div class="hint">{st.text}</div> : null}
    </div>
  );
}

const LINK_DEAD = 'This link has expired or was already used. Ask Hamza for a new one.';

/**
 * /invite/{token}: set a password from the owner's one-time link, or (purpose device) sign this phone or laptop in
 * with one tap and no password (CONTRACT §2.2). A browser where someone is signed in never uses a device link up.
 */
export function Invite({ token, signedIn, onDone }: { token: string; signedIn: { state: string } | null; onDone: () => void }) {
  const [info, setInfo] = useState<InviteInfo | null>(null);
  const [bad, setBad] = useState<string | null>(null);
  const [here, setHere] = useState<string | null>(null);
  const [pw, setPw] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const already = () => { toast("You're already signed in on this device."); onDone(); };
  useEffect(() => {
    api.inviteInfo(token).then((i) => {
      if (i.purpose !== 'device' && signedIn?.state === 'active') return onDone();
      if (i.here === 'you') return already();
      if (i.here === 'someone_else') setHere(i.here_name || 'Someone');
      setInfo(i);
    }).catch((e) => {
      // Signed in and re-tapping an old link (Hamza's WhatsApp message as a bookmark): just open the app.
      if (signedIn && e instanceof ApiError && e.status === 404) return onDone();
      setBad(e instanceof ApiError && e.code === 'invite_invalid' ? LINK_DEAD : errText(e));
    });
  }, [token]);
  const min = info?.password_rules?.min_length ?? 11;
  const submit = async (e: Event) => {
    e.preventDefault();
    if (!info) return;
    if (pw.length < min) { setError(`At least ${min} characters.`); return; }
    setBusy(true); setError(null);
    try {
      const r = await api.inviteAccept(token, pw);
      setPw('');
      history.replaceState(null, '', '/');
      applyAuth(r, onDone);
    } catch (err) {
      setError(err instanceof ApiError && err.fields.password ? err.fields.password : errText(err));
    } finally { setBusy(false); }
  };
  const tap = async () => {
    setBusy(true); setError(null);
    try {
      const r = await api.deviceAccept(token);
      clearClientState();
      shellStore.set(null);
      history.replaceState(null, '', '/');
      applyAuth(r, onDone);
    } catch (err) {
      if (!(err instanceof ApiError)) setError('Something went wrong. Try again.');
      else if (err.code === 'invite_invalid') setBad(LINK_DEAD);
      else if (err.code === 'signed_in_here') { if (err.problem.here === 'you') already(); else setHere(String(err.problem.here_name || 'Someone')); }
      else setError(err.detail);
    } finally { setBusy(false); }
  };
  if (bad) return <AuthCard title="Link not working"><p>{bad}</p></AuthCard>;
  if (!info) return <AuthCard title="Checking your link…">{null}</AuthCard>;
  if (here) {
    return (
      <AuthCard title="Someone is signed in here">
        <div class="stack">
          <p>{here} is signed in on this device. This link is for {info.name}: open it on their own phone or laptop. Nothing has changed.</p>
          <Btn kind="primary" size="lg" block onClick={onDone}>Carry on</Btn>
        </div>
      </AuthCard>
    );
  }
  if (info.purpose === 'device') {
    return (
      <AuthCard title="Sign in on this device">
        <div class="stack">
          <p>Hi {info.name}. Tap the button below and this phone or laptop stays signed in for {info.device_days ?? 90} days. There's no password to remember.</p>
          <p class="small">Only do this on your own phone or laptop.</p>
          {/FBAN|FBAV|Instagram|; wv\)/.test(navigator.userAgent) ? <p class="small">This looks like an app's built-in browser. Open the link in Safari or Chrome instead, so the phone remembers you.</p> : null}
          {error ? <p class="err" role="alert">{error}</p> : null}
          <p class="small">By tapping, you confirm this phone or laptop locks with a passcode, fingerprint or Face ID. That's what keeps patients' details safe.</p>
          <Btn kind="primary" size="lg" block busy={busy} onClick={tap}>Sign in on this device</Btn>
          <p class="meta">The link works once and runs out at {dateTimeFull(info.expires_at)}.</p>
        </div>
      </AuthCard>
    );
  }
  return (
    <AuthCard title={info.purpose === 'reset' ? 'Choose a new password' : 'Set your password'}>
      <form onSubmit={submit} class="stack" noValidate>
        <p>Hi {info.name}. This is for <strong>{info.email}</strong>. The link works once and runs out at {dateTimeFull(info.expires_at)}.</p>
        <Field id="newpw" label="New password" error={error} hint={`At least ${min} characters. A short sentence is easy to remember.`}>
          <PasswordInput id="newpw" value={pw} onInput={setPw} autocomplete="new-password" invalid={!!error} autofocus />
          <StrengthMeter pw={pw} min={min} />
        </Field>
        <Btn kind="primary" type="submit" size="lg" block busy={busy}>Save and sign in</Btn>
      </form>
    </AuthCard>
  );
}

/** First login: the house rules, once, logged with the time (§4.1). Staff-facing copy. */
export const HOUSE_RULES = [
  <>Say only "a new dental practice, opening soon". Never say how care is paid for, "taking on / accepting / registering patients", "get you registered", "limited places" or "first come, first served". Only talk about private treatment if they ask.</>,
  <>Never give an opening date or month. "As soon as we open."</>,
  <>Never mention any other practice, or that we're part of a group.</>,
  <>Texts cost money. Never say "text us". Use WhatsApp or email first; send a text from the person page only when that hasn't worked.</>,
  <>If someone says stop, tap "They said stop". Never contact them again.</>,
  <>Calls and messages only 08:00–21:00. Stuck? Tap "Ask Hamza".</>,
];
export function HouseRulesList() {
  return <ol class="rules-list">{HOUSE_RULES.map((r, i) => <li key={i}><span>{r}</span></li>)}</ol>;
}
export function HouseRulesCard({ onDone }: { onDone: () => void }) {
  const [busy, setBusy] = useState(false);
  const ack = async () => {
    setBusy(true);
    try {
      const r = await api.rulesAck();
      const me = meStore.get();
      if (me) meStore.set({ ...me, user: { ...me.user, rules_ack_at: r.rules_ack_at } });
      onDone();
    } catch (e) { toast(errText(e)); } finally { setBusy(false); }
  };
  return (
    <main class="auth">
      <div class="auth-card card pad" role="dialog" aria-labelledby="rules-h">
        <h1 id="rules-h" class="section-title">Before you start: our house rules</h1>
        <div class="stack"><HouseRulesList /></div>
        <Btn kind="primary" size="lg" block busy={busy} onClick={ack} autoFocus>I've read these</Btn>
      </div>
    </main>
  );
}

/** Idle lock: the cream curtain (§4.17). Requests that hit idle_locked wait for it, then retry. */
export function Curtain() {
  const c = useStore(curtainStore);
  const [pw, setPw] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!c.open) return null;
  const unlock = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setError(null);
    try {
      await api.unlock(pw);
      setPw('');
      const rs = curtainStore.get().resolvers;
      curtainStore.set({ open: false, resolvers: [] });
      rs.forEach((r) => r(true));
    } catch (err) { setError(errText(err)); } finally { setBusy(false); }
  };
  const signOut = async () => {
    await api.logout().catch(() => {});
    const rs = curtainStore.get().resolvers;
    curtainStore.set({ open: false, resolvers: [] });
    rs.forEach((r) => r(false));
    location.replace('/login');
  };
  return (
    <div class="curtain" role="dialog" aria-modal="true" aria-labelledby="curtain-h">
      <div class="auth-card">
        <img class="logo-stacked" src={logoStacked} alt="Kirkcaldy Dental & Implant Clinic" width="160" height="90" />
        <form onSubmit={unlock} class="stack" noValidate>
          <h1 id="curtain-h" class="section-title">Locked after 30 minutes. Enter your password to carry on.</h1>
          <Field id="unlock-pw" label="Password" error={error}>
            <PasswordInput id="unlock-pw" value={pw} onInput={setPw} autocomplete="current-password" invalid={!!error} autofocus />
          </Field>
          <Btn kind="primary" type="submit" size="lg" block busy={busy}>Unlock</Btn>
        </form>
        <p class="auth-note"><button type="button" class="link" onClick={signOut}>Sign out instead</button></p>
      </div>
    </div>
  );
}

/** Re-auth for sensitive actions (CONTRACT §2.5): password or code, then the action is retried. */
export function ReauthDialog() {
  const r = useStore(reauthStore);
  const [v, setV] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  if (!r.open) return null;
  const finish = (ok: boolean) => {
    const rs = reauthStore.get().resolvers;
    reauthStore.set({ open: false, detail: '', resolvers: [] });
    setV(''); setError(null);
    rs.forEach((f) => f(ok));
  };
  const submit = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setError(null);
    const t = v.replace(/\s/g, '');
    try {
      await api.reauth(/^\d{6}$/.test(t) ? { code: t } : { password: v });
      finish(true);
    } catch (err) { setError(errText(err)); } finally { setBusy(false); }
  };
  return (
    <Sheet title="Check it's you" onClose={() => finish(false)} variant="center"
      foot={<><Btn kind="secondary" onClick={() => finish(false)}>Cancel</Btn><Btn kind="primary" type="submit" form="reauth-form" busy={busy}>Carry on</Btn></>}>
      <form id="reauth-form" onSubmit={submit} class="stack" noValidate>
        <p>{r.detail || 'Enter your password or code to carry on.'}</p>
        <Field id="reauth-v" label="Password or 6-digit code" error={error}>
          <PasswordInput id="reauth-v" value={v} onInput={setV} autocomplete="current-password" invalid={!!error} autofocus />
        </Field>
      </form>
    </Sheet>
  );
}
