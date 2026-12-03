// Settings › Meta connection (owner; DESIGN §4.14, META_INTEGRATION §6.3, CONTRACT §17). Keys are write-only:
// a password field and Save, never shown again, no "show" button. Every change asks for the password or code
// (the client's re-auth hook). Reception never sees this tab, and the server refuses them anyway (meta.manage).
import { useState } from 'preact/hooks';
import { ApiError, http } from '../api/client';
import type * as T from '../api/types';
import type { MetaArea, MetaForm, MetaSecret, MetaStatus } from '../api/types';
import { Banner, Btn, Field, Glyph, LoadError, Skeleton, copyText, toast } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { dayTime } from '../lib/time';
import { errMsg } from './common';

const bg = { background: true } as const;
const e = encodeURIComponent;
// §17 endpoints (only this screen uses them). Secrets are write-only: nothing reads one back.
const api = {
  metaStatus: (background = false) => http.get<T.MetaStatus>('/api/meta/status', background ? bg : undefined),
  metaSecret: (key: string, value: string) => http.put<{ key: string; hint: string | null; check: T.MetaSecret['check'] }>(`/api/meta/secrets/${e(key)}`, { value }),
  metaSecretDel: (key: string) => http.del<void>(`/api/meta/secrets/${e(key)}`),
  metaVerifyToken: () => http.post<{ verify_token: string; webhook_url: string }>('/api/meta/verify-token'),
  metaDiscover: () => http.post<T.MetaDiscover>('/api/meta/discover'),
  metaAssets: (b: { app_id: string; page_id: string; forms: Array<{ id: string; mode: string }>; version: number }) => http.put<{ status: T.MetaStatus }>('/api/meta/assets', b),
  metaSubscribe: () => http.post<{ subscribed_fields: string[] }>('/api/meta/subscribe'),
  metaCheck: () => http.post<{ status: T.MetaStatus }>('/api/meta/check'),
  metaSettings: (b: Record<string, unknown>) => http.patch<{ settings: Record<string, unknown>; version: number }>('/api/meta/settings', b),
  capiTest: (test_event_code: string, lead_id: string) => http.post<{ received: number; at: string }>('/api/meta/capi/test', { test_event_code, lead_id }),
};

const GLYPH = { ok: 'got', warn: 'late', down: 'error', off: 'missing' } as const;
const TONE = { ok: 'ok', warn: 'warn', down: 'bad', off: 'info' } as const;
const WORD = { ok: 'Working', warn: 'Needs a look', down: 'Not working', off: 'Off' };

export function MetaConnection() {
  const poll = usePoll((b) => api.metaStatus(b), [], 30000);
  const s = poll.data;
  if (poll.error && !s) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!s) return <Skeleton kind="card" />;
  const run = async (fn: () => Promise<unknown>, ok: string) => {
    try { await fn(); toast(ok); } catch (e) { toast((e instanceof ApiError && Object.values(e.fields)[0]) || errMsg(e)); }
    await poll.reload();
  };
  const set = (k: string, v: unknown, ok: string) => run(() => api.metaSettings({ [k]: v, version: s.version }), ok);
  return (
    <div class="stack-lg wrap-narrow meta-conn">
      <div class="between"><p class="small">Meta connection · Graph API {s.graph_version}</p>
        <Btn kind="secondary" size="sm" icon="refresh-cw" onClick={() => run(() => api.metaCheck(), 'Checked with Meta')}>Check now</Btn></div>
      <ul class="rows" aria-label="Lights">{s.areas.map((a) => <Light key={a.key} a={a} />)}</ul>
      <Keys s={s} run={run} />
      <PageForms s={s} run={run} />
      <section class="card pad stack">
        <h2 class="section-title">Instant sign-ups</h2>
        <Toggle id="m-live" label="Facebook and Instagram form sign-ups straight into Lead Desk" on={s.settings.meta_leads_live === true} onSet={(v) => set('meta_leads_live', v, v ? 'Instant sign-ups on' : 'Instant sign-ups off')} />
        <p class="small">Welcome text and email: sent by the sign-up sheet (not by Lead Desk).{s.leads.held ? ` ${s.leads.held} sign-up${s.leads.held === 1 ? '' : 's'} waiting for this switch.` : ''}</p>
        {s.leads.last_test ? <p class="small">Last test sign-up {dayTime(s.leads.last_test.at)} · fields found: {s.leads.last_test.fields.join(', ') || 'none'}</p> : null}
        <Toggle id="m-alerts" label="The sheet still texts a team member “call now” (hold new people 20 minutes)" on={s.settings.meta_sheet_alerts === true} onSet={(v) => set('meta_sheet_alerts', v, 'Saved')} />
        <Field id="m-poll" label="Safety check every">
          <select id="m-poll" class="select" value={String(s.settings.meta_poll_minutes ?? 5)} onChange={(e) => set('meta_poll_minutes', Number((e.target as HTMLSelectElement).value), 'Saved')}>
            {[5, 10, 15].map((m) => <option key={m} value={m}>{m} minutes</option>)}
          </select>
        </Field>
      </section>
      <Capi s={s} run={run} set={set} />
      <Banner kind="info" icon="message-circle">WhatsApp, Messenger and Instagram chats come later. Nothing is ever sent from here to a patient.</Banner>
    </div>
  );
}

function Light({ a }: { a: MetaArea }) {
  const plain = a.light === 'off' && ['Off', 'Not set up', 'Coming later'].includes(a.detail);
  return (
    <li class="prow">
      <div class="grow">
        <div class="row-name">{a.label} <span class={`status st-plain st-${TONE[a.light]}`}><Glyph name={GLYPH[a.light]} tone={TONE[a.light]} />{plain ? a.detail : WORD[a.light]}</span></div>
        {plain ? null : <div class="meta">{a.detail}</div>}
        {a.fix ? <div class="small">{a.fix}</div> : null}
      </div>
    </li>
  );
}

function Toggle({ id, label, on, onSet }: { id: string; label: string; on: boolean; onSet: (v: boolean) => void }) {
  return (
    <fieldset class="field"><legend class="label">{label}</legend>
      <div class="seg">
        <label><input type="radio" name={id} checked={!on} onChange={() => onSet(false)} /><span>Off</span></label>
        <label><input type="radio" name={id} checked={on} onChange={() => onSet(true)} /><span>On</span></label>
      </div>
    </fieldset>
  );
}

type Run = (fn: () => Promise<unknown>, ok: string) => Promise<void>;

function Keys({ s, run }: { s: MetaStatus; run: Run }) {
  const [vt, setVt] = useState<string | null>(null);
  const page = s.secrets.find((x) => x.key === 'page_token');
  const verify = s.secrets.find((x) => x.key === 'verify_token');
  return (
    <section class="card pad stack">
      <h2 class="section-title">Keys</h2>
      <p class="small">Paste each key here only. Never send it by email, WhatsApp or chat, not even to Claude. Once saved it is never shown again.</p>
      {s.secrets.filter((x) => x.pasted).map((x) => <SecretRow key={x.key} x={x} run={run} />)}
      <p class="small">Page token: {page?.set ? `made from the system user token${page.check.detail ? ` · ${page.check.detail}` : ''}` : 'made when you connect the Page'}.</p>
      <div class="stack-sm">
        <p class="small">Webhook: {s.app.webhook_url} · verify token {verify?.set ? `set ${dayTime(verify.set_at || '')}` : 'not made yet'}{s.app.webhook_verified_at ? ` · Meta verified it ${dayTime(s.app.webhook_verified_at)}` : ''}</p>
        {vt ? (
          <div class="linkbox"><span class="grow">{vt}</span><Btn kind="secondary" size="sm" icon="copy" onClick={() => copyText(vt, 'Verify token copied')}>Copy</Btn></div>
        ) : null}
        <Btn kind="secondary" size="sm" onClick={() => run(async () => setVt((await api.metaVerifyToken()).verify_token), 'Shown once: paste it into Meta now')}>Make a new verify token</Btn>
      </div>
    </section>
  );
}

function SecretRow({ x, run }: { x: MetaSecret; run: Run }) {
  const [v, setV] = useState('');
  const id = `sec-${x.key}`;
  const status = x.set
    ? `Saved · ends ${x.hint || '…'}${x.set_at ? ` · set ${dayTime(x.set_at)}${x.set_by ? ` by ${x.set_by}` : ''}` : ''}${x.check.detail ? ` · ${x.check.detail}` : ''}`
    : 'Not set';
  return (
    <div class="stack-sm">
      <Field id={id} label={x.label} hint={status}>
        <input id={id} class="input" type="password" autocomplete="off" spellcheck={false} value={v} placeholder={x.set ? 'Paste a new one to replace it' : 'Paste it here'}
          onInput={(e) => setV((e.target as HTMLInputElement).value)} />
      </Field>
      <div class="row-wrap">
        <Btn kind="secondary" size="sm" disabled={!v.trim()} onClick={() => run(async () => { await api.metaSecret(x.key, v.trim()); setV(''); }, `${x.label} saved`)}>Save</Btn>
        {x.set ? <Btn kind="quiet" size="sm" onClick={() => run(() => api.metaSecretDel(x.key), `${x.label} removed`)}>Remove</Btn> : null}
        {x.set ? <span class={`status st-plain st-${x.check.status === 'ok' ? 'ok' : x.check.status === 'invalid' ? 'bad' : 'warn'}`}>{x.check.status === 'ok' ? '✓ checked' : x.check.status === 'invalid' ? '✕ refused' : <><Glyph name="late" />not checked yet</>}</span> : null}
      </div>
    </div>
  );
}

function PageForms({ s, run }: { s: MetaStatus; run: Run }) {
  const [appId, setAppId] = useState(s.app.app_id || '');
  const [hidden, setHidden] = useState<string | null>(null);
  const [modes, setModes] = useState<Record<string, MetaForm['mode']>>({});
  const mode = (f: MetaForm) => modes[f.id] || f.mode;
  const find = () => run(async () => {
    const d = await api.metaDiscover();
    const n = d.hidden.pages + d.hidden.ad_accounts + d.hidden.instagram;
    setHidden(d.page ? (n ? `${n} other Meta item${n === 1 ? '' : 's'} hidden: Lead Desk keeps only the Kirkcaldy Page, its forms and the clinic's ad account.` : null)
      : 'The Kirkcaldy Page was not found. Assign it to the Lead Desk system user in Business Settings.');
  }, 'Found');
  return (
    <section class="card pad stack">
      <h2 class="section-title">Page and forms</h2>
      <Field id="m-app" label="App id" hint="App Dashboard › Settings › Basic. Not a secret.">
        <input id="m-app" class="input" inputMode="numeric" value={appId} onInput={(e) => setAppId((e.target as HTMLInputElement).value.trim())} />
      </Field>
      <p class="small">{s.app.page ? `${s.app.page.name}${s.app.ad_account ? ` · ad account ${s.app.ad_account.id}` : ''}${s.app.instagram ? ' · Instagram linked' : ''}` : 'No Page yet.'}</p>
      {hidden ? <p class="small">{hidden}</p> : null}
      {s.forms.length ? (
        <div class="rows">
          {s.forms.map((f) => (
            <div class="prow" key={f.id}>
              <div class="grow"><div class="row-name">{f.name}</div><div class="meta">{f.id}{f.new && mode(f) === 'ignored' ? ' · New form: Live, Test or Ignore?' : ''}{f.last_lead_at ? ` · last sign-up ${dayTime(f.last_lead_at)}` : ''}</div></div>
              <label class="vh" for={`fm-${f.id}`}>Mode for {f.name}</label>
              <select id={`fm-${f.id}`} class="select" value={mode(f)} onChange={(e) => setModes({ ...modes, [f.id]: (e.target as HTMLSelectElement).value as MetaForm['mode'] })}>
                <option value="live">Live</option><option value="test">Test</option><option value="ignored">Ignore</option>
              </select>
            </div>
          ))}
        </div>
      ) : null}
      <div class="row-wrap">
        <Btn kind="secondary" size="sm" onClick={find}>Find my Page and forms</Btn>
        {s.app.page ? <Btn kind="secondary" size="sm" disabled={!appId} onClick={() => run(() => api.metaAssets({ app_id: appId, page_id: s.app.page!.id, forms: s.forms.map((f) => ({ id: f.id, mode: mode(f) })), version: s.version }), 'Page and forms saved')}>Save</Btn> : null}
        {s.app.page ? <Btn kind="secondary" size="sm" onClick={() => run(() => api.metaSubscribe(), 'Page connected')}>Connect Page</Btn> : null}
      </div>
    </section>
  );
}

function Capi({ s, run, set }: { s: MetaStatus; run: Run; set: (k: string, v: unknown, ok: string) => Promise<void> }) {
  const c = s.capi;
  const [ds, setDs] = useState(c.dataset_id || '');
  const [code, setCode] = useState('');
  const [tl, setTl] = useState('');
  const [tErr, setTErr] = useState('');
  return (
    <section class="card pad stack">
      <h2 class="section-title">Lead quality to Meta</h2>
      <p class="small">Tells Meta what happened to each Facebook or Instagram form sign-up ({c.events.join(', ')}), so the ads find people who go on to complete their details. Only Meta's own lead id and the stage are sent: never a name, number, email, date of birth, address or note.</p>
      <Toggle id="m-capi" label="Share lead quality with Meta" on={c.enabled} onSet={(v) => set('meta_capi_enabled', v, v ? 'Sharing lead quality with Meta' : 'Stopped sharing lead quality')} />
      <p class="small">Last sent {c.last_sent_at ? dayTime(c.last_sent_at) : 'never'} · {c.waiting} waiting · last error {c.last_error ? `${dayTime(c.last_error.at)} (${c.last_error.code})` : 'none'}{c.backfill === 'running' ? ' · sending the history once' : ''}</p>
      <div class="row-wrap">
        <Field id="m-ds" label="Dataset id"><input id="m-ds" class="input" inputMode="numeric" value={ds} onInput={(e) => setDs((e.target as HTMLInputElement).value.trim())} /></Field>
        {ds !== (c.dataset_id || '') ? <Btn kind="secondary" size="sm" onClick={() => set('meta_capi_dataset_id', ds, 'Dataset saved')}>Save</Btn> : null}
      </div>
      <div class="row-wrap">
        <Field id="m-code" label="Test code (Events Manager › Test events)"><input id="m-code" class="input" value={code} onInput={(e) => setCode((e.target as HTMLInputElement).value.trim())} /></Field>
        <Field id="m-tl" label="Test lead id (optional: a lead from Meta's Lead Ads Testing Tool)"><input id="m-tl" class="input" inputMode="numeric" value={tl} onInput={(e) => setTl((e.target as HTMLInputElement).value.trim())} /></Field>
        <Btn kind="secondary" size="sm" disabled={!code || !c.token_set} onClick={async () => { setTErr(''); await run(async () => { try { const r = await api.capiTest(code, tl); if (!r.received) throw new Error('Meta did not take it'); } catch (e) { setTErr((e instanceof ApiError && Object.values(e.fields)[0]) || errMsg(e)); throw e; } }, 'Test event sent: check Events Manager'); }}>Send test event</Btn>
      </div>
      {tErr ? <Banner kind="warn">{tErr}</Banner> : null}
      {c.last_test ? <p class="meta">Last test {dayTime(c.last_test.at)} · {c.last_test.result}</p> : null}
    </section>
  );
}
