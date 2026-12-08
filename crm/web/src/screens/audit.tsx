// Audit log, Monday basic viewer (DESIGN.md §10.4, CONTRACT §7.12–§7.13): time, who, action, record,
// change. Personal fields are always hidden. Load older pages; verify the hash chain.
import { useEffect, useState } from 'preact/hooks';
import { api } from '../api/endpoints';
import { ApiError } from '../api/client';
import type { AuditItem, AuditVerify } from '../api/types';
import { Banner, Btn, LoadError, Skeleton } from '../ui/kit';
import { dayTime } from '../lib/time';
import { errMsg } from './common';

const show = (v: unknown) => (v === null || v === undefined ? '–' : typeof v === 'object' ? JSON.stringify(v) : String(v));

export function AuditLog() {
  const [items, setItems] = useState<AuditItem[]>([]);
  const [next, setNext] = useState<number | null>(null);
  const [head, setHead] = useState<{ seq: number; hash: string } | null>(null);
  const [err, setErr] = useState<ApiError | null>(null);
  const [busy, setBusy] = useState(true); // true until the first page lands: the skeleton, never a bare table head
  const [verify, setVerify] = useState<AuditVerify | null>(null);
  // V1.2 C9: the call locks (lock_claim / lock_release) are hidden unless asked for: they drown everything else.
  const [locks, setLocks] = useState(false);
  const load = async (before?: number | null, withLocks = locks) => {
    setBusy(true);
    try {
      const r = await api.audit(before, withLocks);
      setItems((x) => (before ? [...x, ...r.items] : r.items));
      setNext(r.next_before); setHead(r.head); setErr(null);
    } catch (e) { setErr(e instanceof ApiError ? e : null); } finally { setBusy(false); }
  };
  useEffect(() => { void load(); }, []);
  const check = async () => {
    try { setVerify(await api.auditVerify()); } catch (e) { setVerify({ ok: false, checked: 0, head_seq: 0, head_hash: '', broken_at: null, problem: errMsg(e) }); }
  };
  if (err && !items.length) return <LoadError error={err} retry={() => load()} />;
  return (
    <div class="stack">
      <div class="between"><h1 class="page-title">Audit log</h1><Btn kind="secondary" size="sm" onClick={check}>Verify the chain</Btn></div>
      <div class="between">
        {head ? <p class="meta tnum">Head #{head.seq} · {head.hash.slice(0, 16)}…</p> : <span />}
        <label class="check"><input type="checkbox" checked={locks} onChange={(e) => { const v = (e.target as HTMLInputElement).checked; setLocks(v); setItems([]); void load(null, v); }} /> Show call locks</label>
      </div>
      {verify ? (verify.ok
        ? <Banner kind="ok" glyph="in">Chain checked: {verify.checked} entries, nothing changed.</Banner>
        : <Banner kind="bad" glyph="error">Chain broken{verify.broken_at ? ` at #${verify.broken_at}` : ''}. {verify.problem}</Banner>) : null}
      {busy && !items.length ? <Skeleton kind="table" label="Loading the audit log" /> : (
      <div class="table-wrap">
        <table class="dt stackable">
          <thead><tr><th>#</th><th>Time</th><th>Who</th><th>Action</th><th>Record</th><th>Change</th></tr></thead>
          <tbody>
            {items.map((a) => (
              <tr key={a.seq}>
                <td class="tnum">{a.seq}</td>
                <td class="tnum" data-label="Time">{dayTime(a.at)}</td>
                <td data-label="Who">{a.who}</td>
                <td data-label="Action">{a.action}</td>
                <td data-label="Record">{a.entity}{a.entity_id ? <span class="meta"> {a.entity_id.slice(-6)}</span> : null}</td>
                <td class="small" data-label="Change">{a.changes.map((c) => <div key={c.field}>{c.field}: {c.hidden ? <span class="meta">(hidden)</span> : <><span class="strike">{show(c.before)}</span> → {show(c.after)}</>}</div>)}{a.reason ? <div class="meta">Reason: {a.reason}</div> : null}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>)}
      {next ? <Btn kind="secondary" busy={busy} onClick={() => load(next)}>Load older</Btn> : null}
    </div>
  );
}
