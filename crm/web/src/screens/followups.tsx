// Follow-ups, Monday v0: call-backs today (late first) and Finish these, from /api/today.
// The full Follow-ups list (Overdue / Now / Today / Tomorrow, Mine/Everyone/By person) is week 1 (§14.2).
import { api } from '../api/endpoints';
import { Glyph, Icon, LoadError, NeedChips, Empty, Skeleton } from '../ui/kit';
import { usePoll } from '../lib/hooks';
import { href } from '../lib/router';
import { time } from '../lib/time';
import { shellStore } from '../lib/state';
import { useStore } from '../lib/store';
import { TakeIt, logItHref, theirs } from './today';

export function FollowUps() {
  const poll = usePoll((bg) => api.today(bg), [], 30000);
  const due = useStore(shellStore)?.counts.follow_ups ?? 0;
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="page" />;
  const d = poll.data;
  const late = d.callbacks_today.filter((c) => c.status === 'late');
  const rest = d.callbacks_today.filter((c) => c.status !== 'late');
  return (
    <div class="stack-lg wrap-narrow">
      <div class="between"><h1 class="page-title">Follow-ups</h1><a class="btn btn-secondary btn-sm" href={href('/next')}><Icon name="phone" />Start Ring next</a></div>
      {d.finish_these.length ? (
        <section>
          <div class="section-head"><h2 class="sec-h">Finish these <span class="meta tnum">({d.finish_these.length})</span></h2></div>
          <div class="rows ledger">{d.finish_these.map((f) => (
            <div class="prow overdue" key={f.dial_id}><Glyph name="error" tone="bad" /><div class="grow"><span class="row-name">{f.lead.name}</span> <span class="meta">· rang {time(f.rang_at)}</span></div>
              <a class="btn btn-secondary btn-sm" href={href(logItHref(f))}>Log it</a></div>
          ))}</div>
        </section>
      ) : null}
      {late.length ? (
        <section>
          <div class="section-head"><h2 class="sec-h st-bad"><Glyph name="error" tone="bad" /> Late call-backs <span class="meta tnum">({late.length})</span></h2></div>
          <div class="rows ledger">{late.map((c) => <CbRow key={c.lead.id + c.at} c={c} onDone={poll.reload} />)}</div>
        </section>
      ) : null}
      <section>
        <div class="section-head"><h2 class="sec-h">Call-backs today <span class="meta tnum">({rest.length})</span></h2></div>
        {rest.length ? <div class="rows ledger">{rest.map((c) => <CbRow key={c.lead.id + c.at} c={c} onDone={poll.reload} />)}</div> : <p class="empty-line">No more call-backs booked for today.</p>}
      </section>
      <section class="card pad stack-sm">
        <h2 class="eyebrow">Everything else</h2>
        <p class="small">Every other follow-up feeds Ring next, so the next person due is always one tap away. The full list (overdue, tomorrow, by person) arrives later this week.</p>
        <div class="row-wrap">
          <a class="btn btn-secondary btn-sm" href={href('/people?list=ring-today')}>Ring today</a>
          <a class="btn btn-secondary btn-sm" href={href('/people?list=family-to-get')}>Family names to get</a>
          <a class="btn btn-secondary btn-sm" href={href('/people?list=stuck')}>Stuck 3+ days</a>
        </div>
      </section>
      {/* The badge counts everyone whose next step is due now; until the full list ships they all come up in Ring next. */}
      {!d.callbacks_today.length && !d.finish_these.length ? (due > 0
        ? <Empty title={`${due} ${due === 1 ? 'person is' : 'people are'} due now.`} text="They come up in Ring next." action={<a class="btn btn-primary" href={href('/next')}><Icon name="phone" />Start Ring next</a>} />
        : <Empty title="All clear" text="No call-backs or unlogged calls right now." />) : null}
    </div>
  );
}
function CbRow({ c, onDone }: { c: import('../api/types').CallbackToday; onDone: () => void }) {
  return (
    <div class={`prow${c.status === 'late' ? ' late' : ''}`}>
      <span class="when">{time(c.at)}</span>
      <a class="grow" href={href(`/p/${c.lead.id}`)}>
        <div class="row-name">{c.lead.name}</div>
        <div class="row-wrap meta"><span>call-back{c.note ? ` · "${c.note}"` : ''}</span><NeedChips needs={c.lead.needs} max={2} /></div>
        <div class="meta">{c.assigned_to ? (theirs(c) ? `${c.assigned_to.name}'s call-back` : 'Yours') : 'Anyone on shift'}{c.status === 'after_shift' ? ' · after your shift' : ''}</div>
      </a>
      {theirs(c) ? <TakeIt c={c} onDone={onDone} /> : <Icon name="chevron-right" class="chev" />}
    </div>
  );
}
