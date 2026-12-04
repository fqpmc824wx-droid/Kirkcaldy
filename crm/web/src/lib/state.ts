// App-wide state: who is signed in, the shell counts, connectivity, the idle curtain, re-auth.
import { store } from './store';
import type { Me, Shell } from '../api/types';

export const meStore = store<Me | null>(null);
export const shellStore = store<Shell | null>(null);
export const netStore = store<{ online: boolean; lastOkAt: number; poorSignal: boolean }>({ online: true, lastOkAt: Date.now(), poorSignal: false });
export const curtainStore = store<{ open: boolean; resolvers: Array<(ok: boolean) => void> }>({ open: false, resolvers: [] });
export const reauthStore = store<{ open: boolean; detail: string; resolvers: Array<(ok: boolean) => void> }>({ open: false, detail: '', resolvers: [] });
/** Search focus requests from the top bar ("They rang us" sets the caller-ID hint). */
export const searchStore = store<{ focusAt: number; rang: boolean }>({ focusAt: 0, rang: false });
/** "Add someone" sheet, optionally prefilled from a search with no match. */
export const addStore = store<{ open: boolean; phone?: string; name?: string }>({ open: false });
/** People search text: memory only, never in the address or history (B4). */
export const peopleQ = store('');

export const can = (perm: string): boolean => !!meStore.get()?.permissions?.includes(perm);
export const isOwner = (): boolean => meStore.get()?.user.role === 'owner';
/** The server's words when a one-tap-link device was signed out (shown on the login card, memory only). */
export const signedOutNote = { text: '' };
/** Signed in with a one-tap link (no password, CONTRACT §2.2). */
export const isLinkSession = (): boolean => meStore.get()?.session.kind === 'device';
