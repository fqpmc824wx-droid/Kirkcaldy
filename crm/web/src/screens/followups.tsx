// Call-backs: Finish these (unlogged calls), missed call-backs from earlier days, then today's call-backs (late
// first), from /api/today. V1.2 C6: the page uses the full width; "Call-backs today (N)" counts the same rows as the
// badge in the menu (missed + today's); missed ones show their date; unlogged calls show the date and a badge.
// V1.2 D3: "N people are due now" is the Calls queue's own count (the same rule as Calls).
import { api } from '../api/endpoints';
import type { CallbackToday } from '../api/types';
import { Glyph, Icon, LoadError, NeedChips, Empty, Skeleton } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { dateTimeFull, time } from '../lib/time';
import { shellStore } from '../lib/state';
import { useStore } from '../lib/store';
import { TakeIt, logItHref, theirs } from './today';

export function FollowUps() {
  const poll = usePoll((bg) => api.today(bg), [], 30000);
  const due = useStore(shellStore)?.counts.ring_next ?? 0;
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="page" />;
  const d = poll.data;
  const missed = d.missed_callbacks ?? [];
  const late = d.callbacks_today.filter((c) => c.status === 'late');
  const rest = d.callbacks_today.filter((c) => c.status !== 'late');
  const total = missed.length + d.callbacks_today.length;
  return (
    <div class="stack-lg cb-page">
      <div class="between"><h1 class="page-title">Call-backs</h1><a class="btn btn-secondary btn-sm" href={href('/calls')}><Icon name="phone" />Go to Calls</a></div>
      {d.finish_these.length ? (
        <section>
          <div class="section-head"><h2 class="sec-h">Finish these <span class="meta tnum">({d.finish_these.length})</span></h2></div>
          <div class="rows ledger">{d.finish_these.map((f) => (
            <div class="prow overdue" key={f.dial_id}><Glyph name="error" tone="bad" />
              <div class="grow"><span class="row-name">{f.lead.name}</span> <span class="status st-bad-soft">Not logged</span>
                <div class="meta tnum">Rang {dateTimeFull(f.rang_at)}</div></div>
              <a class="btn btn-secondary btn-sm" href={href(logItHref(f))}>Log it</a></div>
          ))}</div>
        </section>
      ) : null}
      <section>
        <div class="section-head"><h2 class="sec-h">Call-backs today <span class="meta tnum">({total})</span></h2></div>
        {missed.length ? (
          <>
            <h3 class="eyebrow st-bad cb-sub"><Glyph name="error" tone="bad" /> Missed, from an earlier day ({missed.length})</h3>
            <div class="rows ledger">{missed.map((c) => <CbRow key={c.lead.id + c.at} c={c} onDone={poll.reload} dated />)}</div>
          </>
        ) : null}
        {late.length ? (
          <>
            <h3 class="eyebrow st-bad cb-sub"><Glyph name="error" tone="bad" /> Late ({late.length})</h3>
            <div class="rows ledger">{late.map((c) => <CbRow key={c.lead.id + c.at} c={c} onDone={poll.reload} />)}</div>
          </>
        ) : null}
        {missed.length || late.length ? <h3 class="eyebrow cb-sub">Still to come ({rest.length})</h3> : null}
        {rest.length ? <div class="rows ledger">{rest.map((c) => <CbRow key={c.lead.id + c.at} c={c} onDone={poll.reload} />)}</div> : <p class="empty-line">No more call-backs booked for today.</p>}
      </section>
      <section class="card pad stack-sm">
        <h2 class="eyebrow">Everything else</h2>
        <p class="small">Everyone else who is due comes up on Calls.</p>
        <div class="row-wrap">
          <a class="btn btn-secondary btn-sm" href={href('/people?list=ring-today')}>Ring today</a>
          <a class="btn btn-secondary btn-sm" href={href('/people?list=family-to-get')}>Family names to get</a>
          <a class="btn btn-secondary btn-sm" href={href('/people?list=stuck')}>Stuck 3+ days</a>
        </div>
      </section>
      {!total && !d.finish_these.length ? (due > 0
        ? <Empty title={`${due} ${due === 1 ? 'person is' : 'people are'} due now.`} text="They come up on Calls." action={<a class="btn btn-primary" href={href('/calls')}><Icon name="phone" />Go to Calls</a>} />
        : <Empty title="All clear" text="No call-backs or unlogged calls right now." />) : null}
    </div>
  );
}
function CbRow({ c, onDone, dated = false }: { c: CallbackToday; onDone: () => void; dated?: boolean }) {
  return (
    <div class={`prow${c.status === 'late' || c.status === 'missed' ? ' late' : ''}`}>
      <span class={`when${dated ? ' dated' : ''}`}>{dated ? dateTimeFull(c.at) : time(c.at)}</span>
      <a class="grow" href={href(`/calls?p=${c.lead.id}`)}>
        <div class="row-name">{c.lead.name}</div>
        <div class="row-wrap meta"><span>{c.status === 'missed' ? 'missed call-back' : 'call-back'}{c.note ? ` · "${c.note}"` : ''}</span><NeedChips needs={c.lead.needs} max={2} /></div>
        <div class="meta">{c.assigned_to ? (theirs(c) ? `${c.assigned_to.name}'s call-back` : 'Yours') : 'Anyone on shift'}{c.status === 'after_shift' ? ' · after your shift' : ''}</div>
      </a>
      {theirs(c) ? <TakeIt c={c} onDone={onDone} /> : <Icon name="chevron-right" class="chev" />}
    </div>
  );
}
