import { useSyncExternalStore } from 'react';
import { api } from './api';

/** The teacher's interface preferences. They live on the server (data/preferences.json), never in the browser. */
export interface ServerPrefs {
  lang?: 'en' | 'cs';
  theme?: 'system' | 'light' | 'dark';
  markingByQuestion?: boolean;
  defaultTabs?: Record<string, string>;
  shortcuts?: { show?: boolean; keys?: Record<string, string>; hidden?: Record<string, boolean> };
}

let state: ServerPrefs = {};
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());

/** Replace everything with what the server sent (on load, login and logout). */
export function loadPrefs(p: ServerPrefs | null | undefined) {
  state = p && typeof p === 'object' ? p : {};
  notify();
}

export const getPrefs = () => state;

/** Apply a change at once and save it on the server. */
export function updatePrefs(patch: ServerPrefs) {
  state = { ...state, ...patch };
  notify();
  api.put('preferences', patch).catch(() => {});
}

export function subscribePrefs(cb: () => void) {
  listeners.add(cb);
  return () => listeners.delete(cb);
}

export function usePrefsStore(): ServerPrefs {
  return useSyncExternalStore(subscribePrefs, getPrefs);
}
