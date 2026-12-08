// Overview v0 (DESIGN.md §4.2, CONTRACT §8.3): four fixed tiles (tile 2 waits for ad data), Needs you
// (the only gold fill is the top item's primary action), Team now, the Queue panel, Claude's heartbeat.
// Initials only. Every number is a door to the records behind it.
import { api } from '../api/endpoints';
import type { KpiTile, Overview as OverviewData } from '../api/types';
import { CallingPill, Empty, Glyph, Icon, LoadError, Btn, Skeleton } from '../ui/kit';
import { usePoll, useDesktop } from '../lib/hooks';
import { href } from '../lib/router';
import { duration, time } from '../lib/time';
import { FlagList } from './common';

function tileHref(t: KpiTile): string | null {
  if (!t.link) return null;
  const q = new URLSearchParams();
  if (t.link.list) q.set('list', t.link.list);
  if (t.link.q) for (const [k, v] of new URLSearchParams(t.link.q)) q.set(k, v);
  if (t.link.header) q.set('header', t.link.header);
  return href(`/people?${q.toString()}`);
}
function value(t: KpiTile): string {
  if (t.value === null || t.value === undefined) return '–';
  if (t.unit === 'pence' && typeof t.value === 'number') return `£${(t.value / 100).toFixed(2)}`;
  if (t.unit === '%') return `${t.value}%`;
  if (t.unit === 'minutes' && typeof t.value === 'number') return duration(t.value);
  return String(t.value);
}
function Tile({ t }: { t: KpiTile }) {
  const to = tileHref(t);
  const inner = (
    <>
      <div class={`n${t.value == null ? ' none' : ''}`}>{value(t)}</div>
      <div class="l">{t.label}</div>
      {t.sub ? <div class="sub">{t.sub}</div> : null}
      {t.compare ? (
        <div class={`cmp ${t.compare.better ? 'better' : 'worse'}`}>
          {t.compare.delta ? <Glyph name={t.compare.better ? 'late' : 'down'} tone={t.compare.better ? 'ok' : 'warn'} /> : null}
          <span>{t.compare.text}</span>
        </div>
      ) : null}
    </>
  );
  return to ? <a class="tile kpi" href={to}>{inner}</a> : <div class="tile kpi">{inner}</div>;
}

export function Overview() {
  const poll = usePoll((bg) => api.overview(bg), [], 30000);
  const desktop = useDesktop();
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="overview" label="Loading Overview" />;
  const d: OverviewData = poll.data;
  const late = d.claude.heartbeat !== 'ok';
  return (
    <div class="stack-lg">
      <header class="stack-sm">
        <h1 class="display">{d.date_label}</h1>
        <div class="row-wrap meta">
          <span>Updated {time(d.updated_at)}</span>
          <button type="button" class="iconbtn" aria-label="Refresh" onClick={poll.reload}><Icon name="refresh-cw" size={16} /></button>
          <CallingPill calling={d.calling} />
        </div>
        <p class={`heartbeat${late ? ' late' : ''}`} role={late ? 'alert' : undefined}><Glyph name="claude" tone={late ? 'bad' : 'info'} />{d.claude.text}</p>
      </header>
      <div class="tiles four" role="list">
        {d.tiles.slice(0, 4).map((t) => <div role="listitem" key={t.key}><Tile t={t} /></div>)}
      </div>
      <div class="ov-grid">
        <section aria-labelledby="ny-h">
          <div class="section-head"><h2 id="ny-h" class="eyebrow">Needs you</h2><span class="tnum badge">{d.needs_you_total ?? d.needs_you.length}</span></div>
          {d.needs_you.length
            ? <FlagList flags={d.needs_you} gold onChanged={poll.reload} initialsOnly />
            : <div class="card"><Empty title="Nothing needs you right now." text={d.queue.text || undefined} /></div>}
          {(d.needs_you_total ?? 0) > d.needs_you.length ? <a class="btn btn-quiet btn-sm" href={href('/numbers?needs=1')}>{(d.needs_you_total ?? 0) - d.needs_you.length} more on Numbers</a> : null}
        </section>
        <div class="stack-lg">
          <section aria-labelledby="tn-h">
            <div class="section-head"><h2 id="tn-h" class="eyebrow">Team now</h2><a class="small" href={href('/team')}>Team</a></div>
            {desktop ? (
              <table class="dt">
                <thead><tr><th>Name</th><th>Status</th><th>Dial</th><th>Rch</th><th>Det</th><th>CB</th><th>Ovd</th></tr></thead>
                <tbody>
                  {d.team_now.map((p) => (
                    <tr key={p.user.id}>
                      <td>{p.user.name}</td>
                      <td>{p.status === 'on_call' ? <span class="status st-chrome"><Glyph name="live" />on a call</span> : p.status === 'active' ? 'active' : <span class="muted">{p.since ? `last action ${time(p.since)}` : 'not today'}</span>}</td>
                      <td class="tnum">{p.dialled}</td><td class="tnum">{p.reached}</td><td class="tnum">{p.details}</td>
                      <td class="tnum">{p.callbacks.due ? `${p.callbacks.kept}/${p.callbacks.due}` : '–'}</td>
                      <td class="tnum">{p.overdue}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            ) : (
              <div class="rows">
                {d.team_now.map((p) => (
                  <div class="prow" key={p.user.id}>
                    <div class="grow">
                      <div class="row-name">{p.user.name} {p.status === 'on_call' ? <span class="status st-chrome"><Glyph name="live" />on a call</span> : null}</div>
                      <div class="meta tnum">dialled {p.dialled} · reached {p.reached} · details {p.details}</div>
                      <div class="meta tnum">call-backs {p.callbacks.kept} of {p.callbacks.due} kept · overdue {p.overdue}</div>
                    </div>
                  </div>
                ))}
              </div>
            )}
          </section>
          <section class="card pad stack-sm" aria-labelledby="q-h">
            <h2 id="q-h" class="eyebrow">Queue</h2>
            <p class="section-title tnum"><span class="q-n">{d.queue.to_ring}</span> to ring{d.queue.estimate_minutes !== null ? ` · ≈ ${duration(d.queue.estimate_minutes)}` : ''}</p>
            {/* V1.2 C8: no shifts set: no "time left / over" maths, a way to set them instead. */}
            {d.queue.shifts_set === false ? <a class="btn btn-secondary btn-sm" href={href('/settings/shifts')}>Set your shifts</a>
              : <>{d.queue.shift_left_minutes !== null ? <p class="small tnum">Shift time left: {duration(d.queue.shift_left_minutes)}</p> : null}
                {d.queue.text ? <p class="small">{d.queue.text}</p> : null}</>}
            <a class="btn btn-secondary btn-sm" href={href('/people?list=ring-today')}>See who</a>
          </section>
          {d.by_source?.length ? (
            <section class="card pad">
              <h2 class="eyebrow">Today by source</h2>
              <ul class="stack-sm">{d.by_source.map((s) => <li key={s.label} class="between"><span>{s.label}</span><span class="tnum">{s.count}</span></li>)}</ul>
            </section>
          ) : null}
        </div>
      </div>
      <div class="row-wrap"><a class="btn btn-quiet" href={href('/numbers')}><Icon name="chart-bar" />Numbers</a><Btn kind="quiet" icon="refresh-cw" onClick={poll.reload}>Refresh</Btn></div>
    </div>
  );
}
