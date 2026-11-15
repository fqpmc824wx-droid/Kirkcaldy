// A tiny observable store and its hook (no state library: keeps the bundle small).
import { useEffect, useState } from 'preact/hooks';

export interface Store<T> { get(): T; set(v: T | ((prev: T) => T)): void; sub(fn: () => void): () => void }
export function store<T>(initial: T): Store<T> {
  let value = initial;
  const subs = new Set<() => void>();
  return {
    get: () => value,
    set(v) {
      const next = typeof v === 'function' ? (v as (p: T) => T)(value) : v;
      if (next === value) return;
      value = next;
      subs.forEach((f) => f());
    },
    sub(fn) { subs.add(fn); return () => { subs.delete(fn); }; },
  };
}
export function useStore<T>(s: Store<T>): T {
  const [, set] = useState(0);
  const force = () => set((x) => x + 1);
  useEffect(() => s.sub(force), [s]);
  return s.get();
}
