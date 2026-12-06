// Routing (DESIGN.md §3.5): hash routes for the app, plus three path routes the server
// rewrites to index.html: /login, /invite/{token}, /h.
import { useEffect, useState } from 'preact/hooks';

export interface Route { path: string[]; query: URLSearchParams; pathRoute: 'login' | 'invite' | 'h' | null; token?: string }

export function currentRoute(): Route {
  const p = location.pathname.replace(/\/+$/, '');
  if (p === '/login') return { path: [], query: new URLSearchParams(), pathRoute: 'login' };
  const inv = p.match(/^\/invite\/([A-Za-z0-9_-]+)$/);
  if (inv) return { path: [], query: new URLSearchParams(), pathRoute: 'invite', token: inv[1] };
  if (p === '/h') return { path: [], query: new URLSearchParams(), pathRoute: 'h' };
  const h = location.hash.replace(/^#\/?/, '');
  const [pathPart, q = ''] = h.split('?');
  return { path: pathPart.split('/').filter(Boolean).map(decodeURIComponent), query: new URLSearchParams(q), pathRoute: null };
}

const subs = new Set<() => void>();
const notify = () => subs.forEach((f) => f());
addEventListener('hashchange', notify);
addEventListener('popstate', notify);

/** Go to a hash route ("/today", "/p/01J…?tab=history"). Leaves /login or /invite for the app root. */
export function go(hashPath: string, replace = false) {
  const target = '/#' + (hashPath.startsWith('/') ? hashPath : '/' + hashPath);
  if (location.pathname !== '/') {
    history[replace ? 'replaceState' : 'pushState'](null, '', target);
    notify();
    return;
  }
  if (replace) { history.replaceState(null, '', target); notify(); } else location.hash = target.slice(1);
}
/** Go to a path route (/login). */
export function goPath(path: string) {
  history.replaceState(null, '', path);
  notify();
}
export function back(fallback = '/calls') {
  if (history.length > 1 && document.referrer !== '' ) history.back(); else go(fallback);
}
export function useRoute(): Route {
  const [, set] = useState(0);
  const force = () => set((x) => x + 1);
  useEffect(() => { subs.add(force); return () => { subs.delete(force); }; }, []);
  return currentRoute();
}
export const href = (hashPath: string) => '#' + (hashPath.startsWith('/') ? hashPath : '/' + hashPath);
