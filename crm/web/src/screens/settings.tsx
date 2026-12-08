// Settings basics (DESIGN.md §4.14; CONTRACT §6–§7): My account, Team & logins (invite and reset links
// the owner sends himself), Shifts, Calling hours (narrow only), Wording (approved, read-only), Claude & API.
import { useEffect, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { LinkInfo, Role, SessionInfo, ShiftPattern, SignInMethod, UserAdmin } from '../api/types';
import { Banner, Btn, Empty, Field, Glyph, LoadError, Pick, Sheet, Skeleton, TimePick, copyText, toast } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { can, isLinkSession, isOwner, meStore } from '../lib/state';
import { WEEKDAYS } from '../lib/labels';
import { dateTimeFull, day, dayTime, time } from '../lib/time';
import { PasswordInput, StrengthMeter, TotpSetupBox } from './auth';
import { errMsg } from './common';
import { Messages } from './messages';
// In the main bundle, not a lazy chunk: under the 80 KB total a second chunk plus Vite's preload helper cost
// 1.3 KB more than the screen itself (web/README W25).
import { MetaConnection } from './settings-meta';

export function Settings({ tab, devices }: { tab: string; devices?: string | null }) {
  const owner = isOwner();
  const tabs: Array<[string, string]> = owner
    ? [['team', 'Team & logins'], ['shifts', 'Shifts'], ['calling', 'Texting hours'], ['wording', 'Wording'], ['claude', 'Claude & API'], ['meta', 'Meta connection'], ['account', 'My account']]
    : [['account', 'My account']];
  const t = tabs.some(([k]) => k === tab) ? tab : tabs[0][0];
  return (
    <div class="stack">
      <h1 class="page-title">Settings</h1>
      {tabs.length > 1 ? <nav class="tabs" aria-label="Settings">{tabs.map(([k, l]) => <a key={k} href={href(`/settings/${k}`)} aria-current={t === k ? 'page' : undefined}>{l}</a>)}</nav> : null}
      {t === 'account' ? <Account /> : t === 'team' ? <Team devicesFor={devices} /> : t === 'shifts' ? <Shifts /> : t === 'calling' ? <Calling /> : t === 'wording' ? <Wording /> : t === 'claude' ? <ClaudeApi /> : t === 'meta' ? <MetaConnection /> : null}
    </div>
  );
}

// ------------------------------------------------------------ My account
function Account() {
  const me = meStore.get()!;
  const [cur, setCur] = useState('');
  const [next, setNext] = useState('');
  const [pwErr, setPwErr] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [setup, setSetup] = useState(false);
  const sessions = usePoll(() => api.sessions(), [], 0);
  const link = isLinkSession();
  const changePw = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setPwErr(null);
    try { await api.password(cur, next); setCur(''); setNext(''); toast('Password changed. Your other devices were signed out.'); void sessions.reload(); }
    catch (x) { setPwErr(x instanceof ApiError ? (x.fields.new || x.detail) : 'Not saved. Try again.'); } finally { setBusy(false); }
  };
  return (
    <div class="stack-lg wrap-narrow">
      <section class="card pad stack-sm">
        <h2 class="section-title">{me.user.name}</h2>
        <p class="small">{me.user.email} · {me.user.role === 'owner' ? 'Owner' : 'Reception'}{link ? ' · One-tap link' : ''}</p>
      </section>
      {link ? (
        <section class="card pad stack-sm">
          <h2 class="section-title">How you sign in</h2>
          <p class="small">You signed in with a one-tap link from Hamza, so you don't have a password. This device stays signed in until {day(me.session.expires_at)}, or until it goes {me.session.device_idle_days ?? 30} days without use.</p>
          <p class="small">Keep your phone locked with a passcode, fingerprint or Face ID. Lost it? Tell Hamza straight away: he can sign it out.</p>
        </section>
      ) : <>
      <form class="card pad stack" onSubmit={changePw} noValidate>
        <h2 class="section-title">Change password</h2>
        <Field id="pw-cur" label="Current password"><PasswordInput id="pw-cur" value={cur} onInput={setCur} autocomplete="current-password" /></Field>
        <Field id="pw-new" label="New password" error={pwErr} hint="At least 11 characters. Three ordinary words are easy to remember.">
          <PasswordInput id="pw-new" value={next} onInput={setNext} autocomplete="new-password" invalid={!!pwErr} />
          <StrengthMeter pw={next} />
        </Field>
        <Btn kind="primary" type="submit" busy={busy} disabled={!cur || next.length < 11}>Change password</Btn>
      </form>
      <section class="card pad stack">
        <h2 class="section-title">6-digit code (2FA)</h2>
        <p class="small">{me.user.totp_enabled ? 'On. You need the code from your authenticator app to sign in.' : 'Off. Recommended: it stops anyone signing in with just your password.'}</p>
        {setup ? (
          <TotpSetupBox intro="Scan this with an authenticator app, then type the code it shows." onEnabled={() => {
            setSetup(false); toast('Code turned on');
            meStore.set({ ...me, user: { ...me.user, totp_enabled: true } });
          }} />
        ) : <Btn kind="secondary" onClick={() => setSetup(true)}>{me.user.totp_enabled ? 'Move to a new phone' : 'Set up the code'}</Btn>}
        {isOwner() ? <OwnerCode /> : null}
      </section>
      </>}
      <section class="card pad stack">
        <h2 class="section-title">Where you're signed in</h2>
        {sessions.error ? <LoadError error={sessions.error} /> : !sessions.data ? <Skeleton kind="line" label="Loading devices" /> : (
          <ul class="stack-sm">
            {sessions.data.sessions.map((s: SessionInfo) => (
              <li key={String(s.id)} class="small">{s.device}{s.current ? ' · this device' : ''}{s.is_clinic_device ? ' · clinic device' : ''} · since {dayTime(s.created_at)}{s.kind === 'device' && s.expires_at ? ` · until ${day(s.expires_at)}` : ''}</li>
            ))}
          </ul>
        )}
        {/* On a link device a sign-out lasts until Hamza makes a new link: only he signs devices out (from Team). */}
        {link ? null : <Btn kind="secondary" onClick={async () => { try { const r = await api.revokeOthers(); toast(`Signed out ${r.signed_out} other device${r.signed_out === 1 ? '' : 's'}`); void sessions.reload(); } catch (e) { toast(errMsg(e)); } }}>Sign out other devices</Btn>}
      </section>
    </div>
  );
}

/** The switch "owner 2FA required" (owner 15 Nov: off for now, on later without a redeploy). Needs a re-auth; logged. */
function OwnerCode() {
  const s = usePoll(() => api.settings(), [], 0);
  const on = s.data?.settings.owner_2fa_required;
  if (typeof on !== 'boolean') return null;
  const say = (v: boolean) => v ? 'Every owner needs the code to sign in.' : 'For now an owner without the code signs in with just the password.';
  const flip = async () => {
    try { await api.patchSettings({ owner_2fa_required: !on }); toast(say(!on)); void s.reload(); } catch (e) { toast(errMsg(e)); }
  };
  return (
    <div class="row-wrap small">
      <span>{say(on)}</span>
      <Btn kind="secondary" size="sm" onClick={flip}>{on ? 'Stop asking owners for it' : 'Ask every owner for the code'}</Btn>
    </div>
  );
}

// ------------------------------------------------------------ Team & logins (D15: the owner sends links himself)
const PURPOSE: Record<string, string> = { invite: 'Invite', reset: 'Reset', device: 'Sign-in' };
function Team({ devicesFor }: { devicesFor?: string | null }) {
  const poll = usePoll(() => api.users(), [], 0);
  const [adding, setAdding] = useState(false);
  const [link, setLink] = useState<{ name: string; link: LinkInfo } | null>(null);
  const [dev, setDev] = useState<string | null>(devicesFor || null);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton />;
  const act = async (fn: () => Promise<unknown>, ok: string) => {
    try { await fn(); toast(ok); await poll.reload(); } catch (e) { toast(errMsg(e)); }
  };
  const makeLink = async (u: UserAdmin, purpose: 'invite' | 'reset' | 'device') => {
    try { const r = await api.userLink(u.id, purpose); setLink({ name: u.name, link: r.link }); void poll.reload(); } catch (e) { toast(errMsg(e)); }
  };
  /** Switch a password Reception login to a one-tap link (PATCH), then make the sign-in link. (The way back, "Give them a password", is P2.) */
  const toLink = async (u: UserAdmin) => {
    if (!confirm(`Switch ${u.name} to a one-tap link? Their password is removed and they're signed out everywhere. You then send them a sign-in link.`)) return;
    try { await api.updateUser(u.id, { version: u.version, sign_in_method: 'link' }); await makeLink(u, 'device'); } catch (e) { toast(errMsg(e)); void poll.reload(); }
  };
  const devUser = poll.data.users.find((u) => u.id === dev);
  return (
    <div class="stack-lg">
      <div class="between row-wrap"><p class="small">People are never deleted, so the audit log stays readable. Turn a login off instead.</p>
        <Btn kind="secondary" onClick={() => setAdding(true)}>Add a team member</Btn></div>
      {link ? <LinkBox name={link.name} link={link.link} onClose={() => setLink(null)} /> : null}
      <div class="table-wrap">
        <table class="dt stackable">
          <thead><tr><th>Name</th><th>Role</th><th>Sign-in</th><th>Last seen</th><th>Status</th><th>Actions</th></tr></thead>
          <tbody>
            {poll.data.users.map((u) => {
              const isLink = u.sign_in_method === 'link';
              const me = u.id === meStore.get()?.user.id;
              return (
                <tr key={u.id}>
                  <td><strong>{u.name}</strong><div class="meta">{u.email}</div></td>
                  <td data-label="Role">{u.role === 'owner' ? 'Owner' : 'Reception'}</td>
                  <td data-label="Sign-in">{isLink ? 'One-tap link' : u.totp_enabled ? 'Password + code' : 'Password'}</td>
                  <td class="tnum" data-label="Last seen">{u.last_seen_at ? dayTime(u.last_seen_at) : (isLink ? u.devices : u.has_password) ? '–' : 'Not signed in yet'}</td>
                  <td data-label="Status">{!u.active ? 'Turned off' : u.locked_until ? `Locked until ${time(u.locked_until)}` : u.open_link ? `${PURPOSE[u.open_link.purpose]} link open until ${dateTimeFull(u.open_link.expires_at)}` : 'Active'}</td>
                  <td>
                    <div class="row-wrap">
                      {u.active ? (isLink
                        ? <><Btn kind="secondary" size="sm" onClick={() => makeLink(u, 'device')}>Make sign-in link</Btn><Btn kind="secondary" size="sm" onClick={() => setDev(u.id)}>Devices ({u.devices ?? 0})</Btn></>
                        : <Btn kind="secondary" size="sm" onClick={() => makeLink(u, u.has_password ? 'reset' : 'invite')}>{u.has_password ? 'Make password reset link' : 'Make invite link'}</Btn>) : null}
                      {u.locked_until ? <Btn kind="secondary" size="sm" onClick={() => act(() => api.userUnlock(u.id), `${u.name} unlocked`)}>Unlock</Btn> : null}
                      {!me ? (
                        <>
                          {!isLink ? <Btn kind="quiet" size="sm" onClick={() => act(() => api.userSignOutEverywhere(u.id), `${u.name} signed out everywhere`)}>Sign out everywhere</Btn> : null}
                          {!isLink && u.active && u.role !== 'owner' ? <Btn kind="quiet" size="sm" onClick={() => toLink(u)}>Switch to one-tap link</Btn> : null}
                          <Btn kind={u.active ? 'danger' : 'secondary'} size="sm" onClick={() => act(() => api.updateUser(u.id, { version: u.version, active: !u.active }), u.active ? `${u.name}'s login turned off` : `${u.name}'s login turned on`)}>{u.active ? 'Turn off' : 'Turn on'}</Btn>
                        </>
                      ) : null}
                    </div>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
      {adding ? <AddUser onClose={() => setAdding(false)} onDone={(name, l) => { setAdding(false); setLink({ name, link: l }); void poll.reload(); }} /> : null}
      {devUser ? <Devices u={devUser} onClose={() => { setDev(null); void poll.reload(); }} /> : null}
    </div>
  );
}

/** A link user's signed-in phones and laptops (7.21): sign one out, or all. Opening it tells the server the owner has seen them. */
function Devices({ u, onClose }: { u: UserAdmin; onClose: () => void }) {
  const s = usePoll(() => api.userSessions(u.id), [u.id], 0);
  const list = s.data?.sessions || [];
  const out = async (x: SessionInfo) => {
    try { await api.userRevokeSession(u.id, String(x.id)); toast(`Signed out ${x.device}`); void s.reload(); } catch (e) { toast(errMsg(e)); }
  };
  const all = async () => {
    try { const r = await api.userSignOutEverywhere(u.id); toast(`${u.name} signed out on ${r.signed_out} device${r.signed_out === 1 ? '' : 's'}`); void s.reload(); } catch (e) { toast(errMsg(e)); }
  };
  return (
    <Sheet title={`${u.name}'s devices`} onClose={onClose} variant="center"
      foot={<><Btn kind="secondary" onClick={onClose}>Close</Btn>{list.length ? <Btn kind="danger" onClick={all}>Sign out all devices</Btn> : null}</>}>
      <div class="stack">
        <p class="small">Lost a phone? Sign it out here. It stops working at once.</p>
        {s.error && !s.data ? <LoadError error={s.error} /> : !s.data ? <Skeleton kind="line" label="Loading devices" /> : !list.length
          ? <p>{u.name} isn't signed in anywhere. Make a sign-in link to add a phone or laptop.</p>
          : <div class="rows">{list.map((x) => (
            <div class="prow" key={String(x.id)}>
              <div class="grow"><div class="row-name">{x.device}</div>
                <div class="meta">Signed in {dayTime(x.created_at)} · last used {dayTime(x.last_active_at || x.created_at)} · until {day(x.expires_at || null)}</div></div>
              <Btn kind="secondary" size="sm" onClick={() => out(x)}>Sign out</Btn>
            </div>
          ))}</div>}
      </div>
    </Sheet>
  );
}

function LinkBox({ name, link, onClose }: { name: string; link: LinkInfo; onClose: () => void }) {
  const when = dateTimeFull(link.expires_at); // V1.2 D7: "Tue 8 Dec, 08:53", never just the time
  return (
    <Banner kind="info" icon="key-round" actions={<button type="button" class="iconbtn" aria-label="Hide the link" onClick={onClose}>✕</button>}>
      <div class="stack-sm">
        <strong>{link.purpose === 'device' ? 'Sign-in' : link.purpose === 'invite' ? 'Invite' : 'Password reset'} link for {name}</strong>
        <div class="linkbox"><span class="grow">{link.url}</span><Btn kind="secondary" size="sm" icon="copy" onClick={() => copyText(link.url, 'Link copied')}>Copy</Btn></div>
        <span class="small">{link.purpose === 'device'
          ? `Send it to ${name} yourself by WhatsApp, not email. They tap it once on their own phone or laptop and stay signed in for ${link.device_days} days (or until ${link.device_idle_days} days unused), with no password. It works once and runs out at ${when}. A new link stops this one working. Don't open it yourself: it would sign your device in as ${name}. The server never sends it.`
          : `Send it yourself by WhatsApp or email. It works once and runs out at ${when}. The server never emails it.`}</span>
      </div>
    </Banner>
  );
}

function AddUser({ onClose, onDone }: { onClose: () => void; onDone: (name: string, link: LinkInfo) => void }) {
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [role, setRole] = useState<Role>('reception');
  const [method, setMethod] = useState<SignInMethod>('link');
  const [errs, setErrs] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const m: SignInMethod = role === 'owner' ? 'password' : method;
  const submit = async () => {
    setBusy(true); setErrs({});
    try { const r = await api.createUser({ name: name.trim(), email: email.trim(), role, sign_in_method: m }); onDone(r.user.name, r.link); }
    catch (e) { if (e instanceof ApiError && e.code === 'validation_failed') setErrs(e.fields); else toast(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <Sheet title="Add a team member" onClose={onClose} variant="center" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} onClick={submit}>{m === 'link' ? 'Make sign-in link' : 'Make invite link'}</Btn></>}>
      <div class="stack">
        <Field id="u-name" label="First name" error={errs.name}><input id="u-name" class="input" value={name} onInput={(e) => setName((e.target as HTMLInputElement).value)} data-autofocus /></Field>
        <Field id="u-email" label="Email" error={errs.email}><input id="u-email" class="input" type="email" value={email} onInput={(e) => setEmail((e.target as HTMLInputElement).value)} /></Field>
        <fieldset class="field"><legend class="label">Role</legend>
          <div class="seg">
            <label><input type="radio" name="role" checked={role === 'reception'} onChange={() => setRole('reception')} /><span>Reception</span></label>
            <label><input type="radio" name="role" checked={role === 'owner'} onChange={() => setRole('owner')} /><span>Owner</span></label>
          </div>
          {errs.role ? <p class="err">{errs.role}</p> : null}
        </fieldset>
        {role === 'owner' ? <p class="meta">Owners sign in with a password.</p> : (
          <fieldset class="field"><legend class="label">How they sign in</legend>
            <div class="seg">
              <label><input type="radio" name="method" checked={method === 'link'} onChange={() => setMethod('link')} /><span>One-tap link</span></label>
              <label><input type="radio" name="method" checked={method === 'password'} onChange={() => setMethod('password')} /><span>Password</span></label>
            </div>
            <p class="hint">{method === 'link'
              ? 'No password. They tap your link once on their own phone or laptop and stay signed in for up to 90 days. Their email is only a name tag for the log.'
              : 'They choose a password from your link. Best for a shared computer.'}</p>
            {errs.sign_in_method ? <p class="err">{errs.sign_in_method}</p> : null}
          </fieldset>
        )}
        <p class="meta">You'll be asked for your password or code. Then you get a one-time link to send yourself.</p>
      </div>
    </Sheet>
  );
}

// ------------------------------------------------------------ Shifts
function Shifts() {
  const poll = usePoll(() => api.shifts(), [], 0);
  const [edit, setEdit] = useState<{ user_id: string; name: string; patterns: ShiftPattern[] } | null>(null);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton />;
  return (
    <div class="stack wrap-narrow">
      <p class="small">The rota decides who gets a call-back, "staffed hours" and the evening band.</p>
      <div class="rows">
        {poll.data.shifts.map((s) => (
          <div class="prow" key={s.user_id}>
            <div class="grow"><div class="row-name">{s.name}</div>
              <div class="meta">{s.patterns.length ? s.patterns.map((p) => `${WEEKDAYS[p.weekday - 1]} ${p.start}–${p.end}`).join(' · ') : 'No shifts'}</div></div>
            {can('shifts.manage') ? <Btn kind="secondary" size="sm" onClick={() => setEdit({ ...s, patterns: s.patterns.map((p) => ({ ...p })) })}>Change</Btn> : null}
          </div>
        ))}
      </div>
      {edit ? <ShiftEditor value={edit} onClose={() => setEdit(null)} onSaved={() => { setEdit(null); void poll.reload(); }} /> : null}
    </div>
  );
}
function ShiftEditor({ value, onClose, onSaved }: { value: { user_id: string; name: string; patterns: ShiftPattern[] }; onClose: () => void; onSaved: () => void }) {
  const [rows, setRows] = useState<ShiftPattern[]>(value.patterns);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const upd = (i: number, p: Partial<ShiftPattern>) => setRows((r) => r.map((x, j) => (j === i ? { ...x, ...p } : x)));
  const save = async () => {
    setBusy(true); setErr(null);
    try { await api.putShifts(value.user_id, rows); toast('Rota saved'); onSaved(); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <Sheet title={`${value.name}'s weekly rota`} onClose={onClose} variant="center" foot={<><Btn kind="secondary" onClick={onClose}>Cancel</Btn><Btn kind="primary" busy={busy} onClick={save}>Save rota</Btn></>}>
      <div class="stack">
        {rows.map((p, i) => (
          <div class="row-wrap" key={i}>
            <Pick label="Day" value={p.weekday} options={WEEKDAYS.map((d, j) => [j + 1, d] as const)} onChange={(v) => upd(i, { weekday: v })} />
            <TimePick label="Start" value={p.start} from="06:00" to="22:00" onChange={(v) => upd(i, { start: v })} />
            <TimePick label="End" value={p.end} from="06:00" to="22:00" onChange={(v) => upd(i, { end: v })} />
            <Btn kind="quiet" size="sm" onClick={() => setRows((r) => r.filter((_, j) => j !== i))}>Remove</Btn>
          </div>
        ))}
        <Btn kind="secondary" size="sm" onClick={() => setRows((r) => [...r, { weekday: 1, start: '09:00', end: '17:00' }])}>Add a shift</Btn>
        {err ? <p class="err">{err}</p> : null}
      </div>
    </Sheet>
  );
}

// ------------------------------------------------------------ Calling hours: narrow only
function Calling() {
  const poll = usePoll(() => api.settings(), [], 0);
  const [form, setForm] = useState<Record<string, string>>({});
  const [errs, setErrs] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  useEffect(() => {
    const s = poll.data?.settings;
    if (s) setForm({
      calling_window_start: String(s.calling_window_start ?? '08:00'), calling_window_end: String(s.calling_window_end ?? '21:00'),
      last_callback_time: String(s.last_callback_time ?? '20:45'), hold_text_minutes: String(s.hold_text_minutes ?? 60), cooloff_hours: String(s.cooloff_hours ?? 3),
    });
  }, [poll.data]);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton />;
  const editable = new Set(poll.data.editable);
  const save = async (e: Event) => {
    e.preventDefault();
    setBusy(true); setErrs({});
    try {
      await api.patchSettings({
        calling_window_start: form.calling_window_start, calling_window_end: form.calling_window_end, last_callback_time: form.last_callback_time,
        hold_text_minutes: Number(form.hold_text_minutes), cooloff_hours: Number(form.cooloff_hours),
      });
      toast('Texting hours saved'); void poll.reload();
    } catch (x) { if (x instanceof ApiError && x.code === 'validation_failed') setErrs(x.fields); else toast(errMsg(x)); } finally { setBusy(false); }
  };
  // V1.2 C2: UK 24-hour pickers (never AM/PM), plain labels, no internal codes on screen.
  const inp = (k: string, label: string, type = 'time', hint?: string, from = '08:00', to = '21:00') => (
    <Field id={`set-${k}`} label={label} error={errs[k]} hint={hint}>
      {type === 'time'
        ? <TimePick id={`set-${k}`} value={form[k] || ''} from={from} to={to} disabled={!editable.has(k)} onChange={(v) => setForm({ ...form, [k]: v })} />
        : <input id={`set-${k}`} class="input" type={type} value={form[k] || ''} disabled={!editable.has(k)} onInput={(e) => setForm({ ...form, [k]: (e.target as HTMLInputElement).value })} />}
    </Field>
  );
  const callHours = String(poll.data.settings.call_hours ?? '0') === '1';
  return (
    <form class="card pad stack wrap-narrow" onSubmit={save} noValidate>
      <h2 class="sec-h">Texts: {form.calling_window_start || '08:00'}–{form.calling_window_end || '21:00'} (Sundays from 11:00)</h2>
      <p class="small">Texts go out through Dentally only inside these hours, UK time. You can narrow them, never widen them (08:00–21:00 at most).
        {callHours ? ' Calls keep to the same hours.' : ' Calls have no time limit: the Calls list is open at any time.'}</p>
      <div class="row-wrap">{inp('calling_window_start', 'Texts from', 'time', 'Not before 08:00')}{inp('calling_window_end', 'Texts until', 'time', 'Not after 21:00')}</div>
      {inp('last_callback_time', 'Last call-back that can be booked')}
      {inp('hold_text_minutes', 'Hold the paid text for (minutes)', 'number', 'While fresh sign-ups are rung first')}
      {inp('cooloff_hours', 'Cool-off between contacts (hours)', 'number', 'At least 3')}
      <Btn kind="primary" type="submit" busy={busy}>Save</Btn>
    </form>
  );
}

function Wording() {
  return (
    <div class="stack">
      <Banner kind="info" icon="lock">Approved wording, checked against the house rules. Editing comes later.</Banner>
      <Messages tab="templates" />
    </div>
  );
}

function ClaudeApi() {
  const tokens = usePoll(() => api.tokens(), [], 0);
  const [fresh, setFresh] = useState<{ name: string; token: string } | null>(null);
  const rotate = async (id: string, name: string) => {
    try { const r = await api.rotateToken(id); setFresh({ name, token: r.token }); void tokens.reload(); } catch (e) { toast(errMsg(e)); }
  };
  const revoke = async (id: string, name: string) => {
    if (!confirm(`Revoke the ${name} token? Claude stops reaching the tracker until you make a new one.`)) return;
    try { await api.revokeToken(id); toast('Token revoked'); void tokens.reload(); } catch (e) { toast(errMsg(e)); }
  };
  return (
    <div class="stack wrap-narrow">
      <p class="small">Claude reaches the tracker with its own token. Pause and the run log are under <a href={href('/claude')}>Claude &amp; rules</a>.</p>
      {fresh ? (
        <Banner kind="info" icon="key-round" actions={<button type="button" class="iconbtn" aria-label="Hide the token" onClick={() => setFresh(null)}>✕</button>}>
          <div class="stack-sm">
            <strong>New {fresh.name} token. It's shown once: paste it into Claude's settings now.</strong>
            <div class="linkbox"><span class="grow">{fresh.token}</span><Btn kind="secondary" size="sm" icon="copy" onClick={() => copyText(fresh.token, 'Token copied')}>Copy</Btn></div>
            <span class="small">The old token stopped working just now.</span>
          </div>
        </Banner>
      ) : null}
      {tokens.error && !tokens.data ? <LoadError error={tokens.error} /> : !tokens.data ? <Skeleton /> : !tokens.data.tokens.length ? <Empty title="No tokens" /> : (
        <div class="rows">
          {tokens.data.tokens.map((t) => (
            <div class="prow" key={t.id}>
              <div class="grow">
                <div class="row-name">{t.name} <span class="meta tnum">{t.hint}</span>{t.revoked_at ? <span class="status st-bad-soft"><Glyph name="error" />revoked</span> : null}</div>
                <div class="meta">{t.scopes.filter((s) => s.active).map((s) => s.scope + (s.expires_at ? ` (until ${dayTime(s.expires_at)})` : '')).join(' · ')}</div>
                <div class="meta">Last used {t.last_used_at ? dayTime(t.last_used_at) : 'never'}</div>
              </div>
              {!t.revoked_at ? (
                <div class="row-wrap">
                  <Btn kind="secondary" size="sm" onClick={() => rotate(t.id, t.name)}>Rotate</Btn>
                  <Btn kind="danger" size="sm" onClick={() => revoke(t.id, t.name)}>Revoke</Btn>
                </div>
              ) : null}
            </div>
          ))}
        </div>
      )}
      <ImportUntil />
      <p class="meta">Rotating or revoking asks for your password or code, and is logged.</p>
    </div>
  );
}

/** Claude's one-off import permission (import:write): default Mon 23 Nov 12:00 UTC, movable up to 14 days ahead. */
function ImportUntil() {
  const s = usePoll(() => api.settings(), [], 0);
  const [v, setV] = useState('');
  const at = s.data?.settings.import_scope_expires_at;
  if (typeof at !== 'string') return null;
  const save = async () => {
    try { await api.patchSettings({ import_scope_expires_at: new Date(v).toISOString() }); toast("Moved. Claude's token follows at once."); setV(''); void s.reload(); }
    catch (e) { toast((e instanceof ApiError && Object.values(e.fields)[0]) || errMsg(e)); }
  };
  return (
    <div class="row-wrap small">
      <span>Claude's one-off import permission ends {dayTime(at)}.</span>
      <label class="vh" for="imp-until">New end</label>
      <input id="imp-until" class="input" type="datetime-local" value={v} onInput={(e) => setV((e.target as HTMLInputElement).value)} />
      {v ? <Btn kind="secondary" size="sm" onClick={save}>Change</Btn> : null}
    </div>
  );
}
