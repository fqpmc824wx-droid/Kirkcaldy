// Date of birth in three boxes (DESIGN.md §4.5): parse, validate, read back in words, age.
import { londonToday } from './time';

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

export interface DobParts { dd: string; mm: string; yyyy: string }
export interface DobResult {
  empty: boolean;
  complete: boolean;
  iso?: string;          // YYYY-MM-DD when valid
  error?: string;        // inline error copy (§4.5 / CONTRACT §9.10)
  words?: string;        // "Sunday 12 August 1984"
  readBack?: string;     // "12th of August 1984"
  age?: number;
  child?: boolean;       // under 16
}

/** Two-digit year → the most recent past year ("84" → 1984, "15" → 2015). */
export function expandYear(yy: string, thisYear = londonToday().y): string {
  if (yy.length !== 2) return yy;
  const n = Number(yy);
  const c = 2000 + n;
  return String(c > thisYear ? 1900 + n : c);
}
/** A two-digit year can be expanded at once unless it might be the start of 19xx / 20xx. */
export const canExpandNow = (yy: string) => yy.length === 2 && yy !== '19' && yy !== '20';

export const ordinal = (n: number) => {
  const s = n % 100 >= 11 && n % 100 <= 13 ? 'th' : ['th', 'st', 'nd', 'rd'][n % 10] || 'th';
  return `${n}${s}`;
};
const daysIn = (y: number, m: number) => new Date(Date.UTC(y, m, 0)).getUTCDate();

export function ageOn(y: number, m: number, d: number, today = londonToday()): number {
  let a = today.y - y;
  if (today.m < m || (today.m === m && today.d < d)) a--;
  return a;
}

export function checkDob(p: DobParts): DobResult {
  const dd = p.dd.trim(), mm = p.mm.trim(), yyyy = p.yyyy.trim();
  if (!dd && !mm && !yyyy) return { empty: true, complete: false };
  if (!/^\d{1,2}$/.test(dd) || !/^\d{1,2}$/.test(mm) || !/^\d{4}$/.test(yyyy)) {
    return { empty: false, complete: false, error: 'Date of birth as day, month, year.' };
  }
  const d = Number(dd), m = Number(mm), y = Number(yyyy);
  if (m < 1 || m > 12 || d < 1 || d > daysIn(y, m)) return { empty: false, complete: true, error: "That date doesn't exist." };
  const t = londonToday();
  const future = y > t.y || (y === t.y && (m > t.m || (m === t.m && d > t.d)));
  if (future) return { empty: false, complete: true, error: 'That date is in the future.' };
  const age = ageOn(y, m, d, t);
  if (age > 110) return { empty: false, complete: true, error: 'Over 110: check the year.' };
  const wd = DAYS[new Date(Date.UTC(y, m - 1, d)).getUTCDay()];
  return {
    empty: false, complete: true,
    iso: `${yyyy}-${String(m).padStart(2, '0')}-${String(d).padStart(2, '0')}`,
    words: `${wd} ${d} ${MONTHS[m - 1]} ${y}`,
    readBack: `${ordinal(d)} of ${MONTHS[m - 1]} ${y}`,
    age, child: age < 16,
  };
}

/** Splits a run of digits (typed or pasted: "120884", "12/08/1984") across the three boxes. */
export function splitDigits(raw: string): DobParts | null {
  const parts = raw.split(/[^\d]+/).filter(Boolean);
  if (parts.length === 3) return { dd: parts[0].slice(0, 2), mm: parts[1].slice(0, 2), yyyy: parts[2].slice(0, 4) };
  const s = raw.replace(/\D/g, '');
  if (s.length < 5) return null;
  return { dd: s.slice(0, 2), mm: s.slice(2, 4), yyyy: s.slice(4, 8) };
}

// ------------------------------------------------------------ address and postcode (§4.5)
const POSTCODE = /^[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}$/i;
export const isPostcode = (s: string) => POSTCODE.test(s.trim());
export function normPostcode(s: string): string {
  const c = s.replace(/\s+/g, '').toUpperCase();
  return c.length > 3 ? `${c.slice(0, -3)} ${c.slice(-3)}` : c;
}
/** First line needs a house number, or a house name of two or more words; a postcode alone is refused. */
export function firstLineError(s: string): string | null {
  const v = s.trim();
  if (!v) return null;
  if (isPostcode(v)) return 'Add a house number or house name.';
  if (/\d/.test(v)) return null;
  return v.split(/\s+/).filter(Boolean).length >= 2 ? null : 'Add a house number or house name.';
}
export const postcodeError = (s: string) => (s.trim() && !isPostcode(s) ? 'Use a UK postcode.' : null);
export const outsideKy = (s: string) => isPostcode(s) && !/^KY/i.test(s.trim());
