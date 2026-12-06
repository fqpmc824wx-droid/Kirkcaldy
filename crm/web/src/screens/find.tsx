// Sort and filters for Calls and People (Dec 2026): the same words on both, checked again by the server (Find.php).
// The last sort and filters each person used are remembered in this browser only (localStorage, per user and screen).
import { Icon } from '../ui/kit';
import { meStore } from '../lib/state';

export type Opt = [string, string];
export type Find = Record<string, string>;
export const FIND_KEYS = ['sort', 'source', 'signed_up', 'signed_from', 'signed_to', 'not_rung', 'has_stop'];
export const SORTS: Opt[] = [['best', 'Best order'], ['oldest', 'Oldest sign-up'], ['newest', 'Newest sign-up'], ['az', 'A–Z by surname'], ['people', 'Most people on the form'], ['best_time', 'Best time to call now']];
const SOURCES: Opt[] = [['facebook', 'Facebook'], ['instagram', 'Instagram'], ['website', 'Website'], ['leaflet', 'Leaflet'], ['other', 'Other']];
const SIGNED: Opt[] = [['7d', 'Last 7 days'], ['month', 'This month'], ['older', 'Older'], ['custom', 'Pick dates']];

const key = (where: string) => `kd.find.${meStore.get()?.user.id || 'x'}.${where}`;
/** The last sort and filters used here (empty when none, or when the browser keeps nothing). */
export function loadFind(where: string): Find {
  try {
    const v = JSON.parse(localStorage.getItem(key(where)) || '{}');
    const out: Find = {};
    for (const k of FIND_KEYS) if (typeof v[k] === 'string' && v[k]) out[k] = v[k];
    return out;
  } catch { return {}; }
}
export function saveFind(where: string, f: Find): void {
  try { localStorage.setItem(key(where), JSON.stringify(f)); } catch { /* private window: nothing kept */ }
}
/** What goes to the server: "Pick dates" only once a date is set, and no Has stop for staff. */
export function findQuery(f: Find, owner: boolean): Find {
  const q: Find = {};
  for (const k of FIND_KEYS) if (f[k]) q[k] = f[k];
  if (q.signed_up === 'custom' && !q.signed_from && !q.signed_to) delete q.signed_up;
  if (q.signed_up !== 'custom') { delete q.signed_from; delete q.signed_to; }
  if (!owner) delete q.has_stop;
  if (q.sort === 'best') delete q.sort;
  return q;
}
export const findOn = (f: Find) => FIND_KEYS.some((k) => k !== 'sort' && f[k]);

/** A filter chip: a native select under a pill (keyboard and screen readers get the real control). */
export function FilterChip({ label, value, options, onChange, any = `${label}: any` }: { label: string; value: string; options: Opt[]; onChange: (v: string | null) => void; any?: string }) {
  const cur = options.find(([k]) => k === value);
  return (
    <span class={`ds-fchip${cur ? ' on' : ''}`}>
      <span aria-hidden="true">{cur ? <>{label}: <b>{cur[1]}</b></> : label}</span>
      {cur ? null : <Icon name="chevron-down" class="i" />}
      <select aria-label={label} value={value} onChange={(e) => onChange((e.target as HTMLSelectElement).value || null)}>
        <option value="">{any}</option>
        {options.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </select>
      {cur ? <button type="button" class="x" aria-label={`Remove the ${label} filter`} onClick={() => onChange(null)}><Icon name="x" class="i" /></button> : null}
    </span>
  );
}

function Toggle({ on, set, children }: { on: boolean; set: (v: boolean) => void; children: string }) {
  return (
    <button type="button" class={`ds-fchip${on ? ' on' : ''}`} aria-pressed={on} onClick={() => set(!on)}>
      {on ? <Icon name="check" class="i" /> : null}{children}
    </button>
  );
}

/** Source, Signed up (with two dates for Pick dates), Not rung yet and, for the owner, Has stop. */
export function FindChips({ f, set, owner }: { f: Find; set: (k: string, v: string | null) => void; owner: boolean }) {
  return (
    <>
      <FilterChip label="Source" value={f.source || ''} options={SOURCES} onChange={(v) => set('source', v)} />
      <FilterChip label="Signed up" value={f.signed_up || ''} options={SIGNED} onChange={(v) => set('signed_up', v)} />
      {f.signed_up === 'custom' ? (
        <span class="ds-dates">
          <input type="date" class="ds-input sm" aria-label="Signed up from" value={f.signed_from || ''} onChange={(e) => set('signed_from', (e.target as HTMLInputElement).value || null)} />
          <span aria-hidden="true">to</span>
          <input type="date" class="ds-input sm" aria-label="Signed up to" value={f.signed_to || ''} onChange={(e) => set('signed_to', (e.target as HTMLInputElement).value || null)} />
        </span>
      ) : null}
      <Toggle on={!!f.not_rung} set={(v) => set('not_rung', v ? '1' : null)}>Not rung yet</Toggle>
      {owner ? <Toggle on={!!f.has_stop} set={(v) => set('has_stop', v ? '1' : null)}>Has stop</Toggle> : null}
    </>
  );
}

export function SortSelect({ id, value, onChange }: { id: string; value: string; onChange: (v: string) => void }) {
  return (
    <span class="ds-sort">
      <label class="ds-label" for={id}>Sort by</label>
      <select id={id} class="ds-select" value={value || 'best'} onChange={(e) => onChange((e.target as HTMLSelectElement).value)}>
        {SORTS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}
      </select>
    </span>
  );
}
