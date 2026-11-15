// Smaller screens: My numbers / Numbers v0, Team today, Claude & rules (read-only v0), House rules.
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { Btn, Empty, Glyph, LoadError, toast } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { can, isOwner } from '../lib/state';
import { dayTime, time } from '../lib/time';
import { HouseRulesList } from './auth';
import { errMsg } from './common';

export function Numbers() {
  const owner = isOwner();
  const poll = usePoll(() => api.myDay(), [], 30000);
  return (
    <div class="stack-lg wrap-narrow">
      <h1 class="page-title">{owner ? 'Numbers' : 'My numbers'}</h1>
      {poll.error && !poll.data ? <LoadError error={poll.error} retry={poll.reload} /> : !poll.data ? <p class="meta">Loading…</p> : (
        <section class="card pad myday">
          <h2 class="eyebrow">{owner ? 'Your day' : 'My day'}</h2>
          <dl>
            <dt>Dialled from the tool</dt><dd>{poll.data.dialled}</dd>
            <dt>Reached</dt><dd>{poll.data.reached}</dd>
            <dt>Details taken (people)</dt><dd>{poll.data.details_people}</dd>
            <dt>Call-backs kept</dt><dd>{poll.data.callbacks.kept} of {poll.data.callbacks.due}</dd>
            <dt>WhatsApps</dt><dd>{poll.data.whatsapps}</dd>
            <dt>Emails</dt><dd>{poll.data.emails}</dd>
            <dt>Notes</dt><dd>{poll.data.notes}</dd>
            <dt>Outcome with no dial from the tool</dt><dd>{poll.data.outcome_no_dial}</dd>
            <dt>Skips</dt><dd>{poll.data.skips}</dd>
          </dl>
          <p class="meta">The same numbers Hamza sees about you in Team.</p>
        </section>
      )}
      {owner ? <Empty title="More numbers in week 2" text="Ads, the funnel, best time to ring and data quality arrive in week 2. Overview has today's four tiles." action={<a class="btn btn-secondary" href={href('/overview')}>Open Overview</a>} /> : null}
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
      {poll.error && !poll.data ? <LoadError error={poll.error} retry={poll.reload} /> : !poll.data ? <p class="meta">Loading…</p> : (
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
      {status.error && !s ? <LoadError error={status.error} retry={status.reload} /> : !s ? <p class="meta">Loading…</p> : (
        <section class="card pad stack-sm">
          <p class={`heartbeat${s.heartbeat !== 'ok' ? ' late' : ''}`}><Glyph name="claude" tone={s.heartbeat === 'ok' ? 'info' : 'bad'} />
            {s.heartbeat === 'never' ? "Claude hasn't checked in yet." : s.heartbeat === 'late' ? `Claude hasn't checked in since ${s.last_run ? time(s.last_run.started_at) : '–'}.` : 'Running normally'}</p>
          {s.last_run ? <p class="small">Last run {dayTime(s.last_run.started_at)}{s.next_expected_at ? ` · next about ${time(s.next_expected_at)}` : ''}</p> : null}
          {s.paused ? <p class="status st-warn-soft">All Claude messages are paused</p> : null}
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
                <span class={`status ${r.locked ? 'st-chrome' : r.enabled ? 'st-ok-soft' : ''}`}>{r.locked ? 'locked' : r.enabled ? 'on' : 'off'}</span>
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
