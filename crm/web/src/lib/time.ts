// Times are shown in Europe/London, 24-hour (DESIGN.md §12.1). The server clock decides every rule;
// we only keep its offset so "Today" / "Tomorrow" labels line up with the server's day.
const TZ = 'Europe/London';
let offset = 0;
export function syncServerTime(iso: string | undefined | null) {
  if (!iso) return;
  const t = Date.parse(iso);
  if (!Number.isNaN(t)) offset = t - Date.now();
}
export const serverNow = () => new Date(Date.now() + offset);

const fmt = (o: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat('en-GB', { timeZone: TZ, ...o });
const fTime = fmt({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
const fDay = fmt({ weekday: 'short', day: 'numeric', month: 'short' });
const fYmd = fmt({ year: 'numeric', month: '2-digit', day: '2-digit' });
const fLong = fmt({ weekday: 'long', day: 'numeric', month: 'long' });
const fFull = fmt({ weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });

const d = (iso: string | Date) => (typeof iso === 'string' ? new Date(iso) : iso);
/** "09:30" */
export const time = (iso: string | Date | null | undefined) => (iso ? fTime.format(d(iso)) : '');
/** "YYYY-MM-DD" in London. */
export function ymd(iso: string | Date): string {
  const p = Object.fromEntries(fYmd.formatToParts(d(iso)).map((x) => [x.type, x.value]));
  return `${p.year}-${p.month}-${p.day}`;
}
export function londonToday(): { y: number; m: number; d: number } {
  const [y, m, dd] = ymd(serverNow()).split('-').map(Number);
  return { y, m, d: dd };
}
function dayDiff(iso: string | Date): number {
  const a = Date.parse(ymd(iso) + 'T00:00:00Z');
  const b = Date.parse(ymd(serverNow()) + 'T00:00:00Z');
  return Math.round((a - b) / 86400000);
}
/** "Today", "Yesterday", "Tomorrow", else "Wed 2 Dec": a weekday always carries its date (V1.2 B6). */
export function day(iso: string | Date | null | undefined): string {
  if (!iso) return '';
  const n = dayDiff(iso);
  if (n === 0) return 'Today';
  if (n === -1) return 'Yesterday';
  if (n === 1) return 'Tomorrow';
  return fDay.format(d(iso)).replace(',', '');
}
/** "Today 09:31", "Wed 2 Dec, 16:43" (never a bare "Wed 16:43", V1.2 B6). */
export const dayTime = (iso: string | null | undefined) => {
  if (!iso) return '';
  const w = day(iso);
  return /^(Today|Yesterday|Tomorrow)$/.test(w) ? `${w} ${time(iso)}` : `${w}, ${time(iso)}`;
};
/** "Monday 16 November" */
export const longDate = (iso: string | Date) => fLong.format(d(iso)).replace(',', '');
/** "Mon 16 Nov 2026" */
export const fullDate = (iso: string | Date) => fFull.format(d(iso)).replace(/,/g, '');
/** "Tue 8 Dec, 08:53": the full date and time (V1.2 D7: link expiry; C6: missed call-backs). */
export const dateTimeFull = (iso: string | null | undefined) => (iso ? `${fDay.format(d(iso)).replace(',', '')}, ${time(iso)}` : '');
/** "6 min ago", "2h 10m ago", else the day and time. */
export function ago(iso: string | null | undefined): string {
  if (!iso) return '';
  const s = Math.max(0, (serverNow().getTime() - Date.parse(iso)) / 1000);
  if (s < 60) return 'just now';
  const m = Math.floor(s / 60);
  if (m < 60) return `${m} min ago`;
  const h = Math.floor(m / 60);
  if (h < 12) return `${h}h ${m % 60}m ago`;
  return dayTime(iso);
}
/** "2h 10m", "45 min" */
export function duration(minutes: number | null | undefined): string {
  if (minutes === null || minutes === undefined) return '–';
  const m = Math.round(minutes);
  if (m < 60) return `${m} min`;
  return `${Math.floor(m / 60)}h ${String(m % 60).padStart(2, '0')}m`;
}
/** London wall-clock date + "HH:MM" → ISO instant (handles GMT/BST). */
export function londonToIso(dateYmd: string, hhmm: string): string {
  const [y, mo, dd] = dateYmd.split('-').map(Number);
  const [h, mi] = hhmm.split(':').map(Number);
  let guess = Date.UTC(y, mo - 1, dd, h, mi);
  for (let i = 0; i < 2; i++) {
    const shown = fmt({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit' })
      .formatToParts(new Date(guess));
    const p = Object.fromEntries(shown.map((x) => [x.type, x.value]));
    const asUtc = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute);
    guess += Date.UTC(y, mo - 1, dd, h, mi) - asUtc;
  }
  return new Date(guess).toISOString();
}
/** Greeting by London hour. */
export function greeting(): string {
  const h = Number(fmt({ hour: '2-digit', hourCycle: 'h23' }).format(serverNow()));
  return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening';
}
