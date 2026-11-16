// Actions shared across screens.
import { api } from './api/endpoints';
import { clearClientState } from './api/client';
import { isLinkSession, meStore, shellStore } from './lib/state';

/** Sign out: the server clears the cookie and sends Clear-Site-Data; we drop all in-memory state. */
export async function signOut() {
  if (isLinkSession() && !confirm("Sign out on this device? You'll need a new link from Hamza to sign back in.")) return;
  try { await api.logout(); } catch { /* signed out anyway */ }
  clearClientState();
  meStore.set(null);
  shellStore.set(null);
  location.replace('/login');
}
/** Home route by role (owners land on Overview, reception on Today). */
export const homePath = () => (meStore.get()?.user.role === 'owner' ? '/overview' : '/today');
