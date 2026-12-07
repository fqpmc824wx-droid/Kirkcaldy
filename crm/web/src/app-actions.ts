// Actions shared across screens.
import { api } from './api/endpoints';
import { ApiError, clearClientState, setCsrf } from './api/client';
import { isLinkSession, meStore, shellStore } from './lib/state';

/** Set by signOut(): this tab shows the sign-in screen until someone signs in again, even if the cookie survived. */
export const SIGNED_OUT = 'kd.signed-out';

/** One sign-out request with a time limit, so a slow or dead line never holds the menu. */
async function logoutOnce(ms = 5000): Promise<void> {
  const ac = new AbortController();
  const t = setTimeout(() => ac.abort(), ms);
  try { await api.logout(ac.signal); } finally { clearTimeout(t); }
}

/**
 * Sign out: the server clears the cookie and sends Clear-Site-Data; we drop all in-memory state. V1.2 D9: it always
 * works. A 403 (a stale security token, e.g. after the laptop slept) fetches a fresh token and tries once more, so the
 * server still clears the cookie where it can; whatever happens, the app drops its state and shows the sign-in screen.
 */
export async function signOut() {
  if (isLinkSession() && !confirm("Sign out on this device? You'll need a new link from Hamza to sign back in.")) return;
  try {
    await logoutOnce();
  } catch (e) {
    if (e instanceof ApiError && e.status === 403) {
      try { const m = await api.me(); setCsrf(m.session.csrf); await logoutOnce(); } catch { /* signed out here anyway */ }
    }
  } finally {
    // If the server could not end the session, this tab still shows the sign-in screen (app.tsx reads the flag).
    try { sessionStorage.setItem(SIGNED_OUT, '1'); } catch { /* private mode: the server sign-out above is all there is */ }
    clearClientState();
    meStore.set(null);
    shellStore.set(null);
    location.replace('/login');
  }
}
/** Everyone lands on Calls (redesign, Dec 2026). */
export const homePath = () => '/calls';
