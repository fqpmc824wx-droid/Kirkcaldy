import { render } from 'preact';
import './styles/tokens.css';
import './styles/app.css';
import './styles/ds.css';
import { App } from './app';
import spriteUrl from './ui/sprite.svg';
import { setHooks, activity } from './api/client';
import { curtainStore, meStore, netStore, reauthStore, signedOutNote } from './lib/state';
import { goPath } from './lib/router';
import { toast, dismissToast } from './ui/kit';
import { applyTheme } from './shell/shell';
import { api } from './api/endpoints';

applyTheme();
// The icon sprite is a hashed static file (cached by the service worker), not JS: it stays out of the
// 80 KB budget. Its root keeps class="sprite", so every <use href="#i-…"> works once it lands.
fetch(spriteUrl).then((r) => (r.ok ? r.text() : '')).then((t) => { if (t) document.body.insertAdjacentHTML('afterbegin', t); }).catch(() => {});

let poorToast = 0;
setHooks({
  signedOut(code, p) {
    meStore.set(null);
    // A one-tap-link device has no password to sign back in with: the login card says so (CONTRACT §2.2).
    if (p.sign_in === 'link') {
      signedOutNote.text = p.detail || '';
      goPath(code === 'session_expired' ? '/login?expired=device' : '/login?link=1');
    } else goPath(code === 'session_expired' ? '/login?expired=1' : '/login');
  },
  idleLocked() {
    return new Promise<boolean>((resolve) => {
      curtainStore.set((c) => ({ open: true, resolvers: [...c.resolvers, resolve] }));
    });
  },
  totpSetup() { void api.me().then((me) => meStore.set(me)).catch(() => {}); },
  reauth(detail) {
    return new Promise<boolean>((resolve) => {
      reauthStore.set((r) => ({ open: true, detail, resolvers: [...r.resolvers, resolve] }));
    });
  },
  connectivity(online, lastOkAt) { netStore.set((n) => ({ ...n, online, lastOkAt })); },
  poorSignal(on) {
    if (on) poorToast = toast("Saving… poor signal, we'll keep trying.", { ms: 31000 });
    else if (poorToast) { dismissToast(poorToast); poorToast = 0; }
  },
});

// Reading counts as activity: at most one touch a minute on keydown/pointerdown (CONTRACT §2.3).
let lastTouch = 0;
const touch = () => {
  const me = meStore.get();
  if (!me || me.session.state !== 'active' || curtainStore.get().open) return;
  const now = Date.now();
  if (now - Math.max(lastTouch, activity.last()) < 60000) return;
  lastTouch = now;
  void api.touch().catch(() => {});
};
addEventListener('keydown', touch, { passive: true });
addEventListener('pointerdown', touch, { passive: true });

// App shell only; never patient data (sw.js never caches /api/).
if ('serviceWorker' in navigator && window.isSecureContext) {
  addEventListener('load', () => { navigator.serviceWorker.register('/sw.js').catch(() => {}); });
}

render(<App />, document.getElementById('app')!);
