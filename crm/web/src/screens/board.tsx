// Board (DESIGN.md §4.8, CONTRACT §9.20): 7 lanes, the done lanes folded, days badges, guarded moves.
// Desktop: drag, plus a keyboard "Move to…" on every card. Phone: an accordion, no dragging.
import { useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { BoardLane, LeadRow, Stage } from '../api/types';
import { Banner, Btn, DaysBadge, Glyph, Icon, LoadError, NeedChips, Sheet, Skeleton, StopPill, toast } from '../ui/kit';
import { usePoll, useDesktop } from '../lib/hooks';
import { go, href } from '../lib/router';
import { STAGE, SOURCE, BAND_SHORT, plainWords } from '../lib/labels';
import { time } from '../lib/time';
import { NotInterestedSheet, errMsg, toastWithUndo } from './common';

/** Why someone can't go On the list yet, from their needs (the same words as the server's refusal). */
function missingWhy(r: LeadRow): string {
  const n = r.needs[0];
  const who = n.first_name ? `${n.first_name}'s` : 'their';
  const what = n.need === 'dob' ? `${who} DOB` : n.need === 'address' ? `${who} first line or postcode` : n.need === 'name_and_dob' ? "a family member's name and DOB"
    : `${n.count ?? 1} family ${(n.count ?? 1) === 1 ? 'name' : 'names'}`;
  return `Still missing ${what}.`;
}

export function BoardScreen() {
  const poll = usePoll(() => api.board({ sort: 'due' }), [], 30000);
  const desktop = useDesktop();
  const [openLane, setOpenLane] = useState<Stage | null>(null);
  const [drag, setDrag] = useState<LeadRow | null>(null);
  const [over, setOver] = useState<Stage | null>(null);
  const [move, setMove] = useState<LeadRow | null>(null);
  const [lost, setLost] = useState<LeadRow | null>(null);
  const [guard, setGuard] = useState<{ text: string; id: string } | null>(null);
  if (poll.error && !poll.data) return <LoadError error={poll.error} retry={poll.reload} />;
  if (!poll.data) return <Skeleton kind="board" label="Loading the Board" />;
  const lanes = poll.data.lanes;

  const doMove = async (r: LeadRow, to: Stage) => {
    if (to === r.stage) return;
    if (r.stop.all) { toast('Stopped people stay where they are.'); return; }
    if (to === 'booked') { toast('Booked in is only set through Book next, after we open.'); return; }
    if (to === 'lost') { setLost(r); return; }
    try { const res = await api.setStage(r.id, { stage: to, version: r.version }); toastWithUndo(`${r.first_name} moved to ${STAGE[to]}`, res, poll.reload); setGuard(null); }
    catch (e) {
      if (e instanceof ApiError && e.code === 'not_allowed_now') setGuard({ text: e.detail, id: r.id });
      else toast(errMsg(e));
    }
    void poll.reload();
  };

  const card = (r: LeadRow) => (
    <div key={r.id} class={`bcard${r.stop.all ? ' stopped' : ''}`} draggable={desktop && !r.stop.all}
      onDragStart={(e) => { setDrag(r); e.dataTransfer?.setData('text/plain', r.id); }} onDragEnd={() => { setDrag(null); setOver(null); }}>
      <div class="l1">
        <a href={href(`/p/${r.id}`)}>{r.name}</a>
        {r.family_badge ? <span class="meta">+{r.family_badge}</span> : null}
        <DaysBadge days={r.stage_days} />
      </div>
      <div class="row-wrap meta">
        <span>{r.ad_name || SOURCE[r.source]}</span>
        <NeedChips needs={r.needs} max={2} />
      </div>
      <div class="row-wrap meta">
        {r.tries.since_reached ? <span>{r.tries.since_reached} tr{r.tries.bands_tried.length ? ` · ${r.tries.bands_tried.map((b) => BAND_SHORT[b]).join(',')}` : ''}</span> : null}
        {r.next_step?.type === 'callback' && r.next_step.at ? <span class="tnum">{time(r.next_step.at)}</span> : null}
        {r.owner ? <span>{r.owner.initials}</span> : null}
        {r.lock && !r.lock.mine ? <span class="status st-chrome"><Glyph name="live" />{r.lock.user.name} on call</span> : null}
        {r.stop.all ? <StopPill /> : null}
      </div>
      {r.claude_will ? <div class="meta"><Glyph name="claude" tone="info" /> {plainWords(r.claude_will.text)}</div> : null}
      {!r.stop.all ? <button type="button" class="btn btn-quiet btn-sm movebtn" onClick={() => setMove(r)} aria-label={`Move ${r.name} to another stage`}>Move to…</button> : null}
    </div>
  );

  const laneHead = (l: BoardLane) => (
    <div class="lane-head">
      <div class="name"><span>{l.label}</span><span class="tnum">{l.count}</span></div>
      <div class="meta">{plainWords(l.hint)}</div>
      {l.stuck ? <div class="status st-plain st-warn"><Glyph name="late" tone="warn" />{l.stuck} stuck 3d+</div> : null}
    </div>
  );

  const total = lanes.reduce((n, l) => n + l.count, 0) || 1;
  return (
    <div class="stack">
      <div class="between"><h1 class="page-title">Board</h1><span class="meta">Waiting list</span></div>
      {guard ? <Banner kind="warn" glyph="late" actions={<Btn kind="secondary" size="sm" onClick={() => go(`/p/${guard.id}`)}>Open Got details</Btn>}>{guard.text}</Banner> : null}
      {desktop ? (
        <div class="board" role="list" aria-label="Stages">
          {lanes.map((l) => {
            const folded = l.folded && openLane !== l.stage;
            const dropProps = {
              onDragOver: (e: DragEvent) => { if (drag && l.stage !== 'booked') { e.preventDefault(); setOver(l.stage); } },
              onDragLeave: () => setOver(null),
              onDrop: (e: DragEvent) => { e.preventDefault(); setOver(null); if (drag) void doMove(drag, l.stage); },
            };
            // V1.2 C5: folded lanes read across (no sideways text), and an empty lane is only a slim header.
            if (folded) {
              return (
                <button type="button" role="listitem" key={l.stage} class={`lane-folded${over === l.stage ? ' drop-ok' : ''}`} onClick={() => setOpenLane(l.stage)}
                  aria-label={`${l.label}, ${l.count}. Open this lane`} {...dropProps}>
                  <span class="lt">{l.label}</span>
                  <span class="tnum">{l.count}</span>
                </button>
              );
            }
            if (!l.count) {
              return (
                <section role="listitem" key={l.stage} class={`lane-empty${over === l.stage ? ' drop-ok' : ''}`} aria-label={`${l.label}, empty`} {...dropProps}>
                  <span class="lt">{l.label}</span>
                  <span class="tnum">0</span>
                </section>
              );
            }
            return (
              <section role="listitem" key={l.stage} class={`lane${over === l.stage ? ' drop-ok' : ''}`} aria-label={`${l.label}, ${l.count}`} {...dropProps}>
                {laneHead(l)}
                {l.folded ? <button type="button" class="btn btn-quiet btn-sm" onClick={() => setOpenLane(null)}>Fold</button> : null}
                <div class="lane-cards">{l.cards.map(card)}{l.count > l.cards.length ? <p class="meta">… {l.count - l.cards.length} more in People</p> : null}</div>
              </section>
            );
          })}
        </div>
      ) : (
        <ul class="rows acc">
          {lanes.map((l) => (
            <li key={l.stage}>
              <details>
                <summary>
                  <span class="row-name">{l.label} <span class="tnum muted">{l.count}</span></span>
                  <span class="meta">{l.oldest_days !== null ? `oldest ${l.oldest_days}d` : ''}</span>
                  <span class="propbar" aria-hidden="true"><i ref={(el) => { if (el) el.style.width = `${Math.round((l.count / total) * 100)}%`; }} /></span>
                </summary>
                <div class="stack-sm pad">{l.cards.map(card)}</div>
              </details>
            </li>
          ))}
        </ul>
      )}
      {move ? (
        <Sheet title={`Move ${move.name} to…`} onClose={() => setMove(null)} variant="bottom">
          <ul class="more-list">
            {(Object.keys(STAGE) as Stage[]).filter((s) => s !== move.stage && s !== 'booked').map((s) => {
              // V1.2 D1: On the list only once every detail is in (the server refuses it too, for every role).
              const why = s === 'complete' && move.needs.length ? missingWhy(move) : null;
              return (
                <li key={s}><button type="button" disabled={!!why} aria-describedby={why ? 'mv-why' : undefined} onClick={() => { const r = move; setMove(null); void doMove(r, s); }}>
                  <Icon name="arrow-right" /><span class="grow">{STAGE[s]}{why ? <span class="meta mv-why" id="mv-why">{why}</span> : null}</span></button></li>
              );
            })}
          </ul>
        </Sheet>
      ) : null}
      {lost ? (
        <NotInterestedSheet title={`Not going ahead · ${lost.name}`} onClose={() => setLost(null)} onSubmit={async (v) => {
          try { await api.setStage(lost.id, { stage: 'lost', version: lost.version, lost_reason: v.reason, lost_note: v.note, no_more_contact: v.no_more_contact }); toast(`${lost.first_name} moved to Not going ahead`); setLost(null); void poll.reload(); }
          catch (e) { toast(errMsg(e)); }
        }} />
      ) : null}
    </div>
  );
}
