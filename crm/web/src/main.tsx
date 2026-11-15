import { render } from 'preact';
import './styles/tokens.css';
import './styles/app.css';
import { App } from './app';
import { SPRITE } from './ui/sprite.gen';
import { setHooks, activity } from './api/client';
import { curtainStore, meStore, netStore, reauthStore } from './lib/state';
import { goPath } from './lib/router';
import { toast, dismissToast } from './ui/kit';
import { applyTheme } from './shell/shell';
import { api } from './api/endpoints';

applyTheme();
document.body.insertAdjacentHTML('afterbegin', SPRITE);

let poorToast = 0;
setHooks({
  signedOut(code) {
    meStore.set(null);
    goPath(code === 'session_expired' ? '/login?expired=1' : '/login');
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
