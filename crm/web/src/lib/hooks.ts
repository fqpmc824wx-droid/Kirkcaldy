import { useCallback, useEffect, useRef, useState } from 'preact/hooks';
import { ApiError } from '../api/client';

/** True while the page is visible (polls and lock heartbeats only run then). */
export function useVisible(): boolean {
  const [v, setV] = useState(document.visibilityState === 'visible');
  useEffect(() => {
    const f = () => setV(document.visibilityState === 'visible');
    document.addEventListener('visibilitychange', f);
    return () => document.removeEventListener('visibilitychange', f);
  }, []);
  return v;
}

export interface Poll<T> {
  data: T | null; error: ApiError | null; loading: boolean; updatedAt: number;
  reload: () => Promise<void>; set: (d: T) => void;
}
/**
 * Loads once, then polls every `ms` while the page is visible (CONTRACT §4), with ETag/304 handled
 * by the client. `fetcher(background)`: the first load counts as activity, polls don't.
 */
export function usePoll<T>(fetcher: (background: boolean) => Promise<T>, deps: unknown[], ms = 30000): Poll<T> {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [loading, setLoading] = useState(true);
  const [updatedAt, setUpdatedAt] = useState(0);
  const visible = useVisible();
  const gen = useRef(0);
  const load = useCallback(async (background: boolean) => {
    const g = gen.current;
    try {
      const d = await fetcher(background);
      if (g !== gen.current) return;
      setData(d); setError(null); setUpdatedAt(Date.now());
    } catch (e) {
      if (g !== gen.current) return;
      if (e instanceof ApiError) setError(e); else setError(new ApiError({ status: 0, code: 'client', detail: String(e) }));
    } finally {
      if (g === gen.current) setLoading(false);
    }
  }, deps); // eslint-disable-line
  useEffect(() => { gen.current++; setLoading(true); setData(null); setError(null); load(false); }, deps); // eslint-disable-line
  useEffect(() => {
    if (!visible || ms <= 0) return;
    load(true);
    const t = setInterval(() => load(true), ms);
    return () => clearInterval(t);
  }, [visible, load, ms]);
  return { data, error, loading, updatedAt, reload: () => load(false), set: setData };
}

/** True when the keydown target is a text field (keys then type rather than act). */
export function typing(e: KeyboardEvent): boolean {
  // The event target and the focused element both count (V1.2 A2: a key typed in any field never logs an outcome).
  const field = (t: Element | null) => !!t && (/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName) || (t as HTMLElement).isContentEditable
    || /^(textbox|combobox|listbox|searchbox|spinbutton)$/.test(t.getAttribute('role') || ''));
  return field(e.target as Element | null) || field(document.activeElement);
}
/** Global keydown listener with the latest handler. */
export function useKeys(handler: (e: KeyboardEvent) => void, active = true) {
  const ref = useRef(handler);
  ref.current = handler;
  useEffect(() => {
    if (!active) return;
    const f = (e: KeyboardEvent) => ref.current(e);
    addEventListener('keydown', f);
    return () => removeEventListener('keydown', f);
  }, [active]);
}
/** Media query as state. */
export function useMedia(q: string): boolean {
  const [m, setM] = useState(() => matchMedia(q).matches);
  useEffect(() => {
    const mq = matchMedia(q);
    const f = () => setM(mq.matches);
    mq.addEventListener('change', f);
    return () => mq.removeEventListener('change', f);
  }, [q]);
  return m;
}
export const useDesktop = () => useMedia('(min-width: 900px)');
export const useWide = () => useMedia('(min-width: 1280px)');
/** A random id per page view (reveal audit rows are one per view, CONTRACT §9.9). */
export function randomId(): string {
  const a = new Uint8Array(12);
  crypto.getRandomValues(a);
  return Array.from(a, (b) => b.toString(16).padStart(2, '0')).join('');
}
