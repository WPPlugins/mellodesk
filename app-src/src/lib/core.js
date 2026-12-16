import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from 'react';

const W = window.MelloDesk || { root: '/wp-json/mellodesk/v1/admin', nonce: '', boot: {} };
export const BOOT = W;

/* ---------------- API ---------------- */

export class ApiError extends Error {
  constructor(message, status) {
    super(message);
    this.status = status;
  }
}

export async function api(path, { method = 'GET', body, query, form } = {}) {
  let url = W.root + path;
  if (query) {
    const q = new URLSearchParams();
    Object.entries(query).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '' && v !== false) q.append(k, v === true ? '1' : v);
    });
    const s = q.toString();
    if (s) url += (url.includes('?') ? '&' : '?') + s;
  }
  const headers = { 'X-WP-Nonce': W.nonce };
  let payload;
  if (form) payload = form;
  else if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  let res;
  try {
    res = await fetch(url, { method, headers, body: payload, credentials: 'same-origin' });
  } catch (e) {
    throw new ApiError('Could not reach your site. Check your connection and try again.', 0);
  }
  let data = null;
  const text = await res.text();
  try {
    data = text ? JSON.parse(text) : null;
  } catch (e) {
    throw new ApiError(res.ok ? 'The server sent something unexpected. A PHP notice may be breaking the response.' : `Server error (${res.status}).`, res.status);
  }
  if (!res.ok) {
    if (res.status === 403 && data && data.code === 'rest_cookie_invalid_nonce') {
      throw new ApiError('Your login session expired. Reload the page.', 403);
    }
    if (data && data.code === 'internal_server_error') {
      const e = (data.data && data.data.error) || {};
      const mem = /Allowed memory size/.test(e.message || '');
      throw new ApiError(mem ? 'Your site ran out of PHP memory doing this. Ask your host to raise the memory limit (WP_MEMORY_LIMIT), or turn off plugins you do not use.' : `Your site hit a PHP error${e.message ? `: ${e.message}` : '.'}`, res.status);
    }
    throw new ApiError((data && data.message) || `Something went wrong (${res.status}).`, res.status);
  }
  return data;
}

/** Load data for a page. Returns { data, error, loading, reload, setData }. */
export function useApi(path, query, deps = []) {
  const t = tick.use();
  const [state, setState] = useState({ data: null, error: null, loading: true });
  const seq = useRef(0);
  const key = path + JSON.stringify(query || {});
  const load = useCallback(
    (quiet) => {
      if (!path) return Promise.resolve();
      const n = ++seq.current;
      if (!quiet) setState((s) => ({ ...s, loading: true, error: null }));
      return api(path, { query })
        .then((data) => n === seq.current && setState({ data, error: null, loading: false }))
        .catch((error) => n === seq.current && setState((s) => ({ data: s.data, error, loading: false })));
    },
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [key, ...deps]
  );
  const first = useRef(true);
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    load(true);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [t]);
  useEffect(() => {
    load();
  }, [load]);
  return {
    ...state,
    reload: () => load(true),
    setData: (fn) => setState((s) => ({ ...s, data: typeof fn === 'function' ? fn(s.data) : fn })),
  };
}

export function useDebounced(value, ms = 300) {
  const [v, setV] = useState(value);
  useEffect(() => {
    const t = setTimeout(() => setV(value), ms);
    return () => clearTimeout(t);
  }, [value, ms]);
  return v;
}

/* ---------------- Router (hash based, works inside wp-admin) ---------------- */

const listeners = new Set();
function current() {
  const h = window.location.hash.replace(/^#/, '') || '/';
  const [path, qs] = h.split('?');
  return { path: path || '/', query: Object.fromEntries(new URLSearchParams(qs || '')), href: h };
}
let snap = current();
function onHistory() {
  const next = current();
  if (next.href === snap.href) return;
  snap = next;
  listeners.forEach((l) => l());
}
window.addEventListener('hashchange', onHistory);
window.addEventListener('popstate', onHistory);
let guard = null;
/** A page with unsaved work can block navigation (returns a message, or null). */
export function setLeaveGuard(fn) {
  guard = fn;
}
export function navigate(to, { replace, force } = {}) {
  if (guard && !force) {
    const msg = guard();
    if (msg && !window.confirm(msg)) return;
  }
  if (!force) guard = null;
  const url = '#' + to;
  if (replace) window.history.replaceState(null, '', url);
  else window.history.pushState(null, '', url);
  snap = current();
  listeners.forEach((l) => l());
  const main = document.querySelector('.m-main');
  if (main) main.scrollTop = 0;
}
export function useRoute() {
  return useSyncExternalStore(
    (l) => {
      listeners.add(l);
      return () => listeners.delete(l);
    },
    () => snap
  );
}
/** Match "/contacts/:id" against a path → params or null. */
export function match(pattern, path) {
  const a = pattern.split('/').filter(Boolean);
  const b = path.split('/').filter(Boolean);
  if (a.length !== b.length) return null;
  const params = {};
  for (let i = 0; i < a.length; i++) {
    if (a[i].startsWith(':')) params[a[i].slice(1)] = decodeURIComponent(b[i]);
    else if (a[i] !== b[i]) return null;
  }
  return params;
}
export function withQuery(path, q) {
  const s = new URLSearchParams(Object.entries(q).filter(([, v]) => v !== '' && v !== undefined && v !== null && v !== false)).toString();
  return s ? `${path}?${s}` : path;
}

/* ---------------- Small global stores: toasts, boot refresh ---------------- */

function store(initial) {
  let value = initial;
  const ls = new Set();
  return {
    get: () => value,
    set: (v) => {
      value = typeof v === 'function' ? v(value) : v;
      ls.forEach((l) => l());
    },
    use: () =>
      useSyncExternalStore(
        (l) => {
          ls.add(l);
          return () => ls.delete(l);
        },
        () => value
      ),
  };
}

export const toasts = store([]);
/** Bumped by the top-bar refresh button: every open page reloads its data. */
export const tick = store(0);
let toastId = 0;
export function toast(message, tone = 'success') {
  if (!message) return;
  const id = ++toastId;
  toasts.set((t) => [...t.slice(-3), { id, message, tone }]);
  setTimeout(() => toasts.set((t) => t.filter((x) => x.id !== id)), tone === 'error' ? 7000 : 4200);
}
export function toastError(e) {
  toast(e && e.message ? e.message : String(e), 'error');
}

export const bootStore = store(W.boot || {});
export function refreshBoot() {
  return api('/boot')
    .then((b) => bootStore.set(b))
    .catch(() => {});
}

/** Run an API action, show its message, return the data (or null on error). */
export async function act(promise, { quiet } = {}) {
  try {
    const d = await promise;
    if (!quiet && d && d.message) toast(d.message, d.warning ? 'warning' : 'success');
    refreshBoot();
    return d || {};
  } catch (e) {
    toastError(e);
    return null;
  }
}
