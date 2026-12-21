import { useCallback, useEffect, useRef, useState } from 'react';
import { App } from 'antd';
import { api, ApiError } from './api';

/** Loads GET `path` (null = skip), exposes reload() and keeps the previous data while reloading. */
export function useLoad<T = any>(path: string | null, opts: { pollMs?: number } = {}) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<ApiError | null>(null);
  const [loading, setLoading] = useState(true);
  const [updatedAt, setUpdatedAt] = useState<number>(0);
  const seq = useRef(0);
  const load = useCallback(
    (silent = false) => {
      if (path === null) return Promise.resolve();
      const mine = ++seq.current;
      if (!silent) setLoading(true);
      return api
        .get<T>(path)
        .then((d) => {
          if (mine !== seq.current) return;
          setData(d);
          setError(null);
          setUpdatedAt(Date.now());
        })
        .catch((e: ApiError) => {
          if (mine === seq.current) setError(e);
        })
        .finally(() => {
          if (mine === seq.current) setLoading(false);
        });
    },
    [path],
  );
  useEffect(() => {
    setData(null);
    load();
  }, [load]);
  useEffect(() => {
    if (!opts.pollMs) return;
    const id = window.setInterval(() => {
      if (!document.hidden) load(true);
    }, opts.pollMs);
    return () => window.clearInterval(id);
  }, [load, opts.pollMs]);
  return { data, error, loading, reload: () => load(true), reloadWithSpinner: () => load(false), updatedAt, setData };
}

/** Runs a mutation, reports errors through a toast and returns whether it worked. */
export function useAction() {
  const { message } = App.useApp();
  return useCallback(
    async <T,>(fn: () => Promise<T>, success?: string): Promise<{ ok: true; data: T } | { ok: false; error: ApiError }> => {
      try {
        const data = await fn();
        if (success) message.success(success);
        return { ok: true, data };
      } catch (e) {
        const err = e instanceof ApiError ? e : new ApiError(String(e), 0);
        message.error(err.message);
        return { ok: false, error: err };
      }
    },
    [message],
  );
}

export function useIsMobile(breakpoint = 768) {
  const [mobile, setMobile] = useState(() => window.innerWidth < breakpoint);
  useEffect(() => {
    const on = () => setMobile(window.innerWidth < breakpoint);
    window.addEventListener('resize', on);
    return () => window.removeEventListener('resize', on);
  }, [breakpoint]);
  return mobile;
}

/** Warns before leaving while `dirty` (browser close/reload; in-app links ask via the page). */
export function useBeforeUnload(dirty: boolean) {
  useEffect(() => {
    if (!dirty) return;
    const on = (e: BeforeUnloadEvent) => {
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', on);
    return () => window.removeEventListener('beforeunload', on);
  }, [dirty]);
}
