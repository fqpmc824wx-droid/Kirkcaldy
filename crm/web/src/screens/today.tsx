// Today (DESIGN.md §4.3, CONTRACT §8.2): the Ring next card (its "Start ringing" is the one gold), the figures
// strip, Finish these, call-backs today, and on the desktop a side column of My day, the fixed Lists and Claude's
// line. The owner also sees Needs you.
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import type { CallbackToday, Today as TodayData } from '../api/types';
import { Banner, Btn, CallingPill, Empty, Glyph, Icon, LoadError, NeedChips, Skeleton, toast } from '../ui/kit';
import { usePoll, useDesktop, useKeys, typing } from '../lib/hooks';
import { go, href } from '../lib/router';
import { isOwner, meStore } from '../lib/state';
import { ACTION_LISTS } from '../lib/labels';
import { greeting, time, serverNow, longDate } from '../lib/time';
import { FlagList, callingOpen, errMsg } from './common';

/** Finish these → Log it: open that call with its dial, so the outcome clears it (no second ring). */
export const logItHref = (f: { lead: { id: string }; dial_id: string; rang_at: string | null }) =>
  `/next?lead=${encodeURIComponent(f.lead.id)}&dial=${encodeURIComponent(f.dial_id)}${f.rang_at ? `&rang=${encodeURIComponent(f.rang_at)}` : ''}`;

/** A call-back someone else has (Hamza's, booked before the rota existed): shown with their name and "Take it". */
export const theirs = (c: CallbackToday) => !!c.assigned_to && c.assigned_to.id !== meStore.get()?.user.id;
export function TakeIt({ c, onDone }: { c: CallbackToday; onDone: () => void }) {
  const [busy, setBusy] = useState(false);
  const take = async () => {
    setBusy(true);
    try {
      await api.setNextStep(c.lead.id, { version: c.lead.version, type: 'callback', at: c.at, user_id: meStore.get()?.user.id });
      toast(`${c.lead.first_name}'s call-back is yours now`);
      onDone();
    } catch (e) { toast(errMsg(e)); } finally { setBusy(false); }
  };
  return <Btn kind="secondary" size="sm" busy={busy} onClick={take}>Take it</Btn>;
}

const TILE_LIST: Record<string, string> = {
  'callbacks-today': 'callbacks-today', 'family-to-get': 'family-to-get', replies: 'replies', new_since: 'ring-today',
};

export function Today() {
  const poll = usePoll((bg) => api.today(bg), [], 30000);
  const desktop = useDesktop();
  const [practiceGone, setPracticeGone] = useState(false);
  useKeys((e) => {
    if (typing(e) || e.ctrlKey || e.metaKey || document.querySelector('.layer')) return;
    if (e.key === 'n' || e.key === 'N') { e.preventDefault(); go('/next'); }
  }, desktop);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="today" label="Loading Today" />;
  const d: TodayData = poll.data;
  const owner = isOwner();
  const open = callingOpen(d.calling);
  const name = d.greeting_name || meStore.get()?.user.name || '';
  const dismissPractice = async () => {
    setPracticeGone(true);
    try { await api.practiceCard(); } catch (e) { toast(errMsg(e)); }
  };

  const n = d.ring_next.count;
  const first = d.ring_next.first_up;
  // One link: the card is the target, the gold "Start ringing" inside it is the screen's one jewel (§5.6).
  // The eyebrow keeps the visible words "Ring next · N to ring" (hidden from sight on the desktop, where the big
  // number says it).
  const ringCard = open && n > 0 ? (
    <a class={`ring-next-card${desktop ? ' rn-desk' : ''}`} href={href('/next')}>
      <div class="rn-count">
        <p class="eyebrow">Ring next<span class="rn-sep"> · <span class="tnum">{n}</span> to ring</span></p>
        <p class="rn-n tnum" aria-hidden="true">{n}</p><p class="meta" aria-hidden="true">to ring</p>
      </div>
      {first ? <div class="rn-first"><p class="eyebrow">First up</p><p class="rn-name">{first.name}</p><p class="rn-why">{first.why}</p></div> : null}
      <span class="rn-cta btn btn-primary btn-lg"><Icon name="phone" />Start ringing{desktop ? <span class="kbd">N</span> : null}</span>
    </a>
  ) : (
    <div class="ring-next-panel">
      <p class="eyebrow">{open ? null : <Icon name="clock" size={16} />}Ring next{n ? ` · ${n}` : ''}</p>
      <p class="rn-line">{d.ring_next.closed_text || d.empty_text || (open ? 'Nobody to ring. Try the Family names list on WhatsApp.' : `Calls open at ${d.calling.start}.`)}</p>
    </div>
  );

  const lists = (
    <section class="card pad side-card" aria-labelledby="lists-h">
      <div class="section-head"><h2 id="lists-h" class="eyebrow">Lists</h2><a href={href('/people')}>All lists</a></div>
      {d.lists.map((l) => (
        <a key={l.key} class="listline" href={href(`/people?list=${l.key}`)}>
          <span>{l.label}</span>
          <span class={`num${ACTION_LISTS.has(l.key) && l.count > 0 ? ' alert' : ''}`}>{l.count}</span>
        </a>
      ))}
    </section>
  );
  const myDay = (
    <section class="card pad myday" aria-labelledby="myday-h">
      <h2 id="myday-h" class="eyebrow">My day</h2>
      <dl>
        <dt>Dialled</dt><dd>{d.my_day.dialled}</dd>
        <dt>Reached</dt><dd>{d.my_day.reached}</dd>
        <dt>Details taken</dt><dd>{d.my_day.details_people}</dd>
        <dt>Call-backs kept</dt><dd>{d.my_day.callbacks.kept} of {d.my_day.callbacks.due}</dd>
        <dt>WhatsApps</dt><dd>{d.my_day.whatsapps}</dd>
      </dl>
    </section>
  );
  const claude = d.claude_line ? <p class="heartbeat"><Glyph name="claude" tone="info" />{d.claude_line}</p> : null;
  const updated = <p class="meta">Updated {time(new Date(poll.updatedAt || Date.now()))}</p>;

  return (
    <div class="today-grid">
      <div class="stack-lg">
        <header class="stack-sm">
          <p class="eyebrow">{d.date_label || longDate(serverNow())}</p>
          <h1 class="display">{greeting()}{name ? <>, <em>{name}.</em></> : null}</h1>
          <div class="between row-wrap"><CallingPill calling={d.calling} />{desktop ? updated : null}</div>
          {desktop ? <hr class="greet-rule" /> : null}
        </header>
        {d.shift_banner ? <Banner kind="chrome" icon="clock">{d.shift_banner}</Banner> : null}
        {d.sunday_text ? <Banner kind="info" icon="calendar-clock">{d.sunday_text}</Banner> : null}
        {d.practice_card && !practiceGone ? (
          <Banner kind="info" icon="sparkles" actions={<>
            <Btn kind="secondary" size="sm" onClick={() => go('/next?practice=1')}>Start practice</Btn>
            <button type="button" class="iconbtn" aria-label="Dismiss the practice card" onClick={dismissPractice}><Icon name="x" /></button>
          </>}>Try it once on the Practice Patient. It won't ring anyone or reach Dentally.</Banner>
        ) : null}
        {ringCard}
        <div class="tiles today">
          {d.tiles.map((t) => (
            <a key={t.key} class="tile" href={href(`/people?list=${TILE_LIST[t.key] || t.key}`)}>
              <div class={`n${t.alert && t.count > 0 ? ' alert' : ''}`}>{t.count}</div>
              <div class="l">{t.label}</div>
            </a>
          ))}
        </div>
        {d.finish_these.length ? (
          <section aria-labelledby="fin-h">
            <div class="section-head"><h2 id="fin-h" class="sec-h">Finish these <span class="meta tnum">({d.finish_these.length}) · dialled, nothing logged</span></h2></div>
            <div class="rows ledger">
              {d.finish_these.map((f) => (
                <div class="prow overdue" key={f.dial_id}>
                  <Glyph name="error" tone="bad" />
                  <div class="grow"><span class="row-name">{f.lead.name}</span> <span class="meta">· rang {time(f.rang_at)}</span></div>
                  <a class="btn btn-secondary btn-sm" href={href(logItHref(f))}>Log it</a>
                </div>
              ))}
            </div>
          </section>
        ) : null}
        {owner && d.needs_you?.length ? (
          <section aria-labelledby="ny-h">
            <div class="section-head"><h2 id="ny-h" class="sec-h">Needs you <span class="meta tnum">({d.needs_you.length})</span></h2></div>
            <FlagList flags={d.needs_you} gold={false} onChanged={poll.reload} initialsOnly={false} />
          </section>
        ) : null}
        <section aria-labelledby="cb-h">
          <div class="section-head"><h2 id="cb-h" class="sec-h">Call-backs today <span class="meta">· times we promised</span></h2></div>
          {d.callbacks_today.length ? (
            <div class="rows ledger">
              {d.callbacks_today.map((c) => (
                <div key={c.lead.id + c.at} class={`prow${c.status === 'late' ? ' late' : ''}`}>
                  <span class="when">{time(c.at)}</span>
                  <a class="grow" href={href(`/p/${c.lead.id}`)}>
                    <div class="row-name ellipsis">{c.lead.name}</div>
                    <div class="row-wrap meta">
                      <NeedChips needs={c.lead.needs} max={3} />
                      {c.status === 'late' ? <span class="status st-plain st-bad"><Glyph name="error" tone="bad" />Late</span> : null}
                      {c.status === 'after_shift' ? <span class="status st-plain st-warn"><Glyph name="late" tone="warn" />after your shift, going to {c.assigned_to?.name ?? 'Hamza'}</span> : null}
                      {theirs(c) && c.status !== 'after_shift' ? <span>{c.assigned_to!.name}'s call-back</span> : null}
                      {c.booked_by ? <span>booked by {c.booked_by.id === meStore.get()?.user.id ? 'you' : c.booked_by.name}</span> : null}
                    </div>
                  </a>
                  {theirs(c) ? <TakeIt c={c} onDone={poll.reload} /> : <Icon name="chevron-right" class="chev" />}
                </div>
              ))}
            </div>
          ) : <p class="empty-line">No call-backs booked for today.</p>}
        </section>
        {desktop ? null : <>{myDay}{lists}{claude}</>}
        {!d.ring_next.count && !d.callbacks_today.length && d.empty_text && open ? <Empty title={d.empty_text.split('. ')[0] + '.'} text={d.empty_text.split('. ').slice(1).join('. ') || undefined} /> : null}
        {desktop ? null : updated}
      </div>
      {desktop ? <div class="side">{myDay}{lists}{claude}</div> : null}
    </div>
  );
}
