// The one fetch wrapper (CONTRACT.md §1–§4).
// - Same origin, cookie session; the CSRF token lives in memory only (never localStorage).
// - X-CSRF-Token on every unsafe method; the browser adds Origin itself.
// - ETag / If-None-Match on GETs; 304 = "unchanged", the last body is kept in memory only.
// - Polls send X-KD-Background: 1 so they don't count as activity for the idle lock.
// - Errors are problem+json: switch on `code`, show `detail` as is.
// - Writes are never queued offline: they retry for up to 30 s on a network failure
//   ("Saving… poor signal, we'll keep trying."), then fail with "Not saved. Try again."

export interface Problem {
  type?: string; title?: string; status: number; code: string; detail?: string;
  fields?: Record<string, string>; current?: unknown; retry_after?: number; request_id?: string;
  [k: string]: unknown;
}

export class ApiError extends Error {
  status: number;
  code: string;
  detail: string;
  fields: Record<string, string>;
  problem: Problem;
  constructor(p: Problem) {
    super(p.detail || p.title || p.code);
    this.status = p.status;
    this.code = p.code;
    this.detail = p.detail || p.title || 'Something went wrong. Try again.';
    this.fields = p.fields || {};
    this.problem = p;
  }
}

export interface ClientHooks {
  /** 401 unauthenticated / session_expired: go to /login (problem.sign_in === 'link' for a one-tap-link device). */
  signedOut(code: string, problem: Problem): void;
  /** 401 idle_locked: show the curtain; resolves true once unlocked (then the request is retried). */
  idleLocked(): Promise<boolean>;
  /** 403 totp_setup_required. */
  totpSetup(): void;
  /** 403 reauth_required: ask for the password or code; resolves true to retry. */
  reauth(detail: string): Promise<boolean>;
  /** Connectivity changed (true = online). */
  connectivity(online: boolean, lastOkAt: number): void;
  /** A write is struggling (true) or finished struggling (false). */
  poorSignal(on: boolean): void;
}

const noop = () => {};
let hooks: ClientHooks = {
  signedOut: noop, idleLocked: async () => false, totpSetup: noop, reauth: async () => false,
  connectivity: noop, poorSignal: noop,
};
export function setHooks(h: Partial<ClientHooks>) { hooks = { ...hooks, ...h }; }

let csrf = '';
export function setCsrf(token: string | undefined | null) { if (token) csrf = token; }
export function clearClientState() { csrf = ''; cache.clear(); }
/** Forget cached GET bodies (the idle curtain: no patient data kept behind the lock). The CSRF token stays for Unlock. */
export function clearCache() { cache.clear(); }

const cache = new Map<string, { etag: string; body: unknown }>();
let lastActivityAt = 0;
let lastOkAt = 0;
let online = true;
export const activity = { last: () => lastActivityAt, lastOk: () => lastOkAt };

export interface ReqOpts {
  background?: boolean;
  /** Don't run the idle / reauth / signed-out hooks (sign-in screens handle their own errors). */
  raw?: boolean;
  signal?: AbortSignal;
  /** A POST that only reads (search, B4): no write retries or "Not saved" wording. */
  read?: boolean;
}

const UNSAFE = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));

function setOnline(v: boolean) {
  if (v) lastOkAt = Date.now();
  if (v !== online) { online = v; hooks.connectivity(v, lastOkAt); }
}

async function send(method: string, path: string, body: unknown, opts: ReqOpts): Promise<Response> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (UNSAFE.has(method) && csrf) headers['X-CSRF-Token'] = csrf;
  if (opts.background) headers['X-KD-Background'] = '1';
  const hit = method === 'GET' ? cache.get(path) : undefined;
  if (hit) headers['If-None-Match'] = hit.etag;
  return fetch(path, {
    method, headers, body: body === undefined ? undefined : JSON.stringify(body),
    credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: opts.signal,
  });
}

export async function request<T>(method: string, path: string, body?: unknown, opts: ReqOpts = {}): Promise<T> {
  const unsafe = UNSAFE.has(method) && !opts.read;
  let res: Response | null = null;
  const started = Date.now();
  let struggling = false;
  for (let attempt = 0; ; attempt++) {
    try {
      res = await send(method, path, body, opts);
      break;
    } catch (e) {
      if ((e as Error).name === 'AbortError') throw e;
      setOnline(false);
      if (!unsafe || Date.now() - started > 30000) {
        if (struggling) hooks.poorSignal(false);
        throw new ApiError({ status: 0, code: 'network', detail: unsafe ? 'Not saved. Try again.' : 'No signal. We\'ll keep trying.' });
      }
      if (!struggling) { struggling = true; hooks.poorSignal(true); }
      await sleep(Math.min(1000 * 2 ** attempt, 5000));
    }
  }
  if (struggling) hooks.poorSignal(false);
  setOnline(true);
  if (!opts.background && res.status < 500) lastActivityAt = Date.now();

  if (res.status === 304) {
    const hit = cache.get(path);
    if (hit) return hit.body as T;
  }
  if (res.status === 204) return undefined as T;

  const type = res.headers.get('Content-Type') || '';
  let data: unknown = null;
  if (type.includes('json')) {
    try { data = await res.json(); } catch { data = null; }
  }
  if (res.ok) {
    const etag = res.headers.get('ETag');
    if (method === 'GET' && etag) cache.set(path, { etag, body: data });
    return data as T;
  }

  const p: Problem = data && typeof data === 'object' && 'code' in (data as object)
    ? (data as Problem)
    : { status: res.status, code: res.status === 501 ? 'not_implemented' : 'server_error', detail: 'Something went wrong. Try again.' };
  p.status = res.status;
  const err = new ApiError(p);
  if (opts.raw) throw err;

  if (p.code === 'unauthenticated' || p.code === 'session_expired') {
    clearClientState();
    hooks.signedOut(p.code, p);
    throw err;
  }
  if (p.code === 'idle_locked') {
    if (await hooks.idleLocked()) return request<T>(method, path, body, opts);
    throw err;
  }
  if (p.code === 'totp_setup_required') { hooks.totpSetup(); throw err; }
  if (p.code === 'reauth_required') {
    if (await hooks.reauth(err.detail)) return request<T>(method, path, body, { ...opts, raw: true });
    throw err;
  }
  throw err;
}

export const http = {
  get: <T>(path: string, opts?: ReqOpts) => request<T>('GET', path, undefined, opts),
  post: <T>(path: string, body?: unknown, opts?: ReqOpts) => request<T>('POST', path, body, opts),
  put: <T>(path: string, body?: unknown, opts?: ReqOpts) => request<T>('PUT', path, body, opts),
  patch: <T>(path: string, body?: unknown, opts?: ReqOpts) => request<T>('PATCH', path, body, opts),
  del: <T>(path: string, body?: unknown, opts?: ReqOpts) => request<T>('DELETE', path, body, opts),
};

/** Builds a query string, dropping empty values. */
export function qs(params: Record<string, string | number | boolean | null | undefined>): string {
  const u = new URLSearchParams();
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined || v === null || v === '' || v === false) continue;
    u.set(k, String(v));
  }
  const s = u.toString();
  return s ? `?${s}` : '';
}
