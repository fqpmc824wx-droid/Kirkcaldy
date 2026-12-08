// Numbers (approved redesign, design-mocks/08-numbers; CONTRACT §9.24 + v2 fields). Range tabs (Today · This week ·
// This month · Since launch) change only the cards marked with the range; the waiting-list cards are running totals.
// Targets are the owner's (Set targets, saved as settings: owner only, audited). Money shows only to money.view.
// "Example figures" shows only off the live server (a dev or test install's seeded data).
import type { ComponentChildren } from 'preact';
import { useEffect, useRef, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import type { Numbers as N, NumbersKpi, NumbersRange, NumbersTargets, TargetStatus } from '../api/types';
import { Drawer, Icon, LoadError, toast } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { can, isOwner, meStore } from '../lib/state';
import { FlagList, errMsg } from './common';

const RANGES: Array<[NumbersRange, string, string]> = [['today', 'Today', 'Today'], ['week', 'This week', 'This week'], ['month', 'This month', 'This month'], ['all', 'Since launch', 'Since launch']];
const ST: Record<TargetStatus, [string, string]> = { on: ['g', 'On target'], close: ['a', 'Close'], behind: ['r', 'Behind'], none: ['n', 'No target'] };
const fmt = (n: number) => n.toLocaleString('en-GB');
const money = (p: number | null | undefined) => (p === null || p === undefined ? '–' : `£${(p / 100).toFixed(p % 100 === 0 && p >= 1000 ? 0 : 2)}`);
const dLong = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', timeZone: 'Europe/London' });

function St({ s }: { s: TargetStatus }) { return <span class={`ds-st ${ST[s][0]}`}>{ST[s][1]}</span>; }
/** A meter: width set through the DOM (the page CSP allows no inline styles). */
function Meter({ v, max, s, tick }: { v: number; max: number; s: TargetStatus; tick?: number }) {
  const pct = max > 0 ? Math.max(0, Math.min(100, (v / max) * 100)) : 0;
  return (
    <div class={`ds-meter2 ${ST[s][0]}`} aria-hidden="true">
      <i ref={(el) => { if (el) el.style.width = `${pct}%`; }} />
      {tick !== undefined ? <span class="tick" ref={(el) => { if (el) el.style.left = `${Math.min(100, tick)}%`; }} /> : null}
    </div>
  );
}
/** A labelled bar list (Numbers v1 panels, kept under "More numbers"): widths through the DOM (CSP). */
function Bars({ title, sub, rows, empty }: { title: string; sub: string; rows: Array<[string, number]>; empty: string }) {
  const max = Math.max(1, ...rows.map((r) => r[1]));
  return (
    <section class="ds-card" aria-label={title}>
      <div class="ds-card-head"><h3>{title}</h3><span class="end">{sub}</span></div>
      {rows.length ? (
        <ul class="ds-bars">
          {rows.map(([l, n]) => <li key={l}><span>{l}</span><span class="tr" aria-hidden="true"><i ref={(el) => { if (el) el.style.width = `${(n / max) * 100}%`; }} /></span><span class="v">{n}</span></li>)}
        </ul>
      ) : <p class="ds-meta ds-pad">{empty}</p>}
    </section>
  );
}
const Scope = ({ children, range }: { children: ComponentChildren; range?: boolean }) => <span class={`ds-scope${range ? ' range' : ''}`}>{children}</span>;

function KpiCard({ k, t }: { k: NumbersKpi; t: NumbersTargets }) {
  const head = (label: string) => <div class="l"><span>{label}</span><St s={k.status} /></div>;
  if (k.key === 'patients') return (
    <div class="ds-card ds-tile">
      {head('Patients in Dentally')}
      <div class="v"><b>{fmt(k.value || 0)}</b><span class="d">+{k.today || 0} put in today</span></div>
      {k.target ? <Meter v={k.today || 0} max={k.target} s={k.status} /> : <div class="spacer" />}
      <div class="foot"><span>{k.target ? <>Target <b>{k.target} a day</b></> : 'No daily target'}</span>{k.target ? <span>{k.today || 0} of {k.target}</span> : null}</div>
    </div>
  );
  if (k.key === 'complete') return (
    <div class="ds-card ds-tile">
      {head('Complete in Dentally')}
      <div class="v"><b>{k.value ?? 0}%</b><span class="u">{fmt(k.complete || 0)} of {fmt(k.people || 0)} people on the waiting list</span></div>
      <Meter v={k.value || 0} max={100} s={k.status} tick={k.target ?? undefined} />
      <div class="foot"><span>{k.target ? <>Target <b>{k.target}%</b></> : 'No target'}</span>{k.target ? <span>{k.to_target ? `${k.to_target} more to reach it` : 'Reached'}</span> : null}</div>
    </div>
  );
  if (k.key === 'family') return (
    <div class="ds-card ds-tile">
      {head('Family members added (names given)')}
      <div class="v"><b>{fmt(k.value || 0)}</b><span class="u">people</span></div>
      <div class="spacer" />
      <div class="foot"><span>{k.per_family ? <><b>{k.per_family}</b> per family sign-up</> : 'No family sign-ups yet'}</span><span>+{k.today || 0} today</span></div>
    </div>
  );
  const gd = t.goal_date ? dLong.format(new Date(`${t.goal_date}T12:00:00Z`)) : null;
  return (
    <div class="ds-card ds-tile">
      {head(gd ? `Projected by ${gd}` : 'Projected')}
      {k.value !== null ? <div class="v"><b>{fmt(k.value)}</b><span class="u">patients</span></div> : <div class="v"><b class="none">–</b><span class="u">set a goal date</span></div>}
      {k.target && k.value !== null ? <Meter v={k.value} max={k.target} s={k.status} /> : <div class="spacer" />}
      <div class="foot"><span>{k.target ? <>Goal <b>{fmt(k.target)}</b></> : 'No goal yet'}</span><span>At this week's pace</span></div>
    </div>
  );
}

/** New patients a day: an SVG line with the target dashed (no chart library; colours from CSS classes). */
function LineChart({ days, target }: { days: Array<{ label: string; n: number }>; target: number | null }) {
  const W = 720, H = 150, L = 34, R = 34, T = 14, B = 26;
  const max = Math.max(4, target || 0, ...days.map((d) => d.n));
  const top = Math.ceil(max / 5) * 5;
  const x = (i: number) => L + (i * (W - L - R)) / Math.max(1, days.length - 1);
  const y = (v: number) => T + (H - T - B) * (1 - v / top);
  const pts = days.map((d, i) => `${x(i).toFixed(1)},${y(d.n).toFixed(1)}`).join(' ');
  const last = days.length - 1;
  return (
    <svg viewBox={`0 0 ${W} ${H}`} role="img" aria-label={`New patients a day, last 14 days: ${days.map((d) => `${d.label} ${d.n}`).join(', ')}`}>
      {[0, top / 2, top].map((v) => <g key={v}><line class="grid" x1={L} x2={W - R} y1={y(v)} y2={y(v)} /><text class="ax" x={L - 8} y={y(v) + 4} text-anchor="end">{v}</text></g>)}
      {target ? <><line class="target" x1={L} x2={W - R} y1={y(target)} y2={y(target)} /><text class="tl" x={W - R + 6} y={y(target) + 4}>{target}</text></> : null}
      {days.length ? <polygon class="area" points={`${x(0)},${y(0)} ${pts} ${x(last)},${y(0)}`} /> : null}
      <polyline class="line" points={pts} />
      {days.map((d, i) => <circle key={i} class={i === last ? 'pt now' : 'pt'} cx={x(i)} cy={y(d.n)} r={i === last ? 5 : 3} />)}
      {days.length ? <text class="vl" x={x(last)} y={y(days[last].n) - 10} text-anchor="middle">{days[last].n}</text> : null}
      {days.map((d, i) => (i % 2 === 0 || i === last) && !(i === last - 1) ? <text key={`l${i}`} class="ax" x={x(i)} y={H - 6} text-anchor="middle">{i === last ? 'Today' : d.label}</text> : null)}
    </svg>
  );
}

function CallsCard({ d, range }: { d: NonNullable<N['calls_range']>; range: string }) {
  const callers = d.by_caller.slice(0, 3).map((c) => `${c.name.split(' ')[0]} ${c.n}`).join(', ');
  const cell = (label: string, v: ComponentChildren, meter: ComponentChildren, s: ComponentChildren) => (
    <div><div class="l">{label}</div><div class="v">{v}</div>{meter}<div class="s">{s}</div></div>
  );
  return (
    <section class="ds-card" aria-label="Calls">
      <div class="ds-card-head"><Icon name="phone" class="i" /><h3>Calls</h3><Scope range>{range}</Scope><span class="end">{callers ? (can('team.view_all') ? `Whole desk · ${callers}` : `Whole desk · yours: ${d.by_caller[0]?.n ?? 0}`) : 'Whole desk'}</span></div>
      <div class="ds-caller">
        {cell('Calls made', <><b>{d.made}</b>{d.made_target ? <span>of {d.made_target}</span> : null}</>, d.made_target ? <Meter v={d.made} max={d.made_target} s={d.made_status} /> : null, <St s={d.made_status} />)}
        {cell('Answered', <><b>{d.answered_pct ?? 0}%</b><span>{d.answered} of {d.made}</span></>, <Meter v={d.answered} max={Math.max(1, d.made)} s="none" />, <><St s="none" />{d.no_answer} no answer</>)}
        {cell('Details got', <><b>{d.details}</b>{d.details_target ? <span>of {d.details_target}</span> : null}</>, d.details_target ? <Meter v={d.details} max={d.details_target} s={d.details_status} /> : null, <St s={d.details_status} />)}
        {cell('Family added', <><b>{d.family}</b><span>people</span></>, null, <St s="none" />)}
      </div>
    </section>
  );
}

const DROP_ACT: Record<string, [string, (list: string) => string, boolean?]> = {
  no_dob_7d: ['Open on Calls', () => '/calls/dob'],
  not_reached_3: ['Call after 5pm', (l) => `/people?list=${l}`],
  stop_or_not: ['See who', (l) => `/people?list=${l}`, true],
  wrong_no_email: ['Find another way', (l) => `/people?list=${l}`],
};

export function Numbers() {
  const [range, setRange] = useState<NumbersRange>('today');
  const [targets, setTargets] = useState(false);
  const poll = usePoll(() => api.numbers(range), [range], 60000);
  // The owner's "Needs you" (flags: missed call-backs, replies, new devices, Ask Hamza…) lives here since the
  // Overview moved into Numbers (redesign): the badge in the menu links to it.
  const ownerFlags = can('flags.resolve_any');
  const flags = usePoll(() => (ownerFlags ? api.flags() : Promise.resolve({ flags: [] })), [ownerFlags], 30000);
  // The red "Needs you" count opens /numbers?needs=1: jump to the list once it has loaded (7 Dec).
  const nCount = flags.data?.flags.length ?? 0;
  const jumped = useRef(false); useEffect(() => { if (nCount && !jumped.current && location.hash.includes('needs')) { jumped.current = true; document.getElementById('needs-you')?.scrollIntoView({ block: 'start' }); } }, [nCount]);
  // My day (Numbers v1): the caller's own figures, on every screen size (the sidebar Today card is desktop only).
  const caller = can('outcomes.log');
  const my = usePoll(() => (caller ? api.myDay() : Promise.resolve(null)), [caller], 60000);
  const d = poll.data;
  const me = meStore.get();
  const hour = +new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hour12: false, timeZone: 'Europe/London' }).format(new Date());
  const hello = `Good ${hour < 12 ? 'morning' : hour < 18 ? 'afternoon' : 'evening'}, ${me?.user.name.split(' ')[0] || ''}`;
  const rl = RANGES.find((r) => r[0] === range)![2];
  const t: NumbersTargets = d?.targets || { patients_day: null, complete_pct: null, calls_day: null, details_day: null, goal_total: null, goal_date: null };
  const ads = d?.ads || [];
  const tot = ads.reduce((a, x) => ({ spend: a.spend + (x.spend_pence || 0), signups: a.signups + x.signups, people: a.people + x.people, complete: a.complete + x.complete }), { spend: 0, signups: 0, people: 0, complete: 0 });
  const best = Math.min(...ads.map((a) => a.per_complete_pence ?? Infinity));
  // V1.2 C7/D2: £ columns only for money.view (owner) and only once ad spend data exists; reception gets no Ads card.
  const cash = !!d?.money && !!d?.spend_known;
  const drops = d?.dropouts || [];
  const dropMax = Math.max(1, ...drops.map((x) => x.n));
  return (
    <div class="ds-numbers">
      <header class="ds-page-head">
        <h1>{hello}</h1>
        {d?.date_label ? <span class="sub">{d.date_label}</span> : null}
        <div class="end">
          {d?.example ? <span class="ds-ex"><Icon name="info" class="i sm" />Example figures</span> : null}
          {isOwner() ? <a class="ds-btn ghost" href={href('/overview')}><Icon name="users" class="i" />Team now and queue</a> : null}
          {can('settings.manage') ? <button type="button" class="ds-btn secondary" onClick={() => setTargets(true)}><Icon name="pencil" class="i" />Set targets</button> : null}
        </div>
      </header>
      <h2 class="vh">Numbers</h2>
      <div class="ds-num-toolbar">
        <div class="ds-segmented" role="tablist" aria-label="Range">
          {RANGES.map(([k, l]) => <button key={k} type="button" role="tab" aria-selected={range === k} class={range === k ? 'on' : ''} onClick={() => setRange(k)}>{l}</button>)}
        </div>
        <span class="note"><Scope range>{rl}</Scope>marks the cards this range changes. The rest are running totals.</span>
      </div>
      {poll.error && !d ? <div class="ds-num-content"><LoadError error={poll.error} retry={poll.reload} /></div> : !d || !d.kpis ? <p class="ds-meta ds-num-content">Loading…</p> : (
        <div class="ds-num-content">
          <section aria-label="Waiting list">
            <div class="ds-sec"><span class="ds-eyebrow">Waiting list</span><Scope>All time</Scope><span class="ds-meta">The range doesn't change these</span>
              {typeof d.signups_today === 'number' ? <span class="ds-meta ds-ml-auto"><b class="tnum">{d.signups_today}</b> sign-up {d.signups_today === 1 ? 'form' : 'forms'} today</span> : null}</div>
            <div class="ds-tiles">{d.kpis.map((k) => <KpiCard key={k.key} k={k} t={t} />)}</div>
          </section>
          <div class="ds-row2">
            {d.calls_range ? <CallsCard d={d.calls_range} range={rl} /> : null}
            <section class="ds-card" aria-label="New patients a day">
              <div class="ds-card-head"><Icon name="chart-line" class="i" /><h3>New patients a day</h3><Scope>Last 14 days</Scope><span class="end">{t.patients_day ? 'Dashed line is target' : 'Set a target to see the line'}</span></div>
              <div class="ds-chart"><LineChart days={d.daily_new || []} target={t.patients_day} /></div>
            </section>
          </div>
          <div class="ds-row3">
            {d.money ? (
            <section class="ds-card ds-ads" aria-label="Ads">
              <div class="ds-card-head"><Icon name="inbox" class="i" /><h3>Ads</h3><Scope>All time</Scope><span class="end">{cash ? 'Lower £ is better' : 'Sign-up forms and people by where they came from'}</span></div>
              <div class="ds-table-scroll">
                <table class="ds-table">
                  <thead><tr><th>Ad</th>{cash ? <th class="r">Spend</th> : null}<th class="r">Sign-up forms</th>{cash ? <th class="r">£ / sign-up</th> : null}<th class="r">People on the list (incl. family)</th>{cash ? <th class="r">£ / complete patient</th> : null}</tr></thead>
                  <tbody>
                    {ads.map((a) => (
                      <tr key={a.key}>
                        <td><span class="adname"><span class={`src ${a.ad_id ? 'fb' : a.source === 'leaflet' ? 'lf' : 'web'}`} aria-hidden="true">{a.ad_id ? 'f' : a.name[0]}</span>{a.name}</span></td>
                        {cash ? <td class="r">{a.spend_pence === null ? <span class="dash">–</span> : money(a.spend_pence)}</td> : null}
                        <td class="r">{a.signups}</td>
                        {cash ? <td class="r">{a.per_signup_pence === null ? <span class="dash">–</span> : money(a.per_signup_pence)}</td> : null}
                        <td class="r">{a.people}</td>
                        {cash ? <td class={`r${a.per_complete_pence !== null && a.per_complete_pence === best ? ' best' : ''}`}>{a.per_complete_pence === null ? <span class="dash">–</span> : money(a.per_complete_pence)}</td> : null}
                      </tr>
                    ))}
                    {ads.length ? (
                      <tr class="total"><td>Total</td>{cash ? <td class="r">{money(tot.spend)}</td> : null}<td class="r">{tot.signups}</td>
                        {cash ? <td class="r">{tot.spend && tot.signups ? money(Math.floor(tot.spend / tot.signups)) : '–'}</td> : null}<td class="r">{tot.people}</td>
                        {cash ? <td class="r">{tot.spend && tot.complete ? money(Math.floor(tot.spend / tot.complete)) : '–'}</td> : null}</tr>
                    ) : <tr><td colSpan={6} class="ds-meta">No sign-ups yet.</td></tr>}
                  </tbody>
                </table>
              </div>
            </section>
            ) : null}
            <section class="ds-card" aria-label="Where people drop out">
              <div class="ds-card-head"><Icon name="circle-alert" class="i" /><h3>Where people drop out</h3><Scope>Now</Scope><span class="end">{drops.reduce((a, x) => a + x.n, 0)} people</span></div>
              <ul class="ds-drops">
                {drops.map((x) => {
                  const [label, to, quiet] = DROP_ACT[x.key] || ['See who', (l: string) => `/people?list=${l}`];
                  return (
                    <li key={x.key}>
                      <div class="t"><b>{x.label}</b><div class="bar"><i class={quiet ? 'r' : ''} ref={(el) => { if (el) el.style.width = `${(x.n / dropMax) * 100}%`; }} /></div></div>
                      <span class="n">{x.n}</span>
                      <a class={`act${quiet ? ' quiet' : ''}`} href={href(to(x.list))}>{label}<Icon name="chevron-right" class="i" /></a>
                    </li>
                  );
                })}
              </ul>
            </section>
          </div>
          {flags.data?.flags.length ? (
            <details class="ds-card ds-needs-you" id="needs-you" open={flags.data.flags.length <= 3 || location.hash.includes('needs')}>
              <summary class="ds-card-head"><Icon name="circle-alert" class="i" /><h3>Needs you</h3><span class="end">{flags.data.flags.length}<Icon name="chevron-down" class="i sm" /></span></summary>
              <div class="ds-card-body"><FlagList flags={flags.data.flags} gold={false} onChanged={flags.reload} initialsOnly /></div>
            </details>
          ) : null}
          {my.data ? (
            <section class="ds-card" aria-label="My day">
              <div class="ds-card-head"><Icon name="user" class="i" /><h3>My day</h3><Scope>Today</Scope><span class="end">The same numbers Hamza sees about you</span></div>
              <dl class="ds-myday">
                <dt>Calls made</dt><dd>{my.data.dialled + my.data.outcome_no_dial}</dd>
                <dt>Answered</dt><dd>{my.data.reached}</dd>
                <dt>Details taken (people)</dt><dd>{my.data.details_people}</dd>
                <dt>Call-backs kept</dt><dd>{my.data.callbacks.kept} of {my.data.callbacks.due}</dd>
                <dt>WhatsApps</dt><dd>{my.data.whatsapps}</dd>
                <dt>Emails</dt><dd>{my.data.emails}</dd>
                <dt>Notes</dt><dd>{my.data.notes}</dd>
                <dt>Skips</dt><dd>{my.data.skips}</dd>
              </dl>
            </section>
          ) : null}
          <details class="ds-num-more">
            <summary><Icon name="chevron-right" class="i" />More numbers: sign-ups by day, stages, sources and how calls ended</summary>
            <div class="ds-num-grid">
              <Bars title="Sign-ups by day" sub="Last 14 days" rows={d.by_day.map((x) => [x.label, x.n])} empty="No sign-ups yet." />
              <Bars title="Where everyone is" sub="Sign-ups in each stage" rows={d.stages.map((x) => [x.label, x.n])} empty="No one yet." />
              <Bars title="Where they came from" sub="Form or way in" rows={d.sources.map((x) => [x.label, x.n])} empty="No one yet." />
              <Bars title="How every call has ended" sub="All time" rows={d.outcomes.map((x) => [x.label, x.n])} empty="No calls logged yet." />
            </div>
          </details>
          <p class="ds-meta">Counted from what happens in the tool. The Practice Patient isn't counted.</p>
        </div>
      )}
      {targets ? <TargetsSheet t={t} onClose={() => setTargets(false)} onSaved={() => { setTargets(false); void poll.reload(); }} /> : null}
    </div>
  );
}

const FIELDS: Array<[keyof NumbersTargets, string, string]> = [
  ['patients_day', 'New patients in Dentally a day', 'For example 15'],
  ['complete_pct', 'Complete in Dentally (%)', 'For example 95'],
  ['calls_day', 'Calls a day (whole desk)', 'For example 50'],
  ['details_day', 'Details got a day', 'For example 20'],
  ['goal_total', 'Goal: patients in total', 'For example 1200'],
];

/** Set targets (owner): saved as settings through PATCH /api/settings (settings.manage, audited). Empty = no target. */
function TargetsSheet({ t, onClose, onSaved }: { t: NumbersTargets; onClose: () => void; onSaved: () => void }) {
  const [v, setV] = useState<Record<string, string>>(Object.fromEntries(Object.entries(t).map(([k, x]) => [k, x === null ? '' : String(x)])));
  const [errs, setErrs] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const save = async () => {
    const body: Record<string, number | string | null> = {};
    const e: Record<string, string> = {};
    for (const [k] of FIELDS) {
      const s = (v[k] || '').trim();
      if (!s) body[`${k === 'goal_total' ? '' : 'target_'}${k}`] = null;
      else if (!/^\d+$/.test(s) || +s < 1) e[k] = 'A whole number, 1 or more.';
      else body[`${k === 'goal_total' ? '' : 'target_'}${k}`] = +s;
    }
    if (+v.complete_pct > 100) e.complete_pct = 'At most 100.';
    body.goal_date = (v.goal_date || '').trim() || null;
    setErrs(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try { await api.patchSettings(body); toast('Targets saved'); onSaved(); }
    catch (x) { toast(errMsg(x)); } finally { setBusy(false); }
  };
  return (
    <Drawer icon="pencil" title="Set targets" sub="Shown to everyone on Numbers. Leave a box empty for no target." onClose={onClose}
      foot={<div class="end"><button type="button" class="ds-btn ghost" onClick={onClose}>Cancel</button><button type="button" class="ds-btn primary" disabled={busy} onClick={save}>Save targets</button></div>}>
      <div class="ds-stack ds-gap-16">
        {FIELDS.map(([k, label, ph]) => (
          <div class="ds-field" key={k}>
            <label class="ds-label" for={`tg-${k}`}>{label}</label>
            <input id={`tg-${k}`} class="ds-input" inputMode="numeric" placeholder={ph} value={v[k]} onInput={(e) => setV({ ...v, [k]: (e.target as HTMLInputElement).value })} />
            {errs[k] ? <span class="ds-help err">{errs[k]}</span> : null}
          </div>
        ))}
        <div class="ds-field">
          <label class="ds-label" for="tg-goal_date">Goal date</label>
          <input id="tg-goal_date" class="ds-input" type="date" value={v.goal_date} onInput={(e) => setV({ ...v, goal_date: (e.target as HTMLInputElement).value })} />
          <span class="ds-help">The projection uses this week's pace up to this date.</span>
        </div>
        <p class="ds-meta">Owner only. Every change is in the audit log.</p>
      </div>
    </Drawer>
  );
}
