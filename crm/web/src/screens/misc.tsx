// Smaller screens: Numbers v1, Team today, Claude & rules (read-only v0), House rules.
import type { ComponentChildren } from 'preact';
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { Btn, Glyph, Icon, LoadError, Skeleton, toast } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { can } from '../lib/state';
import { dayTime, time } from '../lib/time';
import { HouseRulesList } from './auth';
import { errMsg } from './common';

/** A labelled bar list (no chart library; widths set through the DOM so the CSP needs no inline styles). */
function Bars({ title, sub, rows, empty, children }: { title: string; sub: string; rows: Array<[string, number]>; empty: string; children?: ComponentChildren }) {
  const max = Math.max(1, ...rows.map((r) => r[1]));
  return (
    <section class="card pad stack-sm">
      <h2 class="eyebrow">{title}</h2>
      <p class="meta">{sub}</p>
      {rows.length ? (
        <ul class="bars">
          {rows.map(([l, n]) => (
            <li class="bar" key={l}><span class="ellipsis">{l}</span>
              <span class="track" aria-hidden="true"><i ref={(el) => { if (el) el.style.width = `${(n / max) * 100}%`; }} /></span>
              <span class="v tnum">{n}</span></li>
          ))}
        </ul>
      ) : <p class="empty-line">{empty}</p>}
      {children}
    </section>
  );
}

/** Numbers v1 (CONTRACT §9.23), both roles: the prototype's Numbers tab, plus My day. */
export function Numbers() {
  const poll = usePoll(() => api.numbers(), [], 60000);
  const my = usePoll(() => api.myDay(), [], 30000);
  const d = poll.data;
  return (
    <div class="stack-lg">
      <h1 class="page-title">Numbers</h1>
      {poll.error && !d ? <LoadError error={poll.error} retry={poll.reload} /> : !d ? <Skeleton kind="numbers" label="Loading Numbers" /> : (
        <>
          <ul class="tiles tiles-4">
            {([[d.signups, 'Sign-ups'], [d.people, 'People incl. family'], [`${d.details_pct}%`, 'Details complete'], [d.calls_7d, 'Calls, last 7 days']] as Array<[number | string, string]>).map(([n, l]) => (
              <li class="tile" key={l}><div class="n">{n}</div><div class="l">{l}</div></li>
            ))}
          </ul>
          <div class="num-cols">
            <Bars title="Sign-ups by day" sub="From the day each person signed up (last 14 days)." rows={d.by_day.map((x) => [x.label, x.n])} empty="No sign-ups yet." />
            <Bars title="Where everyone is" sub="Sign-ups in each stage." rows={d.stages.map((x) => [x.label, x.n])} empty="No one yet." />
            <Bars title="Where they came from" sub="The form or way they signed up." rows={d.sources.map((x) => [x.label, x.n])} empty="No one yet." />
            <Bars title="Calls" sub="Who rang in the last 7 days." rows={d.callers.map((x) => [x.name, x.n])} empty="No calls logged yet.">
              {d.outcomes.length ? (
                <>
                  <p class="meta">How every call has ended (all time)</p>
                  <div class="chips" aria-label="How every call has ended (all time)">{d.outcomes.map((o) => <span class="chip" key={o.key}>{o.label}: {o.n}</span>)}</div>
                </>
              ) : null}
            </Bars>
          </div>
          <p class="meta">Counted from what happens in the tool. The Practice Patient isn't counted.</p>
        </>
      )}
      {my.data ? (
        <div class="num-cols"><section class="card pad myday">
          <h2 class="eyebrow">My day</h2>
          <dl>
            <dt>Dialled from the tool</dt><dd>{my.data.dialled}</dd>
            <dt>Reached</dt><dd>{my.data.reached}</dd>
            <dt>Details taken (people)</dt><dd>{my.data.details_people}</dd>
            <dt>Call-backs kept</dt><dd>{my.data.callbacks.kept} of {my.data.callbacks.due}</dd>
            <dt>WhatsApps</dt><dd>{my.data.whatsapps}</dd>
            <dt>Emails</dt><dd>{my.data.emails}</dd>
            <dt>Notes</dt><dd>{my.data.notes}</dd>
            <dt>Outcome with no dial from the tool</dt><dd>{my.data.outcome_no_dial}</dd>
            <dt>Skips</dt><dd>{my.data.skips}</dd>
          </dl>
          <p class="meta">The same numbers Hamza sees about you in Team.</p>
        </section></div>
      ) : my.error ? null : <Skeleton kind="card" label="Loading My day" />}
    </div>
  );
}

export function TeamScreen() {
  const [day, setDay] = useState<'today' | 'yesterday'>('today');
  const poll = usePoll(() => api.team(day), [day], 60000);
  return (
    <div class="stack-lg">
      <div class="between"><h1 class="page-title">Team</h1>
        <div class="filters" role="group" aria-label="Day">
          <button type="button" aria-pressed={day === 'today'} onClick={() => setDay('today')}>Today</button>
          <button type="button" aria-pressed={day === 'yesterday'} onClick={() => setDay('yesterday')}>Yesterday</button>
        </div>
      </div>
      {poll.error && !poll.data ? <LoadError error={poll.error} retry={poll.reload} /> : !poll.data ? <Skeleton label="Loading Team" /> : (
        <>
          {poll.data.people.map((p) => (
            <article class="card pad stack-sm" key={p.user.id}>
              <h2 class="row-name">{p.user.name} <span class="meta">· first action {p.first_action_at ? time(p.first_action_at) : '–'} · last {p.last_action_at ? time(p.last_action_at) : '–'}{p.rota ? ` · rota ${p.rota}` : ''}</span></h2>
              <p class="small tnum">Dialled {p.dialled} · reached {p.reached}{p.reach_pct !== null ? ` (${p.reach_pct}%)` : ''} · details taken for {p.details_people} people · family added {p.family_added}</p>
              <p class="small tnum">WhatsApps {p.whatsapps} · emails {p.emails} · notes {p.notes} · replies handled {p.replies_handled}</p>
              <p class="small tnum">Call-backs kept {p.callbacks.kept} of {p.callbacks.due}{p.callbacks.missed.length ? ` · missed ${p.callbacks.missed.map((m) => `${m.initials} ${time(m.at)}`).join(', ')}` : ''}</p>
              <p class="small tnum">Overdue they own {p.overdue} · dialled, no outcome {p.dialled_no_outcome} · outcome with no dial from the tool {p.outcome_no_dial}</p>
              <p class="small tnum">Skips {p.skips.total} · DOB/address views {p.sensitive_views}</p>
            </article>
          ))}
          <p class="small"><Glyph name="claude" tone="info" /> Claude · {poll.data.claude.runs} runs, {poll.data.claude.ok} OK · {poll.data.claude.added} added · {poll.data.claude.into_dentally} into Dentally · {poll.data.claude.texts} texts · {poll.data.claude.emails} emails</p>
        </>
      )}
    </div>
  );
}

export function ClaudeRules() {
  const status = usePoll(() => api.claudeStatus(), [], 30000);
  const rules = usePoll(() => api.rules(), [], 0);
  const [busy, setBusy] = useState(false);
  const s = status.data;
  const togglePause = async () => {
    if (!s) return;
    setBusy(true);
    try { const r = await api.claudePause(!s.paused); toast(r.paused ? 'Claude messages paused. Records still sync; nothing is sent.' : 'Claude messages back on'); await status.reload(); }
    catch (e) { toast(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <div class="stack-lg wrap-narrow">
      <h1 class="page-title">Claude &amp; rules</h1>
      {status.error && !s ? <LoadError error={status.error} retry={status.reload} /> : !s ? <Skeleton kind="card" label="Loading Claude" /> : (
        <section class="card pad stack-sm">
          <p class={`heartbeat${s.heartbeat !== 'ok' ? ' late' : ''}`}><Glyph name="claude" tone={s.heartbeat === 'ok' ? 'info' : 'bad'} />
            {s.heartbeat === 'never' ? "Claude hasn't checked in yet." : s.heartbeat === 'late' ? `Claude hasn't checked in since ${s.last_run ? time(s.last_run.started_at) : '–'}.` : 'Running normally'}</p>
          {s.last_run ? <p class="small">Last run {dayTime(s.last_run.started_at)}{s.next_expected_at ? ` · next about ${time(s.next_expected_at)}` : ''}</p> : null}
          {s.paused ? <p class="status st-warn-soft"><Glyph name="late" />All Claude messages are paused</p> : null}
          {can('claude.pause') ? <Btn kind="secondary" busy={busy} onClick={togglePause}>{s.paused ? 'Turn Claude messages back on' : 'Pause all Claude messages'}</Btn> : null}
          {can('claude.pause') ? <p class="meta">Owner only · asks for your password or code · logged · records still sync; nothing is sent.</p> : null}
        </section>
      )}
      <section class="stack">
        <h2 class="eyebrow">Rules</h2>
        {rules.error && !rules.data ? <LoadError error={rules.error} /> : (
          <div class="rows">
            {(rules.data?.rules || []).map((r) => (
              <div class="prow" key={r.key}>
                <span class={`status ${r.locked ? 'st-chrome' : r.enabled ? 'st-ok-soft' : 'pill'}`}>{r.locked ? <Icon name="lock" size={16} /> : <Glyph name={r.enabled ? 'got' : 'missing'} />}{r.locked ? 'locked' : r.enabled ? 'on' : 'off'}</span>
                <div class="grow small">{r.name}</div>
                <span class="meta">{r.runs}</span>
              </div>
            ))}
          </div>
        )}
        <p class="meta">Switches and numbers come in week 2. Locked rules can never be switched off.</p>
      </section>
    </div>
  );
}

export function HouseRulesPage() {
  return (
    <div class="stack wrap-narrow">
      <h1 class="page-title">House rules</h1>
      <div class="card pad"><HouseRulesList /></div>
      <p class="meta">The full script and the approved answers are in <a href={href('/messages/script')}>What to say</a>.</p>
    </div>
  );
}
